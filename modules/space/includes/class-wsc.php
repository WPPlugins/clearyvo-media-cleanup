<?php
if (!defined('ABSPATH')) exit;

/** Disk Space: what takes up the hosting space. Read-only. */
final class CVDS_Space {
    const VERSION  = '0.8.5';
    const NONCE    = 'cvds_action';
    const SCAN     = 'cvds_scan';        // running scan state
    const RESULT   = 'cvds_result';      // last finished scan
    const DBRES    = 'cvds_db';          // last database analysis
    const HIST     = 'cvds_history';     // summaries of earlier scans
    const TOKEN    = 'wsc_dir_token';   // up to 0.8.3: the token of the working folder (only read to remove it)
    const BUDGET   = 8;                 // seconds of work per request
    const KEEP     = 24;                // scan summaries kept
    const MAX_DIRS = 8000;              // folder totals kept (depth 3)
    const CATS     = ['image', 'video', 'audio', 'pdf', 'archive', 'other'];
    const EXT = [
        'image'   => ['jpg', 'jpeg', 'png', 'gif', 'webp', 'avif', 'heic', 'heif', 'bmp', 'tif', 'tiff', 'ico', 'svg'],
        'video'   => ['mp4', 'm4v', 'mov', 'avi', 'wmv', 'flv', 'webm', 'mkv', 'mpg', 'mpeg', '3gp', 'ogv'],
        'audio'   => ['mp3', 'm4a', 'wav', 'ogg', 'oga', 'flac', 'aac', 'wma', 'mid', 'midi'],
        'pdf'     => ['pdf'],
        'archive' => ['zip', 'gz', 'tgz', 'bz2', '7z', 'rar', 'tar', 'xz', 'wpress', 'sql'],
    ];
    const LOG_TABLES = ['woocommerce_sessions', 'actionscheduler_logs', 'actionscheduler_claims', 'wc_download_log', 'redirection_logs', 'redirection_404', 'wfhits', 'wflogins', 'itsec_logs', 'relevanssi_log', 'aiowps_events', 'wpmailsmtp_debug_events'];

    /** Headline numbers for the Site Toolkit overview (Site health dial). */
    static function health_row($rows) {
        $r = self::get(self::RESULT);
        $row = ['id' => 'spacechecker', 'url' => 'admin.php?page=wp-spacechecker', 'score' => null, 'headline' => __('No scan yet', 'clearyvo-media-cleanup'), 'todo' => __('Run the first scan to see what uses your space', 'clearyvo-media-cleanup'),
            'why' => __('Share of clutter nobody needs (cache, update leftovers, big logs, archives lying in the site root or in wp-content) in the space your site uses. Backups and the Media Cleanup quarantine are kept on purpose and are not counted. The first 100 MB are ignored; a third of the used space or more scores 0.', 'clearyvo-media-cleanup')];
        if (is_array($r) && !empty($r['data']['total'][0])) {
            $a = $r['data'];
            // Backups and the quarantine are kept on purpose, so they do not count against the score. Only things nobody needs: cache, update leftovers, big logs, archives lying in the site root or in wp-content.
            $kept = ['UpdraftPlus backups', 'All-in-One Migration backups', 'backups', 'Media Cleanup quarantine', 'Site Backup backups'];
            $junk = 0; $keptB = 0;
            foreach ((array) $a['waste'] as $label => $w) { if (in_array($label, $kept, true)) $keptB += (int) $w[0]; else $junk += (int) $w[0]; }
            foreach ((array) ($a['logs'] ?? []) as $l) if ((int) ($l[1] ?? 0) >= 10485760) $junk += (int) $l[1];
            foreach ((array) ($a['stray'] ?? []) as $x) $junk += (int) ($x[1] ?? 0);
            $share = max(0, $junk - 104857600) / max(1, (int) $a['total'][0]);   // the first 100 MB are ignored
            $row['score'] = (int) round(100 * max(0, 1 - 3 * $share)); $row['ts'] = (int) $r['at'];
            $row['headline'] = $junk > 0 ? sprintf(/* translators: %s: value */ __('%s of cache, big logs and stray archives', 'clearyvo-media-cleanup'), WPSiteChecker_Family::size($junk, 1)) : __('No cache, log or archive clutter found', 'clearyvo-media-cleanup');
            if ($keptB > 0) $row['headline'] .= ' · ' . sprintf(/* translators: %s: value */ __('%s of backups and quarantine kept (not counted)', 'clearyvo-media-cleanup'), WPSiteChecker_Family::size($keptB, 1));
            $row['todo'] = $junk > 104857600 ? __('Open the scan: empty the cache, rotate big logs, delete stray archives', 'clearyvo-media-cleanup') : '';
            // Contract v2: the findings of "What stands out".
            $counts = ['critical' => 0, 'warning' => 0, 'notice' => 0]; $issues = [];
            foreach (self::findings($a, self::env(), self::get(self::DBRES)) as $f) {
                $counts[$f[0]]++;
                $issues[] = ['severity' => $f[0], 'title' => $f[1] . ' (' . self::fmt($f[3]) . ')', 'detail' => $f[2], 'fix_url' => self::url()];
            }
            $row['counts'] = $counts; $row['issues'] = array_slice($issues, 0, 10);
        }
        $rows[] = $row; return $rows;
    }

    static function init() {
        add_filter('wpsitechecker_health', [__CLASS__, 'health_row']);
        add_action(is_multisite() ? 'network_admin_menu' : 'admin_menu', [__CLASS__, 'menu']);
        add_filter('wpsitechecker_tools', function ($t) { $t['spacechecker'] = ['url' => 'admin.php?page=wp-spacechecker', 'version' => self::VERSION]; return $t; });
        add_action('wp_ajax_cvds_start',  [__CLASS__, 'start']);
        add_action('wp_ajax_cvds_step',   [__CLASS__, 'step']);
        add_action('wp_ajax_cvds_cancel', [__CLASS__, 'cancel']);
        add_action('wp_ajax_cvds_db',     [__CLASS__, 'db_run']);
        add_action('admin_enqueue_scripts', [__CLASS__, 'assets']);
        add_action('admin_post_cvds_settings', [__CLASS__, 'save_settings']);
        add_action('admin_post_cvds_export', [__CLASS__, 'export']);
        add_filter('plugin_action_links_' . plugin_basename(CVDS_FILE), [__CLASS__, 'action_links']);
        add_filter('network_admin_plugin_action_links_' . plugin_basename(CVDS_FILE), [__CLASS__, 'action_links']);
    }

    /** Style and script of the page, only on this page. */
    static function assets() {
        if (!isset($_GET['page']) || 'wp-spacechecker' !== sanitize_key(wp_unslash($_GET['page'])) || !current_user_can(self::cap())) return;   // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- only decides whether to load the files.
        $base = dirname(__DIR__) . '/space.php';   // plugins_url() takes the folder of this file
        wp_enqueue_style('cvds-admin', plugins_url('assets/space.css', $base), [], self::VERSION);
        wp_enqueue_script('cvds-admin', plugins_url('assets/space.js', $base), ['wpsitechecker-ui'], self::VERSION, true);
        try { $data = self::public_result(); $running = is_array(self::get(self::SCAN)); } catch (Throwable $e) { $data = null; $running = false; }
        wp_add_inline_script('cvds-admin', 'window.CVDS_BOOT = ' . wp_json_encode(['nonce' => wp_create_nonce(self::NONCE), 'ajax' => admin_url('admin-ajax.php'), 'scanned' => (bool) $data, 'needDb' => $data && !is_array($data['db']), 'running' => $running,
            'i18n' => ['starting' => __('Starting…', 'clearyvo-media-cleanup'), 'continuing' => __('Continuing…', 'clearyvo-media-cleanup'), 'scanning' => __('Scanning…', 'clearyvo-media-cleanup'), 'db' => __('Measuring the database…', 'clearyvo-media-cleanup'), 'done' => __('Scan finished. Loading the results…', 'clearyvo-media-cleanup'), 'error' => __('Error:', 'clearyvo-media-cleanup'), 'dbFailed' => __('Database analysis failed:', 'clearyvo-media-cleanup')]]) . ';', 'before');
    }

