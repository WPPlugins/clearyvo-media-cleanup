<?php
if (!defined('ABSPATH')) exit;

/**
 * Restorable "delete": files are moved to a private quarantine folder and only removed for good after
 * the retention period. Every move is re-verified against the live site first.
 */
final class WPMC_Quarantine {
    const QLOCK = 'wpmc_qlock';
    const BATCH = 10;
    static function dir() {
        return wp_normalize_path(WP_CONTENT_DIR) . '/wpmc-quarantine-' . WPMC_DB::qtoken();
    }

    static function ensure_dir() {
        $d = self::dir();
        if (!is_dir($d) && !wp_mkdir_p($d)) throw new Exception(esc_html__('Cannot create the quarantine folder.', 'clearyvo-media-cleanup'));
        $files = [
            '.htaccess' => "<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\nOrder allow,deny\nDeny from all\n</IfModule>\n",
            'index.php' => "<?php // Silence is golden.\n",
            'web.config' => '<?xml version="1.0" encoding="UTF-8"?><configuration><system.webServer><authorization><deny users="*" /></authorization></system.webServer></configuration>',
        ];
        foreach ($files as $n => $c) if (!file_exists($d . '/' . $n)) @file_put_contents($d . '/' . $n, $c);
        return $d;
    }

    /** Preconditions for any quarantine action. Returns null when allowed, otherwise the reason. */
    static function blocked_reason() {
        $code = self::blocked_code();
        return $code === '' ? null : self::blocked_text($code);
    }

    /**
     * Why nothing can be moved right now (1.24.2): 'job' (a scan is unfinished; checked first, so an interrupted first
     * scan offers Resume), 'none' (never scanned), 'ref' (the reference check was incomplete), 'old' (the scan is older
     * than 3 days), or '' (moving is allowed).
     */
    static function blocked_code() {
        if (WPMC_Scan::job()) return 'job';
        $last = WPMC_Scan::last();
        if (!$last) return 'none';
        if (empty($last['ref_ok'])) return 'ref';
        if (time() - (int) $last['ts'] > 3 * DAY_IN_SECONDS) return 'old';
        return '';
    }

    /** The message of a blocked_code(): the same words in the notice, the list toolbar and the answer of a refused move. */
    static function blocked_text($code) {
        switch ($code) {
            case 'job':  return __('A scan is unfinished — finish or cancel it. You cannot remove files until it is done.', 'clearyvo-media-cleanup');
            case 'none': return __('Run a scan first — you cannot remove files until the images have been scanned.', 'clearyvo-media-cleanup');
            case 'ref':  return __('The reference check was incomplete — you cannot remove files now. Please scan again.', 'clearyvo-media-cleanup');
            case 'old':  return __('Your scan is outdated — you cannot remove files now. Please scan again.', 'clearyvo-media-cleanup');
        }
        return '';
    }

    // ---- live re-checks --------------------------------------------------------------

