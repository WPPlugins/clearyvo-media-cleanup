<?php
if (!defined('ABSPATH')) exit;

/**
 * Family 3.0: version picking of checker CODE (not only of this framework).
 *
 * Several plugins can ship the same checker: its separate plugin, Site Toolkit (all modules) and later Clearyvo Pro.
 * Every 3.0+ copy registers itself when its plugin file is included, without loading any checker code:
 *
 *   $GLOBALS['wpsitechecker_copies']['ssl'][] = array(
 *       'version' => '1.0.1',                      // version of this copy's code
 *       'dir'     => __DIR__,                      // root of the copy (the folder with includes/)
 *       'main'    => __FILE__,                     // plugin main file, or modules/<id>/module.php in a bundle
 *       'in_core' => false,                        // true: the copy lives in a bundle (Site Toolkit, Clearyvo Pro)
 *       'boot'    => 'cvssl_boot',                 // boot function defined by the files below
 *       'files'   => array( 'includes/bootstrap.php' ),
 *   );
 *
 * Only the newest copy that may run (filter wpsitechecker_copy_enabled: a bundle with the module switched off may
 * not) is started, once, through boot_copy(). Separate plugins are active, so their checker always runs: their
 * winner starts on plugins_loaded priority 0, before any bundle or older plugin could start an older copy. Copies of
 * family 2.x plugins include their code when the plugin file is loaded; they are "legacy owners": they keep running
 * (PHP cannot unload them) and outdated() reports them so the user is told to update them.
 */
final class WPSiteChecker_Family_Copies {

    /** @var array id => the copy that was started (or the legacy owner). */
    private static $booted = [];

    /** All registered copies of a checker, sanitised (garbage in the global is skipped). */
    static function copies($id) {
        $out = [];
        $all = isset($GLOBALS['wpsitechecker_copies']) && is_array($GLOBALS['wpsitechecker_copies']) ? $GLOBALS['wpsitechecker_copies'] : [];
        foreach ((array) ($all[$id] ?? []) as $c) {
            if (!is_array($c) || empty($c['version']) || empty($c['dir']) || empty($c['main']) || empty($c['boot']) || !is_string($c['boot'])) continue;
            $c = [
                'version' => (string) $c['version'],
                'dir'     => rtrim((string) $c['dir'], '/\\'),
                'main'    => (string) $c['main'],
                'in_core' => !empty($c['in_core']),
                'boot'    => $c['boot'],
                'files'   => array_values(array_filter((array) ($c['files'] ?? ['includes/bootstrap.php']), 'is_string')),
            ];
            foreach ($c['files'] as $f) if (!is_readable($c['dir'] . '/' . ltrim($f, '/\\'))) continue 2;   // a broken copy never wins
            $out[] = $c;
        }
        return $out;
    }

    /** Ids that have at least one registered copy. */
    static function ids() {
        $all = isset($GLOBALS['wpsitechecker_copies']) && is_array($GLOBALS['wpsitechecker_copies']) ? $GLOBALS['wpsitechecker_copies'] : [];
        return array_values(array_filter(array_map('strval', array_keys($all))));
    }

    /** May this copy run? A bundle answers for its switched-off modules through the filter. */
    private static function enabled($id, array $c) {
        return (bool) apply_filters('wpsitechecker_copy_enabled', true, $id, $c);
    }

    /** The newest copy that may run (equal versions: the separate plugin, as before 3.0), or null. */
    static function winner($id) {
        $best = null;
        foreach (self::copies($id) as $c) {
            if (!self::enabled($id, $c)) continue;
            if (!$best || version_compare($c['version'], $best['version'], '>') || (version_compare($c['version'], $best['version'], '==') && $best['in_core'] && !$c['in_core'])) $best = $c;
        }
        return $best;
    }

    /** Newest registered copy whether or not it may run (for "update X" notices). */
    static function newest($id) {
        $best = null;
        foreach (self::copies($id) as $c) if (!$best || version_compare($c['version'], $best['version'], '>')) $best = $c;
        return $best;
    }

