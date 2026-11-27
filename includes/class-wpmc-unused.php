<?php
if (!defined('ABSPATH')) exit;

/**
 * Unused Media Library items (1.24.0): items that nothing on the site uses go to the quarantine as a whole.
 *
 * - The scan finds them (WPMC_Scan::ph_unused, from the reference index) and lists each as one row with role 'att'.
 * - Moving one re-checks it against the live site (its ID and the names of all its files, everywhere the scan
 *   looked), moves every file it has (original, each size, -scaled, the full-size original, image-editor backups) to
 *   the quarantine folder and gives the attachment post the internal status 'cvmc_quarantine': the post and all its
 *   data stay in the database, but the Media Library, REST and front-end queries no longer list it.
 * - Restore moves the files back and puts the old status back. Deleting it for good (by hand or when its quarantine
 *   time is up) calls wp_delete_attachment( id, true ) while WordPress is kept from deleting anything in uploads (a
 *   new upload may have taken one of the names meanwhile), then removes the quarantined files.
 * - 404 watch: when a file that sits in the quarantine is requested and WordPress answers 404, the request is noted
 *   and administrators see "a quarantined file was requested on page X – restore?".
 *
 * Quarantine rows of a whole item have status 'q_att' (not 'quarantined'), so an older copy of Media Cleanup that
 * does not know them never touches them.
 */
final class WPMC_Unused {
    const STATUS   = 'cvmc_quarantine';   // post status of a Media Library item in the quarantine
    const Q_STATUS = 'q_att';             // status of its row in the quarantine table
    const INDEX    = 'wpmc_q_index';      // md5(relative path) => quarantine row id, for the 404 watch
    const HITS     = 'wpmc_q_hits';       // quarantine row id => [rel, n, first, last, from]
    const LIVE_MAX = 200;                 // texts read per search; more: "cannot be checked", the item stays

    static function init() {
        add_action('init', [__CLASS__, 'register_status'], 1);
        add_action('template_redirect', [__CLASS__, 'watch_404'], 0);
        add_action('admin_notices', [__CLASS__, 'hit_notice']);
        add_action('admin_post_wpmc_hit', [__CLASS__, 'hit_action']);
    }

    /** Internal status: never public, not in "All", not searchable, not in the status links of any list. */
    static function register_status() {
        register_post_status(self::STATUS, [
            'label'                     => 'Media Cleanup quarantine',
            'public'                    => false,
            'internal'                  => true,
            'protected'                 => true,
            'private'                   => false,
            'exclude_from_search'       => true,
            'show_in_admin_all_list'    => false,
            'show_in_admin_status_list' => false,
        ]);
    }

    // ---- files of an item ---------------------------------------------------------------------------------

    /** Safe absolute path of an uploads file of any type (the image-only WPMC_Images::abs_path for images), or null. */
    static function abs($rel) {
        if (WPMC_Images::is_image_name((string) $rel)) return WPMC_Images::abs_path($rel);
        $u = WPMC_Images::uploads();
        if ($u['base'] === '' || !is_string($rel) || $rel === '' || strpos($rel, "\0") !== false || strpos($rel, '\\') !== false) return null;
        if ($rel[0] === '/' || preg_match('~(^|/)\.\.?(/|$)~', $rel) || preg_match('/\.(?:php\d?|phtml|phar|htaccess)$/i', $rel)) return null;
        $abs = $u['base'] . '/' . $rel;
        if (is_link($abs) || !is_file($abs)) return null;
        $real = realpath($abs);
        if (!$real || strpos(wp_normalize_path($real), $u['base'] . '/') !== 0) return null;
        return $abs;
    }

    /**
     * Every file of a Media Library item as WordPress records it now, relative to uploads, main file first:
     * the attached file, each size (and its WebP/AVIF sources), the full-size original, image-editor backups.
     */
    static function files_of($id) {
        $main = get_post_meta($id, '_wp_attached_file', true);
        if (!is_string($main) || $main === '') return [];
        $main = WPMC_Scan::relative($main);
        $dir = dirname($main); $pre = ($dir === '.') ? '' : $dir . '/';
        $out = [$main];
        $meta = get_post_meta($id, '_wp_attachment_metadata', true);
        if (is_array($meta)) {
            if (!empty($meta['original_image']) && is_string($meta['original_image'])) $out[] = $pre . basename($meta['original_image']);
            foreach ((array) ($meta['sizes'] ?? []) as $sz) {
                if (!is_array($sz)) continue;
                if (!empty($sz['file']) && is_string($sz['file'])) $out[] = $pre . basename($sz['file']);
                foreach ((array) ($sz['sources'] ?? []) as $src) if (is_array($src) && !empty($src['file']) && is_string($src['file'])) $out[] = $pre . basename($src['file']);
            }
            foreach ((array) ($meta['sources'] ?? []) as $src) if (is_array($src) && !empty($src['file']) && is_string($src['file'])) $out[] = $pre . basename($src['file']);
        }
        $bk = get_post_meta($id, '_wp_attachment_backup_sizes', true);
        if (is_array($bk)) foreach ($bk as $sz) if (is_array($sz) && !empty($sz['file']) && is_string($sz['file'])) $out[] = $pre . basename($sz['file']);
        return array_values(array_unique($out));
    }

