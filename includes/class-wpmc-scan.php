<?php
if (!defined('ABSPATH')) exit;

/**
 * Resumable, time-boxed scan. Every AJAX step runs one phase for ~6 seconds and saves a cursor, so large
 * sites never hit PHP time limits and an interrupted scan can simply continue. Each step always completes at
 * least one batch, so it makes progress even if setup work already used up the time budget.
 */
final class WPMC_Scan {
    const OPT    = 'wpmc_job';
    const LAST   = 'wpmc_last';
    const LOCK   = 'wpmc_lock';
    const BUDGET = 12.0;

    const PHASES = ['meta', 'fs', 'classify', 'refs_posts', 'refs_postmeta', 'refs_options', 'refs_termmeta',
                    'refs_usermeta', 'refs_files', 'hash', 'sig', 'pairs', 'group', 'decide', 'unused', 'done'];

    const LABELS = [
        'meta' => 'Reading Media Library records', 'fs' => 'Listing files in uploads', 'classify' => 'Classifying files',
        'refs_posts' => 'Looking for references: posts', 'refs_postmeta' => 'Looking for references: post meta',
        'refs_options' => 'Looking for references: settings', 'refs_termmeta' => 'Looking for references: term meta',
        'refs_usermeta' => 'Looking for references: user meta', 'refs_files' => 'Looking for references: theme and CSS files',
        'hash' => 'Comparing file contents (SHA-256)', 'sig' => 'Computing image signatures', 'pairs' => 'Finding visually similar images',
        'group' => 'Building groups', 'decide' => 'Applying keep/review rules', 'unused' => 'Finding unused Media Library items', 'done' => 'Finishing',
    ];

    const TOKEN_U = '#[\p{L}\p{N}_%.+@~-]+\.(?:jpe?g|png|gif|webp|avif|bmp|tiff?)(?![\p{L}\p{N}])#iu';
    const TOKEN_A = '#[A-Za-z0-9_%.+@~-]+\.(?:jpe?g|png|gif|webp|avif|bmp|tiff?)(?![A-Za-z0-9])#i';
    const ID_KEYS = ['_thumbnail_id', '_product_image_gallery', 'site_icon', 'custom_logo', '_wp_user_avatar', 'wp_user_avatar',
                     'thumbnail_id', 'site_logo', 'woocommerce_placeholder_image', '_menu_item_object_id'];   // 1.24.0: term thumbnails, site logo, Woo placeholder, menu links to attachments
    /**
     * 1.24.0: names of fields, JSON keys, serialized keys and shortcode attributes whose number is taken as a Media
     * Library ID (page builders, ACF, widgets, theme settings). Too many is safe: a number that is not an image ID only
     * keeps an image that is in fact unused.
     */
    const IMG_KEY = '/(?:image|img|photo|picture|logo|icon|avatar|thumb|banner|background|(?:^|[-_])bg|hero|gallery|media|attachment|placeholder|portrait|cover|slide|poster|favicon|(?:^|[-_])ids?$|[a-z]Ids?$|^ID$)/i';
    /** Meta keys without an underscore whose numbers are counters or settings, not Media Library IDs. */
    const NUM_KEY_DENY = '/(?:^|_)(?:count|order|sales|total|level|rating|price|stock|qty|quantity|time|date|version|views|position|priority|parent|width|height|size|limit|number|year|month|day|hour|minute)s?$/i';
    const THEME_FILE_CAP = 4000;

    /**
     * 1.24.2: options that are a background work queue, not a use. WooCommerce's thumbnail regeneration
     * (WC_Regenerate_Images_Request, a WP_Background_Process) keeps the attachment IDs it still has to regenerate in
     * temporary options wc_regenerate_images_batch_<hash> ("attachment_id";i:12;), which looked like 12 being used.
     * Skipped by the scan and by the live re-check before a move (WPMC_Unused). Everything else stays a use.
     */
    const QUEUE_OPT = 'wc_regenerate_images_batch_';

    static function job() { $j = get_option(self::OPT); return is_array($j) ? $j : null; }
    static function last() { $l = get_option(self::LAST); return is_array($l) ? $l : null; }
    private static function save($j) { update_option(self::OPT, $j, false); }

    /** The primary roles, as prepare() arguments for "role IN (…)". */
    private static function primary_args() {
        return array_values(WPMC_Rules::PRIMARY);
    }

    /** Many small writes in one transaction: one disk flush per batch instead of one per row. */
    private static function begin() {
        global $wpdb;
        $wpdb->query('START TRANSACTION');
    }

    private static function commit() {
        global $wpdb;
        $wpdb->query('COMMIT');
    }

    // ---- AJAX entry points -------------------------------------------------------------

    static function ajax_start() {
        WPMC_Admin::auth();
        global $wpdb;
        WPMC_DB::maybe_install();
        if (self::job()) wp_send_json_error(__('A scan is already unfinished. Continue or stop it first.', 'clearyvo-media-cleanup'));
        $u = WPMC_Images::uploads();
        if ($u['base'] === '' || $u['err']) wp_send_json_error(__('The uploads folder is not accessible.', 'clearyvo-media-cleanup'));
        if (get_transient(self::LOCK)) wp_send_json_error(__('Another request is running. Try again in a moment.', 'clearyvo-media-cleanup'));
        foreach (['files', 'edges', 'scanfiles', 'refs'] as $t) $wpdb->query($wpdb->prepare('TRUNCATE TABLE %i', WPMC_DB::t($t)));
        if (class_exists('WPMC_Live', false)) WPMC_Live::reset();   // 1.26.3: the live-page check belongs to one scan
        $j = ['phase' => 'meta', 'cur' => 0, 'started' => time(), 'incomplete' => [], 'notes' => [], 'ref_ok' => true, 'missing' => 0];
        self::save($j);
        wp_send_json_success(['done' => false, 'message' => __('Scan started.', 'clearyvo-media-cleanup'), 'pct' => 0]);
    }

    static function ajax_step() {
        WPMC_Admin::auth();
        $j = self::job();
        if (!$j) wp_send_json_error(__('No active scan.', 'clearyvo-media-cleanup'));
        if (get_transient(self::LOCK)) wp_send_json_success(['done' => false, 'wait' => true, 'message' => __('Waiting for the previous step to finish…', 'clearyvo-media-cleanup'), 'pct' => self::pct($j)]);
        set_transient(self::LOCK, 1, 60);
        // A fatal error (memory limit, a crashing decoder) skips try/catch and the code below. Without
        // this handler the lock stayed set for 60 s and the browser only saw an HTML error page.
        self::$in_step = true; self::$current = '';
        // Stray output of other code (notices, echo in hooks) would break the JSON answer: it is caught here and
        // discarded before the answer is sent, on every path (the fatal-error path cleans it in on_shutdown()).
        ob_start();
        $level = ob_get_level();
        register_shutdown_function([__CLASS__, 'on_shutdown']);
        // WordPress' own fatal error handler runs first and ends the request with wp_die(), so the
        // shutdown function above would never run. Hook into it instead.
        add_filter('wp_php_error_message', [__CLASS__, 'on_wp_fatal'], 1, 1);
        try {
            function_exists( 'set_time_limit' ) && @set_time_limit(90);
            $step_start = microtime(true);
            $deadline = $step_start + self::BUDGET;
            if ($j['phase'] === 'done') {
                self::finish($j);
                delete_transient(self::LOCK);
                $reply = [true, ['done' => true, 'message' => __('Scan finished.', 'clearyvo-media-cleanup'), 'pct' => 100]];
            } else {
                // Short phases are chained inside one request while time is left: every request pays the full
                // WordPress start-up (all plugins load), which on busy sites costs more than the work itself.
                do {
                    $phase = $j['phase'];
                    $t0 = microtime(true);
                    $finished = self::run($j, $deadline);
                    self::$current = '';
                    // Where the time goes: work per phase, and WordPress start-up per request.
                    $tm = $j['timing'][$phase] ?? [0, 0];
                    $j['timing'][$phase] = [$tm[0] + (microtime(true) - $t0), $tm[1] + 1];
                    if ($finished) {
                        $next = self::PHASES[array_search($phase, self::PHASES, true) + 1];
                        $j['phase'] = $next; $j['cur'] = 0;
                        unset($j['prog']);
                        if ($next === 'fs') $j['dirs'] = [''];
                        if ($next === 'refs_files') $j['built'] = false;
                    }
                } while ($finished && $j['phase'] !== 'done' && microtime(true) < $deadline - 1.0);
                if (!empty($_SERVER['REQUEST_TIME_FLOAT'])) $j['boot'] = ($j['boot'] ?? 0) + max(0, $step_start - (float) $_SERVER['REQUEST_TIME_FLOAT']);
                self::save($j);
                delete_transient(self::LOCK);
                $reply = [true, ['done' => false, 'message' => self::message($j), 'pct' => self::pct($j)]];
            }
        } catch (Throwable $e) {
            delete_transient(self::LOCK);
            $reply = [false, $e->getMessage()];
        } finally {
            self::$in_step = false;
            while (ob_get_level() >= $level && ob_get_level() > 0) ob_end_clean();
        }
        if ($reply[0]) wp_send_json_success($reply[1]);
        wp_send_json_error($reply[1]);
    }

