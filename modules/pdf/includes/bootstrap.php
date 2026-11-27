<?php
/**
 * Shared start of PDF Cleanup: used by the separate plugin PDF Cleanup and by the Site Toolkit module.
 * Whoever calls it first owns the code; a second call does nothing.
 */
if (!defined('ABSPATH')) { exit; }

if (!function_exists('wppdf_boot')) {
    /**
     * @param string $base_file Main file (plugin main file or module.php); assets are found next to it.
     * @param bool   $in_core   Loaded as a Site Toolkit module.
     */
    function wppdf_boot($base_file, $in_core = false) {
        list( $base_file, $in_core ) = wpsitechecker_boot_base( dirname( __DIR__ ), $base_file, $in_core );   // always this copy's own files
        if (defined('WPPDF_VERSION')) { return; }
        define('WPPDF_VERSION', '0.10.7');
        define('WPPDF_FILE', $base_file);
        define('WPPDF_URL', plugin_dir_url($base_file));
        define('WPPDF_IN_CORE', (bool) $in_core);
        require_once __DIR__ . '/class-wppdf-scan.php';
        require_once __DIR__ . '/class-wppdf-clean.php';
        require_once __DIR__ . '/class-wppdf-admin.php';
        WPPDF_Clean::init();   // also outside the admin: the daily purge of the quarantine runs from WP-Cron
        if (is_admin()) {
            WPPDF_Admin::init();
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