    private static function cap() { return is_multisite() ? 'manage_network_options' : 'manage_options'; }
    static function menu() {
        if (class_exists('WPSiteChecker_Family')) { WPSiteChecker_Family::add_page('spacechecker', self::cap(), [__CLASS__, 'page'], 85); return; }
        add_menu_page('Disk Space', 'Disk Space', self::cap(), 'wp-spacechecker', [__CLASS__, 'page'], 'dashicons-chart-pie', 85);
    }
    private static function auth() {
        if (!current_user_can(self::cap())) wp_send_json_error('Administrator access required', 403);
        check_ajax_referer(self::NONCE, 'nonce');
    }

    /* ---- storage helpers ---- */
    private static function get($k) { $v = is_multisite() ? get_site_option($k) : get_option($k); return $v; }
    private static function put($k, $v) { if (is_multisite()) update_site_option($k, $v); else update_option($k, $v, false); }
    private static function del($k) { if (is_multisite()) delete_site_option($k); else delete_option($k); }

    // 0.8.4: the folder queue of a running scan is kept in the database (options cvds_q_0, cvds_q_1 … of QCHUNK folders
    // each), no longer in a working file under wp-content/spacechecker-private-<token>/. A folder left by an older
    // version is removed once (legacy_cleanup()).
    const QCHUNK = 2000;
    private static function qkey($n) { return 'cvds_q_' . (int) $n; }
    /** Remove the queue chunks of a scan with $qn entries (and a few past it, left by a request that died). */
    private static function q_clear($qn) {
        $last = (int) floor(max(0, (int) $qn) / self::QCHUNK) + 2;
        for ($n = 0; $n <= $last; $n++) self::del(self::qkey($n));
    }
    /** The working folder of 0.8.3 and older (removed with its files; nothing else is written there any more). */
    /**
     * 0.8.4: the prefix changed from wsc_ to cvds_ (options, AJAX actions, hooks). The results of earlier scans move
     * to the new names once; a scan that was running is dropped (it is started again).
     */
    static function migrate() {
        foreach ([self::RESULT => 'wsc_result', self::DBRES => 'wsc_db', self::HIST => 'wsc_history'] as $new => $old) {
            $v = self::get($old);
            if (false !== $v && false === self::get($new)) self::put($new, $v);
            self::del($old);
        }
        self::del('wsc_scan');
    }

    static function legacy_cleanup() {
        $t = get_site_option(self::TOKEN);
        if (false === $t) return;
        if (is_string($t) && preg_match('/^[a-z0-9]{16}$/', $t)) {
            $d = wp_normalize_path(WP_CONTENT_DIR) . '/spacechecker-private-' . $t;
            if (is_dir($d)) WPSiteChecker_Family::fs()->delete($d, true);
        }
        delete_site_option(self::TOKEN);
    }

    private static $locked = false;
    private static function lock() {
        if (self::$locked) return true;
        self::$locked = WPSiteChecker_Family_Lock::acquire('cvds_scan', 130);   // a step runs at most 120 s (set_time_limit)
        return self::$locked;
    }
    private static function unlock() {
        if (self::$locked) { WPSiteChecker_Family_Lock::release('cvds_scan'); self::$locked = false; }
    }
    private static function ok($d) { self::unlock(); wp_send_json_success($d); }
    private static function fail($m) { self::unlock(); wp_send_json_error($m); }

    /* ---- classification ---- */
    static function category($rel) {
        static $map = null;
        if ($map === null) { $map = []; foreach (self::EXT as $c => $l) foreach ($l as $e) $map[$e] = $c; }
        $e = strtolower(pathinfo((string) $rel, PATHINFO_EXTENSION));
        return isset($map[$e]) ? $map[$e] : 'other';
    }
    // photo-300x200.jpg next to photo.jpg
    private static function is_derived($src) {
        if (!preg_match('/^(.*)-(\d{1,5})x(\d{1,5})\.(jpe?g|png|webp|gif|avif)$/i', $src, $m)) return false;
        $base = $m[1] . '.' . $m[4];
        return is_file($base) && !is_link($base);
    }
    private static function acc_new() {
        $up = []; foreach (self::CATS as $c) $up[$c] = [0, 0];
        return ['total' => [0, 0], 'core' => [0, 0], 'plugins' => [0, 0], 'themes' => [0, 0], 'other' => [0, 0], 'waste' => [], 'up' => $up, 'thumb' => [0, 0],
                'dirs' => [], 'top' => [], 'logs' => [], 'dev' => [0, 0], 'stray' => [], 'unreadable' => 0];
    }
    private static function ctx() {
        $root = wp_normalize_path(ABSPATH);
        $content = wp_normalize_path(WP_CONTENT_DIR);
        $up = wp_get_upload_dir();
        $themes = function_exists('get_theme_root') ? wp_normalize_path(get_theme_root()) : $content . '/themes';
        $plugins = defined('WP_PLUGIN_DIR') ? wp_normalize_path(WP_PLUGIN_DIR) : $content . '/plugins';
        $w = [];
        foreach (['cache' => 'cache', 'upgrade' => 'upgrade', 'upgrade-temp-backup' => 'upgrade-temp-backup', 'updraft' => 'UpdraftPlus backups', 'ai1wm-backups' => 'All-in-One Migration backups', 'backups' => 'backups'] as $d => $label) $w[$content . '/' . $d] = $label;
        foreach (glob($content . '/wpmc-quarantine-*', GLOB_ONLYDIR) ?: [] as $q) $w[wp_normalize_path($q)] = 'Media Cleanup quarantine';
        foreach (glob($content . '/backupchecker-private-*', GLOB_ONLYDIR) ?: [] as $q) $w[wp_normalize_path($q)] = 'Site Backup backups';
        $w = apply_filters('cvds_waste_paths', $w);
        return ['root' => $root, 'content' => $content, 'uploads' => wp_normalize_path($up['basedir']), 'plugins' => $plugins, 'themes' => $themes, 'waste' => $w,
                'private' => $content . '/spacechecker-private'];
    }

    private static function add(array &$a, array $c, $np, $size, $full) {
        $a['total'][0] += $size; $a['total'][1]++;
        $rel = substr($np, strlen($c['root']));
        $parts = explode('/', $rel); array_pop($parts);
        $acc = '';
        for ($i = 0, $n = min(3, count($parts)); $i < $n; $i++) {
            $acc .= ($i ? '/' : '') . $parts[$i];
            if (isset($a['dirs'][$acc]) || count($a['dirs']) < self::MAX_DIRS) {
                if (!isset($a['dirs'][$acc])) $a['dirs'][$acc] = [0, 0];
                $a['dirs'][$acc][0] += $size; $a['dirs'][$acc][1]++;
            }
        }
        if ($size >= 524288) {
            $a['top'][] = [$rel, $size];
            if (count($a['top']) > 60) { usort($a['top'], function ($x, $y) { return $y[1] <=> $x[1]; }); $a['top'] = array_slice($a['top'], 0, 20); }
        }
        $base = basename($np);
        if ($size >= 102400 && preg_match('/^(error_log|php_errorlog|debug\.log)$|\.log(\.\d+)?(\.gz)?$/i', $base)) {
            $a['logs'][] = [$rel, $size, (int) @filemtime($full)];
            if (count($a['logs']) > 60) { usort($a['logs'], function ($x, $y) { return $y[1] <=> $x[1]; }); $a['logs'] = array_slice($a['logs'], 0, 30); }
        }
        if ($size >= 1048576 && count($a['stray']) < 40 && (count($parts) === 0 || $np === $c['content'] . '/' . $base) && self::category($base) === 'archive') {
            $a['stray'][] = [$rel, $size];
        }
        if (strpos($np, '/node_modules/') !== false || strpos($np, '/.git/') !== false) { $a['dev'][0] += $size; $a['dev'][1]++; }
        foreach ($c['waste'] as $p => $label) {
            if ($np === $p || strpos($np, $p . '/') === 0) {
                if (!isset($a['waste'][$label])) $a['waste'][$label] = [0, 0];
                $a['waste'][$label][0] += $size; $a['waste'][$label][1]++;
                return;
            }
        }
        if (strpos($np, $c['uploads'] . '/') === 0) {
            $cat = self::category($base);
            if ($cat === 'image' && self::is_derived($full)) { $a['thumb'][0] += $size; $a['thumb'][1]++; return; }
            $a['up'][$cat][0] += $size; $a['up'][$cat][1]++;
        } elseif (strpos($np, $c['plugins'] . '/') === 0) { $a['plugins'][0] += $size; $a['plugins'][1]++; }
        elseif (strpos($np, $c['themes'] . '/') === 0) { $a['themes'][0] += $size; $a['themes'][1]++; }
        elseif (strpos($np, $c['content'] . '/') === 0) { $a['other'][0] += $size; $a['other'][1]++; }
        else { $a['core'][0] += $size; $a['core'][1]++; }
    }