    /** Set during a step; on_shutdown() only acts when PHP died inside one. */
    private static $in_step = false;
    /** The file (or group) being worked on, for the error message. */
    static $current = '';

    static function on_wp_fatal($message) {
        if (!self::$in_step) return $message;
        self::on_shutdown();
        exit;
    }

    static function on_shutdown() {
        if (!self::$in_step) return;
        $e = error_get_last();
        if (!$e || !in_array($e['type'], [E_ERROR, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR, E_RECOVERABLE_ERROR], true)) return;
        self::$in_step = false;
        delete_transient(self::LOCK);
        $msg = trim(preg_replace('/\s+in \/.*$/s', '', (string) $e['message']));
        if (strlen($msg) > 200) $msg = substr($msg, 0, 200) . '…';
        $j = self::job();
        if (self::$current !== '') {
            // Signature and decision steps mark their item before working on it, so it is skipped next time.
            $out = sprintf(/* translators: %1$s: value, %2$s: value */ __('PHP error while processing %1$s: %2$s (skipped, the scan continues)', 'clearyvo-media-cleanup'), self::$current, $msg);
            if ($j) { $j['notes'][] = sprintf(/* translators: %1$s: value, %2$s: value */ __('PHP stopped while processing %1$s (%2$s). This file was skipped.', 'clearyvo-media-cleanup'), self::$current, $msg); self::save($j); }
        } else {
            $out = sprintf(/* translators: %1$s: value, %2$s: value */ __('PHP error during "%1$s": %2$s', 'clearyvo-media-cleanup'), self::label($j['phase'] ?? ''), $msg);
        }
        while (ob_get_level() > 0) @ob_end_clean();
        if (!headers_sent()) {
            if (function_exists('status_header')) status_header(200);
            header('Content-Type: application/json; charset=' . get_option('blog_charset'));
        }
        echo wp_json_encode(['success' => false, 'data' => $out]);
    }

    static function ajax_cancel() {
        WPMC_Admin::auth();
        delete_option(self::OPT);
        delete_transient(self::LOCK);
        wp_send_json_success(['message' => __('Scan stopped.', 'clearyvo-media-cleanup')]);
    }

    private static function pct($j) {
        $i = array_search($j['phase'], self::PHASES, true);
        $f = 0;
        if (!empty($j['prog']['tot'])) $f = min(1, $j['prog']['done'] / $j['prog']['tot']);
        return (int) floor(100 * ($i + $f) / (count(self::PHASES) - 1));
    }

    // ---- in-phase progress (long phases report "done / total" and an estimate) ----------

    private static function prog_init(array &$j, $tot, $done = 0) {
        $now = time();
        $j['prog'] = ['tot' => (int) $tot, 'done' => (int) $done, 't0' => $now, 'd0' => (int) $done, 'tl' => $now];
    }

    private static function prog_set(array &$j, $done) {
        if (!isset($j['prog'])) return;
        $now = time();
        // A pause (page closed, scan resumed later) must not count as slow progress.
        if ($now - $j['prog']['tl'] > 120) { $j['prog']['t0'] = $now; $j['prog']['d0'] = $j['prog']['done']; }
        $j['prog']['done'] = min((int) $done, $j['prog']['tot']);
        $j['prog']['tl'] = $now;
    }

    static function label($phase) {
        switch ($phase) {
            case 'meta':          return __('Reading the Media Library', 'clearyvo-media-cleanup');
            case 'fs':            return __('Listing files in the uploads folder', 'clearyvo-media-cleanup');
            case 'classify':      return __('Sorting files', 'clearyvo-media-cleanup');
            case 'refs_posts':    return __('Checking where images are used: posts and pages', 'clearyvo-media-cleanup');
            case 'refs_postmeta': return __('Checking where images are used: post data', 'clearyvo-media-cleanup');
            case 'refs_options':  return __('Checking where images are used: settings', 'clearyvo-media-cleanup');
            case 'refs_termmeta': return __('Checking where images are used: categories', 'clearyvo-media-cleanup');
            case 'refs_usermeta': return __('Checking where images are used: users', 'clearyvo-media-cleanup');
            case 'refs_files':    return __('Checking where images are used: theme and CSS files', 'clearyvo-media-cleanup');
            case 'hash':          return __('Comparing file contents', 'clearyvo-media-cleanup');
            case 'sig':           return __('Comparing pictures', 'clearyvo-media-cleanup');
            case 'pairs':         return __('Looking for matching pictures', 'clearyvo-media-cleanup');
            case 'group':         return __('Grouping', 'clearyvo-media-cleanup');
            case 'decide':        return __('Deciding what stays', 'clearyvo-media-cleanup');
            case 'unused':        return __('Finding Media Library items that are not used anywhere', 'clearyvo-media-cleanup');
            case 'done':          return __('Finishing', 'clearyvo-media-cleanup');
        }
        return (string) $phase;
    }

    static function message($j) {
        $msg = self::label($j['phase']);
        $p = $j['prog'] ?? null;
        if (!$p || empty($p['tot'])) return $msg . '…';
        $fmt = function ($n) { return class_exists('WPSiteChecker_Family') ? WPSiteChecker_Family::num($n) : number_format($n); };
        $msg .= ': ' . $fmt($p['done']) . ' / ' . $fmt($p['tot']);
        $el = time() - $p['t0']; $dn = $p['done'] - $p['d0'];
        if ($el >= 15 && $dn > 0 && $p['done'] < $p['tot']) {
            $left = (int) ceil(($p['tot'] - $p['done']) * $el / $dn / 60);
            $msg .= ' ' . sprintf(/* translators: %d: number */ _n('(about %d minute left)', '(about %d minutes left)', $left, 'clearyvo-media-cleanup'), max(1, $left));
        }
        return $msg;
    }

    // ---- phase dispatcher ------------------------------------------------------------

    private static function run(array &$j, $dl) {
        switch ($j['phase']) {
            case 'meta':          return self::ph_meta($j, $dl);
            case 'fs':            return self::ph_fs($j, $dl);
            case 'classify':      return self::ph_classify($j, $dl);
            case 'refs_posts':    return self::ph_refs($j, $dl, 'posts');
            case 'refs_postmeta': return self::ph_refs($j, $dl, 'postmeta');
            case 'refs_options':  return self::ph_refs($j, $dl, 'options');
            case 'refs_termmeta': return self::ph_refs($j, $dl, 'termmeta');
            case 'refs_usermeta': return self::ph_refs($j, $dl, 'usermeta');
            case 'refs_files':    return self::ph_refs_files($j, $dl);
            case 'hash':          return self::ph_hash($j, $dl);
            case 'sig':           return self::ph_sig($j, $dl);
            case 'pairs':         return self::ph_pairs($j, $dl);
            case 'group':         return self::ph_group($j, $dl);
            case 'decide':        return self::ph_decide($j, $dl);
            case 'unused':        return self::ph_unused($j, $dl);
        }
        throw new Exception('Unknown phase');
    }

    // ---- helpers ---------------------------------------------------------------------

    static function relative($p) { return str_replace('\\', '/', ltrim((string) $p, '/\\')); }

    private static function base($path) {
        $b = basename($path);
        return function_exists('mb_substr') ? mb_substr($b, 0, 150, 'UTF-8') : substr($b, 0, 150);
    }

    /** Rows: [path, role, att_id, size, mtime, on_disk]. Known roles are never overwritten by '' rows. */
    private static function upsert(array $rows) {
        global $wpdb;
        if (!$rows) return;
        if (count($rows) > 300) { foreach (array_chunk($rows, 300) as $c) self::upsert($c); return; }
        $t = WPMC_DB::t('files');
        self::begin();
        foreach ($rows as $r) {
            $wpdb->query($wpdb->prepare(
                'INSERT INTO %i (path_hash,path,base,role,att_id,size,mtime,on_disk) VALUES (%s,%s,%s,%s,%d,%d,%d,%d)'
                . ' ON DUPLICATE KEY UPDATE size=IF(VALUES(on_disk)=1,VALUES(size),size), mtime=IF(VALUES(on_disk)=1,VALUES(mtime),mtime),'
                . " on_disk=GREATEST(on_disk,VALUES(on_disk)), role=IF(role='',VALUES(role),role), att_id=IF(att_id=0,VALUES(att_id),att_id)",
                $t, md5($r[0]), $r[0], self::base($r[0]), $r[1], (int) $r[2], (int) $r[3], (int) $r[4], (int) $r[5]
            ));
            if ($wpdb->last_error) { $err = $wpdb->last_error; self::commit(); throw new Exception(esc_html('Database error: ' . $err)); }
        }
        self::commit();
    }