    /** Content that names the files of this batch, fetched with ONE scan of posts and ONE of postmeta instead of one per file. */
    private static $rc = [];
    private static function prefetch(array $rows) {
        global $wpdb;
        self::$rc = [];
        $bases = [];
        foreach ($rows as $r) $bases[basename($r->path)] = true;
        $bases = array_keys($bases);
        if (count($bases) < 2) return;   // one file: the per-file check is as cheap
        $names = [];
        foreach ($bases as $b) foreach (array_unique([$b, rawurlencode($b)]) as $v) $names[] = $v;
        $cap = 3000;
        $likes = array_map(function ($n) use ($wpdb) { return '%' . $wpdb->esc_like($n) . '%'; }, $names);
        // Fixed-shape queries with 5 names each (a short chunk is padded with its own first name, which changes nothing).
        $texts = []; $metas = [];
        foreach (array_chunk($likes, 5) as $c) {
            $c = array_pad($c, 5, $c[0]);
            $found = $wpdb->get_results($wpdb->prepare("SELECT ID AS i, CONCAT_WS(' ',post_content,post_excerpt) AS v FROM %i WHERE post_status<>'auto-draft' AND post_type NOT IN ('revision','attachment')"
                . ' AND (post_content LIKE %s OR post_excerpt LIKE %s OR post_content LIKE %s OR post_excerpt LIKE %s OR post_content LIKE %s OR post_excerpt LIKE %s'
                . ' OR post_content LIKE %s OR post_excerpt LIKE %s OR post_content LIKE %s OR post_excerpt LIKE %s) LIMIT %d',
                $wpdb->posts, $c[0], $c[0], $c[1], $c[1], $c[2], $c[2], $c[3], $c[3], $c[4], $c[4], $cap + 1));
            if ($wpdb->last_error) return;   // fall back to the per-file check
            foreach ($found as $x) $texts[(int) $x->i] = $x->v;
            if (count($texts) > $cap) return;
            $found = $wpdb->get_results($wpdb->prepare("SELECT meta_id AS i, meta_value AS v FROM %i WHERE meta_key NOT IN ('_wp_attached_file','_wp_attachment_metadata','_wp_attachment_backup_sizes','_edit_lock','_edit_last')"
                . ' AND (meta_value LIKE %s OR meta_value LIKE %s OR meta_value LIKE %s OR meta_value LIKE %s OR meta_value LIKE %s) LIMIT %d',
                $wpdb->postmeta, $c[0], $c[1], $c[2], $c[3], $c[4], $cap + 1));
            if ($wpdb->last_error) return;
            foreach ($found as $x) $metas[(int) $x->i] = $x->v;
            if (count($metas) > $cap) return;
        }
        foreach ($bases as $b) self::$rc[$b] = ['texts' => [], 'metas' => [], 'over' => false];
        foreach (['texts' => $texts, 'metas' => $metas] as $kind => $list) {
            foreach ($list as $x) {
                if (!is_string($x)) continue;
                foreach ($bases as $b) {
                    if (stripos($x, $b) === false && stripos($x, rawurlencode($b)) === false) continue;
                    if (count(self::$rc[$b][$kind]) >= 200) self::$rc[$b]['over'] = true; else self::$rc[$b][$kind][] = $x;
                }
            }
        }
    }

    /** One slow query must end with an error (and the file stays) instead of holding the request until the host gives up. */
    private static function db_guard() {
        global $wpdb;
        if (!method_exists($wpdb, 'suppress_errors')) return;
        $old = $wpdb->suppress_errors(true);
        $wpdb->query('SET SESSION MAX_EXECUTION_TIME=15000');   // MySQL 5.7.8+
        $wpdb->query('SET SESSION max_statement_time=15');       // MariaDB 10.1+
        $wpdb->suppress_errors($old);
        $wpdb->last_error = '';
    }

    private static function registered_now($rel) {
        global $wpdb;
        if ($wpdb->get_var($wpdb->prepare("SELECT post_id FROM %i WHERE meta_key='_wp_attached_file' AND meta_value=%s LIMIT 1", $wpdb->postmeta, $rel))) return true;
        // Listed as a size / original / edit backup of some attachment? Match on file name, then confirm
        // the attachment lives in the same folder (a same-named image elsewhere is a different file).
        $like = '%' . $wpdb->esc_like(basename($rel)) . '%';
        $ids = $wpdb->get_col($wpdb->prepare("SELECT DISTINCT post_id FROM %i WHERE meta_key IN ('_wp_attachment_metadata','_wp_attachment_backup_sizes') AND meta_value LIKE %s LIMIT 50", $wpdb->postmeta, $like));
        if ($wpdb->last_error) return true;
        foreach ($ids as $id) {
            $f = $wpdb->get_var($wpdb->prepare("SELECT meta_value FROM %i WHERE post_id=%d AND meta_key='_wp_attached_file' LIMIT 1", $wpdb->postmeta, $id));
            if (!is_string($f) || dirname(WPMC_Scan::relative($f)) === dirname($rel)) return true;
        }
        return false;
    }

