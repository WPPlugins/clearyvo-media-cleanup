<?php
/**
 * Uninstall Media Cleanup. The Site Toolkit plugin keeps using the same data for this checker, so nothing is removed
 * while it is installed.
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

// The same data is used by the Site Toolkit plugin and by this checker under its earlier folder name ("wp-...").
foreach ( array( 'clearyvo-site-toolkit/clearyvo-site-toolkit.php', 'sitechecker/sitechecker.php', 'wp-sitechecker/wp-sitechecker.php', 'mediachecker/mediachecker.php', 'wp-mediachecker/wp-mediachecker.php' ) as $wpmc_other ) {
	if ( is_file( WP_PLUGIN_DIR . '/' . $wpmc_other ) ) {
		return;
	}
}
delete_option( 'mediachecker_setup_version' );
if ( is_file( __DIR__ . '/uninstall-data.php' ) ) {
	require __DIR__ . '/uninstall-data.php';
}
