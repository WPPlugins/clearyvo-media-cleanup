<?php
/**
 * Clearyvo family uninstall helper (stable contract v1; whichever copy is loaded first defines the functions).
 *
 * Included from a plugin's uninstall.php. A checker's data is shared by every plugin that ships the checker (its
 * separate plugin, Site Toolkit up to 0.17 with all modules, Clearyvo Pro), so it is removed only when the plugin being
 * deleted is the last one installed that provides the checker. Only Clearyvo's own plugin folders are looked at
 * (clearyvo-* and the earlier folder names of the family); files of other plugins are never read or executed.
 */

defined('ABSPATH') || exit;

if (!function_exists('wpsitechecker_uninstall_providers')) {

    /**
     * Folders (other than the one being deleted) that ship checker $id: earlier folder names of its separate plugin,
     * any clearyvo-* plugin that registers a copy of it, and bundles with modules/<id>/ (Site Toolkit, Clearyvo Pro).
     *
     * @param string $own_dir Folder of the plugin being uninstalled.
     * @param string $id      Module id (media, ssl, seo...).
     * @return string[] Folder names.
     */
    function wpsitechecker_uninstall_providers($own_dir, $id) {
        // A bulk delete uninstalls several plugins in one request and removes each folder after its uninstall.php ran:
        // PHP's stat and realpath caches would still report a folder deleted a moment ago.
        clearstatcache(true);
        $id   = preg_replace('/[^a-z0-9_-]/', '', strtolower((string) $id));
        $base = wp_normalize_path((string) (realpath(WP_PLUGIN_DIR) ?: WP_PLUGIN_DIR));
        $own  = wp_normalize_path((string) (realpath($own_dir) ?: $own_dir));
        // Separate plugins of the family under their current and earlier folder names.
        static $known = [
            'admin' => ['clearyvo-admin-speed'],
            'backup' => ['clearyvo-site-backup', 'backupchecker', 'wp-backupchecker', 'wp-backupchecker-free'],
            'cron' => ['clearyvo-cron-checker'],
            'database' => ['clearyvo-database-cleanup', 'database-junkchecker', 'wp-database-junkchecker'],
            'links' => ['clearyvo-broken-links', 'linkchecker', 'wp-linkchecker', 'wp-linkchecker-free', 'linkchecker-broken-links'],
            'media' => ['clearyvo-media-cleanup', 'mediachecker', 'wp-mediachecker'],
            'pdf' => ['clearyvo-pdf-cleanup', 'pdfchecker', 'wp-pdfchecker', 'wp-pdfchecker-free'],
            'permalinks' => ['clearyvo-permalink-checker'],
            'plugins' => ['clearyvo-vulnerability-checker', 'clearyvo-plugin-health', 'pluginchecker', 'wp-pluginchecker'],
            'privacy' => ['clearyvo-privacy-audit', 'privacychecker', 'wp-privacychecker'],
            'seo' => ['clearyvo-seo', 'clearyvo-image-alt-seo', 'image-alt-seo-checker', 'wp-image-alt-seo-checker'],
            'space' => ['clearyvo-disk-space', 'spacechecker', 'wp-spacechecker', 'wp-spacechecker-free'],
            'speed' => ['clearyvo-speed-audit', 'speedchecker', 'wp-speedchecker'],
            'ssl' => ['clearyvo-ssl-checker'],
            // Family 3.4: the checkers that were Site Toolkit-only (now separate plugins too) and the phase 3 tools.
            'video' => ['clearyvo-video-embed-checker'], 'content' => ['clearyvo-content-checker'],
            'fonts' => ['clearyvo-font-checker'], 'security' => ['clearyvo-security-checker'], 'indexing' => ['clearyvo-indexing-checker'],
            'schema' => ['clearyvo-schema-checker'], 'translation' => ['clearyvo-translation-checker'], 'hosting' => ['clearyvo-hosting-checker'],
            'errorlog' => ['clearyvo-error-log'], 'accessibility' => ['clearyvo-accessibility-checker'], 'carbon' => ['clearyvo-carbon-checker'],
            'email' => ['clearyvo-email-checker'], 'omnibus' => ['clearyvo-omnibus-price-history'], 'handbook' => ['clearyvo-site-handbook'],
            'loadmanager' => ['clearyvo-load-manager'],
            // Family 3.6: the WooCommerce checkers of the Store Toolkit (first released as productchecker / feedchecker).
            'products' => ['clearyvo-product-checker', 'productchecker'], 'feeds' => ['clearyvo-feed-checker', 'feedchecker'],
            'storespeed' => ['clearyvo-store-speed-test-for-woocommerce'],
        ];
        // The Site Toolkit HUB (1.0+) ships no modules/ folder and registers no copies: it is never a provider of checker
        // data. Clearyvo Pro and other bundles are providers through their modules/<id>/module.php (build.sh assemble_modules).
        $dirs = [];
        foreach ((array) ($known[$id] ?? []) as $f) if (is_dir($base . '/' . $f)) $dirs[] = $base . '/' . $f;
        // Bundles: Site Toolkit (also under its earlier folder names) and Clearyvo Pro ship modules/<id>/.
        foreach (array_merge((array) glob($base . '/clearyvo-*/modules/' . $id . '/module.php'), (array) glob($base . '/sitechecker/modules/' . $id . '/module.php'), (array) glob($base . '/wp-sitechecker/modules/' . $id . '/module.php')) as $m) {
            if (is_string($m) && $m !== '') $dirs[] = $base . '/' . strtok(substr(wp_normalize_path($m), strlen($base) + 1), '/');   // 3.8.7: the plugin folder
        }
        // Separate plugins built with family 3.0+ under any clearyvo-* folder name: their main file registers the copy.
        foreach ((array) glob($base . '/clearyvo-*/includes/bootstrap.php') as $b) {
            if (!is_string($b) || $b === '') continue;
            $d = $base . '/' . strtok(substr(wp_normalize_path($b), strlen($base) + 1), '/'); $main = $d . '/' . basename($d) . '.php';
            if (is_readable($main) && false !== strpos((string) file_get_contents($main, false, null, 0, 8192), "['wpsitechecker_copies']['" . $id . "']")) $dirs[] = $d;
        }
        $out = [];
        foreach ($dirs as $d) {
            $n = wp_normalize_path((string) (realpath($d) ?: $d));
            if ($n === $own || 0 !== strpos($n, $base . '/')) continue;   // the plugin being deleted, or a link pointing outside
            $out[basename($n)] = true;
        }
        return array_keys($out);
    }

    /**
     * Run $callback once per site (every site of a network on multisite, the current site otherwise).
     *
     * @param callable $callback No arguments.
     */
    function wpsitechecker_uninstall_each_site($callback) {
        if (!is_callable($callback)) return;
        if (!is_multisite()) { call_user_func($callback); return; }
        foreach (get_sites(['fields' => 'ids', 'number' => 0]) as $site) {
            switch_to_blog((int) $site);
            try { call_user_func($callback); } catch (Throwable $e) { unset($e); }   // the other sites must still be cleaned
            restore_current_blog();
        }
    }
}