    private static function enc($p) { return implode('/', array_map('rawurlencode', explode('/', $p))); }

    /**
     * Is the file used in content right now? Matches by file name, then applies the scan's rule for
     * same-named files: a text that names another file with this name by its full path refers to that
     * file (e.g. the live 2025/05/photo.jpg, not old-backup/2025/05/photo.jpg). A bare name that could
     * mean either file still counts as a use, and so does anything that cannot be checked in full.
     */
    private static function referenced_now($rel) {
        global $wpdb;
        $t = WPMC_DB::t('files');
        $base = basename($rel);
        $key = function_exists('mb_substr') ? mb_substr($base, 0, 150, 'UTF-8') : substr($base, 0, 150);
        $others = $wpdb->get_col($wpdb->prepare('SELECT path FROM %i WHERE base=%s AND path<>%s LIMIT 100', $t, $key, $rel));
        $others = array_values(array_filter($others, function ($o) use ($base) { return basename($o) === $base; }));
        $mine = [$rel, self::enc($rel)];
        $refers = function ($text) use ($mine, $others) {
            if (!is_string($text)) return false;
            if (strpos($text, '\\/') !== false) $text = str_replace('\\/', '/', $text);
            if (stripos($text, '%2F') !== false) $text = str_ireplace('%2F', '/', $text);
            foreach ($mine as $m) if (strpos($text, $m) !== false) return true;
            if (!$others) return true;
            foreach ($others as $o) if (strpos($text, $o) !== false || strpos($text, self::enc($o)) !== false) return false;
            return true;   // only the bare name: could be this file
        };
        $max = 200;
        if (isset(self::$rc[$base])) {   // fetched for the whole batch at once (prefetch)
            $c = self::$rc[$base];
            if ($c['over']) return true;
            foreach ($c['texts'] as $x) if ($refers($x)) return true;
            foreach ($c['metas'] as $x) if ($refers($x)) return true;
            return false;
        }
        foreach (array_unique([$base, rawurlencode($base)]) as $n) {
            $like = '%' . $wpdb->esc_like($n) . '%';
            $texts = $wpdb->get_col($wpdb->prepare("SELECT CONCAT_WS(' ',post_content,post_excerpt) FROM %i WHERE post_status<>'auto-draft' AND post_type NOT IN ('revision','attachment') AND (post_content LIKE %s OR post_excerpt LIKE %s) LIMIT %d", $wpdb->posts, $like, $like, $max + 1));
            if ($wpdb->last_error) return true;   // a query that failed or timed out is "cannot be checked": the file stays
            $metas = $wpdb->get_col($wpdb->prepare("SELECT meta_value FROM %i WHERE meta_value LIKE %s AND meta_key NOT IN ('_wp_attached_file','_wp_attachment_metadata','_wp_attachment_backup_sizes','_edit_lock','_edit_last') LIMIT %d", $wpdb->postmeta, $like, $max + 1));
            if ($wpdb->last_error) return true;
            if (count($texts) > $max || count($metas) > $max) return true;   // too many to check one by one: keep the file
            foreach ($texts as $x) if ($refers($x)) return true;
            foreach ($metas as $x) if ($refers($x)) return true;
        }
        return false;
    }

