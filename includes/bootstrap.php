<?php
/**
 * Shared start of Media Cleanup: used by the separate plugin Media Cleanup and by the Site Toolkit module.
 * Whoever calls it first owns the code; a second call does nothing.
 *
 * The Pro parts (picture groups, selection across pages and whole-list moves, families, WebP/AVIF, compression, reports) are not in this folder: Clearyvo Pro
 * supplies them through the 'wpmc_part_file' filter and switches the edition to Pro.
 */
if (!defined('ABSPATH')) exit;

if (!function_exists('wpmc_boot')) {
    /**
     * @param string $base_file Main file (plugin main file or module.php); assets are found next to it.
     * @param bool   $in_core   Loaded as a Site Toolkit module.
     */
    function wpmc_boot($base_file, $in_core = false) {
        list( $base_file, $in_core ) = wpsitechecker_boot_base( dirname( __DIR__ ), $base_file, $in_core );   // always this copy's own files
        if (defined('WPMC_VERSION')) return;
        define('WPMC_VERSION', '1.26.6');
        define('WPMC_FILE', $base_file);
        define('WPMC_IN_CORE', (bool) $in_core);
        foreach (['db', 'edition', 'images', 'scan', 'rules', 'quarantine', 'unused', 'live', 'bulk', 'optimize', 'compress', 'admin', 'admin-opt', 'admin-plus', 'admin-pro', 'abilities'] as $wpmc_part) {
            $wpmc_file = (string) apply_filters('wpmc_part_file', __DIR__ . '/class-wpmc-' . $wpmc_part . '.php', $wpmc_part);
            if (is_file($wpmc_file)) require_once $wpmc_file;
        }
        add_action('wpmc_purge_event', ['WPMC_Quarantine', 'purge_expired']);
        if (class_exists('WPMC_Optimize', false) && class_exists('WPMC_Compress', false)) {   // with Clearyvo Pro
            add_action('wpmc_purge_event', ['WPMC_Compress', 'purge_expired']);
            WPMC_Optimize::init();
            WPMC_Compress::init();
            add_action('admin_init', ['WPMC_Compress', 'sync_schedule']);   // the background event exists exactly while it is switched on
        }
        if (class_exists('WPMC_Bulk', false)) WPMC_Bulk::init();   // with Clearyvo Pro
        if (class_exists('WPMC_Live', false)) WPMC_Live::init();   // 1.26.3: live-page check of "Uploaded, not shown"
        WPMC_Unused::init();   // 1.24.0: unused Media Library items (post status, 404 watch of quarantined files)
        WPMC_Admin::init();
        if (class_exists('WPMC_Abilities', false)) WPMC_Abilities::init();   // WordPress 6.9+: read-only results for AI assistants and automation
    }

    /** Set-up when the plugin or the module is switched on. */
    function wpmc_activate() {
        WPMC_DB::install();
        if (class_exists('WPMC_Optimize', false) && WPMC_Optimize::settings()['delivery']) {   // copies are still there: drop the outdated ones, then serve them again
            WPMC_Optimize::prune_stale();
            WPMC_Optimize::set_delivery(true);
        }
        if (!wp_next_scheduled('wpmc_purge_event')) {
            wp_schedule_event(time() + HOUR_IN_SECONDS, 'daily', 'wpmc_purge_event');
        }
    }

    /** Clean-up when the plugin or the module is switched off. */
    function wpmc_deactivate() {
        wp_clear_scheduled_hook('wpmc_purge_event');
        if (class_exists('WPMC_Compress', false)) wp_clear_scheduled_hook(WPMC_Compress::TICK);
        if (class_exists('WPMC_Optimize', false)) {
            // Stop serving WebP/AVIF while the checker is off (it could not keep the copies up to date); the setting is kept.
            $wpmc_was = WPMC_Optimize::settings()['delivery'];
            WPMC_Optimize::set_delivery(false);
            if ($wpmc_was) WPMC_Optimize::save_setting('delivery', true);
        }
    }
}

if ( ! function_exists( 'wpsitechecker_boot_base' ) ) {
	/**
	 * Every copy of a checker (the separate plugin, the Site Toolkit module, an older or newer version) has the same
	 * boot function name, and the copy that is loaded first defines it. These two helpers make sure the files that
	 * start always belong to the copy that owns the boot function, so code of two versions is never mixed.
	 *
	 * @param string $own       Root folder of the copy (the folder with includes/).
	 * @param string $base_file Main file the caller passed.
	 * @param bool   $in_core   Mode the caller passed.
	 * @return array [main file of that copy, loaded as a Site Toolkit module]
	 */
	function wpsitechecker_boot_base( $own, $base_file, $in_core ) {
		if ( '' === $own || wp_normalize_path( dirname( $base_file ) ) === wp_normalize_path( $own ) ) {
			return array( $base_file, $in_core );
		}
		if ( is_file( $own . '/module.php' ) ) {
			return array( $own . '/module.php', true );
		}
		$main = $own . '/' . basename( $own ) . '.php';
		if ( ! is_file( $main ) ) {
			foreach ( (array) glob( $own . '/*.php' ) as $f ) {
				if ( preg_match( '/^\s*\*?\s*Plugin Name:/mi', (string) file_get_contents( $f, false, null, 0, 4096 ) ) ) {
					$main = $f;
					break;
				}
			}
		}
		return array( $main, false );
	}

	/**
	 * Arguments for a checker's boot function: the main file and mode of the copy that defined it.
	 *
	 * @param string $fn        Boot function name.
	 * @param string $base_file Main file of the caller.
	 * @param bool   $in_core   Mode of the caller.
	 * @return array
	 */
	function wpsitechecker_boot_args( $fn, $base_file, $in_core ) {
		$own = '';
		if ( function_exists( $fn ) ) {
			$r   = new ReflectionFunction( $fn );
			$own = untrailingslashit( plugin_dir_path( dirname( (string) $r->getFileName() ) ) );   // the plugin folder (<plugin>/includes/bootstrap.php)
		}
		return wpsitechecker_boot_base( $own, $base_file, $in_core );
	}
}