    /* ---- scan: start / step / cancel ---- */
    static function start() {
        self::auth();
        if (!self::lock()) wp_send_json_error('Another request is still running. Try again shortly.');
        try {
            self::legacy_cleanup();
            $old = self::get(self::SCAN);
            self::q_clear(is_array($old) && isset($old['qn']) ? (int) $old['qn'] : 0);
            self::put(self::qkey(0), ['']);   // the queue starts with the site root ('' = ABSPATH)
            self::put(self::SCAN, ['v' => 2, 'dpos' => 0, 'qn' => 1, 'ndirs' => 1, 'dproc' => 0, 'started' => time(), 'acc' => self::acc_new()]);
            self::ok(['done' => false, 'percent' => 1, 'details' => 'Scanning…']);
        } catch (Throwable $e) { self::fail($e->getMessage()); }
    }

    static function cancel() {
        self::auth();
        if (!self::lock()) wp_send_json_error('A step is still running. Try again in a moment.');
        $s = self::get(self::SCAN);
        self::del(self::SCAN);
        self::q_clear(is_array($s) && isset($s['qn']) ? (int) $s['qn'] : 0);
        self::ok(['message' => 'Scan cancelled.']);
    }

    static function step() {
        self::auth();
        if (!is_array(self::get(self::SCAN))) wp_send_json_success(['done' => true, 'percent' => 100, 'data' => self::public_result()]);
        if (!self::lock()) wp_send_json_success(['done' => false, 'busy' => true, 'percent' => 1, 'details' => 'Waiting for another request…']);
        // Read the state again under the lock: another request may have started, cancelled or finished a scan meanwhile.
        if (is_multisite()) wp_cache_delete(get_current_network_id() . ':' . self::SCAN, 'site-options'); else wp_cache_delete(self::SCAN, 'options');
        $s = self::get(self::SCAN);
        if (!is_array($s)) self::ok(['done' => true, 'percent' => 100, 'data' => self::public_result()]);
        try { $r = self::work($s); } catch (Throwable $e) { self::fail($e->getMessage()); return; }
        self::ok($r);
    }

    private static function work(array $s) {
        $deadline = microtime(true) + (float) apply_filters('cvds_budget', self::BUDGET);
        function_exists( 'set_time_limit' ) && @set_time_limit(120);
        if (!isset($s['v']) || 2 !== (int) $s['v'] || !isset($s['qn'])) { self::del(self::SCAN); throw new Exception('The scan was interrupted; start it again.'); }
        $c = self::ctx();
        $acc = $s['acc'];
        $done = false; $turn = 0;
        $chunks = [];   // chunk number => folder list (read once, written back when changed)
        $dirty = [];
        $chunk = function ($n) use (&$chunks) {
            if (!isset($chunks[$n])) { $v = self::get(self::qkey($n)); $chunks[$n] = is_array($v) ? array_values($v) : []; }
            return $chunks[$n];
        };
        $qn = (int) $s['qn'];
        // Entries past qn were written by a request that died before it saved the state: they are overwritten.
        $push = function ($rel) use (&$chunks, &$dirty, &$qn, $chunk) {
            $n = intdiv($qn, self::QCHUNK); $i = $qn % self::QCHUNK;
            $list = $chunk($n);
            if (count($list) !== $i) $list = array_slice($list, 0, $i);
            $list[] = $rel;
            $chunks[$n] = $list; $dirty[$n] = true;
            $qn++;
        };
        while ($turn++ === 0 || microtime(true) < $deadline) {      // at least one folder per request
            $pos = (int) $s['dpos'];
            if ($pos >= $qn) { $done = true; break; }
            $list = $chunk(intdiv($pos, self::QCHUNK));
            $k = $pos % self::QCHUNK;
            if (!array_key_exists($k, $list)) { self::del(self::SCAN); throw new Exception('The scan was interrupted; start it again.'); }
            $rel = $list[$k];
            $s['dpos'] = $pos + 1;
            $s['dproc'] = (int) $s['dproc'] + 1;
            if (!is_string($rel) || strpos($rel, '..') !== false) continue;
            $abs = ABSPATH . $rel;
            $entries = is_dir($abs) ? @scandir($abs) : false;
            if ($entries === false) { $acc['unreadable']++; continue; }
            foreach ($entries as $e) {
                if ($e === '.' || $e === '..') continue;
                $full = $abs . $e;
                if (is_link($full)) continue;
                $np = wp_normalize_path($full);
                if (strpos($np, $c['private']) === 0) continue;
                if (is_dir($full)) { $push($rel . $e . '/'); $s['ndirs'] = (int) $s['ndirs'] + 1; continue; }
                if (!is_file($full)) continue;
                self::add($acc, $c, $np, (int) @filesize($full), $full);
            }
            // Keep the request small: drop chunks that are fully read and not changed.
            foreach (array_keys($chunks) as $n) {
                if (empty($dirty[$n]) && ($n + 1) * self::QCHUNK <= (int) $s['dpos']) unset($chunks[$n]);
            }
        }
        foreach (array_keys($dirty) as $n) self::put(self::qkey($n), $chunks[$n]);
        $s['qn'] = $qn;
        $s['acc'] = $acc;
        if (!$done) {
            self::put(self::SCAN, $s);
            $p = 1 + (int) floor(97 * min(1, $s['dproc'] / max(1, $s['ndirs'])));
            return ['done' => false, 'percent' => $p, 'details' => (int) $s['dproc'] . ' of ' . (int) $s['ndirs'] . ' folders · ' . WPSiteChecker_Family::num((int) $acc['total'][1]) . ' files · ' . WPSiteChecker_Family::size((int) $acc['total'][0])];
        }
        usort($acc['top'], function ($x, $y) { return $y[1] <=> $x[1]; });
        $acc['top'] = array_slice($acc['top'], 0, 20);
        usort($acc['logs'], function ($x, $y) { return $y[1] <=> $x[1]; });
        $acc['logs'] = array_slice($acc['logs'], 0, 15);
        $acc['paths'] = [];
        foreach (['content', 'plugins', 'themes', 'uploads'] as $k) {
            $acc['paths'][$k] = strpos($c[$k] . '/', $c['root']) === 0 ? rtrim(substr($c[$k] . '/', strlen($c['root'])), '/') : null;
        }
        $acc['secs'] = max(1, time() - (int) $s['started']);
        self::put(self::RESULT, ['at' => time(), 'data' => $acc]);
        self::push_history($acc);
        self::del(self::SCAN);
        self::q_clear($qn);
        return ['done' => true, 'percent' => 100, 'data' => self::public_result()];
    }

    private static function sum_waste(array $a) { $t = 0; foreach ($a['waste'] as $w) $t += $w[0]; return $t; }
    private static function push_history(array $a) {
        $h = self::get(self::HIST); if (!is_array($h)) $h = [];
        $logs = 0; foreach ($a['logs'] as $l) $logs += $l[1];
        $up = 0; foreach ($a['up'] as $u) $up += $u[0]; $up += $a['thumb'][0];
        $h[] = ['t' => time(), 'files' => (int) $a['total'][0], 'db' => null, 'uploads' => (int) $up, 'plugins' => (int) $a['plugins'][0], 'themes' => (int) $a['themes'][0], 'waste' => (int) self::sum_waste($a), 'logs' => (int) $logs];
        self::put(self::HIST, array_slice($h, -self::KEEP));
    }

    /* ---- environment and public data ---- */
    private static function env() {
        $active = [];
        $list = (array) get_option('active_plugins', []);
        if (is_multisite()) $list = array_merge($list, array_keys((array) get_site_option('active_sitewide_plugins', [])));
        foreach ($list as $f) { $d = dirname((string) $f); $active[] = $d === '.' ? (string) $f : $d; }
        return [
            'active_plugins' => array_values(array_unique($active)),
            'themes' => array_values(array_unique(array_filter([function_exists('get_stylesheet') ? get_stylesheet() : '', function_exists('get_template') ? get_template() : '']))),
            'multisite' => is_multisite(),
        ];
    }
    private static function public_result() {
        $r = self::get(self::RESULT);
        if (!is_array($r) || empty($r['data'])) return null;
        $h = self::get(self::HIST);
        return ['at' => (int) $r['at'], 'scan' => $r['data'], 'env' => self::env(), 'history' => is_array($h) ? $h : [], 'db' => self::get(self::DBRES)];
    }