    /**
     * Full verification of one scan row. Returns [abs_path, keeper_path_or_''] or throws with the reason.
     */
    private static function verify_row($row) {
        global $wpdb;
        $t = WPMC_DB::t('files');
        if ($row->decision !== 'candidate' || !in_array($row->cat, ['exact', 'visual', 'orphan', 'orig'], true)) throw new Exception(esc_html__('not a candidate', 'clearyvo-media-cleanup'));
        $abs = WPMC_Images::abs_path($row->path);
        if (!$abs) throw new Exception(esc_html__('file no longer exists', 'clearyvo-media-cleanup'));
        clearstatcache(true, $abs);
        $st = @stat($abs);
        if (!$st || (int) $st['size'] !== (int) $row->size || (int) $st['mtime'] !== (int) $row->mtime) throw new Exception(esc_html__('file changed since the scan', 'clearyvo-media-cleanup'));
        if ((int) $row->refs > 0) throw new Exception(esc_html__('referenced', 'clearyvo-media-cleanup'));
        if ((int) $st['mtime'] >= time() - WPMC_DB::settings()['grace_days'] * DAY_IN_SECONDS) throw new Exception(esc_html__('modified recently', 'clearyvo-media-cleanup'));
        if ($row->cat === 'orig') {
            // A full-size original is registered on purpose (original_image of its attachment): check exactly that link.
            $att = (int) $row->att_id;
            $meta = $att ? wp_get_attachment_metadata($att) : false;
            if (!is_array($meta) || empty($meta['original_image']) || basename($meta['original_image']) !== basename($row->path)) throw new Exception(esc_html__('no longer the original of its Media Library item', 'clearyvo-media-cleanup'));
            $main = get_post_meta($att, '_wp_attached_file', true);
            $main = is_string($main) ? WPMC_Scan::relative($main) : '';
            if ($main === '' || $main === $row->path || dirname($main) !== dirname($row->path) || !WPMC_Images::abs_path($main)) throw new Exception(esc_html__('the scaled copy is missing', 'clearyvo-media-cleanup'));
            if (self::referenced_now($row->path)) throw new Exception(esc_html__('now referenced in content', 'clearyvo-media-cleanup'));
            return [$abs, $main];
        }
        if (self::registered_now($row->path)) throw new Exception(esc_html__('now registered in the Media Library', 'clearyvo-media-cleanup'));
        if (self::referenced_now($row->path)) throw new Exception(esc_html__('now referenced in content', 'clearyvo-media-cleanup'));

        if ($row->cat === 'orphan') {
            foreach (WPMC_Rules::size_parents($row->path) as $p) if (WPMC_Images::abs_path($p)) return [$abs, $p];
            throw new Exception(esc_html__('the original image is gone', 'clearyvo-media-cleanup'));
        }
        $keeper = $wpdb->get_row($wpdb->prepare('SELECT * FROM %i WHERE id=%d', $t, $row->keeper));
        if (!$keeper || $keeper->decision !== 'keep') throw new Exception(esc_html__('kept copy is no longer valid', 'clearyvo-media-cleanup'));
        $kabs = WPMC_Images::abs_path($keeper->path);
        if (!$kabs) throw new Exception(esc_html__('kept copy is missing', 'clearyvo-media-cleanup'));
        if ($row->cat === 'exact') {
            $a = WPMC_Images::sha($abs); $b = WPMC_Images::sha($kabs);
            if (!$a || $a !== $b || ($row->sha && $row->sha !== $a)) throw new Exception(esc_html__('content differs from the kept copy', 'clearyvo-media-cleanup'));
        } else {
            if (!WPMC_Images::deep_same($abs, $kabs)) throw new Exception(esc_html__('not verified as the same picture', 'clearyvo-media-cleanup'));
            $kg = (int) $keeper->w * (int) $keeper->h; $rg = (int) $row->w * (int) $row->h;
            if ($rg > $kg) throw new Exception(esc_html__('higher resolution than the kept copy', 'clearyvo-media-cleanup'));
        }
        return [$abs, $keeper->path];
    }

    /** Move one file (also used for whole Media Library items, WPMC_Unused). */
    static function move_file($abs, $dest) { self::move($abs, $dest); }