    // ---- phases ----------------------------------------------------------------------

    private static function ph_meta(array &$j, $dl) {
        global $wpdb;
        for ($first = true; $first || microtime(true) < $dl; $first = false) {
            // 1.24.0: a Media Library item in the quarantine (its files are not in uploads) is not part of the library.
            $ids = $wpdb->get_col($wpdb->prepare("SELECT ID FROM %i WHERE post_type='attachment' AND post_status<>%s AND post_mime_type LIKE %s AND ID>%d ORDER BY ID LIMIT 200", $wpdb->posts, WPMC_Unused::STATUS, 'image/%', $j['cur']));
            if (!$ids) return true;
            update_meta_cache('post', $ids);
            $rows = [];
            foreach ($ids as $id) {
                $id = (int) $id; $j['cur'] = $id;
                $file = get_post_meta($id, '_wp_attached_file', true);
                if (!is_string($file) || $file === '') continue;
                $main = self::relative($file);
                $dir = dirname($main); $pre = ($dir === '.') ? '' : $dir . '/';
                $rows[] = [$main, 'original', $id, 0, 0, 0];
                $meta = get_post_meta($id, '_wp_attachment_metadata', true);
                if (is_array($meta)) {
                    if (!empty($meta['original_image'])) $rows[] = [$pre . basename($meta['original_image']), 'orig_image', $id, 0, 0, 0];
                    foreach (($meta['sizes'] ?? []) as $sz) {
                        if (!is_array($sz)) continue;
                        if (!empty($sz['file'])) $rows[] = [$pre . basename($sz['file']), 'size', $id, 0, 0, 0];
                        foreach (($sz['sources'] ?? []) as $src) if (is_array($src) && !empty($src['file'])) $rows[] = [$pre . basename($src['file']), 'size', $id, 0, 0, 0];
                    }
                    foreach (($meta['sources'] ?? []) as $src) if (is_array($src) && !empty($src['file'])) $rows[] = [$pre . basename($src['file']), 'size', $id, 0, 0, 0];
                }
                $bk = get_post_meta($id, '_wp_attachment_backup_sizes', true);
                if (is_array($bk)) foreach ($bk as $sz) if (is_array($sz) && !empty($sz['file'])) $rows[] = [$pre . basename($sz['file']), 'edit_backup', $id, 0, 0, 0];
            }
            self::upsert($rows);
        }
        return false;
    }

    private static function ph_fs(array &$j, $dl) {
        global $wpdb;
        $root = WPMC_Images::uploads()['base'];
        $rows = []; $sf = [];
        $skip_sites = is_multisite() && is_main_site();
        for ($first = true; !empty($j['dirs']) && ($first || microtime(true) < $dl); $first = false) {
            $dir = array_pop($j['dirs']);
            $abs = ($dir === '') ? $root : $root . '/' . $dir;
            $list = @scandir($abs);
            if ($list === false) { $j['incomplete'][] = sprintf(/* translators: %s: value */ __('Unreadable folder skipped: %s', 'clearyvo-media-cleanup'), $dir); continue; }
            foreach ($list as $n) {
                if ($n === '.' || $n === '..' || $n[0] === '.') continue;
                $rel = ($dir === '') ? $n : $dir . '/' . $n;
                $p = $abs . '/' . $n;
                if (is_link($p)) continue;
                if (is_dir($p)) {
                    if ($dir === '' && $n === 'sites' && $skip_sites) continue;
                    $j['dirs'][] = $rel;
                    continue;
                }
                if (WPMC_Images::is_image_name($n)) {
                    $st = @stat($p);
                    $rows[] = [$rel, '', 0, (int) ($st['size'] ?? 0), (int) ($st['mtime'] ?? 0), 1];
                    // Write in small batches: one folder can hold tens of thousands of files, and a single
                    // INSERT for all of them can exceed max_allowed_packet or the PHP memory limit.
                    if (count($rows) >= 300) { self::upsert($rows); $rows = []; }
                } elseif (preg_match('/\.css$/i', $n)) {
                    $sz = @filesize($p);
                    if ($sz !== false && $sz <= 1048576) $sf[] = $p;
                }
            }
            if (count($rows) >= 300) { self::upsert($rows); $rows = []; }
        }
        self::upsert($rows);
        self::add_scanfiles($sf);
        return empty($j['dirs']);
    }

    private static function add_scanfiles(array $paths) {
        global $wpdb;
        foreach (array_chunk($paths, 200) as $chunk) {
            self::begin();
            foreach ($chunk as $p) $wpdb->query($wpdb->prepare('INSERT INTO %i (abspath) VALUES (%s)', WPMC_DB::t('scanfiles'), $p));
            self::commit();
        }
    }

    private static function ph_classify(array &$j, $dl) {
        global $wpdb;
        $t = WPMC_DB::t('files');
        if (empty($j['missing_done'])) {
            $j['missing'] = (int) $wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM %i WHERE on_disk=0', $t));
            $wpdb->query($wpdb->prepare('DELETE FROM %i WHERE on_disk=0', $t));
            $j['missing_done'] = true;
        }
        for ($first = true; $first || microtime(true) < $dl; $first = false) {
            $rows = $wpdb->get_results($wpdb->prepare("SELECT id,path FROM %i WHERE role='' AND id>%d ORDER BY id LIMIT 500", $t, $j['cur']));
            if (!$rows) return true;
            $need = [];
            foreach ($rows as $r) {
                if (WPMC_Rules::is_backup($r->path) || WPMC_Rules::is_plugin_dir($r->path)) continue;
                foreach (WPMC_Rules::converted_partners($r->path) as $p) $need[md5($p)] = $p;
                foreach (WPMC_Rules::size_parents($r->path) as $p) $need[md5($p)] = $p;
            }
            $any = []; $reg = [];
            foreach (array_chunk(array_keys($need), 400) as $hashes) {
                foreach ($wpdb->get_results($wpdb->prepare('SELECT path,role FROM %i WHERE path_hash IN (' . implode(',', array_fill(0, count($hashes), '%s')) . ')', array_merge([$t], $hashes))) as $x) {
                    $any[$x->path] = true;
                    if (in_array($x->role, ['original', 'orig_image'], true)) $reg[$x->path] = true;
                }
            }
            $byRole = [];
            foreach ($rows as $r) {
                $j['cur'] = (int) $r->id;
                if (WPMC_Rules::is_backup($r->path)) { $byRole['backup_dir'][] = (int) $r->id; continue; }
                if (WPMC_Rules::is_plugin_dir($r->path)) { $byRole['plugin_dir'][] = (int) $r->id; continue; }
                $role = 'unregistered';
                foreach (WPMC_Rules::converted_partners($r->path) as $p) if (isset($any[$p])) { $role = 'converted'; break; }
                if ($role === 'unregistered') foreach (WPMC_Rules::size_parents($r->path) as $p) if (isset($reg[$p])) { $role = 'orphan_size'; break; }
                $byRole[$role][] = (int) $r->id;
            }
            foreach ($byRole as $role => $ids) {
                $wpdb->query($wpdb->prepare('UPDATE %i SET role=%s WHERE id IN (' . implode(',', array_fill(0, count($ids), '%d')) . ')', array_merge([$t, $role], $ids)));
            }
        }
        return false;
    }

    // ---- reference detection ---------------------------------------------------------

