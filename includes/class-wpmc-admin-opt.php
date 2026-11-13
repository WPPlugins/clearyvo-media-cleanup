<?php
if (!defined('ABSPATH')) exit;

/**
 * What every edition shows about the optimisation area: the "this is part of Pro" panel, the Pro hint lines and the edition
 * comparison table. The real optimisation screens are in class-wpmc-admin-pro.php, which comes with Clearyvo Pro.
 * Everything here asks WPMC_Edition, never a hard-coded edition name.
 */
final class WPMC_Admin_Opt {

    static function pill($feature) {
        return '<span class="wpmc-pill">' . esc_html(WPMC_Edition::required_name($feature)) . '</span>';
    }

    /** What the other editions see instead of the optimisation screens. */
    static function pro_panel($compact) {
        $items = [
            'compress'      => __('Compresses JPEG and PNG files without changing how they look. The original is backed up and can be restored.', 'clearyvo-media-cleanup'),
            'webp'          => __('Makes WebP and AVIF copies that browsers get automatically, at the same address.', 'clearyvo-media-cleanup'),
            'auto_optimize' => __('New uploads are optimised on their own, a few seconds after the upload.', 'clearyvo-media-cleanup'),
            'background'    => __('The existing library is optimised in the background, without keeping a page open.', 'clearyvo-media-cleanup'),
            'reports'       => __('Reports: how much space and download size was saved, run by run, with a CSV export.', 'clearyvo-media-cleanup'),
        ];
        $l = WPMC_Edition::labels();
        WPSiteChecker_Family::out('<div class="wpmc-panel muted"><h2>' . esc_html__('Faster pages and smaller files', 'clearyvo-media-cleanup') . ' ' . self::pill('compress') . '</h2>');
        if (!$compact) {
            $prod = WPMC_Edition::pro_product();
            $intro = $prod === 'Clearyvo Pro'
                ? __('Optimisation is part of Media Cleanup Pro and of Clearyvo Pro, which includes Media Cleanup Pro. Your edition is shown below.', 'clearyvo-media-cleanup')
                /* translators: %s: name of a Pro package */
                : sprintf(__('Optimisation is part of %s, which is also included in Clearyvo Pro. Your edition is shown below.', 'clearyvo-media-cleanup'), $prod);
            echo '<p>' . esc_html($intro) . '</p>';
        }
        echo '<ul class="wpmc-ticks">';
        foreach ($items as $f => $text) echo '<li><strong>' . esc_html($l[$f]) . '</strong> ' . esc_html($text) . '</li>';
        WPSiteChecker_Family::out('</ul><p class="wpmc-small">' . esc_html(sprintf(/* translators: %s: value */ __('Your edition: %s.', 'clearyvo-media-cleanup'), WPMC_Edition::name())) . ' ' . WPMC_Edition::pro_note('compress') . '</p></div>');
    }

    /** Old name of pro_panel(), kept for Media Cleanup Pro 1.5.9 and older (1.24.5). */
    static function locked_panel($compact) { self::pro_panel($compact); }

    /** One line under the lists of the Free edition: what the next edition adds. */
    static function pro_line($features) {
        $l = WPMC_Edition::labels(); $names = [];
        foreach ($features as $f) if (!WPMC_Edition::has($f)) $names[] = $l[$f];
        if (!$names) return;
        WPSiteChecker_Family::out('<p class="wpmc-hint wpmc-pro-hint">' . esc_html(sprintf(/* translators: %1$s: value, %2$s: value */ __('%1$s: %2$s.', 'clearyvo-media-cleanup'), WPMC_Edition::required_name($features[0]), implode(', ', $names))) . ' ' . WPMC_Edition::pro_note($features[0]) . '</p>');
    }

    /** Edition comparison, built from the same table the code uses. */
    static function editions_table() {
        $l = WPMC_Edition::labels(); $cur = WPMC_Edition::current();
        echo '<table class="widefat striped wpmc-eds" style="max-width:640px"><thead><tr><th>' . esc_html__('Feature', 'clearyvo-media-cleanup') . '</th>';
        foreach (WPMC_Edition::names() as $k => $n) echo '<th class="' . ($k === $cur ? 'cur' : '') . '">' . esc_html($n) . '</th>';
        echo '</tr></thead><tbody>';
        foreach (WPMC_Edition::MIN as $f => $min) {
            echo '<tr><td>' . esc_html($l[$f]) . '</td>';
            foreach (WPMC_Edition::RANK as $k => $rank) echo '<td class="' . ($k === $cur ? 'cur' : '') . '">' . ($rank >= WPMC_Edition::RANK[$min] ? '&#10003;' : '&ndash;') . '</td>';
            echo '</tr>';
        }
        echo '</tbody></table><p class="wpmc-small">' . esc_html__('In every edition each file is checked against the live site before it is moved, you confirm every move, and moved files stay restorable.', 'clearyvo-media-cleanup') . '</p>';
    }


    private static function pro_ready() { return class_exists('WPMC_Admin_Pro', false) && (WPMC_Edition::has('compress') || WPMC_Edition::has('webp')); }

    static function overview_panel() {
        if (!self::pro_ready()) { self::pro_panel(true); return; }
        WPMC_Admin_Pro::overview_panel();
    }

    static function view_optimize() {
        if (!self::pro_ready()) { echo '<h2>' . esc_html__('Faster pages and smaller files', 'clearyvo-media-cleanup') . '</h2>'; self::pro_panel(false); return; }
        WPMC_Admin_Pro::view_optimize();
    }

    static function view_reports() {
        if (!self::pro_ready() || !WPMC_Edition::has('reports')) { self::pro_panel(false); return; }
        WPMC_Admin_Pro::view_reports();
    }
}