    private static function move($abs, $dest) {
        if (!wp_mkdir_p(dirname($dest))) throw new Exception(esc_html__('cannot create target folder', 'clearyvo-media-cleanup'));
        if (WPSiteChecker_Family::fs()->move($abs, $dest)) return;
        // Different filesystems: copy, verify, then remove the original.
        if (!@copy($abs, $dest)) throw new Exception(esc_html__('cannot copy file', 'clearyvo-media-cleanup'));
        if (@filesize($dest) !== @filesize($abs)) { wp_delete_file($dest); throw new Exception(esc_html__('copy verification failed', 'clearyvo-media-cleanup')); }
        wp_delete_file($abs);
        if (file_exists($abs)) { wp_delete_file($dest); throw new Exception(esc_html__('cannot remove the original', 'clearyvo-media-cleanup')); }
    }

    // ---- actions ---------------------------------------------------------------------

    /** Process scan rows. Returns [moved, bytes, skipped(list of [path, why])]. */
    static function process(array $rows, $dry, &$processed = null) {
        global $wpdb;
        $t = WPMC_DB::t('files'); $qt = WPMC_DB::t('quarantine');
        $moved = 0; $bytes = 0; $skipped = [];
        $deadline = microtime(true) + (float) apply_filters('wpmc_q_budget', 12);   // one request must end well before a host's 30 s limit
        $processed = 0;
        $days = WPMC_DB::settings()['retention'];
        $q = $dry ? '' : self::ensure_dir();
        self::db_guard();
        try { self::prefetch($rows); } catch (Throwable $e) { self::$rc = []; }   // no batch result: every file is checked on its own
        foreach ($rows as $row) {
            if ($processed > 0 && microtime(true) > $deadline) break;   // the rest is NOT skipped: the caller continues after the last processed row
            $processed++;
            try {
                if ($row->role === 'att' && class_exists('WPMC_Unused', false)) {   // a whole Media Library item (1.24.0)
                    $bytes += WPMC_Unused::process_row($row, $dry, $q, $days);
                    $moved++;
                    continue;
                }
                list($abs, $keeperPath) = self::verify_row($row);
                if ($dry) { $moved++; $bytes += (int) $row->size; continue; }
                $sha = WPMC_Images::sha($abs) ?: '';
                $qrel = gmdate('Ymd-His') . '-' . strtolower(wp_generate_password(6, false, false)) . '/' . $row->path;
                self::move($abs, $q . '/' . $qrel);
                if (class_exists('WPMC_Optimize', false)) WPMC_Optimize::drop($row->path);
                $restore = '';
                if ($row->cat === 'orig') {
                    // WordPress now treats the scaled copy as the original; restoring puts the link back.
                    $meta = wp_get_attachment_metadata((int) $row->att_id);
                    if (is_array($meta)) { unset($meta['original_image']); wp_update_attachment_metadata((int) $row->att_id, $meta); }
                    $restore = 'original_image';
                }
                $wpdb->insert($qt, [
                    'rel_path' => $row->path, 'q_rel' => $qrel, 'size' => (int) $row->size, 'sha' => $sha,
                    'reason' => substr($row->reason, 0, 190), 'keeper_path' => $keeperPath,
                    'created' => gmdate('Y-m-d H:i:s'), 'expires' => gmdate('Y-m-d H:i:s', time() + $days * DAY_IN_SECONDS), 'status' => 'quarantined',
                    'att_id' => (int) $row->att_id, 'restore_meta' => $restore,
                ]);
                $wpdb->query($wpdb->prepare("UPDATE %i SET decision='quarantined' WHERE id=%d", $t, $row->id));
                $moved++; $bytes += (int) $row->size;
                $indexed = true;
            } catch (Throwable $e) {
                $skipped[] = [$row->path, $e->getMessage()];
            }
        }
        if (!empty($indexed) && class_exists('WPMC_Unused', false)) WPMC_Unused::rebuild_index();
        return [$moved, $bytes, $skipped];
    }