    private static function ph_refs(array &$j, $dl, $kind) {
        global $wpdb;
        for ($first = true; $first || microtime(true) < $dl; $first = false) {
            switch ($kind) {
                case 'posts':
                    $rows = $wpdb->get_results($wpdb->prepare("SELECT ID AS i, ID AS o, '' AS k, CONCAT_WS(' ',post_content,post_excerpt) AS v FROM %i WHERE ID>%d AND post_status<>'auto-draft' AND post_type NOT IN ('revision','attachment') ORDER BY ID LIMIT 200", $wpdb->posts, $j['cur']));
                    break;
                case 'postmeta':
                    $rows = $wpdb->get_results($wpdb->prepare("SELECT meta_id AS i, post_id AS o, meta_key AS k, meta_value AS v FROM %i WHERE meta_id>%d AND meta_key NOT IN ('_wp_attached_file','_wp_attachment_metadata','_wp_attachment_backup_sizes','_wp_attachment_context','_edit_lock','_edit_last') AND meta_value<>'' ORDER BY meta_id LIMIT 300", $wpdb->postmeta, $j['cur']));
                    break;
                case 'options':
                    $rows = $wpdb->get_results($wpdb->prepare("SELECT option_id AS i, 0 AS o, option_name AS k, option_value AS v FROM %i WHERE option_id>%d AND option_name NOT LIKE %s AND option_name NOT LIKE %s AND option_name NOT LIKE %s AND option_name NOT LIKE %s ORDER BY option_id LIMIT 100",
                        $wpdb->options, $j['cur'], $wpdb->esc_like('_transient_') . '%', $wpdb->esc_like('_site_transient_') . '%', $wpdb->esc_like('wpmc_') . '%', '%' . $wpdb->esc_like(self::QUEUE_OPT) . '%'));
                    break;
                case 'termmeta':
                    $rows = $wpdb->get_results($wpdb->prepare("SELECT meta_id AS i, term_id AS o, meta_key AS k, meta_value AS v FROM %i WHERE meta_id>%d ORDER BY meta_id LIMIT 300", $wpdb->termmeta, $j['cur']));
                    break;
                default:
                    $rows = $wpdb->get_results($wpdb->prepare("SELECT umeta_id AS i, user_id AS o, meta_key AS k, meta_value AS v FROM %i WHERE umeta_id>%d AND meta_key<>'session_tokens' ORDER BY umeta_id LIMIT 300", $wpdb->usermeta, $j['cur']));
            }
            if ($wpdb->last_error) throw new Exception(esc_html('Database error while reading references: ' . $wpdb->last_error));
            if (!$rows) return true;
            $src = ['posts' => 'post', 'postmeta' => 'pmeta', 'options' => 'opt', 'termmeta' => 'tmeta', 'usermeta' => 'umeta'][$kind];
            $j['seen'][$kind] = ($j['seen'][$kind] ?? 0) + count($rows);   // "Where we looked" (1.24.0)
            foreach ($rows as $r) $r->s = [$src, (int) $r->o, (string) $r->k];
            self::count_refs($rows);
            $j['cur'] = (int) end($rows)->i;
        }
        return false;
    }

    private static function ph_refs_files(array &$j, $dl) {
        global $wpdb;
        $st = WPMC_DB::t('scanfiles');
        if (empty($j['built'])) {
            $dirs = array_unique(array_filter([get_stylesheet_directory(), get_template_directory()]));
            $paths = []; $capped = false;
            foreach ($dirs as $d) {
                if (!is_dir($d)) continue;
                try {
                    $flt = new RecursiveCallbackFilterIterator(new RecursiveDirectoryIterator($d, FilesystemIterator::SKIP_DOTS), function ($c) {
                        if ($c->isLink()) return false;
                        return !($c->isDir() && in_array($c->getFilename(), ['node_modules', 'vendor', '.git'], true));
                    });
                    foreach (new RecursiveIteratorIterator($flt) as $f) {
                        if (!$f->isFile() || !preg_match('/\.(?:css|scss|less|php|js|json|html?|svg)$/i', $f->getFilename()) || $f->getSize() > 1048576) continue;
                        if (count($paths) >= self::THEME_FILE_CAP) { $capped = true; break 2; }
                        $paths[] = wp_normalize_path($f->getPathname());
                    }
                } catch (Throwable $e) { $j['incomplete'][] = sprintf(/* translators: %s: value */ __('The theme folder could not be read completely: %s', 'clearyvo-media-cleanup'), $e->getMessage()); $j['ref_ok'] = false; }
            }
            self::add_scanfiles($paths);
            if ($capped) { $j['incomplete'][] = sprintf(/* translators: %d: number */ __('The theme has too many files: only the first %d were checked for image use.', 'clearyvo-media-cleanup'), self::THEME_FILE_CAP); $j['ref_ok'] = false; }
            $j['built'] = true;
        }
        for ($first = true; $first || microtime(true) < $dl; $first = false) {
            $files = $wpdb->get_results($wpdb->prepare('SELECT id,abspath FROM %i WHERE id>%d ORDER BY id LIMIT 40', $st, $j['cur']));
            if (!$files) return true;
            $rows = [];
            foreach ($files as $f) {
                $j['cur'] = (int) $f->id;
                $txt = @file_get_contents($f->abspath);
                if ($txt === false) { $j['incomplete'][] = __('A theme or CSS file could not be read, so image use could not be checked in it.', 'clearyvo-media-cleanup'); $j['ref_ok'] = false; continue; }
                $rel = wp_normalize_path($f->abspath); $root = wp_normalize_path(WP_CONTENT_DIR) . '/';
                if (strpos($rel, $root) === 0) $rel = substr($rel, strlen($root));
                $rows[] = (object) ['i' => $f->id, 'k' => '', 'v' => $txt, 's' => ['file', 0, $rel]];
            }
            if ($rows) { self::count_refs($rows); $j['seen']['files'] = ($j['seen']['files'] ?? 0) + count($rows); }
        }
        return false;
    }

    private static function enc_path($p) { return implode('/', array_map('rawurlencode', explode('/', $p))); }

    /**
     * Is the number stored under this name a Media Library ID? $kind: 'opt' (option), a meta kind ('pmeta', 'tmeta',
     * 'umeta'), or '' (a key inside JSON, serialized data or a shortcode). Options only by an image-like name; custom
     * fields also when the key has no leading underscore (ACF, Meta Box, Pods name their fields freely), except counters.
     */
    static function id_key($key, $kind = '') {
        $key = (string) $key;
        if ($key === '') return false;
        if (in_array($key, self::ID_KEYS, true) || preg_match(self::IMG_KEY, $key)) return true;
        return in_array($kind, ['pmeta', 'tmeta', 'umeta'], true) && $key[0] !== '_' && !preg_match(self::NUM_KEY_DENY, $key);
    }

    /**
     * Media Library IDs named in a text: [id => times]. Public for the live re-check right before a Media Library item
     * is moved (WPMC_Unused). $kind as in id_key().
     */
    static function collect_ids($key, $t, array &$hits, $kind = '') {
        $add = function ($n) use (&$hits) { $n = (int) $n; if ($n > 0) $hits[$n] = ($hits[$n] ?? 0) + 1; };
        $list = function ($s) use ($add) { if (preg_match_all('/\d+/', $s, $mm)) foreach ($mm[0] as $n) $add($n); };
        if ($key !== '' && in_array($key, self::ID_KEYS, true)) {
            if (preg_match_all('/\d+/', $t, $m)) foreach ($m[0] as $n) $add($n);
            return;
        }
        // 1.24.0: a field that holds only a number or a list of numbers (ACF image/gallery fields, widget and theme settings).
        if ($key !== '' && preg_match('/^\s*\d+(?:\s*,\s*\d+)*\s*$/', $t)) {
            if (self::id_key($key, $kind)) $list($t);
            return;
        }
        if ($key !== '' && strncmp($t, 'a:', 2) === 0 && self::id_key($key, $kind) && preg_match_all('/i:\d+;(?:i:(\d+);|s:\d+:"(\d+)";)/', $t, $m, PREG_SET_ORDER)) {
            foreach ($m as $x) $add($x[1] !== '' ? $x[1] : $x[2]);   // a serialized list of IDs (ACF gallery)
        }
        if (strpos($t, 'wp-image-') !== false && preg_match_all('/wp-image-(\d+)/', $t, $m)) foreach ($m[1] as $n) $add($n);
        if (strpos($t, '"') !== false) {
            // JSON (blocks, Elementor, Bricks, Oxygen): "id":12, "mediaId":"12", "imageId":12 …
            if (preg_match_all('/"([A-Za-z0-9_\-]{1,64})"\s*:\s*"?(\d+)/', $t, $m, PREG_SET_ORDER)) foreach ($m as $x) if (self::id_key($x[1])) $add($x[2]);
            if (preg_match_all('/"([A-Za-z0-9_\-]{1,64})"\s*:\s*\[([\d,\s"]+)\]/', $t, $m, PREG_SET_ORDER)) foreach ($m as $x) if (self::id_key($x[1])) $list($x[2]);
            if (preg_match_all('/"([A-Za-z0-9_\-]{0,60}(?:ids|Ids|IDs))"\s*:\s*"([\d,\s]+)"/', $t, $m, PREG_SET_ORDER)) foreach ($m as $x) $list($x[2]);
            // Serialized data (classic widgets, theme settings, Beaver Builder, Bricks): s:13:"attachment_id";i:12;
            if (strpos($t, 's:') !== false && preg_match_all('/s:\d+:"([A-Za-z0-9_\-]{1,64})";(?:i:(\d+);|s:\d+:"(\d+)";)/', $t, $m, PREG_SET_ORDER)) {
                foreach ($m as $x) if (self::id_key($x[1])) $add(($x[2] ?? '') !== '' ? $x[2] : $x[3]);
            }
        }
        // Shortcodes and attributes: [gallery ids="1,2"], include="…", Divi gallery_ids, WPBakery image="12" / images="1,2".
        if (preg_match_all('/\b([A-Za-z0-9_\-]{1,64})\s*=\s*["\']([\d,\s]+)["\']/', $t, $m, PREG_SET_ORDER)) {
            foreach ($m as $x) if ($x[1] === 'include' || self::id_key($x[1])) $list($x[2]);
        }
        // Links to an attachment page: ?attachment_id=12
        if (strpos($t, 'attachment_id=') !== false && preg_match_all('/[?&;]attachment_id=(\d+)/', $t, $m)) foreach ($m[1] as $n) $add($n);
    }

