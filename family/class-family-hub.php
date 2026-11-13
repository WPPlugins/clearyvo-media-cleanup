<?php
/**
 * Clearyvo family 3.5: the engine the hubs share (Site Toolkit for the site checkers, Store Toolkit for the WooCommerce
 * checkers, and Clearyvo Pro's "install it again" notice): where each checker of the catalog stands on this site, the
 * one-click install and activation of the free Clearyvo plugins from WordPress.org, and the pieces of the hubs'
 * checker screens (status pills, buttons, the grouped table). Moved here from Site Toolkit 1.0 (CVSC_Hub_Installer and
 * the generic parts of CVSC_Hub / CVSC_Hub_Screen), so both hubs use one copy: the newest family copy.
 *
 * Inert until a hub calls enable(): only then are the AJAX endpoints registered. The separate checker plugins ship this
 * file with the rest of the family but never enable it.
 *
 * Nothing is ever installed without a click: every request comes from a button an administrator pressed (one request
 * per plugin; "Install all" sends them one after the other). The checks are the ones of WordPress's own plugin
 * installer: nonce, install_plugins / activate_plugins (manage_network_plugins in the network admin), file
 * modifications allowed (DISALLOW_FILE_MODS), only the plugin folders of the Clearyvo catalog (free plugins: checkers
 * and hubs), the package from the WordPress.org Plugins API (plugins_api) installed by WordPress's Plugin_Upgrader.
 *
 * WordPress.org is asked whether each checker of a hub that is not installed exists there when an administrator who
 * may install plugins opens that hub's screens (in the background, cached for 12 hours), and when Install is clicked.
 * A checker that is not on WordPress.org yet is shown as "Coming soon to WordPress.org": not an error.
 *
 * Filter wpsitechecker_install_package ($package, $folder, $id): false for "not available", or a package URL on
 * downloads.wordpress.org; anything else is ignored and the package comes from the WordPress.org Plugins API.
 *
 * @package Clearyvo\Family
 */

defined( 'ABSPATH' ) || exit;

/**
 * Shared hub engine.
 */
final class WPSiteChecker_Family_Hub {

	const NONCE     = 'cvsc_hub_install';
	const CACHE     = 'cvsc_hub_wporg';
	const CACHE_TTL = 12 * HOUR_IN_SECONDS;
	const ERROR_TTL = HOUR_IN_SECONDS;

	/** @var bool AJAX endpoints registered. */
	private static $on = false;

	/** @var array|null Plugins by folder (request cache). */
	private static $plugins = null;

	/** @var int Unique ids of batch blocks. */
	private static $uid = 0;

	/**
	 * Register the AJAX endpoints (a hub or Clearyvo Pro calls this once; repeated calls do nothing).
	 */
	public static function enable() {
		if ( self::$on ) {
			return;
		}
		self::$on = true;
		add_action( 'wp_ajax_cvsc_hub_install', array( __CLASS__, 'ajax_install' ) );
		add_action( 'wp_ajax_cvsc_hub_availability', array( __CLASS__, 'ajax_availability' ) );
	}

	/**
	 * Has a hub enabled the endpoints?
	 *
	 * @return bool
	 */
	public static function enabled() {
		return self::$on;
	}

	// ---- the catalog, as the hubs see it ---------------------------------------------------------------------------

	/**
	 * Checkers of one hub that come as a plugin of their own (catalog order).
	 *
	 * @param string $hub Hub key (site | woo).
	 * @return array id => catalog entry
	 */
	public static function checkers( $hub = 'site' ) {
		return array_filter(
			WPSiteChecker_Family::hub_checkers( $hub ),
			function ( $c ) {
				return ! empty( $c['folder'] );
			}
		);
	}

	/**
	 * Every free Clearyvo plugin the installer may install: the checkers of every hub and the hub plugins themselves
	 * (Site Toolkit, Store Toolkit). Never a paid plugin (Clearyvo Pro, the Pro add-ons) and never a retired entry.
	 *
	 * @return array id => catalog entry
	 */
	public static function installable() {
		$out = array();
		foreach ( WPSiteChecker_Family::catalog() as $id => $c ) {
			if ( empty( $c['folder'] ) || ! empty( $c['retired'] ) || ! empty( $c['addon'] ) || ( isset( $c['pro'] ) && true === $c['pro'] ) ) {
				continue;
			}
			if ( '' === $c['group'] && empty( $c['core'] ) ) {
				continue;
			}
			$out[ $id ] = $c;
		}
		return $out;
	}

	/**
	 * Catalog id of a plugin folder (current folder name), or ''.
	 *
	 * @param string $folder Folder.
	 * @return string
	 */
	public static function id_of_folder( $folder ) {
		foreach ( self::installable() as $id => $c ) {
			if ( $c['folder'] === $folder ) {
				return $id;
			}
		}
		return '';
	}

	/**
	 * Installed plugins by folder.
	 *
	 * @param bool $fresh Read again (after an install).
	 * @return array folder => plugin file
	 */
	public static function plugin_files( $fresh = false ) {
		if ( null === self::$plugins || $fresh ) {
			if ( ! function_exists( 'get_plugins' ) ) {
				require_once ABSPATH . 'wp-admin/includes/plugin.php';
			}
			if ( $fresh ) {
				wp_clean_plugins_cache( false );
			}
			self::$plugins = array();
			foreach ( array_keys( get_plugins() ) as $file ) {
				$dir = dirname( $file );
				if ( '.' === $dir ) {
					continue;
				}
				// The main file named after the folder wins over other PHP files with a plugin header in the same folder.
				if ( ! isset( self::$plugins[ $dir ] ) || $file === $dir . '/' . $dir . '.php' ) {
					self::$plugins[ $dir ] = $file;
				}
			}
		}
		return self::$plugins;
	}