    static function restore(array $qids) {
        global $wpdb;
        $qt = WPMC_DB::t('quarantine'); $t = WPMC_DB::t('files');
        $ok = 0; $errs = [];
        foreach ($qids as $id) {
            $r = $wpdb->get_row($wpdb->prepare("SELECT * FROM %i WHERE id=%d AND status IN ('quarantined','q_att')", $qt, $id));
            if (!$r) { $errs[] = '#' . $id . ': ' . __('not in quarantine', 'clearyvo-media-cleanup'); continue; }
            if ($r->status === 'q_att') {   // a whole Media Library item (1.24.0)
                $why = class_exists('WPMC_Unused', false) ? WPMC_Unused::restore_row($r) : __('not supported', 'clearyvo-media-cleanup');
                if ($why === '') $ok++; else $errs[] = $r->rel_path . ': ' . $why;
                continue;
            }
            $u = WPMC_Images::uploads();
            $src = self::dir() . '/' . $r->q_rel;
            $rel = $r->rel_path;
            if ($u['base'] === '' || !WPMC_Images::is_image_name($rel) || preg_match('~(^|/)\.\.?(/|$)~', $rel) || $rel[0] === '/') { $errs[] = $rel . ': ' . __('unsafe path', 'clearyvo-media-cleanup'); continue; }
            $dest = $u['base'] . '/' . $rel;
            if (!is_file($src)) { $errs[] = $rel . ': ' . __('quarantined file is missing', 'clearyvo-media-cleanup'); continue; }
            if (file_exists($dest)) { $errs[] = $rel . ': ' . __('a file already exists at the original location', 'clearyvo-media-cleanup'); continue; }
            try { self::move($src, $dest); } catch (Throwable $e) { $errs[] = $rel . ': ' . $e->getMessage(); continue; }
            if ($r->restore_meta === 'original_image' && (int) $r->att_id > 0) {
                $meta = wp_get_attachment_metadata((int) $r->att_id);
                if (is_array($meta) && empty($meta['original_image'])) { $meta['original_image'] = basename($rel); wp_update_attachment_metadata((int) $r->att_id, $meta); }
            }
            $wpdb->update($qt, ['status' => 'restored'], ['id' => (int) $id]);
            $wpdb->query($wpdb->prepare("UPDATE %i SET decision='info',cat='' WHERE path_hash=%s", $t, md5($rel)));
            self::prune_dirs(dirname($src));
            if (class_exists('WPMC_Unused', false)) WPMC_Unused::forget_hit((int) $id);
            $ok++;
        }
        if ($ok && class_exists('WPMC_Unused', false)) WPMC_Unused::rebuild_index();
        return [$ok, $errs];
    }

    static function purge(array $qids) {
        global $wpdb;
        $qt = WPMC_DB::t('quarantine');
        $n = 0; $bytes = 0;
        foreach ($qids as $id) {
            $r = $wpdb->get_row($wpdb->prepare("SELECT * FROM %i WHERE id=%d AND status IN ('quarantined','q_att')", $qt, $id));
            if (!$r) continue;
            if ($r->status === 'q_att') {   // a whole Media Library item: wp_delete_attachment( id, true ), then its files
                if (class_exists('WPMC_Unused', false) && WPMC_Unused::purge_row($r)) { $n++; $bytes += (int) $r->size; }
                continue;
            }
            $f = self::dir() . '/' . $r->q_rel;
            if (is_file($f) && !is_link($f)) { wp_delete_file($f); if (file_exists($f)) continue; }
            $wpdb->update($qt, ['status' => 'purged'], ['id' => (int) $id]);
            self::prune_dirs(dirname($f));
            if (class_exists('WPMC_Unused', false)) WPMC_Unused::forget_hit((int) $id);
            $n++; $bytes += (int) $r->size;
        }
        if ($n && class_exists('WPMC_Unused', false)) WPMC_Unused::rebuild_index();
        return [$n, $bytes];
    }