    /** Count references for a batch of rows (objects with i, k, v). */
    private static function count_refs(array $rows) {
        global $wpdb;
        $t = WPMC_DB::t('files');
        $per = []; $names = []; $idhits = []; $where = [];
        foreach ($rows as $r) {
            $v = $r->v;
            if (!is_string($v) || $v === '') continue;
            $src = $r->s ?? ['', 0, ''];
            // Short values matter too: _thumbnail_id = "123" is a featured image (only file names need 5+ characters);
            // 1.24.0: so does a short number in a field that holds Media Library IDs (ACF, theme settings).
            if (strlen($v) < 5 && !in_array((string) $r->k, self::ID_KEYS, true) && !(ctype_digit(trim($v)) && self::id_key((string) $r->k, $src[0]))) continue;
            if (strpos($v, '\\/') !== false) $v = str_replace('\\/', '/', $v);
            if (stripos($v, '%2F') !== false) $v = str_ireplace('%2F', '/', $v);
            $local = [];
            self::collect_ids((string) $r->k, $v, $local, $src[0]);
            foreach ($local as $att => $n) { $idhits[$att] = ($idhits[$att] ?? 0) + $n; $where[] = [0, (int) $att, $src]; }
            $ok = @preg_match_all(self::TOKEN_U, $v, $m);
            if ($ok === false) $ok = preg_match_all(self::TOKEN_A, $v, $m);
            if (!$ok) continue;
            $toks = [];
            foreach (array_unique($m[0]) as $tk) {
                $orig = rawurldecode($tk);
                $n = WPMC_DB::lc($orig);
                $toks[$n] = true;
                $names[$n] = true; $names[$orig] = true;   // both spellings: works with case-sensitive collations too
            }
            $per[] = [$v, array_keys($toks), $src];
        }
        $inc = [];
        if ($per) {
            $map = [];
            foreach (array_chunk(array_keys($names), 300) as $chunk) {
                $found = $wpdb->get_results($wpdb->prepare('SELECT id,path,base FROM %i WHERE base IN (' . implode(',', array_fill(0, count($chunk), '%s')) . ')', array_merge([$t], array_values($chunk))));
                foreach ($found as $f) $map[WPMC_DB::lc($f->base)][] = $f;
            }
            foreach ($per as $item) {
                list($text, $toks, $src) = $item;
                $seen = [];
                foreach ($toks as $n) {
                    if (empty($map[$n])) continue;
                    $files = $map[$n];
                    if (count($files) > 1) {
                        // Several files share this name: prefer the ones whose full path is present;
                        // if none is, the reference is ambiguous and protects all of them.
                        $hit = [];
                        foreach ($files as $f) if (strpos($text, $f->path) !== false || strpos($text, self::enc_path($f->path)) !== false) $hit[] = $f;
                        if ($hit) $files = $hit;
                    }
                    foreach ($files as $f) $seen[(int) $f->id] = true;
                }
                foreach ($seen as $id => $_) { $inc[$id] = ($inc[$id] ?? 0) + 1; $where[] = [(int) $id, 0, $src]; }
            }
        }
        self::begin();
        foreach ($inc as $id => $n) $wpdb->query($wpdb->prepare('UPDATE %i SET refs=refs+%d WHERE id=%d', $t, (int) $n, (int) $id));
        foreach ($idhits as $id => $n) $wpdb->query($wpdb->prepare('UPDATE %i SET idrefs=idrefs+%d WHERE att_id=%d', $t, (int) $n, (int) $id));
        // Remember where each reference was found, so the results can say where an image is used.
        $vals = []; $dup = [];   // each item: [file_id, att_id, kind, obj, okey]
        foreach ($where as $w) {
            list($fid, $aid, $src) = $w;
            if ($src[0] === '') continue;
            $key = function_exists('mb_substr') ? mb_substr($src[2], 0, 191, 'UTF-8') : substr($src[2], 0, 191);
            $k = $fid . '|' . $aid . '|' . $src[0] . '|' . $src[1] . '|' . $key;
            if (isset($dup[$k])) continue;
            $dup[$k] = true;
            $vals[] = [(int) $fid, (int) $aid, (string) $src[0], (int) $src[1], (string) $key];
        }
        $rt = WPMC_DB::t('refs');
        foreach ($vals as $v) $wpdb->query($wpdb->prepare('INSERT INTO %i (file_id,att_id,kind,obj,okey) VALUES (%d,%d,%s,%d,%s)', $rt, $v[0], $v[1], $v[2], $v[3], $v[4]));
        self::commit();
    }

    // ---- hashing, signatures, pairs --------------------------------------------------

    private static function ph_hash(array &$j, $dl) {
        global $wpdb;
        $t = WPMC_DB::t('files'); $pa = self::primary_args();
        // The subquery lists sizes that occur more than once: only those files can be byte-identical copies.
        if (!isset($j['prog'])) {
            $tot = (int) $wpdb->get_var($wpdb->prepare(
                'SELECT COUNT(*) FROM %i f JOIN (SELECT size FROM %i WHERE role IN (' . implode(',', array_fill(0, count($pa), '%s')) . ') AND size>0 GROUP BY size HAVING COUNT(*)>1) s ON s.size=f.size'
                . ' WHERE f.role IN (' . implode(',', array_fill(0, count($pa), '%s')) . ')', array_merge([$t, $t], $pa, $pa)));
            $done = (int) $wpdb->get_var($wpdb->prepare(
                'SELECT COUNT(*) FROM %i f JOIN (SELECT size FROM %i WHERE role IN (' . implode(',', array_fill(0, count($pa), '%s')) . ') AND size>0 GROUP BY size HAVING COUNT(*)>1) s ON s.size=f.size'
                . ' WHERE f.role IN (' . implode(',', array_fill(0, count($pa), '%s')) . ') AND f.sha IS NOT NULL', array_merge([$t, $t], $pa, $pa)));
            self::prog_init($j, $tot, $done);
        }
        $did = 0;
        while (true) {
            $rows = $wpdb->get_results($wpdb->prepare(
                'SELECT f.id,f.path FROM %i f JOIN (SELECT size FROM %i WHERE role IN (' . implode(',', array_fill(0, count($pa), '%s')) . ') AND size>0 GROUP BY size HAVING COUNT(*)>1) s ON s.size=f.size'
                . ' WHERE f.role IN (' . implode(',', array_fill(0, count($pa), '%s')) . ') AND f.id>%d AND f.sha IS NULL ORDER BY f.id LIMIT 60', array_merge([$t, $t], $pa, $pa, [(int) $j['cur']])));
            if (!$rows) return true;
            foreach ($rows as $r) {
                if ($did > 0 && microtime(true) >= $dl) return false;   // checked per file, not per batch
                $j['cur'] = (int) $r->id;
                $abs = WPMC_Images::abs_path($r->path);
                $h = $abs ? WPMC_Images::sha($abs) : null;
                $wpdb->query($wpdb->prepare('UPDATE %i SET sha=%s WHERE id=%d', $t, $h === null ? '' : $h, $r->id));
                $did++;
                self::prog_set($j, $j['prog']['done'] + 1);
            }
        }
    }

