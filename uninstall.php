<?php
/**
 * Uninstall Clearyvo Media Cleanup. Its data is shared with every other installed plugin that ships the same checker (Site Toolkit,
 * Clearyvo Pro, this plugin under an earlier folder name): it is removed only when this is the last of them.
 * On multisite every site is cleaned.
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;
defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/family/uninstall-helper.php';

wpsitechecker_uninstall_family_options( __DIR__ );   // the shared CSV separator, when this is the last Clearyvo plugin

if ( wpsitechecker_uninstall_providers( __DIR__, 'media' ) ) {
	return; // Another installed plugin ships this checker and keeps using its data.
}

wpsitechecker_uninstall_each_site(
	function () {
		require __DIR__ . '/uninstall-data.php';
	}
);