    /* ---- database size (read-only). What is inside the database is Database Cleanup's job. ---- */
    static function db_run() {
        self::auth();
        try {
            function_exists( 'set_time_limit' ) && @set_time_limit(120);
            $r = self::db_analyze();
            self::put(self::DBRES, $r);
            $h = self::get(self::HIST);
            if (is_array($h) && $h) {
                $i = count($h) - 1;
                if (time() - (int) $h[$i]['t'] < 900 && $h[$i]['db'] === null) { $h[$i]['db'] = (int) $r['total']; self::put(self::HIST, $h); }
            }
            wp_send_json_success($r);
        } catch (Throwable $e) { wp_send_json_error($e->getMessage()); }
    }

    private static function db_analyze() {
        global $wpdb;
        $out = ['at' => time(), 'total' => 0, 'tables' => [], 'ntables' => 0, 'logtables' => 0];
        $rows = $wpdb->get_results("SELECT table_name AS name, data_length AS d, index_length AS i, table_rows AS r FROM information_schema.TABLES WHERE table_schema = DATABASE() ORDER BY (data_length + index_length) DESC", ARRAY_A);
        if (!is_array($rows) || !$rows) throw new Exception('The database sizes could not be read (information_schema is not available to this database user).');
        foreach ($rows as $i => $t) {
            $b = (int) $t['d'] + (int) $t['i'];
            $out['total'] += $b; $out['ntables']++;
            $ln = strtolower((string) $t['name']);
            foreach (self::LOG_TABLES as $l) { if (substr($ln, -strlen($l)) === $l) { $out['logtables'] += $b; break; } }
        }
        return $out;
    }

    /* ---- page (family UI kit). The results are drawn on the server; the script only drives the scan. ---- */

    const BUTTON = 'Scan disk space';

    private static function url(array $args = []) { return add_query_arg(array_merge(['page' => 'wp-spacechecker'], $args), is_multisite() ? network_admin_url('admin.php') : admin_url('admin.php')); }
    private static function fmt($b) { return $b === null ? '–' : (WPSiteChecker_Family::size((int) $b, (int) $b >= 1048576 ? 1 : 0) ?: '0 B'); }
    private static function pct($a, $b) { return $b > 0 ? round(1000 * $a / $b) / 10 : 0; }

    /** Plugins screen: one "Open" link. */
    static function action_links($links) {
        array_unshift($links, '<a href="' . esc_url(self::url()) . '">' . esc_html__('Open', 'clearyvo-media-cleanup') . '</a>');
        return $links;
    }

    /** Junk counted by the score (see health_row): [junk bytes, kept bytes]. */
    private static function junk(array $a) {
        $kept = ['UpdraftPlus backups', 'All-in-One Migration backups', 'backups', 'Media Cleanup quarantine', 'Site Backup backups'];
        $junk = 0; $keptB = 0;
        foreach ((array) $a['waste'] as $label => $w) { if (in_array($label, $kept, true)) $keptB += (int) $w[0]; else $junk += (int) $w[0]; }
        foreach ((array) ($a['logs'] ?? []) as $l) if ((int) ($l[1] ?? 0) >= 10485760) $junk += (int) $l[1];
        foreach ((array) ($a['stray'] ?? []) as $x) $junk += (int) ($x[1] ?? 0);
        return [$junk, $keptB];
    }

    private static function score(array $r) {
        $a = $r['data']; list($junk) = self::junk($a);
        $share = max(0, $junk - 104857600) / max(1, (int) $a['total'][0]);
        return (int) round(100 * max(0, 1 - 3 * $share));
    }

    private static function sums(array $s) {
        $up = 0; foreach ($s['up'] as $u) $up += $u[0];
        $waste = 0; foreach ($s['waste'] as $w) $waste += $w[0];
        return ['up' => $up + $s['thumb'][0], 'waste' => $waste];
    }

    /** "What stands out": [severity, title, details, bytes]. Same thresholds as before. */
    private static function findings(array $s, array $env, $db) {
        $F = []; $sum = self::sums($s); $upAll = $sum['up']; $wasteB = $sum['waste'];
        foreach ((array) $s['logs'] as $l) {
            /* translators: %s: file path */
            if ($l[1] >= 10485760) $F[] = [$l[1] >= 104857600 ? 'critical' : 'warning', sprintf(__('Large log file: %s', 'clearyvo-media-cleanup'), $l[0]), __('Logs grow until someone empties them. Find what writes the errors, fix it, then delete or rotate the file.', 'clearyvo-media-cleanup'), (int) $l[1]];
        }
        if ($wasteB >= 52428800) $F[] = ['warning', __('Temporary and backup files (cache, update leftovers, backups, quarantine)', 'clearyvo-media-cleanup'), __('See Leftovers in the Files view. Cache and update leftovers can simply be cleared. Backups and quarantine are kept on purpose, but old ones are the most common big item: keep one recent copy off the server and remove the rest.', 'clearyvo-media-cleanup'), $wasteB];
        if (!empty($s['stray'])) {
            $names = []; $b = 0; foreach ($s['stray'] as $x) { $names[] = $x[0] . ' (' . self::fmt($x[1]) . ')'; $b += $x[1]; }
            /* translators: %s: list of files */
            $F[] = ['warning', __('Archive files lying in the site root or in wp-content', 'clearyvo-media-cleanup'), sprintf(__('%s. These are usually forgotten migration or backup files and may also be publicly downloadable.', 'clearyvo-media-cleanup'), implode(', ', $names)), $b];
        }
        /* translators: %s: share of the uploads */
        if ($upAll > 0 && $s['thumb'][0] / $upAll > 0.3 && $s['thumb'][0] > 52428800) $F[] = ['notice', sprintf(__('Thumbnails take %s of the uploads', 'clearyvo-media-cleanup'), self::pct($s['thumb'][0], $upAll) . ' %'), __('Many generated image sizes. Disabling sizes your theme does not use saves space for new uploads; existing ones can be regenerated and cleaned.', 'clearyvo-media-cleanup'), (int) $s['thumb'][0]];
        foreach (['video', 'archive'] as $k) {
            if ($s['up'][$k][0] > 104857600 && $s['up'][$k][0] / max(1, $upAll) > 0.25) $F[] = ['notice', $k === 'video' ? __('Video takes a large part of the uploads', 'clearyvo-media-cleanup') : __('Archives take a large part of the uploads', 'clearyvo-media-cleanup'), $k === 'video' ? __('Large video is usually cheaper on a video host or CDN than on web hosting.', 'clearyvo-media-cleanup') : __('ZIP / SQL files in the media library are often old downloads or backups.', 'clearyvo-media-cleanup'), (int) $s['up'][$k][0]];
        }
        $P = $s['paths'] ?? []; $inact = 0; $ni = 0;
        if (!empty($P['plugins'])) { $pre = $P['plugins'] . '/'; foreach ($s['dirs'] as $k => $v) { if (strpos($k, $pre) === 0 && strpos(substr($k, strlen($pre)), '/') === false && !in_array(substr($k, strlen($pre)), $env['active_plugins'], true)) { $inact += $v[0]; $ni++; } } }
        /* translators: %s: number of folders */
        if ($ni && $inact >= 20971520) $F[] = ['notice', sprintf(_n('%s inactive plugin folder', '%s inactive plugin folders', $ni, 'clearyvo-media-cleanup'), WPSiteChecker_Family::num($ni)), __('Deactivated plugins still sit on disk and still need updates. Delete the ones you do not plan to use.', 'clearyvo-media-cleanup'), $inact];
        if ($s['dev'][0] >= 10485760) $F[] = ['notice', __('Development folders (node_modules / .git)', 'clearyvo-media-cleanup'), __('They are not needed on a live site.', 'clearyvo-media-cleanup'), (int) $s['dev'][0]];
        if (is_array($db)) {
            if ($db['logtables'] >= 10485760) $F[] = ['notice', __('Log and session tables', 'clearyvo-media-cleanup'), __('Their rows are disposable; many plugins can purge them automatically.', 'clearyvo-media-cleanup'), (int) $db['logtables']];
            if ($db['total'] >= 524288000) $F[] = ['warning', __('A large database', 'clearyvo-media-cleanup'), __('Database Cleanup shows the largest tables, which plugin owns them and what can be cleaned.', 'clearyvo-media-cleanup'), (int) $db['total']];
        }
        return $F;
    }