    private static function ph_sig(array &$j, $dl) {
        global $wpdb;
        $t = WPMC_DB::t('files'); $pa = self::primary_args();
        if (!function_exists('imagecreatefromstring') || PHP_INT_SIZE < 8) {
            $j['notes'][] = __('PHP GD (64-bit) is not available, so pictures were not compared visually. Exact copies and old resized versions are still found.', 'clearyvo-media-cleanup');
            return true;
        }
        if (!isset($j['prog'])) {
            $tot = (int) $wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM %i WHERE role IN (' . implode(',', array_fill(0, count($pa), '%s')) . ')', array_merge([$t], $pa)));
            $done = (int) $wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM %i WHERE role IN (' . implode(',', array_fill(0, count($pa), '%s')) . ') AND sig IS NOT NULL', array_merge([$t], $pa)));
            self::prog_init($j, $tot, $done);
        }
        $did = 0;
        while (true) {
            $rows = $wpdb->get_results($wpdb->prepare('SELECT id,path,role,att_id,sha FROM %i WHERE role IN (' . implode(',', array_fill(0, count($pa), '%s')) . ') AND sig IS NULL AND id>%d ORDER BY id LIMIT 40', array_merge([$t], $pa, [(int) $j['cur']])));
            if (!$rows) {
                self::sig_notes($j);
                return true;
            }
            $atts = [];
            foreach ($rows as $r) if ((int) $r->att_id > 0) $atts[(int) $r->att_id] = true;
            if ($atts) update_meta_cache('post', array_keys($atts));
            // Byte-identical twins (same SHA-256) show the same picture: reuse a finished signature
            // instead of decoding the file again. Backup folders are often full of such copies.
            $shas = [];
            foreach ($rows as $r) if (!empty($r->sha)) $shas[$r->sha] = true;
            $twin = [];
            if ($shas) {
                $sl = array_map('strval', array_keys($shas));
                foreach ($wpdb->get_results($wpdb->prepare("SELECT sha,w,h,ahash,sig,deep FROM %i WHERE sha IN (" . implode(",", array_fill(0, count($sl), "%s")) . ") AND sig<>'' AND ahash IS NOT NULL", array_merge([$t], $sl))) as $x) {
                    if (!isset($twin[$x->sha]) || ($x->deep && !$twin[$x->sha]->deep)) $twin[$x->sha] = $x;
                }
            }
            foreach ($rows as $r) {
                // The time budget is checked per image: one image can take a second or more to decode,
                // so a whole batch of 40 could run far past the budget and into server/proxy timeouts.
                if ($did > 0 && microtime(true) >= $dl) return false;
                $j['cur'] = (int) $r->id;
                // Claim the row first. If decoding this file kills PHP (out of memory, broken file), the row
                // is no longer NULL, so the next step moves on instead of crashing on the same file forever.
                $wpdb->query($wpdb->prepare("UPDATE %i SET sig='',w=0,h=0 WHERE id=%d", $t, $r->id));
                if ($wpdb->last_error) throw new Exception(esc_html('Database error: ' . $wpdb->last_error));
                $did++;
                self::prog_set($j, $j['prog']['done'] + 1);
                self::$current = $r->path;
                $abs = WPMC_Images::abs_path($r->path);
                if (!$abs) continue;
                if (!empty($r->sha) && isset($twin[$r->sha])) {
                    $x = $twin[$r->sha];
                    $wpdb->query($wpdb->prepare('UPDATE %i SET w=%d,h=%d,ahash=%d,sig=%s,deep=%s WHERE id=%d', $t, $x->w, $x->h, $x->ahash, $x->sig, (string) $x->deep, $r->id));
                    if (!$x->deep) $wpdb->query($wpdb->prepare('UPDATE %i SET deep=NULL WHERE id=%d', $t, $r->id));
                    continue;
                }
                $proxy = ((int) $r->att_id > 0 && in_array($r->role, ['original', 'orig_image'], true)) ? WPMC_Images::proxy_for($abs, $r->att_id) : null;
                $c = WPMC_Images::compute($abs, $proxy);
                if ($c === null) continue;
                list($w, $h, $ah, $sig, $deep) = $c;
                if ($ah === null || $sig === null || min($w, $h) < WPMC_Rules::MIN_SIDE) {
                    if ($ah === null && WPMC_Images::$skip === 'memory') $j['sig_mem'] = ($j['sig_mem'] ?? 0) + 1;
                    $wpdb->query($wpdb->prepare("UPDATE %i SET w=%d,h=%d,sig='' WHERE id=%d", $t, $w, $h, $r->id));
                } else {
                    $wpdb->query($wpdb->prepare('UPDATE %i SET w=%d,h=%d,ahash=%d,sig=%s WHERE id=%d', $t, $w, $h, $ah, $sig, $r->id));
                    if ($deep !== null) $wpdb->query($wpdb->prepare('UPDATE %i SET deep=%s WHERE id=%d', $t, $deep, $r->id));
                    if (!empty($r->sha)) $twin[$r->sha] = (object) ['w' => $w, 'h' => $h, 'ahash' => $ah, 'sig' => $sig, 'deep' => $deep];
                }
            }
        }
    }

    /** Files without a signature are still compared by SHA-256, they just cannot be visual look-alikes. */
    private static function sig_notes(array &$j) {
        global $wpdb;
        $t = WPMC_DB::t('files'); $pa = self::primary_args();
        $bad = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM %i WHERE role IN (" . implode(",", array_fill(0, count($pa), "%s")) . ") AND sig='' AND w=0", array_merge([$t], $pa)));
        if ($bad) $j['notes'][] = sprintf(/* translators: %d: number */ __('%d image file(s) could not be opened (broken file or unsupported format). They were only compared byte by byte.', 'clearyvo-media-cleanup'), $bad);
        if (!empty($j['sig_mem'])) $j['notes'][] = sprintf(/* translators: %d: number */ __('%d very large image(s) did not fit into the PHP memory limit, so they were only compared byte by byte. Raising WP_MAX_MEMORY_LIMIT includes them.', 'clearyvo-media-cleanup'), (int) $j['sig_mem']);
    }

    private static function ph_pairs(array &$j, $dl) {
        global $wpdb;
        $t = WPMC_DB::t('files'); $pa = self::primary_args();
        $rows = $wpdb->get_results($wpdb->prepare("SELECT id,att_id,ahash,w,h FROM %i WHERE role IN (" . implode(",", array_fill(0, count($pa), "%s")) . ") AND sig<>'' AND ahash IS NOT NULL", array_merge([$t], $pa)));
        $items = [];
        foreach ($rows as $r) if ($r->h > 0) $items[] = [$r->w / $r->h, (int) $r->id, (int) $r->att_id, (int) $r->ahash];
        usort($items, function ($a, $b) { return $a[0] <=> $b[0]; });
        $n = count($items);
        if (!isset($j['prog'])) self::prog_init($j, $n, 0);
        for ($first = true; $j['cur'] < $n && ($first || microtime(true) < $dl); $first = false) {
            $end = min($n, $j['cur'] + 40);
            $cand = [];
            for ($i = $j['cur']; $i < $end; $i++) {
                $lim = $items[$i][0] * 1.02;
                for ($k = $i + 1; $k < $n && $items[$k][0] <= $lim; $k++) {
                    if ($items[$i][2] > 0 && $items[$i][2] === $items[$k][2]) continue;   // sizes/originals of one attachment
                    if (WPMC_Rules::hamming($items[$i][3], $items[$k][3]) <= WPMC_Rules::AHASH_MAX) $cand[] = [$items[$i][1], $items[$k][1]];
                }
            }
            if ($cand) {
                $ids = [];
                foreach ($cand as $p) { $ids[$p[0]] = true; $ids[$p[1]] = true; }
                $sigs = [];
                foreach (array_chunk(array_keys($ids), 300) as $chunk) {
                    foreach ($wpdb->get_results($wpdb->prepare('SELECT id,sig FROM %i WHERE id IN (' . implode(',', array_fill(0, count($chunk), '%d')) . ')', array_merge([$t], $chunk))) as $s) $sigs[(int) $s->id] = $s->sig;
                }
                $vals = [];
                foreach ($cand as $p) {
                    if (WPMC_Rules::verify_sig($sigs[$p[0]] ?? '', $sigs[$p[1]] ?? '')) $vals[] = [(int) min($p), (int) max($p)];
                }
                if ($vals) {
                    $et = WPMC_DB::t('edges');
                    self::begin();
                    foreach ($vals as $v) $wpdb->query($wpdb->prepare('INSERT IGNORE INTO %i (a,b) VALUES (%d,%d)', $et, $v[0], $v[1]));
                    self::commit();
                }
            }
            $j['cur'] = $end;
            self::prog_set($j, $end);
        }
        return $j['cur'] >= $n;
    }