	/**
	 * Installed plugin file of a catalog entry: its current folder first, then earlier folder names; ''.
	 *
	 * @param string $id    Catalog id.
	 * @param bool   $fresh Read the plugin list again.
	 * @return string
	 */
	public static function plugin_file( $id, $fresh = false ) {
		$cat = WPSiteChecker_Family::catalog();
		if ( empty( $cat[ $id ]['folder'] ) ) {
			return '';
		}
		$by = self::plugin_files( $fresh );
		foreach ( array_merge( array( $cat[ $id ]['folder'] ), (array) ( isset( $cat[ $id ]['alt'] ) ? $cat[ $id ]['alt'] : array() ) ) as $f ) {
			if ( is_string( $f ) && isset( $by[ $f ] ) ) {
				return $by[ $f ];
			}
		}
		return '';
	}

	/**
	 * Is a plugin active here (in the network admin: network-wide)?
	 *
	 * @param string $file Plugin file.
	 * @return bool
	 */
	public static function plugin_active( $file ) {
		if ( '' === $file ) {
			return false;
		}
		if ( ! function_exists( 'is_plugin_active' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		return is_network_admin() ? is_plugin_active_for_network( $file ) : is_plugin_active( $file );
	}

	/**
	 * Where a checker (or a hub plugin) stands on this site.
	 *
	 * state: active (its code runs: separate plugin, or a provider such as Clearyvo Pro) | off (shipped by an active
	 * provider, switched off there) | inactive (separate plugin installed, not active) | missing (not installed) |
	 * needs (a requirement such as WooCommerce is missing).
	 *
	 * @param string $id Catalog id.
	 * @return array{state:string, file:string, provider:string, provider_key:string, url:string, hub:string}
	 */
	public static function state( $id ) {
		$cat    = WPSiteChecker_Family::catalog();
		$c      = $cat[ $id ];
		$module = isset( $c['module'] ) ? (string) $c['module'] : '';
		$file   = self::plugin_file( $id );
		$pkey   = '' !== $module ? WPSiteChecker_Family::provider_of( $module ) : '';
		$provs  = WPSiteChecker_Family::providers();
		$out    = array(
			'state'        => 'missing',
			'file'         => $file,
			'provider'     => '' !== $pkey ? $provs[ $pkey ]['name'] : '',
			'provider_key' => $pkey,
			'url'          => '',
			'hub'          => WPSiteChecker_Family::hub_of( $id ),
		);
		if ( ! WPSiteChecker_Family_Health::requirements_met( $id ) ) {
			$out['state'] = 'needs';
			return $out;
		}
		if ( ! empty( $c['core'] ) ) {
			// A hub plugin: active when its plugin is.
			if ( '' !== $file ) {
				$out['state'] = self::plugin_active( $file ) ? 'active' : 'inactive';
				$out['url']   = 'active' === $out['state'] ? WPSiteChecker_Family::admin_url( 'admin.php?page=' . $c['page'] ) : '';
			}
			return $out;
		}
		$tools   = WPSiteChecker_Family::tools();
		$running = isset( $tools[ $id ] ) || ( '' !== $module && WPSiteChecker_Family::copy_running( $module ) );
		if ( is_network_admin() ) {
			// The network admin cannot see what runs on each site: network-wide activation is what it manages.
			$running = self::plugin_active( $file );
		}
		if ( $running ) {
			$out['state'] = 'active';
			$out['url']   = WPSiteChecker_Family::admin_url( ! empty( $tools[ $id ]['url'] ) ? (string) $tools[ $id ]['url'] : 'admin.php?page=' . $c['page'] );
			if ( '' !== $file && self::plugin_active( $file ) ) {
				$out['provider'] = '';   // its own plugin runs it
			}
			return $out;
		}
		if ( '' !== $pkey ) {
			$out['state'] = 'off';
			return $out;
		}
		if ( '' !== $file ) {
			$out['state'] = self::plugin_active( $file ) ? 'active' : 'inactive';
			if ( 'active' === $out['state'] ) {
				// An older separate plugin (family 2.x) that registers neither a copy nor a tool: its catalog page.
				$out['url'] = WPSiteChecker_Family::admin_url( 'admin.php?page=' . $c['page'] );
			}
		}
		return $out;
	}

	// ---- installer -------------------------------------------------------------------------------------------------

	/**
	 * May the current user install plugins here (capability and DISALLOW_FILE_MODS)?
	 *
	 * @return bool
	 */
	public static function can_install() {
		return current_user_can( 'install_plugins' ) && wp_is_file_mod_allowed( 'cvsc_hub_install' );
	}

	/**
	 * May the current user activate plugins here?
	 *
	 * @param bool $network Network-wide.
	 * @return bool
	 */
	public static function can_activate( $network = false ) {
		return $network ? current_user_can( 'manage_network_plugins' ) : current_user_can( 'activate_plugins' );
	}

	/**
	 * WordPress.org page of a plugin folder.
	 *
	 * @param string $folder Folder (= WordPress.org slug).
	 * @return string
	 */
	public static function wporg_url( $folder ) {
		return 'https://wordpress.org/plugins/' . rawurlencode( $folder ) . '/';
	}

	/**
	 * Cached availability on WordPress.org: folder => available|missing|unknown (shared by the hubs).
	 *
	 * @return array
	 */
	public static function cached() {
		$c = get_site_transient( self::CACHE );
		return is_array( $c ) && isset( $c['slugs'] ) && is_array( $c['slugs'] ) ? $c['slugs'] : array();
	}

	/**
	 * The package filter (null = ask WordPress.org).
	 *
	 * @param string $folder Folder.
	 * @return string|false|null
	 */
	private static function package_filter( $folder ) {
		$p = apply_filters( 'wpsitechecker_install_package', null, $folder, self::id_of_folder( $folder ) );
		if ( false === $p ) {
			return false;
		}
		// Only WordPress.org packages are ever installed (family 3.6.1).
		if ( is_string( $p ) && 0 === strpos( $p, 'https://downloads.wordpress.org/plugin/' ) ) {
			return $p;
		}
		return null;
	}

	/**
	 * Shorter timeout for the Plugins API while the hub asks.
	 *
	 * @param array  $args HTTP args.
	 * @param string $url  URL.
	 * @return array
	 */
	public static function short_timeout( $args, $url ) {
		if ( is_string( $url ) && false !== strpos( $url, 'api.wordpress.org/plugins/' ) ) {
			$args['timeout'] = 8;
		}
		return $args;
	}

	/**
	 * Where to install a plugin from.
	 *
	 * @param string $folder Folder.
	 * @return string|WP_Error Package, or WP_Error cvsc_coming (not on WordPress.org) / another code (no answer).
	 */
	public static function package( $folder ) {
		$p = self::package_filter( $folder );
		if ( false === $p ) {
			return new WP_Error( 'cvsc_coming', 'not available' );
		}
		if ( null !== $p ) {
			return $p;
		}
		if ( ! function_exists( 'plugins_api' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin-install.php';
		}
		add_filter( 'http_request_args', array( __CLASS__, 'short_timeout' ), 10, 2 );
		$info = plugins_api(
			'plugin_information',
			array(
				'slug'   => $folder,
				'fields' => array(
					'sections'          => false,
					'short_description' => false,
					'description'       => false,
					'reviews'           => false,
					'banners'           => false,
					'icons'             => false,
					'screenshots'       => false,
					'tags'              => false,
					'versions'          => false,
					'compatibility'     => false,
					'contributors'      => false,
				),
			)
		);
		remove_filter( 'http_request_args', array( __CLASS__, 'short_timeout' ), 10 );
		if ( is_wp_error( $info ) ) {
			// WordPress.org answered "not found" (no transport error data): the plugin is not in the directory (yet).
			if ( 'plugins_api_failed' === $info->get_error_code() && null === $info->get_error_data() ) {
				return new WP_Error( 'cvsc_coming', $info->get_error_message() );
			}
			return $info;
		}
		if ( ! is_object( $info ) || empty( $info->download_link ) ) {
			return new WP_Error( 'cvsc_coming', 'no download' );
		}
		return (string) $info->download_link;
	}

	/**
	 * AJAX: is each checker of a hub (POST hub) that is not installed on WordPress.org? Answers folder => state.
	 */
	public static function ajax_availability() {
		check_ajax_referer( self::NONCE );
		if ( ! self::can_install() ) {
			wp_send_json_error( array( 'message' => __( 'Sorry, you are not allowed to install plugins on this site.', 'clearyvo-media-cleanup' ) ), 403 );
		}
		$hub   = isset( $_POST['hub'] ) ? sanitize_key( wp_unslash( $_POST['hub'] ) ) : 'site';
		$hub   = isset( WPSiteChecker_Family::hubs()[ $hub ] ) ? $hub : 'site';
		$slugs = self::cached();
		$error = false;
		foreach ( self::lookup_list( $hub ) as $id => $c ) {
			if ( '' !== self::plugin_file( $id ) || ( isset( $slugs[ $c['folder'] ] ) && 'unknown' !== $slugs[ $c['folder'] ] ) ) {
				continue;
			}
			$p = self::package( $c['folder'] );
			if ( ! is_wp_error( $p ) ) {
				$slugs[ $c['folder'] ] = 'available';
			} elseif ( 'cvsc_coming' === $p->get_error_code() ) {
				$slugs[ $c['folder'] ] = 'missing';
			} else {
				$slugs[ $c['folder'] ] = 'unknown';
				$error                 = true;
			}
		}
		set_site_transient(
			self::CACHE,
			array(
				'slugs' => $slugs,
				'time'  => time(),
			),
			$error ? self::ERROR_TTL : self::CACHE_TTL
		);
		wp_send_json_success( array( 'slugs' => $slugs ) );
	}

	/**
	 * What a hub's screens look up on WordPress.org: its checkers, and the other hub plugin (the cross-link).
	 *
	 * @param string $hub Hub key.
	 * @return array id => catalog entry
	 */
	private static function lookup_list( $hub ) {
		$list  = self::checkers( $hub );
		$other = 'woo' === $hub ? 'site' : 'woo';
		$id    = WPSiteChecker_Family::hub( $other )['id'];
		$all   = self::installable();
		if ( isset( $all[ $id ] ) && WPSiteChecker_Family_Health::requirements_met( $id ) ) {
			$list[ $id ] = $all[ $id ];
		}
		return $list;
	}

	/**
	 * Remember one answer in the availability cache.
	 *
	 * @param string $folder Folder.
	 * @param string $state  available|missing.
	 */
	private static function remember( $folder, $state ) {
		$c = get_site_transient( self::CACHE );
		$c = is_array( $c ) && isset( $c['slugs'] ) ? $c : array(
			'slugs' => array(),
			'time'  => time(),
		);
		$c['slugs'][ $folder ] = $state;
		set_site_transient( self::CACHE, $c, self::CACHE_TTL );
	}

	/**
	 * Answer of one plugin.
	 *
	 * @param string $state   active|installed|coming|error.
	 * @param string $message Text.
	 */
	private static function answer( $state, $message ) {
		wp_send_json_success(
			array(
				'state'   => $state,
				'message' => wp_strip_all_tags( html_entity_decode( (string) $message, ENT_QUOTES, 'UTF-8' ) ),
			)
		);
	}

	/**
	 * AJAX: install (when needed) and activate one free Clearyvo plugin. POST folder, network (0|1).
	 */
	public static function ajax_install() {
		check_ajax_referer( self::NONCE );
		// Capability before any request data is read; the exact one (install or activate, site or network) follows below.
		if ( ! current_user_can( 'activate_plugins' ) && ! current_user_can( 'install_plugins' ) ) {
			wp_send_json_error( array( 'message' => __( 'Sorry, you are not allowed to activate plugins on this site.', 'clearyvo-media-cleanup' ) ), 403 );
		}
		$folder  = isset( $_POST['folder'] ) ? sanitize_key( wp_unslash( $_POST['folder'] ) ) : '';
		$network = ! empty( $_POST['network'] ) && is_multisite();
		$id      = self::id_of_folder( $folder );
		if ( '' === $id ) {
			wp_send_json_error( array( 'message' => __( 'Unknown checker.', 'clearyvo-media-cleanup' ) ), 400 );
		}
		$c = self::installable()[ $id ];
		if ( ! self::can_activate( $network ) ) {
			wp_send_json_error( array( 'message' => __( 'Sorry, you are not allowed to activate plugins on this site.', 'clearyvo-media-cleanup' ) ), 403 );
		}
		if ( ! WPSiteChecker_Family_Health::requirements_met( $id ) ) {
			/* translators: %s: checker name */
			self::answer( 'error', sprintf( __( '%s needs WooCommerce. Install and activate WooCommerce first.', 'clearyvo-media-cleanup' ), $c['name'] ) );
		}
		$file = self::plugin_file( $id, true );
		if ( '' === $file ) {
			if ( ! wp_is_file_mod_allowed( 'cvsc_hub_install' ) ) {
				wp_send_json_error( array( 'message' => __( 'Installing plugins is turned off on this site (DISALLOW_FILE_MODS).', 'clearyvo-media-cleanup' ) ), 403 );
			}
			if ( ! current_user_can( 'install_plugins' ) ) {
				wp_send_json_error( array( 'message' => is_multisite() ? __( 'Only a network administrator can install plugins.', 'clearyvo-media-cleanup' ) : __( 'Sorry, you are not allowed to install plugins on this site.', 'clearyvo-media-cleanup' ) ), 403 );
			}
			$package = self::package( $folder );
			if ( is_wp_error( $package ) ) {
				if ( 'cvsc_coming' === $package->get_error_code() ) {
					self::remember( $folder, 'missing' );
					/* translators: %s: checker name */
					self::answer( 'coming', sprintf( __( '%s is not on WordPress.org yet: coming soon.', 'clearyvo-media-cleanup' ), $c['name'] ) );
				}
				self::answer( 'error', __( 'Could not reach WordPress.org. Check the connection of your server or try again later.', 'clearyvo-media-cleanup' ) );
			}
			self::remember( $folder, 'available' );
			$error = self::install( $package );
			if ( '' !== $error ) {
				/* translators: 1: checker name, 2: reason */
				self::answer( 'error', sprintf( __( '%1$s could not be installed: %2$s', 'clearyvo-media-cleanup' ), $c['name'], $error ) );
			}
			$file = self::plugin_file( $id, true );
			if ( '' === $file ) {
				/* translators: %s: checker name */
				self::answer( 'error', sprintf( __( '%s was installed, but its plugin file was not found.', 'clearyvo-media-cleanup' ), $c['name'] ) );
			}
		}
		$why = self::activate( $file, $network );
		if ( true !== $why ) {
			/* translators: 1: checker name, 2: reason */
			self::answer( 'installed', sprintf( __( '%1$s is installed but not active: %2$s', 'clearyvo-media-cleanup' ), $c['name'], $why ) );
		}
		/* translators: %s: checker name */
		self::answer( 'active', sprintf( __( '%s is active.', 'clearyvo-media-cleanup' ), $c['name'] ) );
	}

	/**
	 * Install a package with WordPress's Plugin_Upgrader (what Plugins → Add New does).
	 *
	 * @param string $package URL or local zip.
	 * @return string '' or the reason it failed.
	 */
	private static function install( $package ) {
		// Plugin_Upgrader needs these admin files; outside wp-admin (AJAX) they may not be loaded yet.
		if ( ! function_exists( 'download_url' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}
		if ( ! function_exists( 'insert_with_markers' ) ) {
			require_once ABSPATH . 'wp-admin/includes/misc.php';
		}
		if ( ! class_exists( 'Plugin_Upgrader', false ) ) {
			require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';
		}
		$skin     = new WP_Ajax_Upgrader_Skin();
		$upgrader = new Plugin_Upgrader( $skin );
		$result   = $upgrader->install( $package );
		if ( is_wp_error( $result ) ) {
			return self::error_text( $result );
		}
		if ( is_wp_error( $skin->result ) ) {
			return self::error_text( $skin->result );
		}
		if ( $skin->get_errors()->has_errors() ) {
			return self::error_text( $skin->get_errors() );
		}
		if ( null === $result || false === $result ) {
			// The file system needs credentials (FTP): WordPress's own installer asks for them.
			return __( 'WordPress needs file system credentials to write to the plugins folder. Install the checker from Plugins → Add New instead.', 'clearyvo-media-cleanup' );
		}
		wp_clean_plugins_cache();
		return '';
	}

	/**
	 * Readable reason of an installer error.
	 *
	 * @param WP_Error $e Error.
	 * @return string
	 */
	private static function error_text( WP_Error $e ) {
		switch ( $e->get_error_code() ) {
			case 'folder_exists':
				return __( 'a folder with this name is already in the plugins folder. Delete or rename it and try again.', 'clearyvo-media-cleanup' );
			case 'download_failed':
				return __( 'the download from WordPress.org failed. Try again later.', 'clearyvo-media-cleanup' );
			case 'incompatible_archive':
			case 'incompatible_archive_no_plugins':
				return __( 'the downloaded file is not a valid plugin.', 'clearyvo-media-cleanup' );
		}
		return wp_strip_all_tags( $e->get_error_message() );
	}

	/**
	 * Activate an installed plugin (its activation hook runs as with Plugins → Activate).
	 *
	 * @param string $file    Plugin file.
	 * @param bool   $network Network-wide.
	 * @return true|string True or the reason.
	 */
	private static function activate( $file, $network ) {
		if ( ! function_exists( 'activate_plugin' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		if ( $network ? is_plugin_active_for_network( $file ) : is_plugin_active( $file ) ) {
			return true;
		}
		if ( ! $network && ! current_user_can( 'activate_plugin', $file ) ) {
			return __( 'you are not allowed to activate it.', 'clearyvo-media-cleanup' );
		}
		ob_start();
		$r = activate_plugin( $file, '', $network );
		ob_end_clean();
		if ( is_wp_error( $r ) ) {
			return wp_strip_all_tags( $r->get_error_message() );
		}
		return true;
	}

	/**
	 * Data for hub.js.
	 *
	 * @param string $hub Hub key whose checkers are looked up on WordPress.org in the background.
	 * @return array
	 */
	public static function script_data( $hub = 'site' ) {
		$avail = self::cached();
		$check = false;
		if ( self::can_install() ) {
			foreach ( self::lookup_list( $hub ) as $id => $c ) {
				if ( '' === self::plugin_file( $id ) && ( ! isset( $avail[ $c['folder'] ] ) || 'unknown' === $avail[ $c['folder'] ] ) ) {
					$check = true;
					break;
				}
			}
		}
		return array(
			'ajaxUrl' => admin_url( 'admin-ajax.php' ),
			'nonce'   => wp_create_nonce( self::NONCE ),
			'network' => is_network_admin() ? 1 : 0,
			'check'   => $check ? 1 : 0,
			'hub'     => $hub,
			'l10n'    => array(
				/* translators: %s: checker name */
				'installing' => __( 'Installing %s…', 'clearyvo-media-cleanup' ),
				/* translators: 1: number done, 2: total */
				'progress'   => __( 'Installing and activating… %1$s of %2$s', 'clearyvo-media-cleanup' ),
				'reloading'  => __( 'Done. Reloading…', 'clearyvo-media-cleanup' ),
				/* translators: 1: number of active checkers, 2: number not on WordPress.org yet, 3: number that failed */
				'summary'    => __( '%1$s active, %2$s coming soon, %3$s failed.', 'clearyvo-media-cleanup' ),
				'failed'     => __( 'Something went wrong. Reload the page and try again.', 'clearyvo-media-cleanup' ),
				'coming'     => __( 'Coming soon to WordPress.org', 'clearyvo-media-cleanup' ),
				'active'     => __( 'Active', 'clearyvo-media-cleanup' ),
				'nothing'    => __( 'Nothing selected.', 'clearyvo-media-cleanup' ),
			),
		);
	}

	/**
	 * Enqueue hub.css + hub.js (needs the UI kit, which the family enqueues on its pages first).
	 *
	 * @param string $hub     Hub key (what the background WordPress.org check covers).
	 * @param string $version Version for the asset URLs (default: the family version).
	 */
	public static function enqueue( $hub = 'site', $version = '' ) {
		$v = '' !== $version ? $version : WPSiteChecker_Family::VERSION;
		WPSiteChecker_UI::enqueue();
		wp_enqueue_style( 'cvsc-hub', plugins_url( 'assets/hub.css', __FILE__ ), array(), $v );
		wp_enqueue_script( 'cvsc-hub', plugins_url( 'assets/hub.js', __FILE__ ), array( 'wpsitechecker-ui' ), $v, true );
		wp_localize_script( 'cvsc-hub', 'cvscHub', self::script_data( $hub ) );
	}

	// ---- pieces of the hubs' screens -------------------------------------------------------------------------------

	/**
	 * Is a plugin "coming soon" (WordPress.org said it is not there yet)?
	 *
	 * @param string $id Catalog id.
	 * @return bool
	 */
	public static function coming( $id ) {
		$c     = WPSiteChecker_Family::catalog()[ $id ];
		$avail = self::cached();
		return isset( $avail[ $c['folder'] ] ) && 'missing' === $avail[ $c['folder'] ];
	}

	/**
	 * Can the current user do the click this row needs (install or activate)?
	 *
	 * @param string $id Catalog id.
	 * @param array  $st State.
	 * @return bool
	 */
	public static function actionable( $id, array $st ) {
		if ( 'inactive' === $st['state'] ) {
			return self::can_activate( is_network_admin() );
		}
		if ( 'missing' === $st['state'] ) {
			return self::can_install() && self::can_activate( is_network_admin() ) && ! self::coming( $id );
		}
		return false;
	}

	/**
	 * Status pill of a checker.
	 *
	 * @param string $id Catalog id.
	 * @param array  $st State.
	 * @return string
	 */
	public static function status_html( $id, array $st ) {
		switch ( $st['state'] ) {
			case 'active':
				/* translators: %s: provider, e.g. Clearyvo Pro */
				return WPSiteChecker_UI::status_badge_html( '' !== $st['provider'] ? sprintf( __( 'On · %s', 'clearyvo-media-cleanup' ), $st['provider'] ) : __( 'Active', 'clearyvo-media-cleanup' ), 'good' );
			case 'off':
				/* translators: %s: provider, e.g. Clearyvo Pro */
				return WPSiteChecker_UI::status_badge_html( sprintf( __( 'Off in %s', 'clearyvo-media-cleanup' ), $st['provider'] ), 'neutral' );
			case 'inactive':
				return WPSiteChecker_UI::status_badge_html( __( 'Installed, not active', 'clearyvo-media-cleanup' ), 'notice' );
			case 'needs':
				return WPSiteChecker_UI::status_badge_html( __( 'Needs WooCommerce', 'clearyvo-media-cleanup' ), 'warning' );
		}
		return self::coming( $id ) ? WPSiteChecker_UI::status_badge_html( __( 'Coming soon to WordPress.org', 'clearyvo-media-cleanup' ), 'neutral' ) : WPSiteChecker_UI::status_badge_html( __( 'Not installed', 'clearyvo-media-cleanup' ), 'neutral' );
	}

	/**
	 * Buttons of a checker (Open / Install / Activate / Turn on / View on WordPress.org).
	 *
	 * @param string $id Catalog id.
	 * @param array  $st State.
	 * @return string
	 */
	public static function action_html( $id, array $st ) {
		$c    = WPSiteChecker_Family::catalog()[ $id ];
		$name = $c['name'];
		switch ( $st['state'] ) {
			case 'active':
				if ( '' === $st['url'] || is_network_admin() ) {
					return '';
				}
				return WPSiteChecker_UI::button_html(
					array(
						'label' => __( 'Open', 'clearyvo-media-cleanup' ),
						'url'   => $st['url'],
						'small' => true,
						/* translators: %s: checker name */
						'attrs' => array( 'aria-label' => sprintf( __( 'Open %s', 'clearyvo-media-cleanup' ), $name ) ),
					)
				);
			case 'off':
				$p = WPSiteChecker_Family::providers()[ $st['provider_key'] ];
				// The provider's switch: Site Toolkit's Modules screen handles the form (admin-post cvsc_hub_toggle).
				if ( $p['set'] && current_user_can( 'manage_options' ) && ! empty( $c['module'] ) && has_action( 'admin_post_cvsc_hub_toggle' ) ) {
					return WPSiteChecker_UI::post_button_html(
						array(
							'action' => 'cvsc_hub_toggle',
							'fields' => array(
								'module' => $c['module'],
								'on'     => 1,
							),
							'button' => array(
								'label' => __( 'Turn on', 'clearyvo-media-cleanup' ),
								'small' => true,
								/* translators: %s: checker name */
								'attrs' => array( 'aria-label' => sprintf( __( 'Turn on %s', 'clearyvo-media-cleanup' ), $name ) ),
							),
						)
					);
				}
				return '' !== $p['manage_url'] ? WPSiteChecker_UI::button_html(
					array(
						'label' => __( 'Manage', 'clearyvo-media-cleanup' ),
						'url'   => WPSiteChecker_Family::admin_url( $p['manage_url'] ),
						'small' => true,
					)
				) : '';
			case 'inactive':
				if ( ! self::can_activate( is_network_admin() ) ) {
					return '';
				}
				return self::install_button( $c, is_network_admin() ? __( 'Network activate', 'clearyvo-media-cleanup' ) : __( 'Activate', 'clearyvo-media-cleanup' ) );
			case 'missing':
				if ( self::coming( $id ) ) {
					return '';
				}
				if ( self::can_install() && self::can_activate( is_network_admin() ) ) {
					return self::install_button( $c, __( 'Install', 'clearyvo-media-cleanup' ) );
				}
				if ( current_user_can( 'manage_options' ) || current_user_can( 'manage_network_plugins' ) ) {
					// Installing is turned off here (DISALLOW_FILE_MODS) or needs a network administrator: where to get it.
					return WPSiteChecker_UI::button_html(
						array(
							'label'   => __( 'View on WordPress.org', 'clearyvo-media-cleanup' ),
							'url'     => self::wporg_url( $c['folder'] ),
							'small'   => true,
							'new_tab' => true,
							/* translators: %s: checker name */
							'attrs'   => array( 'aria-label' => sprintf( __( 'View on WordPress.org: %s (opens in a new tab)', 'clearyvo-media-cleanup' ), $name ) ),
						)
					);
				}
		}
		return '';
	}

	/**
	 * Install / Activate button of one plugin (hub.js).
	 *
	 * @param array  $c     Catalog entry.
	 * @param string $label Label.
	 * @return string
	 */
	public static function install_button( array $c, $label ) {
		return WPSiteChecker_UI::button_html(
			array(
				'label' => $label,
				'small' => true,
				'attrs' => array(
					'data-cvsc-install' => $c['folder'],
					/* translators: 1: Install or Activate, 2: checker name */
					'aria-label'        => sprintf( __( '%1$s %2$s', 'clearyvo-media-cleanup' ), $label, $c['name'] ),
				),
			)
		);
	}

	/**
	 * Status line + progress bar of a batch (hub.js fills them).
	 *
	 * @param string $id Base id.
	 */
	public static function batch_feedback( $id ) {
		echo '<p class="cvsc-hub-status" id="' . esc_attr( $id . '-status' ) . '" role="status" aria-live="polite"></p>';
		WPSiteChecker_UI::progress( $id . '-progress', array( 'label' => __( 'Installing checkers', 'clearyvo-media-cleanup' ) ) );
	}

	/**
	 * A batch button: installs and activates the listed plugins one after the other.
	 *
	 * @param string[] $folders Folders.
	 * @param string   $label   Label.
	 * @param string   $ctx     Base id of the feedback elements.
	 * @param bool     $primary Primary button.
	 * @param string   $picks   Id of a container whose ticked checkboxes choose the folders instead.
	 * @param string   $aria    Accessible name (when the label needs context).
	 * @return string
	 */
	public static function batch_button( array $folders, $label, $ctx, $primary = false, $picks = '', $aria = '' ) {
		return WPSiteChecker_UI::button_html(
			array(
				'label'   => $label,
				'primary' => $primary,
				'attrs'   => array(
					'aria-label'         => '' !== $aria ? $aria : null,
					'data-cvsc-batch'    => implode( ' ', $folders ),
					'data-cvsc-picks'    => '' !== $picks ? $picks : null,
					'data-cvsc-progress' => $ctx . '-progress',
					'data-cvsc-status'   => $ctx . '-status',
				),
			)
		);
	}

	/**
	 * A unique id for a block with batch feedback.
	 *
	 * @param string $prefix Prefix.
	 * @return string
	 */
	public static function uid( $prefix ) {
		return $prefix . '-' . ( ++self::$uid );
	}

	/**
	 * One line with a plugin's status and its button (hub.js updates it), e.g. "Store Toolkit · Install".
	 *
	 * @param string $id   Catalog id.
	 * @param string $text Escaped HTML of the text before the button.
	 * @param string $tag  Wrapping element (p or div).
	 * @return string Escaped HTML.
	 */
	public static function line_html( $id, $text, $tag = 'p' ) {
		$c  = WPSiteChecker_Family::catalog()[ $id ];
		$st = self::state( $id );
		return '<' . $tag . ' class="cvsc-hub-line" data-cvsc-row="' . esc_attr( $c['folder'] ) . '">' . WPSiteChecker_Family::logo( $id, 22 ) . ' <span>' . $text . '</span> '
			. '<span class="cvsc-hub-actions">' . self::action_html( $id, $st ) . '</span><span class="cvsc-hub-msg" role="status" aria-live="polite"></span></' . $tag . '>';
	}

	/**
	 * One row of a hub's checkers table.
	 *
	 * @param string $id Catalog id.
	 * @param array  $st State.
	 * @return string
	 */
	public static function row( $id, array $st ) {
		$c      = WPSiteChecker_Family::catalog()[ $id ];
		$status = 'needs' === $st['state'] ? 'missing' : ( 'off' === $st['state'] ? 'inactive' : $st['state'] );
		if ( 'missing' === $st['state'] && self::coming( $id ) ) {
			$status = 'coming';
		}
		$has_pro = ! empty( $c['pro'] ) && is_array( $c['pro'] );
		$name    = '<span class="cvsc-hub-name">' . WPSiteChecker_Family::logo( $id, 28 ) . '<span><strong>' . esc_html( $c['name'] ) . '</strong>'
			. ( ! empty( $c['plugin'] ) && $c['plugin'] !== $c['name'] ? '<span class="cvf-detail">' . esc_html( $c['plugin'] ) . '</span>' : '' ) . '</span></span>';
		$desc    = esc_html( $c['desc'] );
		if ( $has_pro ) {
			$li = '';
			foreach ( $c['pro'] as $f ) {
				$li .= '<li>' . esc_html( $f ) . '</li>';
			}
			$desc .= '<details class="cvsc-hub-pro"><summary><span class="wpsc-pro-tag">Pro</span> ' . esc_html( WPSiteChecker_Family::pro_for( $id ) ? __( 'Pro is on', 'clearyvo-media-cleanup' ) : __( 'What Pro adds', 'clearyvo-media-cleanup' ) ) . '</summary><ul>' . $li . '</ul></details>';
		}
		return '<tr id="checker-' . esc_attr( $id ) . '" data-cvsc-row="' . esc_attr( $c['folder'] ) . '" data-status="' . esc_attr( $status . ( $has_pro ? ' pro' : '' ) ) . '">'
			. '<td class="column-item">' . $name . '</td><td class="column-details">' . $desc . '</td>'
			. '<td class="column-status">' . self::status_html( $id, $st ) . '</td>'
			. '<td class="column-actions"><span class="cvsc-hub-actions">' . self::action_html( $id, $st ) . '</span><span class="cvsc-hub-msg" role="status" aria-live="polite"></span></td></tr>';
	}

	/**
	 * States of every checker of a hub.
	 *
	 * @param string $hub Hub key.
	 * @return array id => state
	 */
	public static function states( $hub ) {
		$out = array();
		foreach ( array_keys( self::checkers( $hub ) ) as $id ) {
			$out[ $id ] = self::state( $id );
		}
		return $out;
	}

	/**
	 * A hub's checker list: the three summary cards, the filter bar, the grouped table with Install / Activate / Open
	 * and "Install all in this group", and How it works.
	 *
	 * @param string $hub    Hub key.
	 * @param array  $states id => state (states()).
	 * @param array  $how    Lines of How it works.
	 */
	public static function checkers_table( $hub, array $states, array $how ) {
		$cat     = WPSiteChecker_Family::catalog();
		$network = is_network_admin();
		$count   = array(
			'active'   => 0,
			'inactive' => 0,
			'missing'  => 0,
		);
		foreach ( $states as $s ) {
			$k = 'off' === $s['state'] ? 'inactive' : ( 'needs' === $s['state'] ? 'missing' : $s['state'] );
			if ( isset( $count[ $k ] ) ) {
				++$count[ $k ];
			}
		}
		WPSiteChecker_UI::cards(
			array(
				array(
					'label' => $network ? __( 'Active on the whole network', 'clearyvo-media-cleanup' ) : __( 'Active', 'clearyvo-media-cleanup' ),
					'value' => $count['active'],
					'tone'  => 'good',
				),
				array(
					'label' => __( 'Installed, not active', 'clearyvo-media-cleanup' ),
					'value' => $count['inactive'],
					'tone'  => 'notice',
				),
				array(
					'label' => __( 'Not installed', 'clearyvo-media-cleanup' ),
					'value' => $count['missing'],
					'tone'  => 'neutral',
				),
			)
		);
		if ( ! wp_is_file_mod_allowed( 'cvsc_hub_install' ) ) {   // DISALLOW_FILE_MODS also takes install_plugins away from everyone
			WPSiteChecker_UI::notice( __( 'Installing plugins is turned off on this site (DISALLOW_FILE_MODS). Checkers that are installed can still be activated; for the others, the links lead to WordPress.org.', 'clearyvo-media-cleanup' ), 'info', false );
		} elseif ( ! current_user_can( 'install_plugins' ) ) {
			WPSiteChecker_UI::notice( is_multisite() ? __( 'Only a network administrator can install plugins. Installed checkers can be activated here.', 'clearyvo-media-cleanup' ) : __( 'Your account cannot install plugins. Installed checkers can be activated here if you may activate plugins.', 'clearyvo-media-cleanup' ), 'info', false );
		}
		$table = 'woo' === $hub ? 'cvst-checkers' : 'cvsc-checkers';
		if ( count( $states ) > 5 ) {
			WPSiteChecker_UI::filter_bar(
				array(
					'mode'    => 'client',
					'target'  => '#' . $table,
					'label'   => __( 'Filter checkers', 'clearyvo-media-cleanup' ),
					'filters' => array(
						array(
							'name'    => 'status',
							'label'   => __( 'Status', 'clearyvo-media-cleanup' ),
							'options' => array(
								''         => __( 'All checkers', 'clearyvo-media-cleanup' ),
								'active'   => __( 'Active', 'clearyvo-media-cleanup' ),
								'inactive' => __( 'Installed, not active', 'clearyvo-media-cleanup' ),
								'missing'  => __( 'Not installed', 'clearyvo-media-cleanup' ),
								'coming'   => __( 'Coming soon to WordPress.org', 'clearyvo-media-cleanup' ),
								'pro'      => __( 'With Pro features', 'clearyvo-media-cleanup' ),
							),
						),
					),
					'search'  => array(
						'placeholder' => __( 'Search checkers…', 'clearyvo-media-cleanup' ),
						'label'       => __( 'Search checkers', 'clearyvo-media-cleanup' ),
					),
				)
			);
		}
		self::batch_feedback( $table . '-group' );
		WPSiteChecker_UI::table_open(
			array(
				'id'    => $table,
				'label' => __( 'Checkers', 'clearyvo-media-cleanup' ),
				'class' => 'widefat cvf-table--stack cvsc-hub-table',
			)
		);
		WPSiteChecker_UI::table_head(
			array(
				'item'    => __( 'Checker', 'clearyvo-media-cleanup' ),
				'details' => __( 'What it does', 'clearyvo-media-cleanup' ),
				'status'  => __( 'Status', 'clearyvo-media-cleanup' ),
				'actions' => __( 'Actions', 'clearyvo-media-cleanup' ),
			)
		);
		echo '<tbody>';
		foreach ( WPSiteChecker_Family::hub_groups( $hub ) as $g => $gname ) {
			$rows = '';
			$todo = array();
			foreach ( $states as $id => $st ) {
				if ( WPSiteChecker_Family::group_in( $id, $hub ) !== $g ) {   // family 3.6.1: the group in this hub's view
					continue;
				}
				if ( self::actionable( $id, $st ) ) {
					$todo[] = $cat[ $id ]['folder'];
				}
				$rows .= self::row( $id, $st );
			}
			if ( '' === $rows ) {
				continue;
			}
			$btn = count( $todo ) > 1 ? self::batch_button(
				$todo,
				/* translators: %d: number of checkers */
				sprintf( __( 'Install all in this group (%d)', 'clearyvo-media-cleanup' ), count( $todo ) ),
				$table . '-group',
				false,
				'',
				/* translators: 1: number, 2: group */
				sprintf( __( 'Install all in this group (%1$d): %2$s', 'clearyvo-media-cleanup' ), count( $todo ), $gname )
			) : '';
			WPSiteChecker_UI::html( '<tr class="cvf-group-row" data-filter-heading><th scope="colgroup" colspan="4"><span class="cvsc-hub-group">' . esc_html( $gname ) . $btn . '</span></th></tr>' . $rows );
		}
		echo '</tbody>';
		WPSiteChecker_UI::table_close();
		WPSiteChecker_UI::how_it_works( array( 'items' => $how ) );
	}

	/**
	 * "Install your first checkers": cards of a starter set and one button that installs them all. The cards are shown
	 * in menu order (group, then catalog 'order': colour bands, owner 2026-11-05), whatever order the caller gives.
	 *
	 * @param string[] $ids   Catalog ids.
	 * @param array    $args  title, text, all_url (See all checkers), all_label.
	 */
	public static function starter( array $ids, array $args ) {
		$ids  = array_values( array_unique( array_merge( array_intersect( array_keys( WPSiteChecker_Family::checkers() ), $ids ), $ids ) ) );
		$cat  = WPSiteChecker_Family::catalog();
		$ctx  = self::uid( 'cvsc-start' );
		$todo = array();
		$html = '';
		foreach ( $ids as $id ) {
			if ( empty( $cat[ $id ]['folder'] ) ) {
				continue;
			}
			$st = self::state( $id );
			if ( self::actionable( $id, $st ) ) {
				$todo[] = $cat[ $id ]['folder'];
			}
			$html .= '<li class="cvsc-hub-card" data-cvsc-row="' . esc_attr( $cat[ $id ]['folder'] ) . '"><span class="cvsc-hub-card__accent" aria-hidden="true" style="background:' . esc_attr( $cat[ $id ]['color'] ) . '"></span>'
				. WPSiteChecker_Family::logo( $id, 36 ) . '<div class="cvsc-hub-card__body"><h3>' . esc_html( $cat[ $id ]['name'] ) . '</h3><p>' . esc_html( $cat[ $id ]['desc'] ) . '</p>'
				. '<div class="cvsc-hub-card__foot"><span class="column-status">' . self::status_html( $id, $st ) . '</span> ' . self::action_html( $id, $st ) . ' <span class="cvsc-hub-msg" role="status" aria-live="polite"></span></div></div></li>';
		}
		WPSiteChecker_UI::panel_open(
			array(
				'title' => (string) $args['title'],
				'text'  => (string) $args['text'],
				'id'    => $ctx,
			)
		);
		WPSiteChecker_UI::html( '<ul class="cvsc-hub-cards">' . $html . '</ul>' );
		$buttons = '';
		if ( count( $todo ) > 1 ) {
			/* translators: %d: number of checkers */
			$buttons .= self::batch_button( $todo, sprintf( _n( 'Install %d checker', 'Install these %d checkers', count( $todo ), 'clearyvo-media-cleanup' ), count( $todo ) ), $ctx, true );
		}
		if ( ! empty( $args['all_url'] ) && current_user_can( 'manage_options' ) ) {
			$buttons .= WPSiteChecker_UI::button_html(
				array(
					'label' => (string) $args['all_label'],
					'url'   => (string) $args['all_url'],
				)
			);
		}
		if ( '' !== $buttons ) {
			WPSiteChecker_UI::html( '<div class="cvsc-hub-buttons">' . $buttons . '</div>' );
		}
		if ( count( $todo ) > 1 ) {
			self::batch_feedback( $ctx );
		} elseif ( ! $todo && ! self::can_install() ) {
			WPSiteChecker_UI::html( '<p class="cvf-muted">' . esc_html( ! wp_is_file_mod_allowed( 'cvsc_hub_install' ) ? __( 'Installing plugins is turned off on this site (DISALLOW_FILE_MODS): upload the checkers from WordPress.org.', 'clearyvo-media-cleanup' ) : __( 'Ask an administrator who can install plugins to install them.', 'clearyvo-media-cleanup' ) ) . '</p>' );
		}
		WPSiteChecker_UI::panel_close();
	}
}