    private static function views($data) {
        return ['overview' => __('Overview', 'clearyvo-media-cleanup'), 'files' => __('Files and folders', 'clearyvo-media-cleanup'), 'database' => __('Database', 'clearyvo-media-cleanup'),
            'history' => ['label' => __('History', 'clearyvo-media-cleanup'), 'count' => $data ? count($data['history']) : null]]
            // The only setting is the CSV separator: with Site Toolkit it lives on Modules → Settings, so no Settings view.
            + (WPSiteChecker_UI::csv_setting_on_modules() ? [] : ['settings' => __('Settings', 'clearyvo-media-cleanup')]);
    }

    static function page() {
        if (!current_user_can(self::cap())) return;
        $data = null; $err = '';
        try { $data = self::public_result(); } catch (Throwable $e) { $err = $e->getMessage(); }
        $views = self::views($data);
        $view = WPSiteChecker_UI::current_view($views);
        WPSiteChecker_UI::page_open('spacechecker', ['version' => self::VERSION, 'intro' => __('What takes up your hosting space: files by type, folders, plugins and themes, logs and leftovers, and the size of the database. Read-only: nothing is changed or deleted.', 'clearyvo-media-cleanup')]);
        if ($err !== '') WPSiteChecker_UI::notice($err, 'error', false);
        if (is_multisite()) WPSiteChecker_UI::notice(__('Multisite: the file scan covers the whole installation; database details cover the main site\'s tables.', 'clearyvo-media-cleanup'), 'info', false);
        WPSiteChecker_UI::subnav($views, $view, 'view', __('Disk Space views', 'clearyvo-media-cleanup'));
        switch ($view) {
            case 'files':    self::view_files($data); break;
            case 'database': self::view_database($data); break;
            case 'history':  self::view_history($data); break;
            case 'settings': self::view_settings(); break;
            default:         self::view_overview($data);
        }
        WPSiteChecker_UI::page_close('overview' === $view);
    }

    /** "Scan disk space", Cancel (while a scan runs), the status line and the progress bar. */
    private static function scan_bar($data) {
        $running = is_array(self::get(self::SCAN));
        WPSiteChecker_UI::action_bar(['buttons' => [
                ['label' => self::BUTTON, 'primary' => true, 'id' => 'cvds_scan'],
                ['label' => __('Cancel', 'clearyvo-media-cleanup'), 'id' => 'cvds_cancel', 'attrs' => ['hidden' => 'hidden']],
            ],
            'status' => $running ? __('A scan is running…', 'clearyvo-media-cleanup') : WPSiteChecker_UI::last_run_text($data ? (int) $data['at'] : 0, 'scan'),
            'status_id' => 'cvds_status',
            'note' => __('Reads the size of every file in the WordPress folder and of the database. Large sites take a few minutes; the scan keeps going while this page is open, and reloading continues it.', 'clearyvo-media-cleanup'),
            'progress' => 'cvds_progress']);
    }

    private static function not_run() {
        self::scan_bar(null);
        WPSiteChecker_UI::empty_not_run(__('Disk Space', 'clearyvo-media-cleanup'), self::BUTTON, 'scan');
    }

    private static function view_overview($data) {
        $s = $data ? $data['scan'] : null; $db = $data ? $data['db'] : null;
        $junk = $s ? self::junk($s) : [0, 0]; $files = $s ? (int) $s['total'][0] : 0;
        WPSiteChecker_UI::cards([
            ['label' => __('Score', 'clearyvo-media-cleanup'), 'value' => $data ? self::score(['data' => $s]) : null, 'tone' => 'score'],
            /* translators: %s: number of files */
            ['label' => __('Files', 'clearyvo-media-cleanup'), 'value' => $s ? self::fmt($files) : null, 'tone' => 'neutral', 'hint' => $s ? sprintf(__('%s files', 'clearyvo-media-cleanup'), WPSiteChecker_Family::num($s['total'][1])) : '', 'url' => $s ? self::url(['view' => 'files']) : ''],
            // 0 bytes = the server reports no table sizes (e.g. SQLite): "–".
            /* translators: %s: number of tables */
            ['label' => __('Database', 'clearyvo-media-cleanup'), 'value' => is_array($db) && !empty($db['total']) ? self::fmt($db['total']) : null, 'tone' => 'neutral', 'hint' => is_array($db) ? sprintf(__('%s tables', 'clearyvo-media-cleanup'), WPSiteChecker_Family::num($db['ntables'])) : '', 'url' => $s ? self::url(['view' => 'database']) : ''],
            ['label' => __('Total used', 'clearyvo-media-cleanup'), 'value' => $s ? self::fmt($files + (is_array($db) ? (int) $db['total'] : 0)) : null, 'tone' => 'neutral', 'hint' => $s && !is_array($db) ? __('files only', 'clearyvo-media-cleanup') : ''],
            /* translators: %s: size */
            ['label' => __('Cache, big logs and stray archives', 'clearyvo-media-cleanup'), 'value' => $s ? self::fmt($junk[0]) : null, 'tone' => $junk[0] > 104857600 ? 'warning' : 'neutral', 'hint' => $s && $junk[1] ? sprintf(__('%s of backups and quarantine kept (not counted)', 'clearyvo-media-cleanup'), self::fmt($junk[1])) : ''],
        ]);
        self::scan_bar($data);
        WPSiteChecker_UI::heading(__('What stands out', 'clearyvo-media-cleanup'));
        if (!$data) { WPSiteChecker_UI::empty_not_run(__('Disk Space', 'clearyvo-media-cleanup'), self::BUTTON, 'scan'); }
        else {
            $F = self::findings($s, $data['env'], $db);
            if (!$F) WPSiteChecker_UI::empty_clean((int) $data['at'], 'scan');
            else {
                $opts = ['' => __('All severities', 'clearyvo-media-cleanup')] + WPSiteChecker_UI::severity_labels();
                WPSiteChecker_UI::filter_bar(['mode' => 'client', 'target' => '#cvds-findings', 'label' => __('Filter findings', 'clearyvo-media-cleanup'),
                    'filters' => [['name' => 'severity', 'label' => __('Severity', 'clearyvo-media-cleanup'), 'options' => $opts]],
                    'search' => ['placeholder' => __('Search findings…', 'clearyvo-media-cleanup'), 'label' => __('Search findings', 'clearyvo-media-cleanup')],
                    'export_url' => WPSiteChecker_UI::export_url('cvds_export', ['what' => 'findings'])]);
                WPSiteChecker_UI::table_open(['id' => 'cvds-findings', 'label' => __('What stands out', 'clearyvo-media-cleanup')]);
                WPSiteChecker_UI::table_head(['severity' => __('Severity', 'clearyvo-media-cleanup'), 'item' => __('Finding', 'clearyvo-media-cleanup'), 'details' => __('Details', 'clearyvo-media-cleanup'), 'size' => ['label' => __('Size', 'clearyvo-media-cleanup'), 'class' => 'cvf-nowrap']]);
                $h = '<tbody>';
                foreach ($F as $f) $h .= '<tr data-severity="' . esc_attr($f[0]) . '"><td class="column-severity">' . WPSiteChecker_UI::severity_badge_html($f[0]) . '</td><td class="column-item cvf-break"><strong>' . esc_html($f[1]) . '</strong></td><td class="column-details cvf-break">' . esc_html($f[2]) . '</td><td class="column-size cvf-nowrap">' . esc_html(self::fmt($f[3])) . '</td></tr>';
                WPSiteChecker_UI::html($h . '</tbody>');
                WPSiteChecker_UI::table_close();
            }
            self::composition($s, $db);
        }
        if (class_exists('WPSiteChecker_Family')) {
            $hints = WPSiteChecker_Family::hint('mediachecker', __('Uploads often hide duplicate or unused images. Find and clean them with', 'clearyvo-media-cleanup'))
                . WPSiteChecker_Family::hint('backupchecker', __('Backups are the other big space user. Make them smaller with', 'clearyvo-media-cleanup'))
                . WPSiteChecker_Family::hint('pdfchecker', __('Large or duplicate PDF files? List them with', 'clearyvo-media-cleanup'))
                . WPSiteChecker_Family::hint('junkchecker', __('What fills the database, and what can be cleaned:', 'clearyvo-media-cleanup'));
            if ($hints !== '') { WPSiteChecker_UI::heading(__('Next steps', 'clearyvo-media-cleanup')); WPSiteChecker_Family::out($hints); }
        }
        WPSiteChecker_UI::pro_box('spacechecker');
        WPSiteChecker_UI::how_it_works(['items' => [
            __('What is scanned: the size of every file in the WordPress folder, three folder levels deep, sorted into uploads (by type), plugins, themes, WordPress itself, logs and leftovers (cache, update leftovers, backups, the Media Cleanup quarantine).', 'clearyvo-media-cleanup'),
            __('Database: the size of each table, read from the database itself. What fills the tables is Database Cleanup\'s job.', 'clearyvo-media-cleanup'),
            __('Score: the share of clutter nobody needs (cache, update leftovers, big logs, stray archives) in the space the site uses. Backups and the quarantine are kept on purpose and not counted; the first 100 MB are ignored; a third of the space or more scores 0.', 'clearyvo-media-cleanup'),
            __('Limits: sizes are bytes as reported by PHP (not counting file-system block rounding); folders outside the WordPress folder are not included; symbolic links are skipped.', 'clearyvo-media-cleanup'),
            __('Read-only: nothing is changed or deleted. The last result and up to 24 earlier summaries are kept in this site\'s database; a running scan keeps its folder list in a protected folder in wp-content. No external services.', 'clearyvo-media-cleanup'),
        ]]);
    }