    private static function ph_group(array &$j, $dl) {
        global $wpdb;
        $t = WPMC_DB::t('files');
        $parent = [];
        $find = function ($x) use (&$parent) {
            $root = $x;
            while (isset($parent[$root]) && $parent[$root] !== $root) $root = $parent[$root];
            while ($x !== $root) { $nx = $parent[$x]; $parent[$x] = $root; $x = $nx; }
            return $root;
        };
        $union = function ($a, $b) use (&$parent, $find) {
            if (!isset($parent[$a])) $parent[$a] = $a;
            if (!isset($parent[$b])) $parent[$b] = $b;
            $ra = $find($a); $rb = $find($b);
            if ($ra !== $rb) $parent[$rb] = $ra;
        };
        $edges = $wpdb->get_results($wpdb->prepare('SELECT a,b FROM %i', WPMC_DB::t('edges')));
        foreach ($edges as $e) $union((int) $e->a, (int) $e->b);
        $sha = [];
        $prev = null; $prevId = 0;
        foreach ($wpdb->get_results($wpdb->prepare("SELECT id,sha FROM %i WHERE sha IS NOT NULL AND sha<>'' ORDER BY sha, id", $t)) as $r) {
            $sha[(int) $r->id] = $r->sha;
            if ($prev === $r->sha) $union($prevId, (int) $r->id);
            $prev = $r->sha; $prevId = (int) $r->id;
        }
        $comps = [];
        foreach (array_keys($parent) as $id) $comps[$find($id)][] = $id;
        $wpdb->query($wpdb->prepare("UPDATE %i SET grp=0,grp_kind=''", $t));
        $g = 0; $assign = [];
        foreach ($comps as $members) {
            if (count($members) < 2) continue;
            $g++;
            $one = true; $first = $sha[$members[0]] ?? null;
            foreach ($members as $m) if (($sha[$m] ?? null) === null || $sha[$m] !== $first) { $one = false; break; }
            foreach ($members as $m) $assign[$m] = [$g, $one ? 'exact' : 'visual'];
        }
        foreach (array_chunk($assign, 200, true) as $chunk) {
            self::begin();
            foreach ($chunk as $id => $a) $wpdb->query($wpdb->prepare('UPDATE %i SET grp=%d, grp_kind=%s WHERE id=%d', $t, (int) $a[0], (string) $a[1], (int) $id));
            self::commit();
        }
        $j['groups'] = $g;
        return true;
    }

    // ---- decisions -------------------------------------------------------------------

