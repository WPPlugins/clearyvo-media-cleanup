<?php
/**
 * Clearyvo family framework: every Site Toolkit plugin ships this folder (the Site Toolkit plugin, the separate
 * checker plugins and Clearyvo Pro). Each copy registers itself here and the newest copy is loaded once, so
 * plugins of different ages work together. Copies of version 1.x (older plugins) are compatible: 2.0 keeps their API.
 */
if (!defined('ABSPATH')) exit;

$GLOBALS['wpsitechecker_family'][__DIR__] = '3.6.0';

// The interface is English only for now: ignore any translation file of the family's plugins, wherever it comes from
// (a language pack in wp-content/languages, an older copy of the plugin). Return false from this filter to allow translations.
if (!function_exists('wpsitechecker_english_only')) {
    function wpsitechecker_english_only($override, $domain) {
        static $own = ['clearyvo-site-toolkit', 'clearyvo-seo', 'clearyvo-seo-pro', 'clearyvo-media-cleanup', 'clearyvo-image-alt-seo', 'clearyvo-broken-links', 'clearyvo-pdf-cleanup', 'clearyvo-disk-space', 'clearyvo-site-backup', 'clearyvo-database-cleanup', 'clearyvo-privacy-audit', 'clearyvo-speed-audit', 'clearyvo-plugin-health', 'clearyvo-vulnerability-checker', 'clearyvo-cron-checker', 'clearyvo-admin-speed', 'clearyvo-ssl-checker', 'clearyvo-permalink-checker', 'clearyvo-pro', 'clearyvo-media-cleanup-pro', 'clearyvo-image-alt-seo-pro', 'sitechecker', 'sitechecker-pro', 'mediachecker', 'pdfchecker', 'linkchecker', 'image-alt-seo-checker', 'spacechecker', 'backupchecker', 'database-junkchecker', 'privacychecker', 'speedchecker', 'pluginchecker', 'wp-sitechecker', 'wp-sitechecker-pro', 'wp-pdfchecker', 'wp-linkchecker', 'wp-backupchecker', 'wp-spacechecker', 'wp-image-alt-seo-checker', 'wp-woochecker', 'wpsitechecker', 'wp-mediachecker', 'wp-seochecker-free', 'wp-seochecker-pro', 'wp-pdfchecker-free', 'wp-linkchecker-free', 'wp-backupchecker-free', 'wp-spacechecker-free', 'wp-woochecker-free', 'wp-speedchecker', 'wp-pluginchecker', 'wp-database-junkchecker', 'wp-privacychecker', 'wp-imagesizechecker', 'clearyvo-accessibility-checker', 'clearyvo-carbon-checker', 'clearyvo-email-checker', 'clearyvo-omnibus-price-history', 'clearyvo-site-handbook', 'clearyvo-content-decay-checker', 'clearyvo-embed-checker', 'clearyvo-renewal-checker', 'clearyvo-site-toolkit-pro', 'clearyvo-video-checker', 'clearyvo-font-checker', 'clearyvo-security-checker', 'clearyvo-indexing-checker', 'clearyvo-schema-checker', 'clearyvo-content-checker', 'clearyvo-translation-checker', 'clearyvo-hosting-checker', 'clearyvo-error-log', 'clearyvo-store-toolkit', 'clearyvo-woo-toolkit', 'clearyvo-load-manager', 'clearyvo-product-checker', 'clearyvo-feed-checker', 'clearyvo-store-speed-test-for-woocommerce', 'clearyvo-store-pro', 'productchecker', 'feedchecker', 'clearyvo-woo-pro'];
        return (in_array($domain, $own, true) && apply_filters('wpsitechecker_english_only', true)) ? true : $override;
    }
    add_filter('override_load_textdomain', 'wpsitechecker_english_only', 10, 2);
}

if (!function_exists('wpsitechecker_family_boot')) {
    function wpsitechecker_family_boot() {
        if (class_exists('WPSiteChecker_Family')) return;
        $best = null;
        foreach ((array) $GLOBALS['wpsitechecker_family'] as $dir => $ver) if (!$best || version_compare($ver, $best[1], '>')) $best = [$dir, $ver];
        if (!$best) return;
        define('WPSITECHECKER_FAMILY_DIR', $best[0]);
        define('WPSITECHECKER_FAMILY_VERSION', $best[1]);
        require_once $best[0] . '/class-family.php';
        WPSiteChecker_Family::init();
        // License and updates come only with Clearyvo Pro (and older Pro add-ons): newest copy that has them.
        $lic = null;
        foreach ((array) $GLOBALS['wpsitechecker_family'] as $dir => $ver) if (is_file($dir . '/class-family-license.php') && (!$lic || version_compare($ver, $lic[1], '>'))) $lic = [$dir, $ver];
        if ($lic) { require_once $lic[0] . '/class-family-license.php'; WPSiteChecker_Family_License::init(); }
    }
}
if (!function_exists('wpsitechecker_boot_copy')) {
    /**
     * Start checker $id (module id: media, ssl, seo...): stable contract v1, defined by the first family 3.0+ copy.
     * With family 3.0+ loaded, the newest registered copy starts (WPSiteChecker_Family::boot_copy). While a family
     * 2.x class is loaded (only possible in the request that activates a 3.0 plugin next to older ones), this
     * plugin's own copy starts the 2.x way.
     *
     * @param string $id   Module id.
     * @param string $main Main file of the caller's copy (fallback only).
     * @return bool The checker's code runs.
     */
    function wpsitechecker_boot_copy($id, $main = '') {
        if (class_exists('WPSiteChecker_Family', false) && method_exists('WPSiteChecker_Family', 'boot_copy')) return WPSiteChecker_Family::boot_copy($id);
        $all = isset($GLOBALS['wpsitechecker_copies'][$id]) && is_array($GLOBALS['wpsitechecker_copies'][$id]) ? $GLOBALS['wpsitechecker_copies'][$id] : [];
        foreach ($all as $c) {
            if (!is_array($c) || empty($c['boot']) || empty($c['dir']) || ($main !== '' && ($c['main'] ?? '') !== $main)) continue;
            foreach ((array) ($c['files'] ?? ['includes/bootstrap.php']) as $f) if (is_readable($c['dir'] . '/' . $f)) require_once $c['dir'] . '/' . $f;
            if (!function_exists($c['boot']) || !function_exists('wpsitechecker_boot_args')) return false;
            call_user_func_array($c['boot'], wpsitechecker_boot_args($c['boot'], $c['main'], !empty($c['in_core'])));
            return true;
        }
        return false;
    }
}

// Priority 0: the Site Toolkit plugin starts its modules at priority 1 and they use the family class. An older copy
// that was loaded first hooked the same function at priority 5; running it earlier as well is harmless (it loads once).
add_action('plugins_loaded', 'wpsitechecker_family_boot', 0);
