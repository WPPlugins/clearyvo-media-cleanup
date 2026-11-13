<?php
if (!defined('ABSPATH')) exit;

/**
 * Editions: Free and Pro come from ONE code base (the former Plus features are part of Pro). This class is the
 * only place that knows which feature belongs to which edition. The Pro features are in a separate plugin (Media
 * Cleanup Pro, or Clearyvo Pro), which adds its own files and answers 'pro' on the 'wpmc_edition' filter.
 *
 * - To move a feature to another edition, change its entry in MIN below. Nothing else.
 * - To add a feature, add it to MIN and to labels(), then guard the code with has() (screens) and need()
 *   (AJAX handlers: a hidden button must never be the only protection).
 * - Where the edition comes from: the build script (tools/build.py) writes it into the main plugin
 *   file as WPMC_EDITION; a Pro plugin changes it at current() through the 'wpmc_edition'
 *   filter, so the rest of the plugin does not change.
 *
 * Safety is NOT an edition feature: the live check of every file before it is moved, the separate
 * confirmation and the restorable quarantine are the same in all editions and are not listed here.
 */
final class WPMC_Edition {
    const RANK = ['free' => 1, 'pro' => 3];

    /** feature => lowest edition that has it. */
    const MIN = [
        'scan'          => 'free',   // full Media Library scan
        'duplicates'    => 'free',   // duplicate detection
        'stats'         => 'free',   // file size and storage statistics
        'manual_delete' => 'free',   // tick files one by one (or per page) and move them to quarantine
        'preview'       => 'free',   // image previews: everyone sees the picture before it is moved (1.21.7)
        'unused'        => 'free',   // unused Media Library items: list and move the ticked ones (1.24.0; the whole list at once is bulk_delete)
        'families'      => 'pro',    // pictures grouped into families
        'keep_hint'     => 'pro',    // smart KEEP suggestion with the reason
        'auto_select'   => 'pro',    // everything proposed is ticked, across all pages
        'bulk_delete'   => 'pro',    // move a whole list at once
        'webp'          => 'pro',    // WebP and AVIF copies
        'compress'      => 'pro',    // JPEG/PNG compression
        'auto_optimize' => 'pro',    // new uploads are optimised automatically
        'background'    => 'pro',    // optimisation of the existing library in the background
        'reports'       => 'pro',    // optimisation reports
    ];

    static function labels() {
        return [
            'scan'          => __('Check the whole Media Library', 'clearyvo-media-cleanup'),
            'duplicates'    => __('Find duplicate files', 'clearyvo-media-cleanup'),
            'stats'         => __('File size and storage statistics', 'clearyvo-media-cleanup'),
            'manual_delete' => __('Select and remove files by hand', 'clearyvo-media-cleanup'),
            'preview'       => __('Image previews', 'clearyvo-media-cleanup'),
            'unused'        => __('Unused Media Library images', 'clearyvo-media-cleanup'),
            'families'      => __('Pictures grouped into families', 'clearyvo-media-cleanup'),
            'keep_hint'     => __('Smart KEEP suggestion', 'clearyvo-media-cleanup'),
            'auto_select'   => __('Automatic bulk selection', 'clearyvo-media-cleanup'),
            'bulk_delete'   => __('Bulk removal', 'clearyvo-media-cleanup'),
            'webp'          => __('WebP and AVIF copies', 'clearyvo-media-cleanup'),
            'compress'      => __('JPEG/PNG compression', 'clearyvo-media-cleanup'),
            'auto_optimize' => __('Automatic image optimisation', 'clearyvo-media-cleanup'),
            'background'    => __('Background optimisation', 'clearyvo-media-cleanup'),
            'reports'       => __('Optimisation reports', 'clearyvo-media-cleanup'),
        ];
    }

    static function names() {
        return ['free' => __('Free', 'clearyvo-media-cleanup'), 'pro' => __('Pro', 'clearyvo-media-cleanup')];
    }

    private static $cached = null;