if (!function_exists('wpsitechecker_uninstall_family_options')) {

    /**
     * Family 3.1: options shared by every Clearyvo plugin (today the global CSV separator) are removed with the last
     * plugin of the family. Separate function block: an older copy of this file may have defined the functions above.
     *
     * @param string $own_dir Folder of the plugin being uninstalled.
     * @return bool Removed (no other family plugin is installed).
     */
    function wpsitechecker_uninstall_family_options($own_dir) {
        clearstatcache(true);
        $base = wp_normalize_path((string) (realpath(WP_PLUGIN_DIR) ?: WP_PLUGIN_DIR));
        $own  = wp_normalize_path((string) (realpath($own_dir) ?: $own_dir));
        foreach ((array) glob($base . '/*/family/loader.php') as $l) {
            if (!is_string($l) || $l === '') continue;
            $d = $base . '/' . strtok(substr(wp_normalize_path($l), strlen($base) + 1), '/');   // 3.8.7: the plugin folder
            if ($d !== $own) return false;   // another Clearyvo plugin keeps using them
        }
        wpsitechecker_uninstall_each_site(function () { delete_option('wpsitechecker_csv_separator'); });
        if (function_exists('wpsitechecker_uninstall_review_data')) wpsitechecker_uninstall_review_data();   // family 3.4.4
        if (function_exists('wpsitechecker_uninstall_ui_data')) wpsitechecker_uninstall_ui_data();           // family 3.6.1
        if (function_exists('wpsitechecker_uninstall_merged_data')) wpsitechecker_uninstall_merged_data();   // family 3.6.4
        return true;
    }
}