    /**
     * Old sizes of an item that WordPress no longer lists (role orphan_size: e.g. "photo-300x300.jpg" after a theme or
     * WooCommerce changed its sizes), as scan rows. They go and come back with the item; alone they could never be
     * moved once their original is in the quarantine.
     */
    static function orphans_of($main, $orig = '') {
        global $wpdb;
        $parents = array_filter([(string) $main, (string) $orig]);
        $stems = [];
        foreach ($parents as $p) $stems[preg_replace('/(?:-scaled)?\.[A-Za-z0-9]+$/', '', basename($p))] = dirname($p);
        $out = [];
        foreach ($stems as $stem => $dir) {
            $like = $wpdb->esc_like($stem) . '-%';
            foreach ($wpdb->get_results($wpdb->prepare("SELECT id,path,role,att_id,size,mtime,w,h,refs,idrefs,decision FROM %i WHERE role='orphan_size' AND base LIKE %s", WPMC_DB::t('files'), $like)) as $r) {
                if (dirname((string) $r->path) !== $dir || isset($out[$r->path])) continue;
                if (array_intersect(WPMC_Rules::size_parents((string) $r->path), $parents)) $out[$r->path] = $r;
            }
        }
        // "photo.jpg" next to the item's "photo-scaled.jpg" when the metadata lost its original_image link (some plugins
        // rewrite the metadata): by WordPress' naming it is this item's full-size original. Only an unregistered file.
        if (preg_match('/^(.*)-scaled(\.[A-Za-z0-9]+)$/', (string) $main, $m) && (string) $orig === '') {
            $r = $wpdb->get_row($wpdb->prepare("SELECT id,path,role,att_id,size,mtime,w,h,refs,idrefs,decision FROM %i WHERE path_hash=%s AND role='unregistered'", WPMC_DB::t('files'), md5($m[1] . $m[2])));
            if ($r) $out[$r->path] = $r;
        }
        return array_values($out);
    }

    /** Rows like the scan's for an item that is not an image (only when the 'cvmc_unused_mime_types' filter adds its type). */
    static function other_rows($id) {
        global $wpdb;
        $out = [];
        foreach (self::files_of($id) as $i => $rel) {
            $abs = self::abs($rel);
            if (!$abs) continue;
            $st = @stat($abs);
            $known = $wpdb->get_row($wpdb->prepare('SELECT id,refs,idrefs,decision FROM %i WHERE path_hash=%s', WPMC_DB::t('files'), md5($rel)));
            $out[] = (object) ['id' => $known ? (int) $known->id : 0, 'path' => $rel, 'role' => $i === 0 ? 'original' : 'size', 'att_id' => $id, 'size' => (int) ($st['size'] ?? 0),
                'mtime' => (int) ($st['mtime'] ?? 0), 'w' => 0, 'h' => 0, 'refs' => $known ? (int) $known->refs : 0, 'idrefs' => $known ? (int) $known->idrefs : 0, 'decision' => $known ? (string) $known->decision : ''];
        }
        return $out;
    }

    // ---- live re-check --------------------------------------------------------------------------------------

    /** LIKE patterns that find a number written as an ID in content, JSON, serialized data, lists and shortcodes. */
    private static function id_likes($id) {
        global $wpdb;
        $n = $wpdb->esc_like((string) (int) $id);
        return ['%wp-image-' . $n . '%', '%:' . $n . ',%', '%:' . $n . '}%', '%:' . $n . ';%', '%"' . $n . '"%', '%"' . $n . ',%', '%,' . $n . '"%',
            '%,' . $n . ',%', '%[' . $n . ']%', '%[' . $n . ',%', '%,' . $n . ']%', "%'" . $n . "'%", '%attachment_id=' . $n . '%', $n, $n . ',%', '%,' . $n];
    }