    static function current() {
        if (self::$cached === null) {
            $e = defined('WPMC_EDITION') ? (string) WPMC_EDITION : 'free';
            if (function_exists('apply_filters')) $e = (string) apply_filters('wpmc_edition', $e);
            if ($e === 'plus') $e = 'pro';   // Plus was folded into Pro
            // Pro features need the Pro files (Clearyvo Pro); without them the Free edition is shown.
            // Pro features need the Pro files (Clearyvo Pro 1.0.7+, which brings WPMC_Bulk); an older Pro add-on
            // still expects code the free plugin no longer has, so it counts as Free too.
            if ($e === 'pro' && (!class_exists('WPMC_Admin_Pro', false) || !class_exists('WPMC_Bulk', false))) $e = 'free';
            self::$cached = isset(self::RANK[$e]) ? $e : 'free';
        }
        return self::$cached;
    }

    static function name() {
        return self::names()[self::current()];
    }

    static function has($feature) {
        return isset(self::MIN[$feature]) && self::RANK[self::current()] >= self::RANK[self::MIN[$feature]];
    }

    /** Lowest edition that has the feature, as a display name. */
    static function required_name($feature) {
        return self::names()[self::MIN[$feature] ?? 'pro'];
    }

    /** AJAX guard: answers with an error and stops when the current edition lacks the feature. */
    static function need($feature) {
        if (self::has($feature)) return;
        $l = self::labels();
        wp_send_json_error(sprintf(
            /* translators: 1: feature name, 2: edition name */
            __('"%1$s" is part of %2$s.', 'clearyvo-media-cleanup'), $l[$feature] ?? $feature, self::pro_products()));
    }

    /** Where "upgrade" links go: the Clearyvo Pro page (filterable). */
    static function upgrade_url() {
        $u = class_exists('WPSiteChecker_Family') && method_exists('WPSiteChecker_Family', 'shop_url') ? WPSiteChecker_Family::shop_url() : '';
        return (string) apply_filters('wpmc_upgrade_url', $u);
    }

    /**
     * The Pro package to name for a Pro feature: Media Cleanup Pro (Clearyvo Pro 2.x does not contain the Media
     * Cleanup Pro parts); Clearyvo Pro inside a Site Toolkit 0.x bundle. The family decides (pro_offer(), family 3.4.1),
     * so the Pro box, the Pro banner and these notes always name the same product.
     */
    static function pro_product() {
        if (class_exists('WPSiteChecker_Family') && method_exists('WPSiteChecker_Family', 'pro_offer')) return WPSiteChecker_Family::pro_offer('mediachecker');
        if (class_exists('CVSC_Modules', false) && !defined('CVPRO_VERSION')) return 'Clearyvo Pro';
        return 'Media Cleanup Pro';
    }

    /**
     * The products to name where a Pro feature is described (1.24.1): "Media Cleanup Pro or Clearyvo Pro" (Clearyvo Pro
     * 2.1.0+ includes Media Cleanup Pro, owner decision 2026-11-07), or the single product pro_product() names.
     */
    static function pro_products() {
        $p = self::pro_product();
        /* translators: %s: name of the Pro add-on (Media Cleanup Pro) */
        return $p === 'Media Cleanup Pro' ? sprintf(__('%s or Clearyvo Pro', 'clearyvo-media-cleanup'), $p) : $p;
    }

    /** Small "available in Media Cleanup Pro or Clearyvo Pro" note for a Pro feature. Escaped HTML. */
    static function pro_note($feature) {
        $t = sprintf(/* translators: %s: name of a Pro package */ __('Available in %s', 'clearyvo-media-cleanup'), self::pro_products());
        $u = self::upgrade_url();
        return '<span class="wpmc-pro-note">' . ($u !== '' ? '<a href="' . esc_url($u) . '" target="_blank" rel="noopener">' . esc_html($t) . '</a>' : esc_html($t)) . '</span>';
    }

    /** Test helper: forget the cached edition. */
    static function reset() { self::$cached = null; }
}