    /** "Where the space goes": the ring chart and its legend. */
    private static function composition(array $s, $db) {
        $sum = self::sums($s); $dbB = is_array($db) ? (int) $db['total'] : 0; $all = (int) $s['total'][0] + $dbB;
        $seg = [[__('Uploads', 'clearyvo-media-cleanup'), $sum['up'], '#00a32a'], [__('Plugins', 'clearyvo-media-cleanup'), $s['plugins'][0], '#2271b1'], [__('Themes', 'clearyvo-media-cleanup'), $s['themes'][0], '#d63638'],
            [__('WordPress core', 'clearyvo-media-cleanup'), $s['core'][0], '#8c8f94'], [__('Other wp-content', 'clearyvo-media-cleanup'), $s['other'][0], '#dba617'], [__('Leftovers (cache, old backups…)', 'clearyvo-media-cleanup'), $sum['waste'], '#b45309']];
        if ($dbB) $seg[] = [__('Database', 'clearyvo-media-cleanup'), $dbB, '#8c5ad6'];
        // Arcs as paths (the kit's allowed SVG has no stroke-dasharray): one ring segment per part, clockwise from 12 o'clock.
        $svg = '<svg viewBox="0 0 200 200" width="170" height="170" role="img" aria-label="' . esc_attr__('Space composition', 'clearyvo-media-cleanup') . '">';
        $pt = function ($f) { $a = 2 * M_PI * $f - M_PI / 2; return round(100 + 70 * cos($a), 3) . ' ' . round(100 + 70 * sin($a), 3); };
        $at = 0.0;
        foreach ($seg as $x) {
            if ($x[1] <= 0 || $all <= 0) continue;
            $f = $x[1] / $all; $gap = $f > 0.01 ? 0.0025 : 0;
            $title = '<title>' . esc_html($x[0] . ': ' . self::fmt($x[1])) . '</title>';
            if ($f >= 0.999) $svg .= '<circle cx="100" cy="100" r="70" fill="none" stroke="' . esc_attr($x[2]) . '" stroke-width="24">' . $title . '</circle>';
            else $svg .= '<path d="M ' . $pt($at) . ' A 70 70 0 ' . ($f - $gap > 0.5 ? 1 : 0) . ' 1 ' . $pt($at + $f - $gap) . '" fill="none" stroke="' . esc_attr($x[2]) . '" stroke-width="24">' . $title . '</path>';
            $at += $f;
        }
        $svg .= '<text class="cvds-donut__total" x="100" y="104" text-anchor="middle" fill="currentColor">' . esc_html(self::fmt($all)) . '</text><text class="cvds-donut__sub" x="100" y="124" text-anchor="middle" fill="#646970">' . esc_html__('this site', 'clearyvo-media-cleanup') . '</text></svg>';
        $lg = '<ul class="cvds-legend">';
        foreach ($seg as $x) $lg .= '<li><span class="cvds-swatch" style="background:' . esc_attr($x[2]) . '"></span>' . esc_html($x[0] . ' ' . self::fmt($x[1]) . ' (' . self::pct($x[1], $all) . ' %)') . '</li>';
        WPSiteChecker_UI::panel_open(['title' => __('Where the space goes', 'clearyvo-media-cleanup')]);
        WPSiteChecker_UI::html('<div class="cvds-donut">' . $svg . $lg . '</ul></div>');
        WPSiteChecker_UI::panel_close();
    }

    /** A simple kit table: head (key => label|[label, class]), rows of cells (escaped HTML). */
    private static function table($label, array $head, array $rows, $id = '') {
        WPSiteChecker_UI::table_open(['label' => $label, 'id' => $id, 'class' => 'widefat striped cvf-table--compact']);   // few, short columns: fit phones without scrolling
        $num = ['size', 'files'];   // number columns: end-aligned (kit cvf-num)
        $cols = [];
        foreach ($head as $k => $l) $cols[$k] = in_array($k, $num, true) ? ['label' => $l, 'class' => 'cvf-num'] : $l;
        WPSiteChecker_UI::table_head($cols);
        $keys = array_keys($head); $h = '<tbody>';
        foreach ($rows as $r) { $h .= '<tr>'; foreach (array_values($r) as $i => $c) $h .= '<td class="column-' . esc_attr($keys[$i] ?? '') . (in_array($keys[$i] ?? '', $num, true) ? ' cvf-num' : '') . '">' . $c . '</td>'; $h .= '</tr>'; }
        WPSiteChecker_UI::html($h . '</tbody>');
        WPSiteChecker_UI::table_close();
    }

