<?php
if (!defined('ABSPATH')) exit;
if (!defined('WP_UNINSTALL_PLUGIN')) { exit; }
// Files still in the quarantine are deleted for good together with their (trashed) Media Library items.
require_once __DIR__ . '/includes/class-wppdf-scan.php';
require_once __DIR__ . '/includes/class-wppdf-clean.php';
WPPDF_Clean::purge_expired(true);
$wppdf_dir = WPPDF_Clean::dir();
if (is_dir($wppdf_dir)) {
    require_once ABSPATH . 'wp-admin/includes/class-wp-filesystem-base.php';
    require_once ABSPATH . 'wp-admin/includes/class-wp-filesystem-direct.php';
    if (!defined('FS_CHMOD_DIR')) { define('FS_CHMOD_DIR', (fileperms(ABSPATH) & 0777 | 0755)); }
    if (!defined('FS_CHMOD_FILE')) { define('FS_CHMOD_FILE', (fileperms(ABSPATH . 'index.php') & 0777 | 0644)); }
    (new WP_Filesystem_Direct(null))->delete($wppdf_dir, true, 'd');
}
wp_clear_scheduled_hook(WPPDF_Clean::CRON);
foreach (array('wppdf_state', 'wppdf_work', 'wppdf_result', WPPDF_Clean::OPT, WPPDF_Clean::TOKEN) as $wppdf_o) {
    delete_option($wppdf_o);
    delete_site_option($wppdf_o);
}
delete_transient('wppdf_lock');

// Set-up marker of the separate plugin (removed with the data, when no plugin with this checker is left).
delete_option( 'wppdf_setup_version' );
delete_option( 'pdfchecker_setup_version' );   // up to 0.10.3
