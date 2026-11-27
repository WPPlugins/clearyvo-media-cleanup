<?php
/**
 * Clearyvo Media Cleanup: the checkers it includes (family 3.8.0). Each one is the same code as its separate plugin; on
 * plugins_loaded the newest installed copy of each checker starts, once, whichever plugin ships it. Settings and
 * results are shared.
 *
 * @package clearyvo_media_cleanup
 */

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( 'WPMC_Bundled_Modules', false ) ) {

	/**
	 * The checkers included in Clearyvo Media Cleanup.
	 */
	final class WPMC_Bundled_Modules {

		/** Option: modules switched off in this plugin. */
		const OFF = 'clearyvo_bundle_clearyvo_media_cleanup_off';

		/** Option: set-up done per module version. */
		const SETUP = 'clearyvo_bundle_clearyvo_media_cleanup_setup';

		/**
		 * The modules: id => array( version, name ).
		 *
		 * @return array
		 */
		public static function modules() {
			return array(
				'pdf' => array( '0.10.7', 'PDF Cleanup', 'wppdf_boot' ),
				'space' => array( '0.8.5', 'Disk Space', 'cvds_boot' )
			);
		}

		/**
		 * Main plugin file.
		 *
		 * @return string
		 */
		public static function main() {
			return dirname( __DIR__ ) . '/clearyvo-media-cleanup.php';
		}

		/**
		 * Folder of a module.
		 *
		 * @param string $id Module id.
		 * @return string
		 */
		public static function dir( $id ) {
			return dirname( __DIR__ ) . '/modules/' . $id;
		}

		/**
		 * Modules switched off. Family 3.8.7: the options are named clearyvo_bundle_* (were cvb_*, a prefix of three
		 * letters); the old value moves over once.
		 *
		 * @return string[]
		 */
		private static function off_list() {
			$v = get_option( self::OFF, null );
			if ( null === $v ) {
				$v = get_option( 'cvb_clearyvo_media_cleanup_off', null );
				if ( null !== $v ) {
					update_option( self::OFF, $v, false );
					delete_option( 'cvb_clearyvo_media_cleanup_off' );
				}
				delete_option( 'cvb_clearyvo_media_cleanup_setup' );
			}
			return array_values( array_filter( (array) $v, 'is_string' ) );
		}

		/**
		 * Is module $id switched on here?
		 *
		 * @param string $id Module id.
		 * @return bool
		 */
		public static function is_on( $id ) {
			return isset( self::modules()[ $id ] ) && ! in_array( $id, self::off_list(), true );
		}

		/**
		 * Calls a set-up or clean-up callable of a module when its code is loaded.
		 *
		 * @param callable $cb Callable.
		 */
		private static function call( $cb ) {
			if ( is_callable( $cb ) ) {
				call_user_func( $cb );
			}
		}

		/**
		 * Set-up of a module (scheduled events, tables): idempotent.
		 *
		 * @param string $id Module id.
		 */
		public static function activate_module( $id ) {
			switch ( $id ) {

			}
		}

		/**
		 * Clean-up of a module when no other plugin keeps running it (settings and results stay until uninstall).
		 *
		 * @param string $id Module id.
		 */
		public static function deactivate_module( $id ) {
			switch ( $id ) {
				case 'pdf':
					if ( class_exists( 'WPPDF_Clean', false ) ) { wp_clear_scheduled_hook( WPPDF_Clean::CRON ); }
					break;
			}
		}

		/**
		 * Another active plugin runs module $id.
		 *
		 * @param string $id Module id.
		 * @return bool
		 */
		private static function elsewhere( $id ) {
			return method_exists( 'WPSiteChecker_Family', 'other_provider_active' ) && WPSiteChecker_Family::other_provider_active( $id, self::main() );
		}

		/**
		 * Switches module $id on or off here (the Plugins screen links, the hub's Modules screen).
		 *
		 * @param string $id Module id.
		 * @param bool   $on On.
		 * @return bool
		 */
		public static function set( $id, $on ) {
			if ( ! isset( self::modules()[ $id ] ) ) {
				return false;
			}
			$off = array_values( array_diff( self::off_list(), array( $id ) ) );
			if ( ! $on ) {
				$off[] = $id;
			}
			update_option( self::OFF, $off, false );
			if ( ! $on && ! self::elsewhere( $id ) ) {
				self::deactivate_module( $id );
			}
			if ( $on ) {
				delete_option( self::SETUP );   // set up on the next admin request, once its code is loaded
			}
			return true;
		}

		/**
		 * Registers the copies and this plugin as provider of the modules (once per request).
		 */
		public static function register() {
			static $done = false;
			if ( $done ) {
				return;
			}
			$done = true;
			foreach ( self::modules() as $id => $m ) {
				$GLOBALS['wpsitechecker_copies'][ $id ][] = array(
					'version' => $m[0],
					'dir'     => self::dir( $id ),
					'main'    => self::dir( $id ) . '/module.php',
					'in_core' => true,
					'boot'    => $m[2],
					'files'   => array( 'includes/bootstrap.php' ),
				);
			}
			$GLOBALS['wpsitechecker_providers']['clearyvo-media-cleanup'] = array(
				'name'    => 'Clearyvo Media Cleanup',
				'file'    => self::main(),
				'version' => '1.26.6',
				'modules' => array_keys( self::modules() ),
				'is_on'   => array( __CLASS__, 'is_on' ),
				'set'     => array( __CLASS__, 'set' ),
			);
			add_filter( 'wpsitechecker_copy_enabled', array( __CLASS__, 'copy_enabled' ), 10, 3 );
			add_action( 'plugins_loaded', array( __CLASS__, 'boot' ), 5 );
			register_activation_hook( self::main(), array( __CLASS__, 'on_activate' ) );
			register_deactivation_hook( self::main(), array( __CLASS__, 'on_deactivate' ) );
			add_filter( 'plugin_row_meta', array( __CLASS__, 'row_meta' ), 10, 2 );
			add_action( 'admin_post_clearyvo_media_cleanup_module', array( __CLASS__, 'handle' ) );
		}

		/**
		 * A module switched off here: this plugin's copy does not run (another plugin's copy still may).
		 *
		 * @param bool   $on   May run.
		 * @param string $id   Module id.
		 * @param array  $copy Copy.
		 * @return bool
		 */
		public static function copy_enabled( $on, $id, $copy ) {
			if ( $on && isset( self::modules()[ $id ] ) && ! self::is_on( $id ) && 0 === strpos( wp_normalize_path( (string) $copy['dir'] ), wp_normalize_path( dirname( __DIR__ ) . '/modules/' ) ) ) {
				return false;
			}
			return $on;
		}

		/**
		 * Starts the modules; sets each one up once per site and module version (WordPress runs no activation on
		 * updates, and a network activation only on the main site of a multisite).
		 */
		public static function boot() {
			foreach ( array_keys( self::modules() ) as $id ) {
				if ( self::is_on( $id ) ) {
					wpsitechecker_boot_copy( $id, self::dir( $id ) . '/module.php' );
				}
			}
			if ( ! is_admin() && ! wp_doing_cron() ) {
				return;
			}
			$done = (array) get_option( self::SETUP, array() );
			$now  = array();
			foreach ( self::modules() as $id => $m ) {
				$now[ $id ] = $m[0];
				if ( self::is_on( $id ) && ( $done[ $id ] ?? '' ) !== $m[0] ) {
					self::activate_module( $id );
				}
			}
			if ( $now !== $done ) {
				update_option( self::SETUP, $now, false );
			}
		}

		/** Activation: the modules are set up on the next admin request, once their code is loaded. */
		public static function on_activate() {
			delete_option( self::SETUP );
		}

		/** Deactivation: clean up each module no other active plugin runs. */
		public static function on_deactivate() {
			foreach ( array_keys( self::modules() ) as $id ) {
				if ( ! self::elsewhere( $id ) ) {
					self::deactivate_module( $id );
				}
			}
			delete_option( self::SETUP );
		}

		/**
		 * Plugins screen: the included checkers under this plugin's row, each with Turn off / Turn on.
		 *
		 * @param array  $meta Row meta.
		 * @param string $file Plugin file.
		 * @return array
		 */
		public static function row_meta( $meta, $file ) {
			if ( plugin_basename( self::main() ) !== $file || ! current_user_can( 'manage_options' ) ) {
				return $meta;
			}
			$items = array();
			foreach ( self::modules() as $id => $m ) {
				$on      = self::is_on( $id );
				$url     = wp_nonce_url( admin_url( 'admin-post.php?action=clearyvo_media_cleanup_module&module=' . $id . '&on=' . ( $on ? '0' : '1' ) ), 'clearyvo_media_cleanup_module_' . $id );
				$items[] = esc_html( $m[1] ) . ( $on ? '' : ' (off)' ) . ' <a href="' . esc_url( $url ) . '">' . esc_html( $on ? 'Turn off' : 'Turn on' ) . '</a>';
			}
			$meta[] = 'Includes: ' . implode( ' · ', $items );
			return $meta;
		}

		/** Turn off / Turn on link. */
		public static function handle() {
			$id = isset( $_GET['module'] ) ? sanitize_key( wp_unslash( $_GET['module'] ) ) : '';
			check_admin_referer( 'clearyvo_media_cleanup_module_' . $id );
			if ( ! current_user_can( 'manage_options' ) ) {
				wp_die( esc_html( 'You are not allowed to do this.' ) );
			}
			self::set( $id, ! empty( $_GET['on'] ) );
			wp_safe_redirect( self_admin_url( 'plugins.php' ) );
			exit;
		}
	}
}

WPMC_Bundled_Modules::register();