    /**
     * Legacy owner: a family 2.x copy that defined the boot function when its plugin file was included.
     * Returns ['dir', 'main', 'version', 'name'] or null.
     */
    static function legacy_owner($fn) {
        if (!is_string($fn) || !function_exists($fn)) return null;
        foreach (self::$booted as $b) if (($b['boot'] ?? '') === $fn) return null;   // started by us
        try { $file = (string) (new ReflectionFunction($fn))->getFileName(); } catch (Throwable $e) { return null; }
        $dir  = self::plugin_root($file);   // 3.8.7: the plugin folder from plugin_basename(), no dirname() chains
        $main = is_file($dir . '/module.php') ? $dir . '/module.php' : $dir . '/' . basename($dir) . '.php';
        $ver = ''; $name = '';
        if (is_file($main) && function_exists('get_file_data')) {
            $h = get_file_data($main, ['v' => 'Version', 'n' => 'Plugin Name']);
            $ver = (string) $h['v']; $name = (string) $h['n'];
        }
        if ($ver === '' && is_file($dir . '/module.php')) {   // a bundle (Site Toolkit before 0.14): the module descriptor
            $d = include $dir . '/module.php';
            if (is_array($d)) $ver = (string) ($d['version'] ?? '');
            $name = 'Site Toolkit';
        }
        return ['dir' => $dir, 'main' => $main, 'version' => $ver, 'name' => $name, 'boot' => $fn];
    }

    /** Is the checker's code running (started by any copy, legacy included)? */
    static function running($id) { return isset(self::$booted[$id]); }

    /** The copy that runs: ['version', 'main', 'in_core', 'legacy' => bool] or null. */
    static function booted($id) { return self::$booted[$id] ?? null; }

    /**
     * Start the checker once. Returns true when its code runs (by this or an earlier call, or by a legacy copy).
     */
    static function boot($id) {
        $id = (string) $id;
        if (isset(self::$booted[$id])) return true;
        $all = self::copies($id);
        if (!$all) return false;
        $fn = $all[0]['boot'];
        if ($legacy = self::legacy_owner($fn)) {
            // A family 2.x plugin owns the code: start it the 2.x way (its own files), it is the only copy PHP can run now.
            if (function_exists('wpsitechecker_boot_args')) call_user_func_array($fn, wpsitechecker_boot_args($fn, $legacy['main'], is_file($legacy['dir'] . '/module.php')));
            self::$booted[$id] = $legacy + ['in_core' => is_file($legacy['dir'] . '/module.php'), 'legacy' => true];
            return true;
        }
        $c = self::winner($id);
        if (!$c) return false;
        foreach ($c['files'] as $f) require_once $c['dir'] . '/' . ltrim($f, '/\\');
        if (!function_exists($fn)) return false;
        self::$booted[$id] = $c + ['legacy' => false];   // before the call: legacy_owner() must know the function is ours
        call_user_func($fn, $c['main'], $c['in_core']);
        return true;
    }

    /**
     * plugins_loaded priority 0: start every checker that a separate plugin provides (that plugin is active, so the
     * checker runs anyway), so that no bundle or older copy can start an older copy first.
     */
    static function boot_separate() {
        foreach (self::ids() as $id) {
            foreach (self::copies($id) as $c) {
                if (!$c['in_core']) { self::boot($id); break; }
            }
        }
    }

    /**
     * Copies that run although a newer one is installed: [id => ['running' => [...], 'newer' => [...]]].
     * Only legacy owners can be in this state (3.0 copies always pick the newest).
     */
    static function outdated() {
        $out = [];
        foreach (self::$booted as $id => $b) {
            if (empty($b['legacy']) || ($b['version'] ?? '') === '') continue;
            $n = self::newest($id);
            if ($n && version_compare($n['version'], $b['version'], '>')) $out[$id] = ['running' => $b, 'newer' => $n];
        }
        return $out;
    }