if (!function_exists('wpsitechecker_uninstall_review_data')) {

    /**
     * Family 3.4.4: the review request's data – the site option wpsitechecker_review (every site) and the user meta
     * wpsitechecker_review (every user). Called by wpsitechecker_uninstall_family_options() once no other Clearyvo plugin
     * is installed.
     */
    function wpsitechecker_uninstall_review_data() {
        wpsitechecker_uninstall_each_site(function () { delete_option('wpsitechecker_review'); });
        delete_metadata('user', 0, 'wpsitechecker_review', '', true);
    }
}

if (!function_exists('wpsitechecker_uninstall_merged_data')) {

    /**
     * Family 3.6.4: the data of the one-time "now together under Clearyvo Hub" notice – the site option
     * wpsitechecker_hub_merged (every site) and the user meta wpsitechecker_hub_merged (every user). Called by
     * wpsitechecker_uninstall_family_options() once no other Clearyvo plugin is installed.
     */
    function wpsitechecker_uninstall_merged_data() {
        wpsitechecker_uninstall_each_site(function () { delete_option('wpsitechecker_hub_merged'); });
        delete_metadata('user', 0, 'wpsitechecker_hub_merged', '', true);
    }
}

if (!function_exists('wpsitechecker_uninstall_ui_data')) {

    /**
     * Family 3.6.1: what the family's screens keep – the user meta of "Hide for 30 days" (every user) and the cached
     * WordPress.org answer of the hubs (site transient). Called once no other Clearyvo plugin is installed.
     */
    function wpsitechecker_uninstall_ui_data() {
        delete_metadata('user', 0, 'wpsitechecker_pro_hidden', '', true);
        delete_site_transient('cvsc_hub_wporg');
    }
}

if (!function_exists('wpsitechecker_uninstall_hub_installed')) {

    /**
     * Family 3.5: the hub plugins (no checker code, never data providers) under their current and earlier folder names:
     * hub key => folders. The Store Toolkit's working name was "Clearyvo Woo Toolkit" (clearyvo-woo-toolkit).
     *
     * @return array
     */
    function wpsitechecker_uninstall_hub_folders() {
        return [
            'site' => ['clearyvo-site-toolkit'],
            'woo'  => ['clearyvo-store-toolkit', 'clearyvo-woo-toolkit'],
        ];
    }

    /**
     * Family 3.5: is a hub plugin installed (active or not)? Clearyvo Pro keeps the data of a checker that left it (Omnibus
     * Price History) while the Store Toolkit is installed: the checker can be installed again from there.
     *
     * @param string $hub Hub key (site | woo).
     * @return bool
     */
    function wpsitechecker_uninstall_hub_installed($hub) {
        clearstatcache(true);
        $base = wp_normalize_path((string) (realpath(WP_PLUGIN_DIR) ?: WP_PLUGIN_DIR));
        foreach ((array) (wpsitechecker_uninstall_hub_folders()[$hub] ?? []) as $f) {
            if (is_file($base . '/' . $f . '/' . $f . '.php')) return true;
        }
        return false;
    }
}