    /**
     * Is the item's ID used anywhere right now? Every text that could name it is read and checked with the scan's
     * own rules (WPMC_Scan::collect_ids). true also when a search failed or found too much to check.
     */
    static function ids_now($id) {
        global $wpdb;
        $id = (int) $id;
        $l = self::id_likes($id);
        $max = self::LIVE_MAX + 1;
        $sets = [
            // [kind, rows]
            ['post', $wpdb->get_results($wpdb->prepare("SELECT '' AS k, CONCAT_WS(' ',post_content,post_excerpt) AS v FROM %i WHERE post_status<>'auto-draft' AND post_type NOT IN ('revision','attachment') AND (post_content LIKE %s OR post_content LIKE %s OR post_content LIKE %s OR post_content LIKE %s OR post_content LIKE %s OR post_content LIKE %s OR post_content LIKE %s OR post_content LIKE %s OR post_content LIKE %s OR post_content LIKE %s OR post_content LIKE %s OR post_content LIKE %s OR post_content LIKE %s) LIMIT %d",
                $wpdb->posts, $l[0], $l[1], $l[2], $l[3], $l[4], $l[5], $l[6], $l[7], $l[8], $l[9], $l[10], $l[11], $l[12], $max))],
        ];
        if ($wpdb->last_error) return true;
        $sets[] = ['pmeta', $wpdb->get_results($wpdb->prepare("SELECT meta_key AS k, meta_value AS v FROM %i WHERE post_id<>%d AND meta_key NOT IN ('_wp_attached_file','_wp_attachment_metadata','_wp_attachment_backup_sizes','_edit_lock','_edit_last') AND (meta_value LIKE %s OR meta_value LIKE %s OR meta_value LIKE %s OR meta_value LIKE %s OR meta_value LIKE %s OR meta_value LIKE %s OR meta_value LIKE %s OR meta_value LIKE %s OR meta_value LIKE %s OR meta_value LIKE %s OR meta_value LIKE %s OR meta_value LIKE %s OR meta_value LIKE %s OR meta_value=%s OR meta_value LIKE %s OR meta_value LIKE %s) LIMIT %d",
            $wpdb->postmeta, $id, $l[0], $l[1], $l[2], $l[3], $l[4], $l[5], $l[6], $l[7], $l[8], $l[9], $l[10], $l[11], $l[12], $l[13], $l[14], $l[15], $max))];
        if ($wpdb->last_error) return true;
        $sets[] = ['opt', $wpdb->get_results($wpdb->prepare("SELECT option_name AS k, option_value AS v FROM %i WHERE option_name NOT LIKE %s AND option_name NOT LIKE %s AND option_name NOT LIKE %s AND option_name NOT LIKE %s AND (option_value LIKE %s OR option_value LIKE %s OR option_value LIKE %s OR option_value LIKE %s OR option_value LIKE %s OR option_value LIKE %s OR option_value LIKE %s OR option_value LIKE %s OR option_value LIKE %s OR option_value LIKE %s OR option_value LIKE %s OR option_value LIKE %s OR option_value LIKE %s OR option_value=%s OR option_value LIKE %s OR option_value LIKE %s) LIMIT %d",
            $wpdb->options, $wpdb->esc_like('_transient_') . '%', $wpdb->esc_like('_site_transient_') . '%', $wpdb->esc_like('wpmc_') . '%', '%' . $wpdb->esc_like(WPMC_Scan::QUEUE_OPT) . '%', $l[0], $l[1], $l[2], $l[3], $l[4], $l[5], $l[6], $l[7], $l[8], $l[9], $l[10], $l[11], $l[12], $l[13], $l[14], $l[15], $max))];
        if ($wpdb->last_error) return true;
        $sets[] = ['tmeta', $wpdb->get_results($wpdb->prepare("SELECT meta_key AS k, meta_value AS v FROM %i WHERE meta_value LIKE %s OR meta_value LIKE %s OR meta_value LIKE %s OR meta_value LIKE %s OR meta_value LIKE %s OR meta_value LIKE %s OR meta_value LIKE %s OR meta_value LIKE %s OR meta_value LIKE %s OR meta_value LIKE %s OR meta_value LIKE %s OR meta_value LIKE %s OR meta_value LIKE %s OR meta_value=%s OR meta_value LIKE %s OR meta_value LIKE %s LIMIT %d",
            $wpdb->termmeta, $l[0], $l[1], $l[2], $l[3], $l[4], $l[5], $l[6], $l[7], $l[8], $l[9], $l[10], $l[11], $l[12], $l[13], $l[14], $l[15], $max))];
        if ($wpdb->last_error) return true;
        $sets[] = ['umeta', $wpdb->get_results($wpdb->prepare("SELECT meta_key AS k, meta_value AS v FROM %i WHERE meta_key<>'session_tokens' AND (meta_value LIKE %s OR meta_value LIKE %s OR meta_value LIKE %s OR meta_value LIKE %s OR meta_value LIKE %s OR meta_value LIKE %s OR meta_value LIKE %s OR meta_value LIKE %s OR meta_value LIKE %s OR meta_value LIKE %s OR meta_value LIKE %s OR meta_value LIKE %s OR meta_value LIKE %s OR meta_value=%s OR meta_value LIKE %s OR meta_value LIKE %s) LIMIT %d",
            $wpdb->usermeta, $l[0], $l[1], $l[2], $l[3], $l[4], $l[5], $l[6], $l[7], $l[8], $l[9], $l[10], $l[11], $l[12], $l[13], $l[14], $l[15], $max))];
        if ($wpdb->last_error) return true;
        foreach ($sets as $set) {
            list($kind, $rows) = $set;
            if (count((array) $rows) > self::LIVE_MAX) return true;
            foreach ((array) $rows as $r) {
                $v = (string) $r->v;
                if (strpos($v, '\\/') !== false) $v = str_replace('\\/', '/', $v);
                $hits = [];
                WPMC_Scan::collect_ids((string) $r->k, $v, $hits, $kind);
                if (!empty($hits[$id])) return true;
            }
        }
        // Theme settings that hold an ID by name.
        foreach (['custom_logo', 'site_logo'] as $mod) if ((int) get_theme_mod($mod) === $id) return true;
        foreach (['site_icon', 'site_logo', 'woocommerce_placeholder_image'] as $opt) if ((int) get_option($opt) === $id) return true;
        return false;
    }