    /**
     * Another active plugin that provides this checker (and wants it running), besides $own_file?
     * Used before cleaning up on deactivation. Reads the active plugins fresh, so it is right at shutdown too.
     */
    static function other_provider_active($id, $own_file = '') {
        $own = $own_file !== '' ? wp_normalize_path((string) $own_file) : '';
        $active = self::active_plugin_files();
        foreach (self::copies($id) as $c) {
            $plugin = self::plugin_file_of($c['main']);
            if ($plugin === '' || ($own !== '' && wp_normalize_path($plugin) === $own)) continue;
            if (!in_array(wp_normalize_path($plugin), $active, true)) continue;
            if (!self::enabled($id, $c)) continue;
            return true;
        }
        // Family 3.4: providers (Clearyvo Pro, bundles) registered in $GLOBALS['wpsitechecker_providers'] that ship the
        // checker and have it switched on (no is_on callable: on).
        if (class_exists('WPSiteChecker_Family', false) && method_exists('WPSiteChecker_Family', 'providers')) {
            foreach (WPSiteChecker_Family::providers() as $p) {
                if (!in_array($id, $p['modules'], true)) continue;
                $file = wp_normalize_path((string) $p['file']);
                if (($own !== '' && $file === $own) || !in_array($file, $active, true)) continue;
                $on = true;
                if ($p['is_on']) { try { $on = (bool) call_user_func($p['is_on'], $id); } catch (Throwable $e) { $on = true; } }
                if ($on) return true;
            }
        }
        // Site Toolkit before 0.14 (no registered copies) with the module switched on.
        if (class_exists('CVSC_Modules', false) && method_exists('CVSC_Modules', 'enabled') && !method_exists('CVSC_Modules', 'copy_enabled')
            && defined('CVSC_FILE') && wp_normalize_path(CVSC_FILE) !== $own && in_array(wp_normalize_path(CVSC_FILE), $active, true)) {
            return in_array($id, (array) CVSC_Modules::enabled(), true);
        }
        return false;
    }

    /**
     * Folder of the plugin a file belongs to (3.8.7): the first part of plugin_basename() under the plugins folder;
     * a file outside it gives its own folder.
     */
    static function plugin_root($file) {
        $file = wp_normalize_path((string) $file);
        $rel  = plugin_basename($file);
        $seg  = strtok($rel, '/');
        if ($seg !== false && $seg !== $rel) return wp_normalize_path(trailingslashit(WP_PLUGIN_DIR) . $seg);
        return wp_normalize_path(plugin_dir_path($file));
    }

    /** Main plugin file of a copy (a bundle's module.php belongs to the bundle's main file). */
    private static function plugin_file_of($main) {
        $main = wp_normalize_path((string) $main);
        if (basename($main) !== 'module.php') return $main;
        $root = self::plugin_root($main);   // .../<bundle>/modules/<id>/module.php
        $f = $root . '/' . basename($root) . '.php';
        return is_file($f) ? $f : '';
    }

    /** Absolute, normalised paths of the active plugins (site and network), read fresh from the database. */
    private static function active_plugin_files() {
        $files = [];
        foreach (['active_plugins' => false, 'active_sitewide_plugins' => true] as $opt => $network) {
            if ($network && !is_multisite()) continue;
            wp_cache_delete($network ? 'site-options' : 'alloptions', $network ? 'site-options' : 'options');
            wp_cache_delete($opt, $network ? 'site-options' : 'options');
            $v = $network ? get_site_option($opt, []) : get_option($opt, []);
            $list = $network ? array_keys((array) $v) : (array) $v;
            foreach ($list as $p) if (is_string($p) && $p !== '') $files[] = wp_normalize_path(WP_PLUGIN_DIR . '/' . $p);
        }
        return $files;
    }

    // ---- deferred clean-up on deactivation (bulk-safe) ----------------------------------------------------------

    /** @var array id => [own file, callable] */
    private static $cleanup = [];

    /**
     * Run $cleanup for checker $id at shutdown, when no other active plugin provides it any more. WordPress saves the
     * new list of active plugins only after every deactivation hook of a bulk action ran, so the decision waits.
     */
    static function cleanup_later($id, $own_file, $cleanup) {
        if (!is_callable($cleanup)) return;
        self::$cleanup[(string) $id] = [(string) $own_file, $cleanup];
        if (!has_action('shutdown', [__CLASS__, 'run_cleanup'])) add_action('shutdown', [__CLASS__, 'run_cleanup'], 0);
    }

    static function run_cleanup() {
        foreach (self::$cleanup as $id => $x) {
            if (self::other_provider_active($id, $x[0])) continue;
            try { call_user_func($x[1]); } catch (Throwable $e) { unset($e); }
        }
        self::$cleanup = [];
    }
}
