<?php
if (!defined('ABSPATH')) { exit; }

/**
 * Cleanup. Removing a PDF never deletes it at once: the file (and the preview images WordPress made of it)
 * moves to a private quarantine folder, and the Media Library item is put in the trash. Both come back with
 * "Restore" for 30 days; after that they are deleted for good. Right before a file is moved it is checked
 * again: a file that is now linked somewhere, or the last copy of a duplicate group, is never moved.
 */
final class WPPDF_Clean {
    const OPT   = 'wppdf_quarantine';
    const TOKEN = 'wppdf_qtoken';
    const DAYS  = 30;
    const CRON  = 'wppdf_purge';

    static function init() {
        add_action('wp_ajax_wppdf_remove', array(__CLASS__, 'ajax_remove'));
        add_action('wp_ajax_wppdf_restore', array(__CLASS__, 'ajax_restore'));
        add_action(self::CRON, array(__CLASS__, 'purge_expired'));
        add_action('admin_init', function () { if (!wp_next_scheduled(WPPDF_Clean::CRON)) { wp_schedule_event(time() + HOUR_IN_SECONDS, 'daily', WPPDF_Clean::CRON); } });
    }

    static function items() { $q = get_option(self::OPT); return is_array($q) ? $q : array(); }
    private static function save(array $q) { update_option(self::OPT, $q, false); }

    static function dir() {
        $t = get_option(self::TOKEN);
        if (!is_string($t) || !preg_match('/^[a-z0-9]{16}$/', $t)) { $t = strtolower(wp_generate_password(16, false, false)); update_option(self::TOKEN, $t, false); }
        return wp_normalize_path(WP_CONTENT_DIR) . '/wppdf-quarantine-' . $t;
    }

    private static function fs() {
        static $fs = null;
        if ($fs === null) {
            require_once ABSPATH . 'wp-admin/includes/class-wp-filesystem-base.php';
            require_once ABSPATH . 'wp-admin/includes/class-wp-filesystem-direct.php';
            if (!defined('FS_CHMOD_DIR')) { define('FS_CHMOD_DIR', (fileperms(ABSPATH) & 0777 | 0755)); }
            if (!defined('FS_CHMOD_FILE')) { define('FS_CHMOD_FILE', (fileperms(ABSPATH . 'index.php') & 0777 | 0644)); }
            $fs = new WP_Filesystem_Direct(null);
        }
        return $fs;
    }

    private static function ensure_dir() {
        $d = self::dir();
        if (!is_dir($d) && !wp_mkdir_p($d)) { throw new Exception(esc_html__('The quarantine folder cannot be created.', 'clearyvo-media-cleanup')); }
        $fs = self::fs();
        if (!file_exists($d . '/.htaccess')) { $fs->put_contents($d . '/.htaccess', "<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\nDeny from all\n</IfModule>\n"); }
        if (!file_exists($d . '/index.php')) { $fs->put_contents($d . '/index.php', "<?php // Silence is golden.\n"); }
        if (!file_exists($d . '/web.config')) { $fs->put_contents($d . '/web.config', "<?xml version=\"1.0\"?><configuration><system.webServer><authorization><deny users=\"*\" /></authorization></system.webServer></configuration>\n"); }
        return $d;
    }

    /** The PDF and the preview images WordPress generated for it (absolute paths that exist). */
    private static function files_of($id) {
        $out = array();
        $main = get_attached_file($id);
        if ($main && is_file($main)) { $out[] = wp_normalize_path($main); }
        $meta = wp_get_attachment_metadata($id);
        if ($main && is_array($meta) && !empty($meta['sizes'])) {
            $dir = wp_normalize_path(dirname($main));
            foreach ($meta['sizes'] as $s) {
                if (empty($s['file'])) { continue; }
                $f = $dir . '/' . basename($s['file']);
                if (is_file($f) && !in_array($f, $out, true)) { $out[] = $f; }
            }
        }
        return $out;
    }

