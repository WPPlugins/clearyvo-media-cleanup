<?php
if (!defined('ABSPATH')) exit;
// Runs when the plugin is deleted from the Plugins screen (current site).
// Quarantined files are YOUR files: they are kept unless you opt in. To remove them as well,
// add define('WPMC_REMOVE_QUARANTINE_ON_UNINSTALL', true); to wp-config.php before deleting the plugin.
if (!defined('WP_UNINSTALL_PLUGIN')) exit;

global $wpdb;
require_once ABSPATH . 'wp-admin/includes/class-wp-filesystem-base.php';
require_once ABSPATH . 'wp-admin/includes/class-wp-filesystem-direct.php';
$wpmc_fs = new WP_Filesystem_Direct(null);
$wpmc_token = get_option('wpmc_qtoken');
$wpmc_dir = (is_string($wpmc_token) && preg_match('/^[a-z0-9]{16}$/', $wpmc_token)) ? WP_CONTENT_DIR . '/wpmc-quarantine-' . $wpmc_token : '';

// Media Library items in the quarantine (1.24.0): their posts have the internal status 'cvmc_quarantine' and their
// files are in the quarantine folder. They are restored (files back to uploads, the old status back), so the Media
// Library is whole again. With WPMC_REMOVE_QUARANTINE_ON_UNINSTALL they are deleted for good instead (WordPress is kept
// from deleting anything in uploads; the folder removal below takes their files). No post is ever left in that status.
$wpmc_qt = $wpdb->prefix . 'wpmc_quarantine';
$wpmc_remove_q = defined('WPMC_REMOVE_QUARANTINE_ON_UNINSTALL') && WPMC_REMOVE_QUARANTINE_ON_UNINSTALL;
if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpmc_qt)) === $wpmc_qt && $wpdb->get_var($wpdb->prepare('SHOW COLUMNS FROM %i LIKE %s', $wpmc_qt, 'restore_data'))) {
    $wpmc_up0 = wp_get_upload_dir();
    $wpmc_ubase = !empty($wpmc_up0['basedir']) ? rtrim(wp_normalize_path(realpath($wpmc_up0['basedir']) ?: $wpmc_up0['basedir']), '/') : '';
    foreach ((array) $wpdb->get_results($wpdb->prepare("SELECT * FROM %i WHERE status='q_att'", $wpmc_qt)) as $wpmc_r) {
        $wpmc_id = (int) $wpmc_r->att_id;
        $wpmc_d = json_decode((string) $wpmc_r->restore_data, true);
        $wpmc_d = is_array($wpmc_d) ? $wpmc_d : [];
        $wpmc_p = $wpmc_id ? get_post($wpmc_id) : null;
        if ($wpmc_p && $wpmc_p->post_status === 'cvmc_quarantine') {
            if ($wpmc_remove_q) {
                $wpmc_guard = function ($f) { return ''; };
                add_filter('wp_delete_file', $wpmc_guard, PHP_INT_MAX);
                wp_delete_attachment($wpmc_id, true);
                remove_filter('wp_delete_file', $wpmc_guard, PHP_INT_MAX);
            } else {
                if ($wpmc_dir && $wpmc_ubase !== '') {
                    foreach ((array) ($wpmc_d['files'] ?? []) as $wpmc_rel) {
                        $wpmc_rel = (string) $wpmc_rel;
                        if ($wpmc_rel === '' || $wpmc_rel[0] === '/' || strpos($wpmc_rel, '..') !== false || strpos($wpmc_rel, '\\') !== false) continue;
                        $wpmc_src = $wpmc_dir . '/' . $wpmc_r->q_rel . '/' . $wpmc_rel;
                        $wpmc_dest = $wpmc_ubase . '/' . $wpmc_rel;
                        // A file that is missing, or whose place is taken by another file, stays in the (kept) quarantine folder.
                        if (!is_file($wpmc_src) || is_link($wpmc_src) || file_exists($wpmc_dest)) continue;
                        wp_mkdir_p(dirname($wpmc_dest));
                        if (!$wpmc_fs->move($wpmc_src, $wpmc_dest) && @copy($wpmc_src, $wpmc_dest) && filesize($wpmc_dest) === filesize($wpmc_src)) wp_delete_file($wpmc_src);
                    }
                }
                $wpmc_old = in_array($wpmc_d['status'] ?? '', ['inherit', 'private'], true) ? $wpmc_d['status'] : 'inherit';
                $wpdb->update($wpdb->posts, ['post_status' => $wpmc_old], ['ID' => $wpmc_id, 'post_status' => 'cvmc_quarantine']);
                clean_post_cache($wpmc_id);
            }
        }
        $wpdb->update($wpmc_qt, ['status' => $wpmc_remove_q ? 'purged' : 'restored'], ['id' => (int) $wpmc_r->id]);
    }
}
// Anything still in that status (without a record) goes back to the Media Library.
foreach ($wpdb->get_col($wpdb->prepare('SELECT ID FROM %i WHERE post_type=%s AND post_status=%s', $wpdb->posts, 'attachment', 'cvmc_quarantine')) as $wpmc_id) {
    $wpdb->update($wpdb->posts, ['post_status' => 'inherit'], ['ID' => (int) $wpmc_id]);
    clean_post_cache((int) $wpmc_id);
}