    private static function view_files($data) {
        if (!$data) { WPSiteChecker_UI::heading(__('Files and folders', 'clearyvo-media-cleanup')); self::not_run(); return; }
        $s = $data['scan']; $env = $data['env']; $P = $s['paths'] ?? []; $sum = self::sums($s);
        $num = function ($n) { return '<span class="cvf-nowrap">' . esc_html(WPSiteChecker_Family::num($n)) . '</span>'; };
        $sz = function ($b) { return '<span class="cvf-nowrap">' . esc_html(self::fmt($b)) . '</span>'; };
        WPSiteChecker_UI::filter_bar(['mode' => 'server', 'label' => __('Export', 'clearyvo-media-cleanup'), 'export_url' => WPSiteChecker_UI::export_url('cvds_export', ['what' => 'folders']), 'export_title' => __('All folders (three levels) as CSV', 'clearyvo-media-cleanup')]);
        // Uploads by type
        $names = ['image' => __('Images (originals)', 'clearyvo-media-cleanup'), 'video' => __('Video', 'clearyvo-media-cleanup'), 'audio' => __('Audio', 'clearyvo-media-cleanup'), 'pdf' => 'PDF', 'archive' => __('Archives / ZIP / SQL', 'clearyvo-media-cleanup'), 'other' => __('Other files', 'clearyvo-media-cleanup')];
        $up = $s['up']; uasort($up, function ($a, $b) { return $b[0] <=> $a[0]; });
        $rows = [];
        foreach ($up as $k => $v) $rows[] = [esc_html($names[$k] ?? $k), $sz($v[0]), $num($v[1]), '<span class="cvds-bar" style="inline-size:' . esc_attr((string) max(1, round(2 * self::pct($v[0], $sum['up'])))) . 'px"></span>'];
        $rows[] = [esc_html__('Image thumbnails (generated)', 'clearyvo-media-cleanup'), $sz($s['thumb'][0]), $num($s['thumb'][1]), '<span class="cvf-detail">' . esc_html__('can be regenerated', 'clearyvo-media-cleanup') . '</span>'];
        WPSiteChecker_UI::heading(__('Uploads by type', 'clearyvo-media-cleanup'));
        self::table(__('Uploads by type', 'clearyvo-media-cleanup'), ['type' => __('Type', 'clearyvo-media-cleanup'), 'size' => __('Size', 'clearyvo-media-cleanup'), 'files' => __('Files', 'clearyvo-media-cleanup'), 'share' => __('Share', 'clearyvo-media-cleanup')], $rows);
        // Plugins and themes
        foreach (['plugins' => [__('Plugins', 'clearyvo-media-cleanup'), __('Plugin folder', 'clearyvo-media-cleanup'), $env['active_plugins']], 'themes' => [__('Themes', 'clearyvo-media-cleanup'), __('Theme folder', 'clearyvo-media-cleanup'), $env['themes']]] as $base => $def) {
            if (empty($P[$base])) continue;
            WPSiteChecker_UI::heading($def[0]);
            $pre = $P[$base] . '/'; $list = [];
            foreach ($s['dirs'] as $k => $v) if (strpos($k, $pre) === 0 && strpos(substr($k, strlen($pre)), '/') === false) $list[] = [substr($k, strlen($pre)), $v[0], $v[1]];
            usort($list, function ($a, $b) { return $b[1] <=> $a[1]; });
            if (!$list) { WPSiteChecker_UI::empty_state(['title' => __('Nothing found', 'clearyvo-media-cleanup')]); continue; }
            $rows = [];
            foreach (array_slice($list, 0, 25) as $x) { $act = in_array($x[0], $def[2], true); $rows[] = ['<code>' . esc_html($x[0]) . '</code>', WPSiteChecker_UI::status_badge_html($act ? __('Active', 'clearyvo-media-cleanup') : __('Inactive', 'clearyvo-media-cleanup'), $act ? 'good' : 'neutral'), $sz($x[1]), $num($x[2])]; }
            self::table($def[0], ['folder' => $def[1], 'status' => __('Status', 'clearyvo-media-cleanup'), 'size' => __('Size', 'clearyvo-media-cleanup'), 'files' => __('Files', 'clearyvo-media-cleanup')], $rows);
            $rest = 0; foreach (array_slice($list, 25) as $x) $rest += $x[1];
            /* translators: %1$s: number of folders, %2$s: size */
            if ($rest) WPSiteChecker_UI::html('<p class="cvf-detail">' . esc_html(sprintf(__('%1$s more, %2$s in total.', 'clearyvo-media-cleanup'), WPSiteChecker_Family::num(count($list) - 25), self::fmt($rest))) . '</p>');
        }
        // Folder tree
        WPSiteChecker_UI::heading(__('Folders', 'clearyvo-media-cleanup'));
        WPSiteChecker_UI::panel_open(['text' => __('Three levels deep. Open a folder to see what is inside.', 'clearyvo-media-cleanup')]);
        WPSiteChecker_UI::html('<div class="cvds-tree">' . self::tree($s['dirs'], '', 0, (int) $s['total'][0]) . '</div>');
        WPSiteChecker_UI::panel_close();
        // Largest files, logs, leftovers
        WPSiteChecker_UI::heading(__('Largest files', 'clearyvo-media-cleanup'));
        $rows = []; foreach ((array) $s['top'] as $t) $rows[] = ['<span class="cvf-break">' . esc_html($t[0]) . '</span>', $sz($t[1])];
        self::table(__('Largest files', 'clearyvo-media-cleanup'), ['file' => __('File', 'clearyvo-media-cleanup'), 'size' => __('Size', 'clearyvo-media-cleanup')], $rows);
        if (!empty($s['logs'])) {
            WPSiteChecker_UI::heading(__('Log files', 'clearyvo-media-cleanup'));
            $rows = []; foreach ($s['logs'] as $t) $rows[] = ['<span class="cvf-break">' . esc_html($t[0]) . '</span>', WPSiteChecker_UI::severity_badge_html($t[1] >= 104857600 ? 'critical' : ($t[1] >= 10485760 ? 'warning' : 'ok')), $sz($t[1]), '<span class="cvf-nowrap">' . esc_html($t[2] ? WPSiteChecker_Family::date('Y-m-d', (int) $t[2]) : '') . '</span>'];
            self::table(__('Log files', 'clearyvo-media-cleanup'), ['file' => __('File', 'clearyvo-media-cleanup'), 'severity' => __('Severity', 'clearyvo-media-cleanup'), 'size' => __('Size', 'clearyvo-media-cleanup'), 'written' => __('Last written', 'clearyvo-media-cleanup')], $rows);
        }
        if ($s['waste'] || !empty($s['stray']) || $s['dev'][1]) {
            WPSiteChecker_UI::heading(__('Leftovers', 'clearyvo-media-cleanup'));
            $w = $s['waste']; uasort($w, function ($a, $b) { return $b[0] <=> $a[0]; }); $rows = [];
            foreach ($w as $k => $v) $rows[] = [esc_html($k), $sz($v[0]), $num($v[1])];
            /* translators: %s: file path */
            foreach ((array) ($s['stray'] ?? []) as $t) $rows[] = ['<span class="cvf-break">' . esc_html(sprintf(__('Archive in the site root or wp-content: %s', 'clearyvo-media-cleanup'), $t[0])) . '</span>', $sz($t[1]), $num(1)];
            if ($s['dev'][1]) $rows[] = [esc_html__('node_modules / .git folders inside plugins and themes (already counted above)', 'clearyvo-media-cleanup'), $sz($s['dev'][0]), $num($s['dev'][1])];
            self::table(__('Leftovers', 'clearyvo-media-cleanup'), ['what' => __('What', 'clearyvo-media-cleanup'), 'size' => __('Size', 'clearyvo-media-cleanup'), 'files' => __('Files', 'clearyvo-media-cleanup')], $rows);
        }
        /* translators: 1: date, 2: seconds */
        $note = sprintf(__('Scanned %1$s in %2$s s. Sizes are bytes on disk as reported by PHP (not counting file-system block rounding). Folders outside the WordPress folder are not included.', 'clearyvo-media-cleanup'), WPSiteChecker_Family::date('Y-m-d H:i', (int) $data['at']), (int) ($s['secs'] ?? 0));
        /* translators: %d: number of folders */
        if (!empty($s['unreadable'])) $note .= ' ' . sprintf(_n('%d folder could not be read.', '%d folders could not be read.', (int) $s['unreadable'], 'clearyvo-media-cleanup'), (int) $s['unreadable']);
        WPSiteChecker_UI::html('<p class="cvf-detail">' . esc_html($note) . '</p>');
    }

    /** Folder tree: nested <details>, 12 biggest folders per level, three levels. */
    private static function tree(array $dirs, $prefix, $depth, $parentB) {
        $kids = [];
        foreach ($dirs as $k => $v) {
            $parts = explode('/', (string) $k);
            if (count($parts) !== $depth + 1 || ($prefix !== '' && strpos($k, $prefix . '/') !== 0)) continue;
            $kids[] = [(string) $k, $parts[$depth], $v[0], $v[1]];
        }
        usort($kids, function ($a, $b) { return $b[2] <=> $a[2]; });
        $h = '<ul>';
        foreach (array_slice($kids, 0, 12) as $x) {
            /* translators: 1: folder, 2: size, 3: number of files, 4: share */
            $label = sprintf(__('%1$s — %2$s · %3$s files · %4$s', 'clearyvo-media-cleanup'), $x[1], self::fmt($x[2]), WPSiteChecker_Family::num($x[3]), self::pct($x[2], $parentB) . ' %');
            $has = false;
            if ($depth < 2) foreach ($dirs as $k => $v) { if (strpos((string) $k, $x[0] . '/') === 0) { $has = true; break; } }
            $h .= $has ? '<li><details><summary>' . esc_html($label) . '</summary>' . self::tree($dirs, $x[0], $depth + 1, $x[2]) . '</details></li>' : '<li class="cvds-leaf">' . esc_html($label) . '</li>';
        }
        $sumAll = 0; foreach ($kids as $x) $sumAll += $x[2];
        if (count($kids) > 12) { $r = 0; foreach (array_slice($kids, 12) as $x) $r += $x[2]; /* translators: %1$s: number, %2$s: size */ $h .= '<li class="cvds-leaf cvf-detail">' . esc_html(sprintf(__('%1$s smaller folders — %2$s', 'clearyvo-media-cleanup'), count($kids) - 12, self::fmt($r))) . '</li>'; }
        /* translators: %s: size */
        if ($parentB - $sumAll > 1048576 || ($depth === 0 && $parentB - $sumAll > 0)) $h .= '<li class="cvds-leaf cvf-detail">' . esc_html(sprintf($depth === 0 ? __('Files directly in the site root — %s', 'clearyvo-media-cleanup') : __('Files directly in this folder — %s', 'clearyvo-media-cleanup'), self::fmt($parentB - $sumAll))) . '</li>';
        return $h . '</ul>';
    }