    /** Is the PDF linked from content, custom fields or settings right now? (Fresh check before moving.) */
    static function referenced_now($id) {
        global $wpdb;
        $rel = (string) get_post_meta($id, '_wp_attached_file', true);
        if ($rel === '') { return false; }
        $like = '%' . $wpdb->esc_like(basename($rel)) . '%';
        $ctx = array('map' => array(strtolower($rel) => (int) $id), 'depth' => substr_count($rel, '/') + 1, 'set' => array((int) $id => 0));
        $texts = (array) $wpdb->get_col($wpdb->prepare("SELECT CONCAT_WS(' ', post_content, post_excerpt) FROM %i WHERE post_status IN ('publish','private','draft','pending','future') AND post_type NOT IN ('revision','attachment') AND (post_content LIKE %s OR post_excerpt LIKE %s) LIMIT 50", $wpdb->posts, $like, $like));
        $texts = array_merge($texts, (array) $wpdb->get_col($wpdb->prepare("SELECT m.meta_value FROM %i m INNER JOIN %i p ON p.ID = m.post_id WHERE p.post_type NOT IN ('attachment','revision') AND p.post_status <> 'trash' AND m.meta_value LIKE %s LIMIT 50", $wpdb->postmeta, $wpdb->posts, $like)));
        $texts = array_merge($texts, (array) $wpdb->get_col($wpdb->prepare('SELECT option_value FROM %i WHERE option_value LIKE %s AND option_name NOT LIKE %s AND option_name NOT LIKE %s LIMIT 50', $wpdb->options, $like, $wpdb->esc_like('_transient') . '%', $wpdb->esc_like('wppdf_') . '%')));
        foreach ($texts as $t) { if (WPPDF_Scan::urls((string) $t, $ctx)) { return true; } }
        // File blocks and menus that store the attachment ID.
        $blocks = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM %i WHERE post_status IN ('publish','private','draft','pending','future') AND post_type NOT IN ('revision','attachment') AND post_content LIKE %s AND (post_content LIKE %s OR post_content LIKE %s)", $wpdb->posts, '%wp:file%', '%"id":' . (int) $id . ',%', '%"id":' . (int) $id . '}%'));
        if ($blocks) { return true; }
        return (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM %i m INNER JOIN %i p ON p.ID = m.post_id WHERE p.post_type = 'nav_menu_item' AND m.meta_key = '_menu_item_object_id' AND m.meta_value = %s", $wpdb->postmeta, $wpdb->posts, (string) $id)) > 0;
    }

    /** A PDF that is still in the Media Library (not trashed, not deleted). get_post_status() says "publish" for unattached files, so read the row. */
    private static function live($id) {
        $p = get_post($id);
        return $p && $p->post_type === 'attachment' && $p->post_status !== 'trash';
    }

    // ---- remove --------------------------------------------------------------------------

    static function ajax_remove() {
        check_ajax_referer('wppdf_scan', 'nonce');
        if (!current_user_can('manage_options')) { wp_send_json_error(__('Access denied.', 'clearyvo-media-cleanup'), 403); }
        $ids = array_values(array_unique(array_filter(array_map('absint', explode(',', sanitize_text_field(wp_unslash($_POST['ids'] ?? '')))))));
        if (!$ids) { wp_send_json_error(__('Nothing selected.', 'clearyvo-media-cleanup')); }
        if (function_exists('set_time_limit')) { @set_time_limit(120); }  // phpcs:ignore Squiz.PHP.DiscouragedFunctions.Discouraged -- moving many files can take longer than the default.
        $res = WPPDF_Scan::result();
        $hash = $res['hash'] ?? array();
        $chosen = array_flip($ids);
        $moved = array(); $skipped = array(); $bytes = 0;
        foreach ($ids as $id) {
            $p = get_post($id);
            $name = $p ? ($p->post_title !== '' ? $p->post_title : basename((string) get_attached_file($id))) : '#' . $id;
            if (!$p || $p->post_type !== 'attachment' || $p->post_mime_type !== 'application/pdf' || $p->post_status === 'trash') { $skipped[] = array($name, __('no longer a PDF in the Media Library', 'clearyvo-media-cleanup')); continue; }
            // The last copy of a duplicate group is never removed together with the others.
            if (!empty($hash[$id])) {
                $left = 0;
                foreach ($hash as $oid => $h) { if ($h === $hash[$id] && !isset($chosen[$oid]) && self::live($oid)) { $left++; } }
                $copies = count(array_keys($hash, $hash[$id], true));
                if ($copies > 1 && !$left) { $skipped[] = array($name, __('every copy of this file was selected: one copy is kept', 'clearyvo-media-cleanup')); unset($chosen[$id]); continue; }
            }
            if (self::referenced_now($id)) { $skipped[] = array($name, __('it is linked from a page, setting or menu now', 'clearyvo-media-cleanup')); continue; }
            try {
                $bytes += self::quarantine($id, sanitize_key(wp_unslash($_POST['reason_' . $id] ?? '')));
                $moved[] = $id;
            } catch (Exception $e) { $skipped[] = array($name, $e->getMessage()); }
        }
        if ($moved && class_exists('WPSiteChecker_Family_Activity', false)) WPSiteChecker_Family_Activity::log('pdfchecker', 'quarantine', sprintf('Moved %d PDF(s) to the quarantine (%s)', count($moved), size_format($bytes)), array('do' => 'restore', 'ids' => $moved));   // 0.10.7: with Undo
        wp_send_json_success(array('moved' => count($moved), 'ids' => $moved, 'bytes' => WPSiteChecker_Family::size($bytes, $bytes >= MB_IN_BYTES ? 1 : 0) ?: '0 B', 'skipped' => $skipped));
    }

    /** Move one PDF to the quarantine and trash its Media Library item. Returns the bytes moved. */
    static function quarantine($id, $reason) {
        $files = self::files_of($id);
        $up = wp_normalize_path(wp_get_upload_dir()['basedir']);
        $stamp = gmdate('Ymd-His') . '-' . $id;
        $done = array(); $bytes = 0;
        if ($files) {
            $base = self::ensure_dir() . '/' . $stamp;
            $fs = self::fs();
            foreach ($files as $f) {
                $rel = strpos($f, $up . '/') === 0 ? substr($f, strlen($up) + 1) : basename($f);
                $dest = $base . '/' . $rel;
                if (!wp_mkdir_p(dirname($dest))) { throw new Exception(esc_html__('The quarantine folder cannot be created.', 'clearyvo-media-cleanup')); }
                $size = (int) filesize($f);
                if (!$fs->move($f, $dest)) {
                    foreach ($done as $d) { $fs->move($d[1], $up . '/' . $d[0]); }   // put back what was already moved
                    throw new Exception(esc_html__('the file could not be moved', 'clearyvo-media-cleanup'));
                }
                $done[] = array($rel, $dest); $bytes += $size;
            }
        }
        $p = get_post($id);
        update_post_meta($id, '_wp_trash_meta_status', $p->post_status);
        // No _wp_trash_meta_time: WordPress' own trash emptying (EMPTY_TRASH_DAYS) must not delete the item before
        // the quarantine period ends; the quarantine purges it itself.
        wp_update_post(array('ID' => $id, 'post_status' => 'trash'));
        $q = self::items();
        $q[$id] = array('t' => time(), 'files' => $done, 'size' => $bytes, 'title' => $p->post_title, 'name' => basename((string) get_attached_file($id)), 'reason' => $reason, 'stamp' => $stamp);
        self::save($q);
        return $bytes;
    }

    // ---- restore and purge -------------------------------------------------------------------

    static function ajax_restore() {
        check_ajax_referer('wppdf_scan', 'nonce');
        if (!current_user_can('manage_options')) { wp_send_json_error(__('Access denied.', 'clearyvo-media-cleanup'), 403); }
        $ids = array_filter(array_map('absint', explode(',', sanitize_text_field(wp_unslash($_POST['ids'] ?? '')))));
        list($ok, $err) = self::restore($ids);
        if ($ok && class_exists('WPSiteChecker_Family_Activity', false)) WPSiteChecker_Family_Activity::log('pdfchecker', 'restore', sprintf('Restored %d PDF(s) from the quarantine', count($ok)));   // 0.10.7
        wp_send_json_success(array('restored' => count($ok), 'ids' => $ok, 'skipped' => $err));
    }

    /**
     * Put quarantined PDFs back (files and Media Library item). 0.10.6: shared by the button and AI assistants.
     *
     * @param int[] $ids Attachment IDs.
     * @return array [restored ids, [[label, reason]]]
     */
    static function restore(array $ids) {
        $q = self::items(); $ok = array(); $err = array();
        $up = wp_normalize_path(wp_get_upload_dir()['basedir']);
        $fs = self::fs();
        foreach ($ids as $id) {
            if (!isset($q[$id])) { continue; }
            $label = $q[$id]['title'] !== '' ? $q[$id]['title'] : $q[$id]['name'];
            if (get_post_status($id) !== 'trash') { $err[] = array($label, __('the Media Library item is gone', 'clearyvo-media-cleanup')); continue; }
            foreach ($q[$id]['files'] as $f) { if (file_exists($up . '/' . $f[0])) { /* translators: %s: file name */ $err[] = array($label, sprintf(__('a file with the same name (%s) is in the uploads folder again', 'clearyvo-media-cleanup'), $f[0])); continue 2; } }
            $back = array();
            foreach ($q[$id]['files'] as $f) {
                if (!is_file($f[1]) || !wp_mkdir_p(dirname($up . '/' . $f[0])) || !$fs->move($f[1], $up . '/' . $f[0])) {
                    foreach ($back as $b) { $fs->move($up . '/' . $b[0], $b[1]); }
                    $err[] = array($label, __('the file could not be moved back', 'clearyvo-media-cleanup'));
                    continue 2;
                }
                $back[] = $f;
            }
            $status = get_post_meta($id, '_wp_trash_meta_status', true) ?: 'inherit';
            wp_update_post(array('ID' => $id, 'post_status' => $status));
            delete_post_meta($id, '_wp_trash_meta_status'); delete_post_meta($id, '_wp_trash_meta_time');
            self::prune(self::dir() . '/' . $q[$id]['stamp']);
            unset($q[$id]); $ok[] = $id;
        }
        self::save($q);
        return array($ok, $err);
    }

    private static function prune($dir) {
        if (is_dir($dir)) { self::fs()->delete($dir, true, 'd'); }
    }

    /** Delete for good what has been in the quarantine for more than 30 days (daily). */
    static function purge_expired($all = false) {
        $q = self::items(); $changed = false;
        foreach ($q as $id => $it) {
            if (!$all && $it['t'] > time() - self::DAYS * DAY_IN_SECONDS) { continue; }
            self::prune(self::dir() . '/' . $it['stamp']);
            if (get_post_status($id) === 'trash') {
                // The files are no longer in uploads; a new upload may use the same name now. Detach the paths first
                // so deleting the Media Library item cannot touch any file.
                delete_post_meta($id, '_wp_attached_file');
                delete_post_meta($id, '_wp_attachment_metadata');
                wp_delete_attachment($id, true);
            }
            unset($q[$id]); $changed = true;
        }
        if ($changed) { self::save($q); }
    }
}