if ($wpmc_dir && is_dir($wpmc_dir) && defined('WPMC_REMOVE_QUARANTINE_ON_UNINSTALL') && WPMC_REMOVE_QUARANTINE_ON_UNINSTALL) {
    $wpmc_it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($wpmc_dir, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($wpmc_it as $wpmc_f) {
        if ($wpmc_f->isLink() || $wpmc_f->isFile()) wp_delete_file($wpmc_f->getPathname());
        elseif ($wpmc_f->isDir()) $wpmc_fs->rmdir($wpmc_f->getPathname());
    }
    $wpmc_fs->rmdir($wpmc_dir);
    delete_option('wpmc_qtoken');
}

// WebP copies made by this plugin, and the rule that serves them.
$wpmc_up = wp_get_upload_dir();
if (!empty($wpmc_up['basedir'])) {
    $wpmc_base = rtrim(wp_normalize_path(realpath($wpmc_up['basedir']) ?: $wpmc_up['basedir']), '/');
    $wpmc_wt = $wpdb->prefix . 'wpmc_webp';
    if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpmc_wt)) === $wpmc_wt) {
        foreach ($wpdb->get_col($wpdb->prepare("SELECT path FROM %i WHERE status='ok'", $wpmc_wt)) as $wpmc_p) {
            if (strpos($wpmc_p, '..') !== false) continue;
            $wpmc_f = $wpmc_base . '/' . $wpmc_p . '.webp';
            if (is_file($wpmc_f) && !is_link($wpmc_f)) wp_delete_file($wpmc_f);
        }
        if ($wpdb->get_var($wpdb->prepare('SHOW COLUMNS FROM %i LIKE %s', $wpmc_wt, 'avif_status'))) {
            foreach ($wpdb->get_col($wpdb->prepare("SELECT path FROM %i WHERE avif_status='ok'", $wpmc_wt)) as $wpmc_p) {
                if (strpos($wpmc_p, '..') !== false) continue;
                $wpmc_f = $wpmc_base . '/' . $wpmc_p . '.avif';
                if (is_file($wpmc_f) && !is_link($wpmc_f)) wp_delete_file($wpmc_f);
            }
        }
    }
    if (file_exists($wpmc_base . '/.htaccess')) {
        require_once ABSPATH . 'wp-admin/includes/misc.php';
        insert_with_markers($wpmc_base . '/.htaccess', 'WP-Media Cleanup WebP', []);
    }
}
foreach (['files', 'edges', 'scanfiles', 'refs', 'webp'] as $wpmc_t) $wpdb->query($wpdb->prepare('DROP TABLE IF EXISTS %i', $wpdb->prefix . 'wpmc_' . $wpmc_t));
// The quarantine table is the only record of where quarantined files belong: drop it only together with them.
// The same goes for the table of compressed images: their originals (backups) live in the quarantine folder.
if (!$wpmc_dir || !is_dir($wpmc_dir)) foreach (['quarantine', 'opt'] as $wpmc_t) $wpdb->query($wpdb->prepare('DROP TABLE IF EXISTS %i', $wpdb->prefix . 'wpmc_' . $wpmc_t));


foreach (['wpmc_job', 'wpmc_last', 'wpmc_last_audit', 'wpmc_settings', 'wpmc_db_ver', 'wpmc_webp', 'wpmc_picks', 'wpmc_opt_settings', 'wpmc_opt_queue', 'wpmc_opt_runs', 'wpmc_q_index', 'wpmc_q_hits', 'wpmc_live_seen'] as $wpmc_o) delete_option($wpmc_o);
delete_transient('wpmc_lock');
delete_transient('wpmc_qlock');
delete_transient('wpmc_webp_lock');
delete_transient('wpmc_opt_lock');
wp_clear_scheduled_hook('wpmc_opt_tick');
wp_clear_scheduled_hook('wpmc_purge_event');

// Set-up marker of the separate plugin (removed with the data, when no plugin with this checker is left).
delete_option( 'mediachecker_setup_version' );