    private static function view_database($data) {
        WPSiteChecker_UI::heading(__('Database', 'clearyvo-media-cleanup'));
        if (!$data) { self::not_run(); return; }
        $db = $data['db'];
        if (!is_array($db)) {
            self::scan_bar($data);
            WPSiteChecker_UI::empty_state(['title' => __('Not measured yet', 'clearyvo-media-cleanup'), 'text' => __('The database is measured right after each scan. Keep this page open a moment, or scan again.', 'clearyvo-media-cleanup')]);
            return;
        }
        WPSiteChecker_UI::panel_open(['title' => __('Size of the database', 'clearyvo-media-cleanup')]);
        WPSiteChecker_UI::facts([__('Database', 'clearyvo-media-cleanup') => self::fmt($db['total']), __('Tables', 'clearyvo-media-cleanup') => WPSiteChecker_Family::num($db['ntables']), __('Known log and session tables', 'clearyvo-media-cleanup') => self::fmt($db['logtables']), __('Measured', 'clearyvo-media-cleanup') => WPSiteChecker_Family::date('Y-m-d H:i', (int) $db['at'])], ['label' => __('Size of the database', 'clearyvo-media-cleanup')]);
        WPSiteChecker_UI::html('<p class="cvf-detail">' . esc_html__('What fills the database (largest tables and their owners, autoloaded options, revisions, transients, orphaned data) is shown by Database Cleanup, which can also clean it.', 'clearyvo-media-cleanup') . '</p>');
        WPSiteChecker_UI::panel_close();
        if (class_exists('WPSiteChecker_Family')) WPSiteChecker_Family::out(WPSiteChecker_Family::hint('junkchecker', __('What fills the database, and what can be cleaned:', 'clearyvo-media-cleanup')));
    }

    private static function view_history($data) {
        WPSiteChecker_UI::heading(__('Earlier scans', 'clearyvo-media-cleanup'));
        if (!$data) { self::not_run(); return; }
        $hist = (array) $data['history'];
        if (count($hist) > 1) {
            $a = $hist[count($hist) - 1]; $b = $hist[count($hist) - 2]; $d = $a['files'] - $b['files']; $secs = max(0, $a['t'] - $b['t']);
            $sign = $d >= 0 ? '+' : '−';
            $rate = $d !== 0 && $secs >= 86400 ? ' (' . $sign . self::fmt((int) (abs($d) / ($secs / 86400))) . ' ' . __('per day', 'clearyvo-media-cleanup') . ')' : '';
            /* translators: 1: date, 2: time span, 3: change */
            WPSiteChecker_UI::notice(sprintf(__('Files since the previous scan (%1$s, %2$s before this scan): %3$s', 'clearyvo-media-cleanup'), WPSiteChecker_Family::date('Y-m-d H:i', (int) $b['t']), WPSiteChecker_Family::ago(0, max(60, $secs)), $sign . self::fmt(abs($d)) . $rate), 'info', false);
        }
        WPSiteChecker_UI::filter_bar(['mode' => 'server', 'label' => __('Export', 'clearyvo-media-cleanup'), 'export_url' => WPSiteChecker_UI::export_url('cvds_export', ['what' => 'history'])]);
        $rows = [];
        foreach (array_reverse($hist) as $x) $rows[] = ['<span class="cvf-nowrap">' . esc_html(WPSiteChecker_Family::date('Y-m-d H:i', (int) $x['t'])) . '</span>', esc_html(self::fmt($x['files'])), $x['db'] === null ? WPSiteChecker_UI::none_html(__('Not measured', 'clearyvo-media-cleanup')) : esc_html(self::fmt($x['db'])), esc_html(self::fmt($x['uploads'])), esc_html(self::fmt($x['plugins'])), esc_html(self::fmt($x['waste']))];
        self::table(__('Earlier scans', 'clearyvo-media-cleanup'), ['date' => __('Date', 'clearyvo-media-cleanup'), 'files' => __('Files', 'clearyvo-media-cleanup'), 'db' => __('Database', 'clearyvo-media-cleanup'), 'uploads' => __('Uploads', 'clearyvo-media-cleanup'), 'plugins' => __('Plugins', 'clearyvo-media-cleanup'), 'waste' => __('Leftovers', 'clearyvo-media-cleanup')], $rows);
        /* translators: %d: number of scans */
        WPSiteChecker_UI::html('<p class="cvf-detail">' . esc_html(sprintf(__('The summaries of the last %d scans are kept.', 'clearyvo-media-cleanup'), self::KEEP)) . '</p>');
    }

    private static function view_settings() {
        WPSiteChecker_UI::settings_notices('spacechecker');
        WPSiteChecker_UI::settings_open(['action' => 'cvds_settings']);
        WPSiteChecker_UI::csv_setting_row();
        WPSiteChecker_UI::settings_close();
        WPSiteChecker_UI::html('<p class="cvf-detail">' . esc_html__('The scan itself has no settings: it is read-only and covers the whole WordPress folder.', 'clearyvo-media-cleanup') . '</p>');
    }

    static function save_settings() {
        if (!current_user_can(self::cap())) wp_die(esc_html__('Not allowed.', 'clearyvo-media-cleanup'), 403);
        check_admin_referer('cvds_settings');
        $corr = [];
        $line = WPSiteChecker_UI::save_csv_separator(isset($_POST[WPSiteChecker_UI::CSV_OPTION]) ? sanitize_key(wp_unslash($_POST[WPSiteChecker_UI::CSV_OPTION])) : null);
        if ($line !== '') $corr[] = $line;
        WPSiteChecker_UI::remember_corrections('spacechecker', $corr);
        wp_safe_redirect(self::url(['view' => 'settings']));
        exit;
    }

    /** Export CSV: findings | folders | history. */
    static function export() {
        if (!current_user_can(self::cap())) wp_die(esc_html__('Not allowed.', 'clearyvo-media-cleanup'), 403);
        check_admin_referer('cvds_export');
        $what = isset($_GET['what']) ? sanitize_key(wp_unslash($_GET['what'])) : '';
        $data = self::public_result();
        if (!$data) wp_die(esc_html__('Run a scan first.', 'clearyvo-media-cleanup'), 400);
        $s = $data['scan']; $out = [];
        $mb = function ($b) { return round((int) $b / 1048576, 2); };
        if ($what === 'findings') {
            $labels = WPSiteChecker_UI::severity_labels();
            foreach (self::findings($s, $data['env'], $data['db']) as $f) $out[] = [$labels[$f[0]], $f[1], $f[2], $mb($f[3])];
            WPSiteChecker_UI::csv_download('disk-space-findings', ['Severity', 'Finding', 'Details', 'Size (MB)'], $out);
        }
        if ($what === 'folders') {
            $dirs = $s['dirs']; uksort($dirs, 'strnatcasecmp');
            foreach ($dirs as $k => $v) $out[] = [(string) $k, substr_count((string) $k, '/') + 1, $mb($v[0]), (int) $v[1]];
            WPSiteChecker_UI::csv_download('disk-space-folders', ['Folder', 'Level', 'Size (MB)', 'Files'], $out);
        }
        if ($what === 'history') {
            foreach (array_reverse((array) $data['history']) as $x) $out[] = [WPSiteChecker_UI::csv_date((int) $x['t']), $mb($x['files']), $x['db'] === null ? null : $mb($x['db']), $mb($x['uploads']), $mb($x['plugins']), $mb($x['waste'])];
            WPSiteChecker_UI::csv_download('disk-space-history', ['Date', 'Files (MB)', 'Database (MB)', 'Uploads (MB)', 'Plugins (MB)', 'Leftovers (MB)'], $out);
        }
        wp_die(esc_html__('Unknown list.', 'clearyvo-media-cleanup'), 400);
    }
}