    /** The name parts a search for an item uses: each file name without the extension, size and -scaled suffixes. */
    private static function stems(array $rels) {
        $out = [];
        foreach ($rels as $rel) {
            $b = preg_replace('/\.[A-Za-z0-9]+$/', '', basename($rel));
            $b = preg_replace('/(?:-\d+x\d+|-scaled|-e\d{10,}|-rotated)+$/', '', $b);
            $out[$b] = true;
        }
        return array_keys($out);
    }

    /**
     * Is any file of the item named (file name or URL) anywhere right now: content, custom fields (not its own),
     * settings, term and user data? Same rule for same-named files as the rest of Media Cleanup. true also when a
     * search failed, a name is too short to search for, or too much was found to check.
     */
    static function named_now($id, array $rels) {
        global $wpdb;
        $id = (int) $id;
        if (!$rels) return true;
        $bases = array_values(array_unique(array_map('basename', $rels)));
        $mine = [];
        foreach ($rels as $r) { $mine[basename($r)][] = $r; $mine[basename($r)][] = implode('/', array_map('rawurlencode', explode('/', $r))); }
        // Other files with one of these names (another folder): a text that names one of them by its path means that one.
        $others = [];
        $ph = implode(',', array_fill(0, count($bases), '%s'));
        foreach ($wpdb->get_col($wpdb->prepare("SELECT DISTINCT path FROM %i WHERE role<>'att' AND base IN ($ph)", array_merge([WPMC_DB::t('files')], array_map(function ($b) { return function_exists('mb_substr') ? mb_substr($b, 0, 150, 'UTF-8') : substr($b, 0, 150); }, $bases)))) as $o) { // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $ph is a list of %s placeholders.
            if (!in_array($o, $rels, true)) $others[basename($o)][] = $o;
        }
        $names = function ($text) use ($bases, $mine, $others) {
            if (strpos($text, '\\/') !== false) $text = str_replace('\\/', '/', $text);
            if (stripos($text, '%2F') !== false) $text = str_ireplace('%2F', '/', $text);
            foreach ($bases as $b) {
                if (stripos($text, $b) === false && stripos($text, rawurlencode($b)) === false) continue;
                foreach ($mine[$b] as $m) if (strpos($text, $m) !== false) return true;
                $theirs = false;
                foreach ($others[$b] ?? [] as $o) if (strpos($text, $o) !== false || strpos($text, implode('/', array_map('rawurlencode', explode('/', $o)))) !== false) $theirs = true;
                if (!$theirs) return true;   // only the bare name: could be this file
            }
            return false;
        };
        $max = self::LIVE_MAX + 1;
        foreach (self::stems($rels) as $stem) {
            if (strlen($stem) < 3) return true;   // too short to search for reliably
            foreach (array_unique([$stem, rawurlencode($stem)]) as $n) {
                $like = '%' . $wpdb->esc_like($n) . '%';
                $texts = $wpdb->get_col($wpdb->prepare("SELECT CONCAT_WS(' ',post_content,post_excerpt) FROM %i WHERE post_status<>'auto-draft' AND post_type NOT IN ('revision','attachment') AND (post_content LIKE %s OR post_excerpt LIKE %s) LIMIT %d", $wpdb->posts, $like, $like, $max));
                if ($wpdb->last_error || count($texts) > self::LIVE_MAX) return true;
                $more = $wpdb->get_col($wpdb->prepare("SELECT meta_value FROM %i WHERE post_id<>%d AND meta_value LIKE %s AND meta_key NOT IN ('_wp_attached_file','_wp_attachment_metadata','_wp_attachment_backup_sizes','_edit_lock','_edit_last') LIMIT %d", $wpdb->postmeta, $id, $like, $max));
                if ($wpdb->last_error || count($more) > self::LIVE_MAX) return true;
                $texts = array_merge($texts, $more);
                $more = $wpdb->get_col($wpdb->prepare('SELECT option_value FROM %i WHERE option_value LIKE %s AND option_name NOT LIKE %s AND option_name NOT LIKE %s AND option_name NOT LIKE %s AND option_name NOT LIKE %s LIMIT %d', $wpdb->options, $like, $wpdb->esc_like('_transient_') . '%', $wpdb->esc_like('_site_transient_') . '%', $wpdb->esc_like('wpmc_') . '%', '%' . $wpdb->esc_like(WPMC_Scan::QUEUE_OPT) . '%', $max));
                if ($wpdb->last_error || count($more) > self::LIVE_MAX) return true;
                $texts = array_merge($texts, $more);
                $more = $wpdb->get_col($wpdb->prepare('SELECT meta_value FROM %i WHERE meta_value LIKE %s LIMIT %d', $wpdb->termmeta, $like, $max));
                if ($wpdb->last_error || count($more) > self::LIVE_MAX) return true;
                $texts = array_merge($texts, $more);
                $more = $wpdb->get_col($wpdb->prepare("SELECT meta_value FROM %i WHERE meta_key<>'session_tokens' AND meta_value LIKE %s LIMIT %d", $wpdb->usermeta, $like, $max));
                if ($wpdb->last_error || count($more) > self::LIVE_MAX) return true;
                $texts = array_merge($texts, $more);
                foreach ($texts as $x) if (is_string($x) && $names($x)) return true;
            }
        }
        return false;
    }