    static function purge_expired() {
        global $wpdb;
        $qt = WPMC_DB::t('quarantine');
        $ids = $wpdb->get_col($wpdb->prepare("SELECT id FROM %i WHERE status IN ('quarantined','q_att') AND expires<%s LIMIT 500", $qt, gmdate('Y-m-d H:i:s')));
        if ($ids) self::purge(array_map('intval', $ids));
    }

    static function prune_dirs($dir) {
        $root = self::dir();
        $dir = wp_normalize_path($dir);
        while (strpos($dir, $root . '/') === 0 && $dir !== $root) {
            if (!WPSiteChecker_Family::fs()->rmdir($dir)) break;

            $dir = dirname($dir);
        }
    }

    // ---- AJAX ------------------------------------------------------------------------

    /** "12,15,40" (already sanitized) → [12, 15, 40]. */
    private static function ids_param($raw) {
        return array_values(array_filter(array_map('absint', explode(',', (string) $raw))));
    }

    static function ajax_run() {
        WPMC_Admin::auth();
        check_ajax_referer('wpmc_nonce', 'nonce');
        global $wpdb;
        $t = WPMC_DB::t('files');
        if ($why = self::blocked_reason()) wp_send_json_error($why);
        $lock = get_transient(self::QLOCK);
        if ($lock && (int) $lock > time() - 40) wp_send_json_error(__('Another quarantine request is running. Try again in a moment.', 'clearyvo-media-cleanup'), 429);
        set_transient(self::QLOCK, time(), 60);
        // A request that dies (time limit, memory) must not keep the lock: shutdown functions also run after a fatal error.
        register_shutdown_function(function () { delete_transient(WPMC_Quarantine::QLOCK); });
        try {
            function_exists( 'set_time_limit' ) && @set_time_limit(60);
            $dry = !empty($_POST['dry']);
            $cat = isset($_POST['cat']) ? sanitize_key(wp_unslash($_POST['cat'])) : '';
            $cursor = isset($_POST['cursor']) ? absint($_POST['cursor']) : 0;
            $all = [];
            if ($cat !== '') {
                // A whole list in one go: Clearyvo Pro supplies the selected rows. Without it, files are moved as ticked on the page (ids).
                if (class_exists('WPMC_Bulk', false) && !in_array($cat, (array) WPMC_Bulk::PICK_CATS, true)) throw new Exception(esc_html__('This list is moved item by item: tick the items on the page instead.', 'clearyvo-media-cleanup'));
                if (!class_exists('WPMC_Bulk', false)) throw new Exception(esc_html(sprintf(/* translators: %s: name of a Pro package */ __('Moving a whole list at once comes with %s. Tick the files on the page instead.', 'clearyvo-media-cleanup'), WPMC_Edition::pro_products())));
                $rows = WPMC_Bulk::rows($cat, $cursor, self::BATCH);
            } else {
                $ids = array_slice(self::ids_param(isset($_POST['ids']) ? sanitize_text_field(wp_unslash($_POST['ids'])) : ''), 0, self::BATCH);
                if (!$ids) throw new Exception(__('Nothing selected.', 'clearyvo-media-cleanup'));
                $rows = $wpdb->get_results($wpdb->prepare('SELECT * FROM %i WHERE id IN (' . implode(',', array_fill(0, count($ids), '%d')) . ')', array_merge([$t], $ids)));
            }
            $since = gmdate('Y-m-d H:i:s', time() - 1);
            list($moved, $bytes, $skipped) = self::process($rows, $dry, $n);
            if (!$dry && $moved && class_exists('WPSiteChecker_Family_Activity', false)) {
                // 1.25.1: logged under Recent changes; Undo puts the files back.
                $qids = array_map('intval', (array) $wpdb->get_col($wpdb->prepare("SELECT id FROM %i WHERE status IN ('quarantined','q_att') AND created >= %s", WPMC_DB::t('quarantine'), $since)));
                WPSiteChecker_Family_Activity::log('mediachecker', 'quarantine', sprintf('Moved %d image file(s) to the quarantine (%s)', $moved, size_format($bytes)), $qids ? ['do' => 'restore', 'ids' => $qids] : null);
            }
            // How far did it get? A cut-short request continues after the last processed row.
            $cut = $n < count($rows);
            if ($cat !== '') { $done = !$cut && count($rows) < self::BATCH; $next = $n ? (int) $rows[$n - 1]->id : $cursor; $rest = ''; }
            else { $done = true; $next = 0; $rest = $cut ? implode(',', array_map(function ($r) { return (int) $r->id; }, array_slice($rows, $n))) : ''; }
            delete_transient(self::QLOCK);
            wp_send_json_success(['done' => $done, 'cursor' => $next, 'rest' => $rest, 'moved' => $moved, 'bytes' => $bytes, 'seen' => $n, 'skipped' => array_slice($skipped, 0, 10), 'skipped_n' => count($skipped), 'dry' => $dry]);
        } catch (Throwable $e) {
            delete_transient(self::QLOCK);
            wp_send_json_error($e->getMessage());
        }
    }

