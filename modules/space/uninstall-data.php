<?php
if (!defined('ABSPATH')) exit;
// Runs when the plugin is deleted from the Plugins screen: removes its settings, results and working folder.
if (!defined('WP_UNINSTALL_PLUGIN')) exit;
require_once ABSPATH . 'wp-admin/includes/class-wp-filesystem-base.php';
require_once ABSPATH . 'wp-admin/includes/class-wp-filesystem-direct.php';
$cvds_token = get_site_option('wsc_dir_token');   // up to 0.8.3: token of the working folder
foreach (['cvds_scan', 'cvds_result', 'cvds_db', 'cvds_history', 'wsc_scan', 'wsc_result', 'wsc_db', 'wsc_history', 'wsc_quota_gb'] as $cvds_o) { delete_option($cvds_o); delete_site_option($cvds_o); }
if (is_string($cvds_token) && preg_match('/^[a-z0-9]{16}$/', $cvds_token)) {
    $cvds_dir = WP_CONTENT_DIR . '/spacechecker-private-' . $cvds_token;
    if (is_dir($cvds_dir)) {
        foreach (scandir($cvds_dir) ?: [] as $cvds_f) {
            if ($cvds_f === '.' || $cvds_f === '..') continue;
            $cvds_p = $cvds_dir . '/' . $cvds_f;
            if (is_file($cvds_p) || is_link($cvds_p)) wp_delete_file($cvds_p);
        }
        (new WP_Filesystem_Direct(null))->rmdir($cvds_dir);
    }
}
delete_site_option('wsc_dir_token');
// 0.8.4: the folder queue of a running scan (options cvds_q_0, cvds_q_1 …) and its lock.
global $wpdb;
// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- one-time removal of our own options.
$wpdb->query($wpdb->prepare("DELETE FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like('cvds_q_') . '%'));
if (is_multisite()) {
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- one-time removal of our own network options.
    $wpdb->query($wpdb->prepare("DELETE FROM {$wpdb->sitemeta} WHERE meta_key LIKE %s", $wpdb->esc_like('cvds_q_') . '%'));
}
delete_option('wpsitechecker_lock_cvds_scan');

// Set-up marker of the separate plugin (removed with the data, when no plugin with this checker is left).
delete_option( 'cvds_setup_version' );
delete_option( 'spacechecker_setup_version' );   // up to 0.8.3
