<?php
/**
 * Plugin Name:       Clearyvo Media Cleanup – Safely Delete Unused Images & Duplicates, Free Disk Space
 * Description:       Finds duplicate, unused and oversized images, leftover sizes and backup copies, and moves the ones the site does not need to a restorable quarantine. Media Cleanup Pro (an add-on, also included in Clearyvo Pro) adds WebP, AVIF and compression.
 * Version:           1.26.6
 * Requires at least: 6.2
 * Requires PHP:      7.4
 * Author:            Clearyvo
 * Author URI:        https://clearyvo.com/
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       clearyvo-media-cleanup
 */

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/family/loader.php';
require_once __DIR__ . '/includes/cv-bundled-modules.php';   // family 3.8.0: the checkers this plugin includes
require_once __DIR__ . '/includes/cv-ai-actions.php';         // family 3.8.0: actions for AI assistants, with undo
// Family 3.0: register this copy of the checker. Nothing is loaded here: on plugins_loaded the newest installed copy
// (this plugin's, or Site Toolkit's) starts, once. See family/class-family-copies.php.
$GLOBALS['wpsitechecker_copies']['media'][] = array(
	'version' => '1.26.6',
	'dir'     => __DIR__,
	'main'    => __FILE__,
	'in_core' => false,
	'boot'    => 'wpmc_boot',
	'files'   => array( 'includes/bootstrap.php' ),
);

/*
 * Start once all plugins are loaded. When the Site Toolkit plugin is active with this checker switched on, it has
 * started the same code already (priority 1) and this copy stays idle: settings and results are shared.
 */
add_action(
	'plugins_loaded',
	function () {
		wpsitechecker_boot_copy( 'media', __FILE__ );
		// An older copy of the checker may own the code and not know this constant: only Site Toolkit sets it.
		if ( defined( 'WPMC_IN_CORE' ) && WPMC_IN_CORE ) {
			$GLOBALS['wpsitechecker_idle'][] = 'Media Cleanup';
			if ( ! has_action( 'admin_notices', 'wpsitechecker_idle_notice' ) ) {
				add_action( 'admin_notices', 'wpsitechecker_idle_notice' );
			}
		} elseif ( ( is_admin() || wp_doing_cron() ) && '1.26.6' !== get_option( 'mediachecker_setup_version' ) ) {
			// The set-up of activation, once per site and version: WordPress runs no activation on updates, and a
			// network activation only on the main site of a multisite.
			wpmc_activate();
			update_option( 'mediachecker_setup_version', '1.26.6', true );
		}
	},
	5
);

if ( ! function_exists( 'wpsitechecker_idle_notice' ) ) {
	/**
	 * Plugins screen, once for all separate checkers: Site Toolkit already runs them.
	 */
	function wpsitechecker_idle_notice() {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen || 'plugins' !== $screen->id || ! current_user_can( 'activate_plugins' ) || empty( $GLOBALS['wpsitechecker_idle'] ) ) {
			return;
		}
		$names = array_unique( (array) $GLOBALS['wpsitechecker_idle'] );
		sort( $names );
		echo '<div class="notice notice-info"><p>' . esc_html( sprintf( 'Site Toolkit already includes and runs %s, so the separate %s idle. You can deactivate %s; settings and results are shared.', implode( ', ', $names ), count( $names ) > 1 ? 'plugins are' : 'plugin is', count( $names ) > 1 ? 'them' : 'it' ) ) . '</p></div>';
	}
}

register_activation_hook(
	__FILE__,
	function () {
		if ( function_exists( 'wpsitechecker_family_boot' ) ) {
			wpsitechecker_family_boot();
		}
		wpsitechecker_boot_copy( 'media', __FILE__ );
		wpmc_activate();
		// The same checker under its name before the rename (mediachecker, wp-mediachecker) runs the same code: switch it off.
		foreach ( array( 'mediachecker', 'wp-mediachecker' ) as $old ) {
			if ( is_plugin_active( $old . '/' . $old . '.php' ) ) {
				deactivate_plugins( $old . '/' . $old . '.php', true );
			}
		}
	}
);

register_deactivation_hook(
	__FILE__,
	function () {
		if ( method_exists( 'WPSiteChecker_Family', 'other_provider_active' ) ? WPSiteChecker_Family::other_provider_active( 'media', __FILE__ ) : ( ( defined( 'WPMC_IN_CORE' ) && WPMC_IN_CORE ) || ( class_exists( 'CVSC_Modules', false ) && method_exists( 'CVSC_Modules', 'enabled' ) && in_array( 'media', (array) CVSC_Modules::enabled(), true ) ) ) ) {
			return; // Site Toolkit keeps running this checker: nothing to clean up.
		}
		wpsitechecker_boot_copy( 'media', __FILE__ );
		wpmc_deactivate();
	}
);