    static function ajax_retention() {
        WPMC_Admin::auth();
        check_ajax_referer('wpmc_nonce', 'nonce');
        $d = isset($_POST['days']) ? absint($_POST['days']) : 0;
        if (!in_array($d, WPMC_DB::RETENTION, true)) wp_send_json_error(__('Choose 3, 7, 10 or 30 days.', 'clearyvo-media-cleanup'));
        $s = get_option('wpmc_settings', []);
        $s = is_array($s) ? $s : [];
        $s['retention'] = $d;
        update_option('wpmc_settings', $s, false);
        wp_send_json_success(['days' => $d]);
    }

    static function ajax_restore() {
        WPMC_Admin::auth();
        check_ajax_referer('wpmc_nonce', 'nonce');
        $ids = self::ids_param(isset($_POST['ids']) ? sanitize_text_field(wp_unslash($_POST['ids'])) : '');
        if (!$ids) wp_send_json_error(__('Nothing selected.', 'clearyvo-media-cleanup'));
        global $wpdb;
        $items = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM %i WHERE status='q_att' AND id IN (" . implode(',', array_fill(0, count($ids), '%d')) . ')', array_merge([WPMC_DB::t('quarantine')], $ids)));
        list($ok, $errs) = self::restore($ids);
        if ($ok && class_exists('WPSiteChecker_Family_Activity', false)) WPSiteChecker_Family_Activity::log('mediachecker', 'restore', sprintf('Restored %d item(s) from the quarantine', $ok));   // 1.25.1
        // 1.25.3: singular and plural spelled out.
        $msg = $items ? sprintf(/* translators: %d: number */ _n('%d image restored to its original place, back in the Media Library with all its sizes.', '%d images restored to their original place, back in the Media Library with all their sizes.', $ok, 'clearyvo-media-cleanup'), $ok)
            : sprintf(/* translators: %d: number */ _n('%d file restored to its original place.', '%d files restored to their original place.', $ok, 'clearyvo-media-cleanup'), $ok);
        wp_send_json_success(['message' => $msg . ($errs ? ' ' . __('Problems:', 'clearyvo-media-cleanup') . ' ' . implode('; ', array_slice($errs, 0, 5)) : '')]);
    }

    static function ajax_purge() {
        WPMC_Admin::auth();
        check_ajax_referer('wpmc_nonce', 'nonce');
        $ids = self::ids_param(isset($_POST['ids']) ? sanitize_text_field(wp_unslash($_POST['ids'])) : '');
        if (!$ids) wp_send_json_error(__('Nothing selected.', 'clearyvo-media-cleanup'));
        list($n, $bytes) = self::purge($ids);
        wp_send_json_success(['message' => sprintf(/* translators: %1$d: number, %2$s: value */ __('%1$d file(s) deleted for good, %2$s freed.', 'clearyvo-media-cleanup'), $n, WPSiteChecker_Family::size($bytes))]);
    }
}