    private static function ph_decide(array &$j, $dl) {
        global $wpdb;
        $t = WPMC_DB::t('files');
        $cutoff = time() - WPMC_DB::settings()['grace_days'] * DAY_IN_SECONDS;
        if (empty($j['decide_init'])) {
            $wpdb->query($wpdb->prepare("UPDATE %i SET decision='info',cat='',reason='',keeper=0", $t));
            // Orphan sizes: leftovers of Media Library images that WordPress no longer lists.
            $wpdb->query($wpdb->prepare("UPDATE %i SET decision='candidate',cat='orphan',reason=%s WHERE role='orphan_size' AND refs=0 AND mtime<%d",
                $t, 'Orphan size: not listed in the image metadata, no reference found', $cutoff));
            $wpdb->query($wpdb->prepare("UPDATE %i SET decision='protected',reason=%s WHERE role='orphan_size' AND refs>0", $t, 'Referenced in content, settings or theme files'));
            $wpdb->query($wpdb->prepare("UPDATE %i SET decision='protected',reason=%s WHERE role='orphan_size' AND refs=0 AND mtime>=%d", $t, 'Modified recently', $cutoff));
            // Full-size originals WordPress keeps next to the "-scaled" copy of a big upload. Visitors never
            // get them; WordPress only uses them to make new sizes, and falls back to the scaled copy.
            // Offered only when nothing refers to the file itself and the scaled copy is on disk.
            $ids = $wpdb->get_col($wpdb->prepare("SELECT o.id FROM %i o JOIN %i m ON m.att_id=o.att_id AND m.role='original'
                WHERE o.role='orig_image' AND o.att_id>0 AND o.refs=0 AND o.grp=0 AND o.mtime<%d", $t, $t, $cutoff));
            foreach (array_chunk(array_map('intval', $ids), 300) as $chunk) {
                $wpdb->query($wpdb->prepare("UPDATE %i SET decision='candidate',cat='orig',reason=%s WHERE id IN (" . implode(",", array_fill(0, count($chunk), "%d")) . ")", array_merge([$t, 'Full-size original kept by WordPress; the scaled copy stays'], $chunk)));
            }
            $j['decide_init'] = true;
        }
        $verify = function ($f, $best) use ($wpdb, $t) {
            $a = $wpdb->get_var($wpdb->prepare('SELECT sig FROM %i WHERE id=%d', $t, $f['id']));
            $b = $wpdb->get_var($wpdb->prepare('SELECT sig FROM %i WHERE id=%d', $t, $best['id']));
            if (!WPMC_Rules::verify_sig($a, $b)) return false;
            // Strict 32x32 check from stored grids (no second decode). Right before a file is moved,
            // WPMC_Quarantine repeats this check on the real files.
            $ga = WPMC_Images::deep_grid($f); $gb = WPMC_Images::deep_grid($best);
            return $ga !== null && $gb !== null && WPMC_Rules::verify_deep($ga, $gb);
        };
        if (!isset($j['prog'])) self::prog_init($j, (int) ($j['groups'] ?? 0), $j['cur']);
        $did = 0;
        while (true) {
            $gids = $wpdb->get_col($wpdb->prepare('SELECT DISTINCT grp FROM %i WHERE grp>%d ORDER BY grp LIMIT 25', $t, $j['cur']));
            if (!$gids) return true;
            foreach ($gids as $gid) {
                // Per group: verifying look-alikes decodes the real files, which can be slow.
                if ($did > 0 && microtime(true) >= $dl) return false;
                $did++;
                $j['cur'] = (int) $gid;
                self::prog_set($j, (int) $gid);
                // Saved before the group is processed: if PHP dies on it, the next step skips it and its
                // members stay "info" (never candidates) instead of the scan stalling on the same group.
                self::save($j);
                self::$current = 'duplicate group ' . (int) $gid;
                $mem = [];
                foreach ($wpdb->get_results($wpdb->prepare('SELECT id,path,role,att_id,size,mtime,w,h,sha,refs,idrefs,deep FROM %i WHERE grp=%d', $t, $gid)) as $r) {
                    $mem[] = ['id' => (int) $r->id, 'path' => $r->path, 'role' => $r->role, 'att' => (int) $r->att_id, 'reg' => in_array($r->role, WPMC_Rules::REGISTERED, true),
                              'refs' => (int) $r->refs + (int) $r->idrefs, 'px' => (int) $r->w * (int) $r->h, 'bytes' => (int) $r->size,
                              'mtime' => (int) $r->mtime, 'sha' => ($r->sha === null || $r->sha === '') ? null : $r->sha, 'deep' => $r->deep];
                }
                if (count($mem) < 2) continue;
                foreach (WPMC_Rules::decide_group($mem, $verify, $cutoff) as $id => $d) {
                    $wpdb->query($wpdb->prepare('UPDATE %i SET decision=%s,cat=%s,reason=%s,keeper=%d WHERE id=%d', $t, $d[0], $d[1], $d[2], $d[3], $id));
                }
            }
        }
    }

    // ---- unused Media Library items (1.24.0) -------------------------------------------

    /**
     * Media Library items that nothing on the site uses. The reference index of the phases above decides: an item is
     * used when any of its files is named (file name or URL) or its ID appears anywhere that was searched; derived
     * files count for it too (an old size or a WebP copy of it that is named somewhere). Conservative: recent uploads,
     * items in plugin or backup folders, non-image types (unless the 'cvmc_unused_mime_types' filter adds them) and
     * anything the 'cvmc_attachment_in_use' filter marks are never listed. Each listed item gets one row with role
     * 'att' (size = all its files); items attached to a live post but not shown are a separate, lower-confidence list.
     */
    private static function ph_unused(array &$j, $dl) {
        global $wpdb;
        $t = WPMC_DB::t('files');
        if (empty($j['unused_init'])) {
            $wpdb->query($wpdb->prepare("DELETE FROM %i WHERE role='att'", $t));   // a resumed phase starts again
            // Old sizes and converted copies (WebP/AVIF of other plugins) that are named somewhere: their image is shown.
            $derived = [];
            foreach ($wpdb->get_col($wpdb->prepare("SELECT path FROM %i WHERE role IN ('orphan_size','converted') AND refs>0", $t)) as $p) {
                foreach (array_merge(WPMC_Rules::size_parents($p), WPMC_Rules::converted_partners($p)) as $pp) $derived[md5($pp)] = 1;
            }
            $j['unused_derived'] = array_keys($derived);
            $j['unused'] = ['unused' => 0, 'attached' => 0, 'recent' => 0, 'used' => 0, 'skipped' => 0];
            $j['unused_init'] = true;
        }
        $derived = array_flip((array) ($j['unused_derived'] ?? []));
        $types = array_values(array_filter(array_map('strval', (array) apply_filters('cvmc_unused_mime_types', ['image/']))));
        $recent = gmdate('Y-m-d H:i:s', time() - WPMC_DB::settings()['unused_days'] * DAY_IN_SECONDS);
        $grace = time() - WPMC_DB::settings()['grace_days'] * DAY_IN_SECONDS;
        $rt = WPMC_DB::t('refs');
        for ($first = true; $first || microtime(true) < $dl; $first = false) {
            $atts = $wpdb->get_results($wpdb->prepare("SELECT ID,post_parent,post_date_gmt,post_mime_type,post_title FROM %i WHERE post_type='attachment' AND post_status IN ('inherit','private') AND ID>%d ORDER BY ID LIMIT 100", $wpdb->posts, $j['cur']));
            if (!$atts) { unset($j['unused_derived']); return true; }
            $ids = array_map(function ($a) { return (int) $a->ID; }, $atts);
            $j['cur'] = (int) end($atts)->ID;
            $ph = implode(',', array_fill(0, count($ids), '%d'));
            $files = [];
            foreach ($wpdb->get_results($wpdb->prepare("SELECT id,path,role,att_id,size,mtime,w,h,refs,idrefs,decision FROM %i WHERE role IN ('original','size','orig_image','edit_backup') AND att_id IN ($ph)", array_merge([$t], $ids))) as $f) $files[(int) $f->att_id][] = $f; // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $ph is a list of %d placeholders.
            // Where the reference index found each item (by ID) or one of its files (by name or URL). A mention in the item's
            // own data (an optimiser's or offload plugin's record of its files) is not a use.
            $owner = [];
            foreach ($files as $aid => $fl) foreach ($fl as $f) $owner[(int) $f->id] = $aid;
            $byid = [];
            $fids = array_keys($owner) ?: [0];
            foreach (array_chunk($fids, 500) as $chunk) {
                $fp = implode(',', array_fill(0, count($chunk), '%d'));
                foreach ($wpdb->get_results($wpdb->prepare("SELECT DISTINCT file_id,att_id,kind,obj FROM %i WHERE att_id IN ($ph) OR file_id IN ($fp)", array_merge([$rt], $ids, $chunk))) as $r) { // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $ph and $fp are lists of %d placeholders.
                    $aid = (int) $r->att_id > 0 ? (int) $r->att_id : ($owner[(int) $r->file_id] ?? 0);
                    if ($aid && !($r->kind === 'pmeta' && (int) $r->obj === $aid)) $byid[$aid] = true;
                }
            }
            // A file that several Media Library items share (translation plugins duplicate items): never offered.
            $shared = [];
            $mains = [];
            foreach ($files as $fl) foreach ($fl as $f) if ($f->role === 'original') $mains[] = (string) $f->path;
            foreach (array_chunk($mains, 200) as $chunk) {
                $mp = implode(',', array_fill(0, count($chunk), '%s'));
                foreach ($wpdb->get_col($wpdb->prepare("SELECT meta_value FROM %i WHERE meta_key='_wp_attached_file' AND meta_value IN ($mp) GROUP BY meta_value HAVING COUNT(*)>1", array_merge([$wpdb->postmeta], $chunk))) as $v) $shared[(string) $v] = true; // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $mp is a list of %s placeholders.
            }
            $parents = [];
            $pids = array_values(array_unique(array_filter(array_map(function ($a) { return (int) $a->post_parent; }, $atts))));
            if ($pids) {
                $pp = implode(',', array_fill(0, count($pids), '%d'));
                foreach ($wpdb->get_results($wpdb->prepare("SELECT ID,post_status,post_type FROM %i WHERE ID IN ($pp)", array_merge([$wpdb->posts], $pids))) as $p) $parents[(int) $p->ID] = $p; // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $pp is a list of %d placeholders.
            }
            $rows = [];
            foreach ($atts as $a) {
                $id = (int) $a->ID;
                $image = strpos((string) $a->post_mime_type, 'image/') === 0;
                $typed = false;
                foreach ($types as $tp) if (strpos((string) $a->post_mime_type, $tp) === 0) $typed = true;
                if (!$typed) continue;
                if ((string) $a->post_date_gmt > $recent && (string) $a->post_date_gmt !== '0000-00-00 00:00:00') { $j['unused']['recent']++; continue; }
                $fs = $image ? ($files[$id] ?? []) : WPMC_Unused::other_rows($id);
                $main = null; $used = isset($byid[$id]); $bytes = 0; $mt = 0; $bad = false;
                foreach ($fs as $f) {
                    if ($f->role === 'original') $main = $f;
                    if (isset($derived[md5($f->path)]) || ($image ? false : ((int) $f->refs > 0 || (int) $f->idrefs > 0))) $used = true;
                    if ($f->decision === 'quarantined' || WPMC_Rules::is_plugin_dir($f->path) || WPMC_Rules::is_backup($f->path)) $bad = true;
                    $bytes += (int) $f->size; $mt = max($mt, (int) $f->mtime);
                }
                if (!$main) { $j['unused']['skipped']++; continue; }   // its file is missing from disk (or belongs to another item): nothing to free
                if ($image) {   // its old sizes go with it (WPMC_Unused::orphans_of)
                    $og = '';
                    foreach ($fs as $f) if ($f->role === 'orig_image') $og = (string) $f->path;
                    foreach (WPMC_Unused::orphans_of((string) $main->path, $og) as $o) {
                        if ((int) $o->refs > 0) $used = true;
                        $bytes += (int) $o->size; $mt = max($mt, (int) $o->mtime);
                    }
                }
                if (isset($shared[(string) $main->path])) { $j['unused']['used']++; continue; }
                if (!$image && !$used) $used = WPMC_Unused::named_now($id, array_map(function ($f) { return (string) $f->path; }, $fs));   // not in the index: live search
                $in_use = (bool) apply_filters('cvmc_attachment_in_use', $used, $id, ['files' => array_map(function ($f) { return (string) $f->path; }, $fs), 'mime' => (string) $a->post_mime_type]);
                if ($in_use) { $j['unused']['used']++; continue; }
                // No upload date (some imports): the newest of its files stands in for it.
                if (in_array((string) $a->post_date_gmt, ['', '0000-00-00 00:00:00'], true) && $mt > time() - WPMC_DB::settings()['unused_days'] * DAY_IN_SECONDS) { $j['unused']['recent']++; continue; }
                if ($bad || $mt >= $grace) { $j['unused']['skipped']++; continue; }
                $par = (int) $a->post_parent > 0 ? ($parents[(int) $a->post_parent] ?? null) : null;
                $live = $par && !in_array($par->post_status, ['trash', 'auto-draft', 'inherit'], true) && $par->post_type !== 'revision';
                $cat = $live ? 'attached' : 'unused';
                $j['unused'][$cat]++;
                $rows[] = [$main, $cat, $bytes, $mt, $id, $live ? 'Attached to a post but not shown in it' : 'Unused Media Library item: no reference found'];
            }
            if ($rows) {
                self::begin();
                foreach ($rows as $x) {
                    list($m, $cat, $bytes, $mt, $id, $why) = $x;
                    $wpdb->query($wpdb->prepare("INSERT INTO %i (path_hash,path,base,role,att_id,size,mtime,on_disk,w,h,decision,cat,reason) VALUES (%s,%s,%s,'att',%d,%d,%d,1,%d,%d,'candidate',%s,%s)",
                        $t, md5('att:' . $id), $m->path, self::base($m->path), $id, $bytes, $mt, (int) $m->w, (int) $m->h, $cat, $why));
                }
                self::commit();
            }
        }
        return false;
    }

    private static function finish(array $j) {
        global $wpdb;
        if (class_exists('WPMC_Optimize', false)) WPMC_Optimize::prune_stale();   // a WebP copy of an image that has changed since must not be served
        $t = WPMC_DB::t('files');
        $dec = []; foreach ($wpdb->get_results($wpdb->prepare('SELECT decision,cat,COUNT(*) c,SUM(size) s FROM %i GROUP BY decision,cat', $t)) as $r) $dec[$r->decision . '|' . $r->cat] = [(int) $r->c, (int) $r->s];
        // 1.24.0: rows with role 'att' stand for a whole Media Library item (their size is the sum of its files): not files.
        $roles = []; foreach ($wpdb->get_results($wpdb->prepare("SELECT role,COUNT(*) c,SUM(size) s FROM %i WHERE role<>'att' GROUP BY role", $t)) as $r) $roles[$r->role] = [(int) $r->c, (int) $r->s];
        $total = [(int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM %i WHERE role<>'att'", $t)), (int) $wpdb->get_var($wpdb->prepare("SELECT SUM(size) FROM %i WHERE role<>'att'", $t))];
        update_option(self::LAST, [
            'time' => current_time('mysql'), 'ts' => time(), 'ref_ok' => !empty($j['ref_ok']),
            'incomplete' => array_slice(array_unique($j['incomplete'] ?? []), 0, 20), 'notes' => array_values(array_unique($j['notes'] ?? [])),
            'missing' => (int) ($j['missing'] ?? 0), 'dec' => $dec, 'roles' => $roles, 'total' => $total,
            'timing' => $j['timing'] ?? [], 'boot' => (float) ($j['boot'] ?? 0), 'wall' => time() - (int) ($j['started'] ?? time()),
            'seen' => (array) ($j['seen'] ?? []), 'unused' => (array) ($j['unused'] ?? []),
        ], false);
        delete_option(self::OPT);
        if (class_exists('WPMC_Bulk', false)) WPMC_Bulk::reset_picks();   // a new scan is a new proposal: everything proposed is selected again
    }
}