    // ---- quarantine -----------------------------------------------------------------------------------------

    /**
     * Verify (and unless $dry, move) one listed Media Library item (a scan row with role 'att'). Returns the bytes
     * moved; throws with the reason it stays. $q: the quarantine folder; $days: how long it stays restorable.
     */
    static function process_row($row, $dry, $q, $days) {
        global $wpdb;
        $id = (int) $row->att_id;
        if ($row->role !== 'att' || $row->decision !== 'candidate' || !in_array($row->cat, ['unused', 'attached'], true) || $id <= 0) throw new Exception(esc_html__('not a candidate', 'clearyvo-media-cleanup'));
        $post = get_post($id);
        if (!$post || $post->post_type !== 'attachment') throw new Exception(esc_html__('the Media Library item no longer exists', 'clearyvo-media-cleanup'));
        if (!in_array($post->post_status, ['inherit', 'private'], true)) throw new Exception(esc_html__('the Media Library item is not in the library', 'clearyvo-media-cleanup'));
        $s = WPMC_DB::settings();
        if ($post->post_date_gmt !== '0000-00-00 00:00:00' && strtotime($post->post_date_gmt . ' UTC') > time() - $s['unused_days'] * DAY_IN_SECONDS) throw new Exception(esc_html__('uploaded recently', 'clearyvo-media-cleanup'));
        $parent = (int) $post->post_parent > 0 ? get_post((int) $post->post_parent) : null;
        $attached = $parent && !in_array($parent->post_status, ['trash', 'auto-draft', 'inherit'], true) && $parent->post_type !== 'revision';
        if ($row->cat === 'unused' && $attached) throw new Exception(esc_html__('now attached to a post', 'clearyvo-media-cleanup'));
        if ($row->cat === 'attached' && class_exists('WPMC_Live', false) && WPMC_Live::state($id) === 'shown') throw new Exception(esc_html__('shown on a live page', 'clearyvo-media-cleanup'));   // 1.26.3
        $rels = self::files_of($id);
        if (!$rels || WPMC_Scan::relative((string) $row->path) !== $rels[0]) throw new Exception(esc_html__('its file changed since the scan', 'clearyvo-media-cleanup'));
        $meta = wp_get_attachment_metadata($id);
        $orig = is_array($meta) && !empty($meta['original_image']) ? (dirname($rels[0]) === '.' ? '' : dirname($rels[0]) . '/') . basename((string) $meta['original_image']) : '';
        foreach (self::orphans_of($rels[0], $orig) as $o) if ($o->decision !== 'quarantined' && !in_array($o->path, $rels, true)) $rels[] = (string) $o->path;
        $abs = []; $bytes = 0;
        foreach ($rels as $i => $rel) {
            if (WPMC_Rules::is_plugin_dir($rel) || WPMC_Rules::is_backup($rel)) throw new Exception(esc_html__('in a plugin or backup folder', 'clearyvo-media-cleanup'));
            $a = self::abs($rel);
            if (!$a) { if ($i === 0) throw new Exception(esc_html__('file no longer exists', 'clearyvo-media-cleanup')); continue; }   // a size that is missing already
            clearstatcache(true, $a);
            $st = @stat($a);
            if (!$st) throw new Exception(esc_html__('file no longer exists', 'clearyvo-media-cleanup'));
            if ((int) $st['mtime'] >= time() - $s['grace_days'] * DAY_IN_SECONDS) throw new Exception(esc_html__('modified recently', 'clearyvo-media-cleanup'));
            $abs[$rel] = $a; $bytes += (int) $st['size'];
            if ($post->post_date_gmt === '0000-00-00 00:00:00' && (int) $st['mtime'] > time() - $s['unused_days'] * DAY_IN_SECONDS) throw new Exception(esc_html__('uploaded recently', 'clearyvo-media-cleanup'));   // no upload date: its files tell
        }
        // The same file as another Media Library item (translation plugins): never.
        if ((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM %i WHERE meta_key='_wp_attached_file' AND meta_value=%s", $wpdb->postmeta, $rels[0])) > 1) throw new Exception(esc_html__('another Media Library item uses the same file', 'clearyvo-media-cleanup'));
        if (self::ids_now($id)) throw new Exception(esc_html__('now used on the site (by its ID)', 'clearyvo-media-cleanup'));
        if (self::named_now($id, $rels)) throw new Exception(esc_html__('now used on the site (by file name or URL)', 'clearyvo-media-cleanup'));
        if (apply_filters('cvmc_attachment_in_use', false, $id, ['files' => $rels, 'mime' => (string) $post->post_mime_type])) throw new Exception(esc_html__('marked as in use by a plugin', 'clearyvo-media-cleanup'));
        if ($dry) return $bytes;

        $stamp = gmdate('Ymd-His') . '-' . strtolower(wp_generate_password(6, false, false));
        $sha = WPMC_Images::sha($abs[$rels[0]]) ?: '';
        $done = [];
        try {
            foreach ($abs as $rel => $a) { WPMC_Quarantine::move_file($a, $q . '/' . $stamp . '/' . $rel); $done[$rel] = $a; }
        } catch (Throwable $e) {
            foreach ($done as $rel => $a) { try { WPMC_Quarantine::move_file($q . '/' . $stamp . '/' . $rel, $a); } catch (Throwable $e2) {} }   // put back what moved
            WPMC_Quarantine::prune_dirs(dirname($q . '/' . $stamp . '/' . $rels[0]));
            throw $e;
        }
        $old = $post->post_status;
        $wpdb->update($wpdb->posts, ['post_status' => self::STATUS], ['ID' => $id, 'post_status' => $old]);
        clean_post_cache($id);
        if (class_exists('WPMC_Optimize', false)) foreach (array_keys($done) as $rel) WPMC_Optimize::drop($rel);
        $wpdb->insert(WPMC_DB::t('quarantine'), [
            'rel_path' => $rels[0], 'q_rel' => $stamp, 'size' => $bytes, 'sha' => $sha,
            'reason' => substr((string) $row->reason, 0, 190), 'keeper_path' => '',
            'created' => gmdate('Y-m-d H:i:s'), 'expires' => gmdate('Y-m-d H:i:s', time() + $days * DAY_IN_SECONDS), 'status' => self::Q_STATUS,
            'att_id' => $id, 'restore_meta' => 'attachment',
            'restore_data' => wp_json_encode(['v' => 1, 'status' => $old, 'files' => array_keys($done), 'title' => (string) $post->post_title, 'mime' => (string) $post->post_mime_type, 'parent' => (int) $post->post_parent]),
        ]);
        $wpdb->query($wpdb->prepare("UPDATE %i SET decision='quarantined' WHERE att_id=%d", WPMC_DB::t('files'), $id));
        foreach (array_keys($done) as $rel) $wpdb->query($wpdb->prepare("UPDATE %i SET decision='quarantined' WHERE path_hash=%s", WPMC_DB::t('files'), md5($rel)));   // its old sizes
        self::rebuild_index();
        return $bytes;
    }

    private static function data($r) {
        $d = json_decode((string) ($r->restore_data ?? ''), true);
        return is_array($d) ? $d : [];
    }

    /** Files of a quarantine row of a whole item, relative to uploads (only safe paths). */
    static function row_files($r) {
        $out = [];
        foreach ((array) (self::data($r)['files'] ?? []) as $rel) {
            $rel = (string) $rel;
            if ($rel === '' || $rel[0] === '/' || strpos($rel, '\\') !== false || strpos($rel, "\0") !== false || preg_match('~(^|/)\.\.?(/|$)~', $rel)) continue;
            $out[] = $rel;
        }
        return $out;
    }

    /** Put a whole item back: every file to its place, the post back in the Media Library. Returns '' or the problem. */
    static function restore_row($r) {
        global $wpdb;
        $id = (int) $r->att_id;
        $post = $id ? get_post($id) : null;
        if (!$post || $post->post_type !== 'attachment') return __('the Media Library item was deleted meanwhile', 'clearyvo-media-cleanup');
        if ($post->post_status !== self::STATUS) return __('the Media Library item is no longer in the quarantine', 'clearyvo-media-cleanup');
        $u = WPMC_Images::uploads();
        if ($u['base'] === '') return __('the uploads folder is not accessible', 'clearyvo-media-cleanup');
        $files = self::row_files($r);
        if (!$files) return __('nothing recorded to restore', 'clearyvo-media-cleanup');
        $root = WPMC_Quarantine::dir() . '/' . $r->q_rel;
        $todo = [];
        foreach ($files as $i => $rel) {
            $src = $root . '/' . $rel; $dest = $u['base'] . '/' . $rel;
            if (file_exists($dest)) return sprintf(/* translators: %s: file path */ __('a file already exists at %s', 'clearyvo-media-cleanup'), $rel);
            if (!is_file($src) || is_link($src)) { if ($i === 0) return __('the quarantined file is missing', 'clearyvo-media-cleanup'); continue; }
            $todo[$src] = $dest;
        }
        $done = [];
        try {
            foreach ($todo as $src => $dest) { WPMC_Quarantine::move_file($src, $dest); $done[$src] = $dest; }
        } catch (Throwable $e) {
            foreach ($done as $src => $dest) { try { WPMC_Quarantine::move_file($dest, $src); } catch (Throwable $e2) {} }
            return $e->getMessage();
        }
        $old = (string) (self::data($r)['status'] ?? 'inherit');
        if (!in_array($old, ['inherit', 'private'], true)) $old = 'inherit';
        $wpdb->update($wpdb->posts, ['post_status' => $old], ['ID' => $id, 'post_status' => self::STATUS]);
        clean_post_cache($id);
        $wpdb->update(WPMC_DB::t('quarantine'), ['status' => 'restored'], ['id' => (int) $r->id]);
        $wpdb->query($wpdb->prepare("UPDATE %i SET decision='info',cat='' WHERE att_id=%d", WPMC_DB::t('files'), $id));
        foreach ($files as $rel) $wpdb->query($wpdb->prepare("UPDATE %i SET decision='info',cat='' WHERE path_hash=%s AND decision='quarantined'", WPMC_DB::t('files'), md5($rel)));
        foreach (array_keys($todo) as $src) WPMC_Quarantine::prune_dirs(dirname($src));
        self::forget_hit((int) $r->id);
        self::rebuild_index();
        return '';
    }

    /** Delete a whole item for good: wp_delete_attachment( id, true ), then its quarantined files. Returns true when done. */
    static function purge_row($r) {
        global $wpdb;
        $id = (int) $r->att_id;
        $post = $id ? get_post($id) : null;
        if ($post && ($post->post_type !== 'attachment' || $post->post_status !== self::STATUS)) return false;   // restored by other means: not ours to delete
        if ($post) {
            // The item's files are in the quarantine, not in uploads: anything WordPress would delete there now (a new
            // upload that took the same name, a size another item shares) is not this item's. Nothing in uploads is deleted.
            $guard = function ($file) { return ''; };
            add_filter('wp_delete_file', $guard, PHP_INT_MAX);
            try { wp_delete_attachment($id, true); } finally { remove_filter('wp_delete_file', $guard, PHP_INT_MAX); }
            if (get_post($id)) return false;
        }
        $root = WPMC_Quarantine::dir() . '/' . $r->q_rel;
        foreach (self::row_files($r) as $rel) {
            $f = $root . '/' . $rel;
            if (is_file($f) && !is_link($f)) wp_delete_file($f);
            WPMC_Quarantine::prune_dirs(dirname($f));
        }
        $wpdb->update(WPMC_DB::t('quarantine'), ['status' => 'purged'], ['id' => (int) $r->id]);
        self::forget_hit((int) $r->id);
        self::rebuild_index();
        return true;
    }

    // ---- 404 watch --------------------------------------------------------------------------------------------

    /** md5(path relative to uploads) => quarantine row id of every quarantined file (single files and whole items). */
    static function rebuild_index() {
        global $wpdb;
        $qt = WPMC_DB::t('quarantine');
        if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $qt)) !== $qt) return;
        $map = [];
        foreach ((array) $wpdb->get_results($wpdb->prepare("SELECT id,rel_path,status,restore_data FROM %i WHERE status IN ('quarantined',%s) ORDER BY id DESC LIMIT 20000", $qt, self::Q_STATUS)) as $r) {
            $rels = $r->status === self::Q_STATUS ? self::row_files($r) : [(string) $r->rel_path];
            foreach ($rels as $rel) if (!isset($map[md5($rel)])) $map[md5($rel)] = (int) $r->id;
        }
        update_option(self::INDEX, $map, false);
    }

    /**
     * Front end: a 404 for a file under the uploads URL that sits in the quarantine is noted, so administrators learn
     * that something still asks for it (and on which page). Costs nothing on other requests.
     */
    static function watch_404() {
        if (!is_404() || empty($_SERVER['REQUEST_URI'])) return;
        $u = WPMC_Images::uploads();
        if ($u['url'] === '') return;
        $base = (string) wp_parse_url($u['url'], PHP_URL_PATH);
        $path = (string) wp_parse_url(esc_url_raw(wp_unslash($_SERVER['REQUEST_URI'])), PHP_URL_PATH);
        if ($base === '' || strpos($path, rtrim($base, '/') . '/') !== 0) return;
        $rel = rawurldecode(substr($path, strlen(rtrim($base, '/')) + 1));
        $map = get_option(self::INDEX);
        if ($map === false) { self::rebuild_index(); $map = get_option(self::INDEX); }
        if (!is_array($map) || !isset($map[md5($rel)])) return;
        $qid = (int) $map[md5($rel)];
        $hits = get_option(self::HITS);
        $hits = is_array($hits) ? $hits : [];
        $h = $hits[$qid] ?? ['rel' => $rel, 'n' => 0, 'first' => time(), 'last' => 0, 'from' => ''];
        if ($h['last'] > time() - 60 && $h['n'] > 0) return;   // at most one write a minute per file
        $from = isset($_SERVER['HTTP_REFERER']) ? esc_url_raw(wp_unslash($_SERVER['HTTP_REFERER'])) : '';
        if ($from !== '' && wp_parse_url($from, PHP_URL_HOST) !== wp_parse_url(home_url(), PHP_URL_HOST)) $from = '';   // only pages of this site
        $h['n']++; $h['last'] = time(); $h['rel'] = $rel;
        if ($from !== '') $h['from'] = substr($from, 0, 300);
        $hits[$qid] = $h;
        if (count($hits) > 30) { uasort($hits, function ($a, $b) { return $b['last'] <=> $a['last']; }); $hits = array_slice($hits, 0, 30, true); }
        update_option(self::HITS, $hits, false);
    }

    static function forget_hit($qid) {
        $hits = get_option(self::HITS);
        if (!is_array($hits) || !isset($hits[$qid])) return;
        unset($hits[$qid]);
        update_option(self::HITS, $hits, false);
    }

    /** Requests for quarantined files that are still restorable (row id => hit). */
    static function open_hits() {
        global $wpdb;
        $hits = get_option(self::HITS);
        if (!is_array($hits) || !$hits) return [];
        $ids = array_map('intval', array_keys($hits));
        $live = $wpdb->get_col($wpdb->prepare("SELECT id FROM %i WHERE status IN ('quarantined',%s) AND id IN (" . implode(',', array_fill(0, count($ids), '%d')) . ')', array_merge([WPMC_DB::t('quarantine'), self::Q_STATUS], $ids)));
        $out = [];
        foreach ($live as $id) $out[(int) $id] = $hits[(int) $id];
        if (count($out) !== count($hits)) update_option(self::HITS, $out, false);
        uasort($out, function ($a, $b) { return $b['last'] <=> $a['last']; });
        return $out;
    }

    /** Dashboard, Media and Media Cleanup screens: "a quarantined file was requested on page X – restore?". */
    static function hit_notice() {
        if (!current_user_can('manage_options')) return;
        $screen = function_exists('get_current_screen') ? get_current_screen() : null;
        if (!$screen || !(in_array($screen->id, ['dashboard', 'upload'], true) || strpos((string) $screen->id, 'wp-mediachecker') !== false)) return;
        $hits = self::open_hits();
        if (!$hits) return;
        $items = '';
        foreach (array_slice($hits, 0, 3, true) as $qid => $h) {
            $act = function ($do) use ($qid) { return wp_nonce_url(admin_url('admin-post.php?action=wpmc_hit&do=' . $do . '&q=' . (int) $qid), 'wpmc_hit_' . (int) $qid); };
            $from = (string) ($h['from'] ?? '');
            $items .= '<li><code>' . esc_html((string) $h['rel']) . '</code> – '
                . esc_html(sprintf(/* translators: %1$d: number of requests, %2$s: time */ _n('requested %1$d time, last %2$s ago', 'requested %1$d times, last %2$s ago', (int) $h['n'], 'clearyvo-media-cleanup'), (int) $h['n'], WPSiteChecker_Family::ago((int) $h['last'])))
                . ($from !== '' ? ' ' . esc_html__('on', 'clearyvo-media-cleanup') . ' <a href="' . esc_url($from) . '" target="_blank" rel="noopener">' . esc_html(wp_parse_url($from, PHP_URL_PATH) ?: $from) . '</a>' : '')
                . ' <a class="button button-small button-primary" href="' . esc_url($act('restore')) . '">' . esc_html__('Restore', 'clearyvo-media-cleanup') . '</a>'
                . ' <a class="button button-small" href="' . esc_url($act('dismiss')) . '">' . esc_html__('Dismiss', 'clearyvo-media-cleanup') . '</a></li>';
        }
        $more = count($hits) > 3 ? '<p>' . esc_html(sprintf(/* translators: %d: number */ __('and %d more – see the quarantine.', 'clearyvo-media-cleanup'), count($hits) - 3)) . '</p>' : '';
        echo '<div class="notice notice-warning wpmc-hit-notice"><p><strong>' . esc_html__('Media Cleanup: a file in the quarantine was requested', 'clearyvo-media-cleanup') . '</strong> '
            . esc_html__('A page or visitor asked for a file you moved to the quarantine, and got "not found". If the site still needs it, restore it.', 'clearyvo-media-cleanup') . '</p><ul>' . $items . '</ul>' . $more // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- $items and $more are escaped above.
            . '<p><a href="' . esc_url(WPMC_Admin::url(['view' => 'quarantine'])) . '">' . esc_html__('Open the quarantine', 'clearyvo-media-cleanup') . '</a></p></div>';
    }

    /** Restore / Dismiss of the notice (admin-post, nonce per quarantine row). */
    static function hit_action() {
        if (!current_user_can('manage_options')) wp_die(esc_html__('Access denied.', 'clearyvo-media-cleanup'), 403);
        $qid = isset($_GET['q']) ? absint($_GET['q']) : 0;
        check_admin_referer('wpmc_hit_' . $qid);
        $do = isset($_GET['do']) ? sanitize_key(wp_unslash($_GET['do'])) : '';
        $msg = '';
        if ($do === 'restore') {
            list($ok, $errs) = WPMC_Quarantine::restore([$qid]);
            $msg = $ok ? 'restored' : 'failed';
            if ($errs) set_transient('wpmc_hit_err_' . get_current_user_id(), implode('; ', array_slice($errs, 0, 3)), 120);
        }
        self::forget_hit($qid);
        $back = wp_get_referer();
        wp_safe_redirect(add_query_arg('wpmc_hit', $msg ?: 'dismissed', $back ?: WPMC_Admin::url(['view' => 'quarantine'])));
        exit;
    }
}
