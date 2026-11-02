<?php
if (!defined('ABSPATH')) exit;

/**
 * Admin screen. One overview page that answers three questions in order: has the site been scanned,
 * what can be removed (and one button to do it), what only needs a look. Detail lists open from there
 * and always lead back to the overview.
 */
final class WPMC_Admin {
    private static $hook = '';   // the screen id WordPress gives the page: it depends on the menu it sits in
    const VIEWS = ['exact', 'orphan', 'visual', 'orig', 'similar', 'regdup', 'heavy', 'speed', 'reports', 'quarantine', 'settings'];
    const HEAVY_BYTES = 307200;   // a served image above 300 KB is heavy
    const MAX_PX = 2560;          // longest side above WordPress' own big-image threshold

    /** Headline numbers for the Site Toolkit overview (Site health dial). */
    static function health_row($rows) {
        $row = ['id' => 'mediachecker', 'url' => 'admin.php?page=wp-mediachecker', 'score' => null, 'headline' => __('No scan yet', 'clearyvo-media-cleanup'), 'todo' => __('Run the first scan', 'clearyvo-media-cleanup'),
            'why' => __('Share of the image data that is duplicate or not used anywhere. Counted against at least 5 MB of images. 40% or more scores 0.', 'clearyvo-media-cleanup')];
        $l = get_option(WPMC_Scan::LAST);
        if (is_array($l) && !empty($l['ts']) && !empty($l['total'][1])) {
            // Live: files moved to the quarantine since the scan no longer count.
            global $wpdb;
            $live = $wpdb->get_row($wpdb->prepare("SELECT COUNT(*) c, COALESCE(SUM(size),0) s FROM %i WHERE decision='candidate'", WPMC_DB::t('files')));
            $n = (int) ($live->c ?? 0); $b = (int) ($live->s ?? 0);
            $row['score'] = (int) round(100 * max(0, 1 - 2.5 * $b / max(5242880, (int) $l['total'][1]))); $row['ts'] = (int) $l['ts'];
            $row['headline'] = $n ? sprintf(/* translators: %1$s: value, %2$s: value */ _n('%1$s file (%2$s) can be removed', '%1$s files (%2$s) can be removed', $n, 'clearyvo-media-cleanup'), WPSiteChecker_Family::num($n), WPSiteChecker_Family::size($b, 1)) : __('No unused or duplicate files', 'clearyvo-media-cleanup');
            $row['todo'] = $n ? __('Check them and move them to the quarantine', 'clearyvo-media-cleanup') : '';
        }
        $rows[] = $row; return $rows;
    }

    static function init() {
        add_filter('wpsitechecker_health', [__CLASS__, 'health_row']);
        add_action('init', [__CLASS__, 'textdomain']);
        add_action('admin_menu', [__CLASS__, 'menu']);
        add_filter('wpsitechecker_tools', function ($t) { $t['mediachecker'] = ['url' => 'admin.php?page=wp-mediachecker', 'version' => WPMC_VERSION, 'edition' => defined('WPMC_EDITION') ? WPMC_EDITION : 'free']; return $t; });
        add_action('admin_init', function () {   // the page used to live under Media: keep old bookmarks working
            global $pagenow;
            if ($pagenow === 'upload.php' && isset($_GET['page']) && sanitize_key(wp_unslash($_GET['page'])) === 'wp-mediachecker') { wp_safe_redirect(self::url()); exit; }   // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- redirect only.
        });
        add_action('admin_init', [__CLASS__, 'admin_init']);
        add_action('admin_enqueue_scripts', [__CLASS__, 'enqueue']);
        add_action('admin_post_wpmc_settings', [__CLASS__, 'save_settings']);
        add_filter('plugin_action_links_' . plugin_basename(WPMC_FILE), [__CLASS__, 'action_links']);
        add_action('wp_ajax_wpmc_scan_start',  ['WPMC_Scan', 'ajax_start']);
        add_action('wp_ajax_wpmc_scan_step',   ['WPMC_Scan', 'ajax_step']);
        add_action('wp_ajax_wpmc_scan_cancel', ['WPMC_Scan', 'ajax_cancel']);
        add_action('wp_ajax_wpmc_q_run',       ['WPMC_Quarantine', 'ajax_run']);
        add_action('wp_ajax_wpmc_q_restore',   ['WPMC_Quarantine', 'ajax_restore']);
        add_action('wp_ajax_wpmc_q_purge',     ['WPMC_Quarantine', 'ajax_purge']);
        add_action('wp_ajax_wpmc_q_retention', ['WPMC_Quarantine', 'ajax_retention']);
        add_action('wp_ajax_wpmc_promo_hide',  [__CLASS__, 'ajax_promo_hide']);
    }

    static function textdomain() {
        // WordPress loads the translations of plugins hosted on WordPress.org by itself (since 4.6).
    }

    /**
     * A navigation parameter of the plugin's own admin page (view, page number, "saved" notice). Read-only:
     * it only picks what is displayed and never changes data, so it carries no nonce.
     */
    private static function nav_arg($key) {
        return isset($_GET[$key]) ? sanitize_key(wp_unslash($_GET[$key])) : '';   // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display-only navigation, no data is changed.
    }

    static function auth() {
        if (!current_user_can('manage_options')) wp_send_json_error(__('Administrator access required.', 'clearyvo-media-cleanup'), 403);
        check_ajax_referer('wpmc_nonce', 'nonce');
    }

    static function admin_init() {
        if (!current_user_can('manage_options')) return;
        WPMC_DB::maybe_install();
        if (!wp_next_scheduled('wpmc_purge_event')) wp_schedule_event(time() + HOUR_IN_SECONDS, 'daily', 'wpmc_purge_event');
    }

    static function menu() {
        // One entry in the Site Toolkit menu (or, when it is the only family plugin, its own top-level menu): not under Media.
        if (class_exists('WPSiteChecker_Family')) self::$hook = WPSiteChecker_Family::add_page('mediachecker', 'manage_options', [__CLASS__, 'page'], 81);
        else self::$hook = add_menu_page('Media Cleanup', 'Media Cleanup', 'manage_options', 'wp-mediachecker', [__CLASS__, 'page'], 'dashicons-images-alt2', 81);
    }

    static function action_links($links) {
        array_unshift($links, '<a href="' . esc_url(self::url()) . '">' . esc_html__('Open', 'clearyvo-media-cleanup') . '</a>');
        return $links;
    }

    static function url(array $args = []) {
        return add_query_arg(array_merge(['page' => 'wp-mediachecker'], $args), admin_url('admin.php'));
    }

    static function enqueue($hook) {
        if (!self::$hook || $hook !== self::$hook) return;
        wp_register_style('wpmc-admin', false, [], WPMC_VERSION);
        wp_enqueue_style('wpmc-admin');
        wp_add_inline_style('wpmc-admin', self::css());
        wp_add_inline_style('wpmc-admin', '/* Vivid family palette: grass green, sun yellow, orange, pink, blue, purple */.wpmc-panel{border-left-width:5px}.wpmc-panel.muted{border-left-color:#ec4899}.wpmc-tile{border-top-width:4px}.wpmc-tiles .wpmc-tile:nth-child(6n+1){border-top-color:#3b82f6}.wpmc-tiles .wpmc-tile:nth-child(6n+2){border-top-color:#8b5cf6}.wpmc-tiles .wpmc-tile:nth-child(6n+3){border-top-color:#22c55e}.wpmc-tiles .wpmc-tile:nth-child(6n+4){border-top-color:#f97316}.wpmc-tiles .wpmc-tile:nth-child(6n+5){border-top-color:#ec4899}.wpmc-tiles .wpmc-tile:nth-child(6n+6){border-top-color:#facc15}.wpmc-tiles .wpmc-tile.ok{border-top-color:#22c55e}.wpmc-tiles .wpmc-tile.act{border-top-color:#facc15}.wpmc-tiles .wpmc-tile.err{border-top-color:#ef4444}.wpmc-bar>div{background:linear-gradient(90deg,#22c55e,#3b82f6)}.wpmc-steps li.now{box-shadow:inset 0 -3px 0 #2563eb}.wpmc-steps li.done{box-shadow:inset 0 -3px 0 #22c55e}.wpmc-cards .wpmc-card{border-top-width:4px}');
        wp_add_inline_style('wpmc-admin', self::promo_css());
        wp_enqueue_script('wpmc-admin', plugins_url('assets/admin.js', WPMC_FILE), [], WPMC_VERSION, true);
        $days = WPMC_DB::settings()['retention'];
        wp_localize_script('wpmc-admin', 'WPMC', [
            'ajax' => admin_url('admin-ajax.php'), 'nonce' => wp_create_nonce('wpmc_nonce'),
            'retention' => $days, 'quarantineUrl' => self::url(['view' => 'quarantine']),
            'i18n' => [
                'starting'      => __('Starting…', 'clearyvo-media-cleanup'),
                'retrying'      => /* translators: %1$d: number, %2$s: value */ __('Connection problem, retrying (%1$d/5): %2$s', 'clearyvo-media-cleanup'),
                'finished'      => __('Scan finished. Loading the results…', 'clearyvo-media-cleanup'),
                'error'         => /* translators: %s: value */ __('Error: %s. Reload the page; the scan can be resumed from where it stopped.', 'clearyvo-media-cleanup'),
                'cancelConfirm' => __('Stop the scan? Its progress is discarded.', 'clearyvo-media-cleanup'),
                'selected'      => /* translators: %d: number */ __('%d selected', 'clearyvo-media-cleanup'),
                'nothingSel'    => __('Select at least one file first.', 'clearyvo-media-cleanup'),
                'checking'      => /* translators: %1$d: number, %2$d: number */ __('Checking each file against the live site (nothing is moved yet)… %1$d checked, %2$d can be moved', 'clearyvo-media-cleanup'),
                'noneOk'        => __('No file passed the safety checks, so nothing was moved. The reasons are listed below.', 'clearyvo-media-cleanup'),
                'confirmMove'   => __("%1\$d file(s), %2\$s, passed every check.\n\nMove them to quarantine?\n\nThey disappear from the uploads folder now and are deleted for good after %3\$d days. Until then you can put any of them back with one click.", 'clearyvo-media-cleanup'),
                'cancelled'     => __('Cancelled. Nothing was moved.', 'clearyvo-media-cleanup'),
                'moving'        => /* translators: %1$d: number, %2$s: value */ __('Moving… %1$d moved (%2$s)', 'clearyvo-media-cleanup'),
                'done'          => /* translators: %1$d: number, %2$s: value, %3$d: number */ __('Done: %1$d file(s), %2$s moved to quarantine. You can restore them for %3$d days.', 'clearyvo-media-cleanup'),
                'skippedHead'   => __('Left in place by the safety checks:', 'clearyvo-media-cleanup'),
                'more'          => __('(more, same reasons)', 'clearyvo-media-cleanup'),
                'eg'            => __('e.g.', 'clearyvo-media-cleanup'),
                'purgeConfirm'  => /* translators: %d: number */ __('Delete %d file(s) for good? This cannot be undone.', 'clearyvo-media-cleanup'),
                'noAnswer'      => /* translators: %d: number */ __('The server did not answer within %d s', 'clearyvo-media-cleanup'),
                'network'       => __('Network error', 'clearyvo-media-cleanup'),
                'badResponse'   => /* translators: %d: number */ __('Unexpected server response (HTTP %d)', 'clearyvo-media-cleanup'),
                'reqFailed'     => __('Request failed', 'clearyvo-media-cleanup'),
                'openQ'         => __('Open the quarantine', 'clearyvo-media-cleanup'),
                'webpProgress'  => /* translators: %1$d: number, %2$s: value, %3$d: number */ __('Creating WebP and AVIF copies… %1$d WebP made, %2$s smaller, %3$d files left to check', 'clearyvo-media-cleanup'),
                'webpDone'      => /* translators: %1$d: number, %2$s: value */ __('Done: %1$d WebP copies made (and AVIF where possible), %2$s less to download.', 'clearyvo-media-cleanup'),
                'webpRemoveQ'   => __('Remove all WebP and AVIF copies made by this plugin and stop serving them? The original images are not touched.', 'clearyvo-media-cleanup'),
                'webpRemoving'  => __('Removing WebP and AVIF copies…', 'clearyvo-media-cleanup'),
                'webpRemoved'   => __('All WebP and AVIF copies removed. Browsers get the original images again.', 'clearyvo-media-cleanup'),
                'testOk'        => __('working (checked just now: the browser received WebP)', 'clearyvo-media-cleanup'),
                'testFail'      => __('NOT working: the server still sends the original format. Your .htaccess rules are probably ignored (Nginx, or a proxy that serves files itself). Nothing breaks; visitors simply get the originals.', 'clearyvo-media-cleanup'),
                'testUnknown'   => __('could not be checked', 'clearyvo-media-cleanup'),
                'failedHead'    => __('Could not convert:', 'clearyvo-media-cleanup'),
                'pickCount'     => /* translators: %1$d: number, %2$d: number, %3$s: value */ __('%1$d of %2$d selected (%3$s)', 'clearyvo-media-cleanup'),
                'pickNone'      => __('Nothing is selected.', 'clearyvo-media-cleanup'),
                'cmpProgress'   => /* translators: %1$d: number, %2$d: number, %3$s: value, %4$d: number */ __('Compressing… %1$d files looked at, %2$d compressed, %3$s freed, %4$d left to check', 'clearyvo-media-cleanup'),
                'cmpDone'       => /* translators: %1$d: number, %2$s: value */ __('Done: %1$d files compressed, %2$s freed.', 'clearyvo-media-cleanup'),
                'cmpUndoQ'      => __('Put the original files back for every compressed image that still has its backup? Compressed files are replaced by the originals.', 'clearyvo-media-cleanup'),
                'cmpUndoing'    => /* translators: %d: number */ __('Restoring originals… %d restored', 'clearyvo-media-cleanup'),
                'cmpUndone'     => /* translators: %d: number */ __('Done: %d original file(s) restored.', 'clearyvo-media-cleanup'),
                'cmpFailedHead' => __('Left as they are because of a problem:', 'clearyvo-media-cleanup'),
                'cmpStalled'    => __('The number of files left does not go down. Stopped; see the problem list in the report.', 'clearyvo-media-cleanup'),
            ],
        ]);
    }

    static function save_settings() {
        if (!current_user_can('manage_options')) wp_die(esc_html__('Access denied.', 'clearyvo-media-cleanup'), 403);
        check_admin_referer('wpmc_settings');
        if (isset($_POST['webp_quality']) && WPMC_Edition::has('webp') && class_exists('WPMC_Optimize', false)) {
            WPMC_Optimize::save_setting('quality', max(50, min(95, absint($_POST['webp_quality']))));
            WPMC_Optimize::save_setting('avif', !empty($_POST['avif']));
            if (isset($_POST['avif_quality'])) WPMC_Optimize::save_setting('avif_quality', max(30, min(90, absint($_POST['avif_quality']))));
        }
        update_option('wpmc_settings', [
            'retention'  => WPMC_DB::snap_retention(isset($_POST['retention']) ? absint($_POST['retention']) : 30),
            'grace_days' => isset($_POST['grace_days']) ? absint($_POST['grace_days']) : 7,
        ], false);
        wp_safe_redirect(self::url(['view' => 'settings', 'saved' => 1]));
        exit;
    }

    private static function css() {
        return '.wpmc{max-width:1100px}.wpmc *,.wpmc *:before{box-sizing:border-box}.wpmc-row>div:last-child{text-align:right}.wpmc h1 small{font-size:13px;color:#646970;font-weight:400;margin-left:6px}
.wpmc-lead{font-size:14px;max-width:820px;color:#3c434a}
.wpmc-steps{display:flex;gap:0;margin:18px 0 6px;padding:0;list-style:none;max-width:820px;counter-reset:s}
.wpmc-steps li{flex:1;position:relative;padding:8px 10px 8px 40px;background:#fff;border:1px solid #dcdcde;margin-right:-1px;font-size:13px;color:#646970;counter-increment:s;line-height:1.35}
.wpmc-steps li:before{content:counter(s);position:absolute;left:10px;top:50%;transform:translateY(-50%);width:22px;height:22px;border-radius:50%;background:#dcdcde;color:#3c434a;text-align:center;line-height:22px;font-weight:600}
.wpmc-steps li.done:before{background:#22c55e;color:#fff;content:"\2713"}.wpmc-steps li.now{color:#1d2327;font-weight:600}.wpmc-steps li.now:before{background:#2563eb;color:#fff}
.wpmc-steps small{display:block;font-weight:400;color:#646970}
.wpmc-panel{background:#fff;border:1px solid #dcdcde;border-left-width:4px;border-radius:4px;padding:16px 20px;margin:16px 0;max-width:980px}
.wpmc-panel h2{margin:0 0 6px;font-size:17px}.wpmc-panel>p:first-of-type{margin-top:0}
.wpmc-panel.ok{border-left-color:#22c55e}.wpmc-panel.act{border-left-color:#facc15}.wpmc-panel.info{border-left-color:#3b82f6}.wpmc-panel.muted{border-left-color:#c3c4c7}.wpmc-panel.err{border-left-color:#ef4444}
.wpmc-big{font-size:28px;font-weight:600;line-height:1.2;margin:4px 0 2px}.wpmc-big small{font-size:14px;font-weight:400;color:#646970}
.wpmc-rows{border-top:1px solid #f0f0f1;margin:12px 0}
.wpmc-row{display:grid;grid-template-columns:1fr 110px 170px;gap:14px;align-items:center;padding:12px 0;border-bottom:1px solid #f0f0f1}
.wpmc-row strong{font-size:14px}.wpmc-row p{margin:2px 0 0;color:#50575e;font-size:13px}.wpmc-row .num{text-align:right;font-size:14px;white-space:nowrap}.wpmc-row .num b{display:block;font-size:16px}
.wpmc-row.zero{opacity:.55}
.wpmc-cta{display:flex;flex-wrap:wrap;gap:10px;align-items:center;margin-top:14px}.wpmc-cta .button-hero{font-size:15px!important}
.wpmc-hint{font-size:12px;color:#646970;max-width:620px}
.wpmc-bar{height:12px;background:#dcdcde;border-radius:6px;max-width:560px;overflow:hidden;margin:12px 0 6px}
.wpmc-bar>div{height:100%;width:0;background:#2563eb;transition:width .3s}
.wpmc-back{display:inline-block;margin:10px 0 4px;text-decoration:none}
.wpmc-explain{display:grid;grid-template-columns:1fr 1fr;gap:16px}.wpmc-explain h3{margin:0 0 4px;font-size:13px;text-transform:uppercase;letter-spacing:.03em;color:#646970}.wpmc-explain p{margin:0}
.wpmc-group{background:#fff;border:1px solid #dcdcde;border-radius:6px;padding:14px;margin:14px 0}
.wpmc-group-h{display:flex;justify-content:space-between;gap:10px;flex-wrap:wrap;font-size:13px;color:#50575e}.wpmc-group-h b{color:#1d2327}
.wpmc-cards{display:grid;grid-template-columns:repeat(auto-fill,minmax(220px,1fr));gap:12px;margin-top:10px}
.wpmc-card{border:1px solid #dcdcde;border-radius:6px;padding:10px;min-width:0;background:#fff;position:relative}
.wpmc-card.keep{border-color:#22c55e;background:#f0fdf4}.wpmc-card.candidate{border-color:#facc15;background:#fefce8}.wpmc-card.similar{border-color:#3b82f6;background:#eff6ff}.wpmc-card.quarantined{opacity:.5}
.wpmc-card.sel{outline:3px solid #2563eb;outline-offset:-1px}
.wpmc-prev{display:block;width:100%;height:140px;object-fit:contain;background:#f6f7f7 repeating-conic-gradient(#eee 0 25%,#fff 0 50%) 50%/16px 16px;border-radius:4px}
.wpmc-card code{display:block;margin-top:6px;font-size:11px;overflow-wrap:anywhere;background:none;padding:0;color:#50575e}
.wpmc-badge{display:inline-block;font-size:11px;font-weight:600;padding:3px 8px;border-radius:10px;margin-top:8px;background:#f0f0f1;color:#3c434a;letter-spacing:.02em}
.wpmc-badge.keep{background:#dcfce7;color:#15803d}.wpmc-badge.candidate{background:#fef08a;color:#854d0e}.wpmc-badge.similar{background:#dbeafe;color:#1e40af}
.wpmc-meta{font-size:12px;color:#50575e;margin-top:4px;line-height:1.4}
.wpmc-pick{display:flex;gap:6px;align-items:center;margin-top:8px;font-weight:600;cursor:pointer}
.wpmc-toolbar{position:sticky;top:32px;z-index:5;background:#fff;border:1px solid #c3c4c7;border-radius:4px;padding:10px 12px;margin:12px 0;display:flex;gap:8px;flex-wrap:wrap;align-items:center;box-shadow:0 2px 6px rgba(0,0,0,.05)}
.wpmc-toolbar .sp{flex:1}
.wpmc-msg{max-width:980px;font-size:13px;margin:8px 0}.wpmc-msg:empty{display:none}.wpmc-msg{background:#fff;border-left:4px solid #3b82f6;padding:10px 14px}
.wpmc-log{max-width:980px;font-size:12px}.wpmc-small{font-size:12px;color:#50575e}
.wpmc-table td{vertical-align:middle}.wpmc-thumb{display:block;width:72px;height:54px;object-fit:contain;background:#f6f7f7;border:1px solid #dcdcde;border-radius:3px}.wpmc-table .wpmc-prev-col{width:80px}
.wpmc-promo-box{position:relative;max-width:1100px}.wpmc-promo-box .wpsc-promo{padding-right:130px}.wpmc-promo-x{position:absolute;top:12px;right:16px;font-size:12px;color:#646970!important;text-decoration:underline}
.wpmc details{max-width:980px;margin:10px 0;background:#fff;border:1px solid #dcdcde;border-radius:4px;padding:0 16px}.wpmc summary{cursor:pointer;padding:12px 0;font-weight:600}
.wpmc details[open] summary{border-bottom:1px solid #f0f0f1;margin-bottom:10px}
.wpmc-legend dl{display:grid;grid-template-columns:max-content 1fr;gap:8px 14px;align-items:center;margin:8px 0}.wpmc-legend dt{margin:0}.wpmc-legend dd{margin:0;font-size:13px;color:#3c434a}.wpmc-legend .wpmc-badge{margin-top:0}.wpmc-legend p{margin:6px 0 0}
.wpmc-where{font-size:12px;margin-top:6px;padding:6px 8px;background:#fff;border:1px solid #dcfce7;border-radius:4px}.wpmc-where ul{margin:2px 0 0 16px;list-style:disc}.wpmc-where li{margin:1px 0;overflow-wrap:anywhere}
.wpmc-pager{margin:10px 0;display:flex;gap:6px;align-items:center}
.wpmc-ret{display:inline-flex;align-items:center;gap:8px;position:relative}.wpmc-ret-l{font-size:12px;color:#50575e}
.wpmc-ret .seg{display:inline-flex;border:1px solid #8c8f94;border-radius:4px;overflow:hidden}
.wpmc-ret label{margin:0;cursor:pointer}.wpmc-ret input{position:absolute;opacity:0;pointer-events:none}
.wpmc-ret label span{display:block;padding:4px 11px;font-size:13px;line-height:20px;background:#fff;color:#2c3338;border-right:1px solid #dcdcde}
.wpmc-ret label:last-child span{border-right:0}.wpmc-ret input:checked+span{background:#2563eb;color:#fff}.wpmc-ret input:focus-visible+span{outline:2px solid #2563eb;outline-offset:-2px}.wpmc-ret input:disabled+span{opacity:.6}
.wpmc-left{display:block;font-size:11px;color:#646970}.wpmc-left.soon{color:#dc2626;font-weight:600}

.wpmc-pill{display:inline-block;font-size:11px;font-weight:600;padding:2px 8px;border-radius:10px;background:#ede9fe;color:#6d28d9;vertical-align:middle;letter-spacing:.02em}
.wpmc-lock{display:inline-block;font-size:12px;color:#6d28d9}.wpmc-lock a{color:inherit}.wpmc-upsell{margin:8px 0}
.wpmc-ticks{margin:8px 0 8px 18px;list-style:disc;max-width:760px}.wpmc-ticks li{margin:4px 0;font-size:13px;color:#3c434a}
.wpmc-tiles{display:grid;grid-template-columns:repeat(auto-fit,minmax(170px,1fr));gap:12px;margin:10px 0;max-width:900px}
.wpmc-tile{border:1px solid #dcdcde;border-radius:6px;padding:12px 14px;background:#fff}.wpmc-tile b{display:block;font-size:22px;line-height:1.2}.wpmc-tile span{font-size:12px;color:#50575e}
.wpmc-eds th.cur,.wpmc-eds td.cur{background:#eff6ff;font-weight:600}.wpmc-eds td,.wpmc-eds th{text-align:center}.wpmc-eds td:first-child,.wpmc-eds th:first-child{text-align:left}
.wpmc-cmp{min-width:200px}.wpmc-cmp>div{position:relative;height:16px;margin:2px 0}.wpmc-cmp i{display:block;height:100%;border-radius:3px}.wpmc-cmp .b i{background:#c3c4c7}.wpmc-cmp .a i{background:#2563eb}.wpmc-cmp span{position:absolute;left:6px;top:0;font-size:11px;line-height:16px;color:#1d2327;mix-blend-mode:normal}
@media (max-width:782px){.wpmc-legend dl{grid-template-columns:1fr}.wpmc-legend dd{margin-bottom:6px}.wpmc-row{grid-template-columns:1fr}.wpmc-row>div:last-child{text-align:left}.wpmc-row .num{text-align:left}.wpmc-explain{grid-template-columns:1fr}.wpmc-steps{flex-direction:column}.wpmc-toolbar{top:46px}}';
    }

    // ---- small helpers ------------------------------------------------------------------

    static function n($x) { return WPSiteChecker_Family::num((int) $x); }
    static function sz($x) { return WPSiteChecker_Family::size((int) $x, (int) $x >= 1048576 ? 1 : 0) ?: '0 B'; }
    private static function dec($last, $k) { return $last['dec'][$k] ?? [0, 0]; }

    /** 3 / 7 / 10 / 30 days: how long a moved file stays restorable. Saved at once; the page reloads to show the new wording. */
    static function retention_control() {
        $cur = WPMC_DB::settings()['retention'];
        $h = '<span class="wpmc-ret" role="radiogroup" aria-label="' . esc_attr__('Delete for good after', 'clearyvo-media-cleanup') . '"><span class="wpmc-ret-l">' . esc_html__('Delete for good after', 'clearyvo-media-cleanup') . '</span><span class="seg">';
        foreach (WPMC_DB::RETENTION as $d) {
            $h .= '<label><input type="radio" name="wpmc-ret" value="' . (int) $d . '"' . checked($cur, $d, false) . '><span>' . esc_html(sprintf(/* translators: %d: number */ _n('%d day', '%d days', $d, 'clearyvo-media-cleanup'), $d)) . '</span></label>';
        }
        return $h . '</span></span>';
    }

    /** Checkbox of a proposed file: ticked from the start, unless the user un-ticked it (kept on the server, so it holds on every page). */
    static function pick_box($r) {
        if (class_exists('WPMC_Bulk', false)) return WPMC_Bulk::pick_box($r);   // Clearyvo Pro: ticked from the start, held across pages
        return '<input type="checkbox" class="wpmc-cb" value="' . (int) $r->id . '" data-size="' . (int) $r->size . '" aria-label="' . esc_attr(sprintf(/* translators: %s: file path */ __('Select %s', 'clearyvo-media-cleanup'), (string) ($r->rel_path ?? ''))) . '">';
    }

    /** How long "Hide for 30 days" keeps the Pro banner away, per admin user. */
    const PROMO_HIDE = 30 * DAY_IN_SECONDS;

    private static function promo_hidden() {
        return (int) get_user_meta(get_current_user_id(), 'wpmc_promo_hidden', true) > time();
    }

    /** Illustration of the Pro banners: a bundled SVG drawn as the first item of the banner row. */
    private static function promo_css() {
        $art = function ($f) { return 'url("' . esc_url(plugins_url('assets/' . $f, WPMC_FILE) . '?ver=' . WPMC_VERSION) . '")'; };
        return '.wpmc-promo-box .wpsc-promo::before{content:"";flex:none;width:240px;height:150px;background:no-repeat center/contain}'
            . '.wpmc-promo-box.is-family .wpsc-promo::before{background-image:' . $art('promo-family.svg') . '}'
            . '.wpmc-promo-box.is-optimize .wpsc-promo::before{background-image:' . $art('promo-optimize.svg') . '}'
            . '@media (max-width:782px){.wpmc-promo-box .wpsc-promo{padding-right:18px}.wpmc-promo-box .wpsc-promo::before{width:192px;height:120px}.wpmc-promo-x{position:static;display:block;margin:-6px 0 12px}}';
    }

    /** AJAX: the admin closed the Pro banner. It stays away for 30 days for this user. */
    static function ajax_promo_hide() {
        self::auth();
        update_user_meta(get_current_user_id(), 'wpmc_promo_hidden', time() + self::PROMO_HIDE);
        wp_send_json_success();
    }

    /** Pro banner above a list: what Pro adds to the same list. The free list works fully without it; it can be hidden. */
    static function promo($kind) {
        if (self::bulk() && $kind !== 'heavy') return;
        if ($kind === 'heavy' && WPMC_Edition::has('compress')) return;
        if (self::promo_hidden()) return;
        if (!method_exists('WPSiteChecker_Family', 'pro_banner')) { WPMC_Admin_Opt::upsell_line($kind === 'heavy' ? ['compress', 'webp', 'auto_optimize'] : ['bulk_delete', 'auto_select', 'families', 'keep_hint']); return; }
        ob_start();
        if ($kind === 'heavy') {
            WPSiteChecker_Family::pro_banner('mediachecker',
                __('Make these images lighter right here', 'clearyvo-media-cleanup'),
                __('No downloading, editing and uploading again: Pro shrinks the images on the server and keeps a verified backup of every original.', 'clearyvo-media-cleanup'),
                [__('JPEG/PNG compression with backups', 'clearyvo-media-cleanup'), __('WebP and AVIF copies at the same address', 'clearyvo-media-cleanup'), __('New uploads optimised automatically', 'clearyvo-media-cleanup'), __('The existing library optimised in the background', 'clearyvo-media-cleanup')]);
        } else {
            WPSiteChecker_Family::pro_banner('mediachecker',
                __('Clean up a big library in one step', 'clearyvo-media-cleanup'),
                __('Pro groups every copy of a picture together, tells you which one to keep and why, and moves the whole list to the quarantine at once. The same safety checks run before every move.', 'clearyvo-media-cleanup'),
                [__('Pictures grouped with all their copies', 'clearyvo-media-cleanup'), __('KEEP suggestion with its reason', 'clearyvo-media-cleanup'), __('Everything proposed ticked at once, across all pages', 'clearyvo-media-cleanup'), __('Image compression and WebP/AVIF copies', 'clearyvo-media-cleanup')]);
        }
        $banner = (string) ob_get_clean();
        if (trim($banner) === '') return;   // a Pro add-on that covers this checker shows no banner
        // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- printed by pro_banner(), which escapes every part.
        echo '<div class="wpmc-promo-box ' . ($kind === 'heavy' ? 'is-optimize' : 'is-family') . '">' . $banner
            . '<button type="button" class="button-link wpmc-promo-x">' . esc_html__('Hide for 30 days', 'clearyvo-media-cleanup') . '</button></div>';
    }

    /** Header cell of the preview column. Clearyvo Pro may draw its own. */
    static function preview_head() {
        if (self::bulk() && method_exists('WPMC_Bulk', 'preview_head')) return WPMC_Bulk::preview_head();
        return '<th class="wpmc-prev-col">' . esc_html__('Preview', 'clearyvo-media-cleanup') . '</th>';
    }

    /**
     * Small preview of a listed file (all editions). Lazy loaded, opens the full file in a new tab.
     * $small: for big files (heavy images, full-size originals) show the Media Library thumbnail of the same picture
     * instead of loading the multi-megabyte file 50 times on one page.
     */
    static function preview_cell($r, $small = false) {
        if (self::bulk() && method_exists('WPMC_Bulk', 'preview_cell')) return WPMC_Bulk::preview_cell($r);
        $full = self::preview_url((string) $r->path);
        if ($full === '') return '<td class="wpmc-prev-col">&ndash;</td>';
        $src = '';
        if ($small && (int) $r->att_id > 0) $src = (string) wp_get_attachment_image_url((int) $r->att_id, 'thumbnail');
        if ($src === '') $src = $full;
        return '<td class="wpmc-prev-col"><a href="' . esc_url($full) . '" target="_blank" rel="noopener" title="' . esc_attr__('Open the file in a new tab', 'clearyvo-media-cleanup') . '"><img class="wpmc-thumb" src="' . esc_url($src) . '" alt="" loading="lazy" decoding="async" width="72" height="54"></a></td>';
    }

    /** Public URL of an image in uploads, or '' (not an image, unsafe path, or the file is gone). */
    private static function preview_url($rel) {
        if (WPMC_Images::abs_path($rel) === null || WPMC_Images::uploads()['url'] === '') return '';
        return self::file_url($rel);
    }

    /** Clearyvo Pro adds previews, the kept copy and whole-list moves (its code is not part of this plugin). */
    private static function bulk() { return class_exists('WPMC_Bulk', false); }

    /** Stored reasons are English keys; show them in the admin's language. */
    static function reason_text($reason) {
        $map = [
            'KEEP ACTIVE (also highest resolution)' => __('Kept: this is the copy the site uses, and it has the best resolution.', 'clearyvo-media-cleanup'),
            'KEEP ACTIVE' => __('Kept: this is the copy the site uses.', 'clearyvo-media-cleanup'),
            'KEEP: highest resolution copy' => __('Kept: this copy has the best resolution.', 'clearyvo-media-cleanup'),
            'Another file of the same Media Library image' => __('Another file of the same Media Library item.', 'clearyvo-media-cleanup'),
            'Registered duplicate in the Media Library: merge manually' => __('A separate Media Library item showing the same picture.', 'clearyvo-media-cleanup'),
            'Referenced in content, settings or theme files' => __('Used in content, settings or theme files.', 'clearyvo-media-cleanup'),
            'Plugin-managed file' => __('Managed by a plugin: left alone.', 'clearyvo-media-cleanup'),
            'Modified recently' => __('Changed recently: left alone for now.', 'clearyvo-media-cleanup'),
            'Byte-identical to a kept copy' => __('Exactly the same file as the kept copy.', 'clearyvo-media-cleanup'),
            'Visually verified copy; resolution not above the kept copy' => __('Same picture as the kept copy, not larger. Verified.', 'clearyvo-media-cleanup'),
            'Looks similar but could not be verified: review only' => __('Looks similar, but it could not be proven to be the same picture.', 'clearyvo-media-cleanup'),
            'Orphan size: not listed in the image metadata, no reference found' => __('Old resized copy that WordPress no longer uses.', 'clearyvo-media-cleanup'),
            'Full-size original kept by WordPress; the scaled copy stays' => __('Full-size original that visitors never get. The 2560 px copy stays and becomes the original.', 'clearyvo-media-cleanup'),
        ];
        return $map[$reason] ?? $reason;
    }

    static function badge_text($decision) {
        switch ($decision) {
            case 'keep':        return __('KEEP', 'clearyvo-media-cleanup');
            case 'candidate':   return __('CAN BE REMOVED', 'clearyvo-media-cleanup');
            case 'similar':     return __('NOT VERIFIED', 'clearyvo-media-cleanup');
            case 'protected':   return __('LEFT ALONE', 'clearyvo-media-cleanup');
            case 'quarantined': return __('IN QUARANTINE', 'clearyvo-media-cleanup');
        }
        return '';
    }

    // ---- page -----------------------------------------------------------------------

    static function page() {
        if (!current_user_can('manage_options')) wp_die(esc_html__('Access denied.', 'clearyvo-media-cleanup'));
        WPMC_DB::maybe_install();
        $last = WPMC_Scan::last();
        $view = self::nav_arg('view');
        if (!in_array($view, self::VIEWS, true)) $view = '';
        WPSiteChecker_Family::out('<div class="wrap wpmc"><h1>' . (class_exists('WPSiteChecker_Family') ? WPSiteChecker_Family::title('mediachecker', WPMC_VERSION, WPMC_Edition::name()) : esc_html__('Media Cleanup', 'clearyvo-media-cleanup') . ' <small>' . esc_html(WPMC_VERSION) . ' · ' . esc_html(WPMC_Edition::name()) . '</small>') . '</h1>');
        if ($view === '') {
            self::overview($last);
        } else {
            echo '<a class="wpmc-back" href="' . esc_url(self::url()) . '">&larr; ' . esc_html__('Back to the overview', 'clearyvo-media-cleanup') . '</a>';
            switch ($view) {
                case 'orphan':     self::view_orphans($last); break;
                case 'orig':       self::view_originals($last); break;
                case 'heavy':      self::view_heavy($last); break;
                case 'speed':      WPMC_Admin_Opt::view_optimize(); break;
                case 'reports':    WPMC_Admin_Opt::view_reports(); break;
                case 'quarantine': self::view_quarantine(); break;
                case 'settings':   self::view_settings(); break;
                default:           self::view_groups($view, $last);
            }
        }
        if (class_exists('WPSiteChecker_Family')) WPSiteChecker_Family::promo('mediachecker');
        echo '</div>';
    }

    // ---- overview ---------------------------------------------------------------------

    private static function overview($last) {
        global $wpdb;
        $job = WPMC_Scan::job();
        $s = WPMC_DB::settings();
        $qt = WPMC_DB::t('quarantine');
        $q = $wpdb->get_row($wpdb->prepare("SELECT COUNT(*) c, COALESCE(SUM(size),0) s, MIN(expires) e FROM %i WHERE status='quarantined'", $qt));
        $qn = (int) ($q->c ?? 0);
        // Live counts: files moved to quarantine or restored since the scan must not be offered again.
        if ($last) {
            $live = [];
            foreach ($wpdb->get_results($wpdb->prepare("SELECT decision,cat,COUNT(*) c,COALESCE(SUM(size),0) s FROM %i WHERE decision IN ('candidate','similar','protected') GROUP BY decision,cat", WPMC_DB::t('files'))) as $r)
 $live[$r->decision . '|' . $r->cat] = [(int) $r->c, (int) $r->s];
            $last['dec'] = $live;
        }
        $exact = self::dec($last, 'candidate|exact'); $orphan = self::dec($last, 'candidate|orphan'); $visual = self::dec($last, 'candidate|visual');
        $safeN = $exact[0] + $orphan[0]; $safeB = $exact[1] + $orphan[1];
        $orig = self::dec($last, 'candidate|orig');

        echo '<p class="wpmc-lead">' . esc_html(sprintf(
            /* translators: %d: retention days */
            __('Finds image files in the uploads folder that the site does not need: exact copies, old resized versions and smaller duplicates of the same picture. Nothing is deleted straight away: files go to a quarantine first, and you can put them back for %d days.', 'clearyvo-media-cleanup'), $s['retention'])) . '</p>';

        // Where am I in the process?
        $st1 = $last && !$job ? 'done' : 'now';
        $st2 = $st1 === 'done' ? ($safeN + $visual[0] + $orig[0] > 0 ? 'now' : 'done') : '';
        $st3 = $qn ? 'now' : ($st2 === 'done' ? 'done' : '');
        echo '<ol class="wpmc-steps">'
            . '<li class="' . esc_attr($st1) . '">' . esc_html__('Scan', 'clearyvo-media-cleanup') . '<small>' . esc_html__('reads files, nothing changes', 'clearyvo-media-cleanup') . '</small></li>'
            . '<li class="' . esc_attr($st2) . '">' . esc_html__('Move to quarantine', 'clearyvo-media-cleanup') . '<small>' . esc_html__('only what is safe to remove', 'clearyvo-media-cleanup') . '</small></li>'
            . '<li class="' . esc_attr($st3) . '">' . esc_html__('Deleted automatically', 'clearyvo-media-cleanup') . '<small>' . esc_html(sprintf(/* translators: %d: number */ __('after %d days, restorable until then', 'clearyvo-media-cleanup'), $s['retention'])) . '</small></li>'
            . '</ol>';
        if ($last && !$job) self::legend(self::bulk() ? WPMC_Bulk::legend_rows() : ['remove', 'similar']);

        // 1. Scan
        echo '<div class="wpmc-panel ' . ($job ? 'act' : 'info') . '">';
        if ($job) {
            echo '<h2>' . esc_html__('A scan was interrupted', 'clearyvo-media-cleanup') . '</h2><p>' . esc_html(WPMC_Scan::message($job)) . '</p>';
            echo '<div class="wpmc-cta"><button type="button" class="button button-primary button-hero" id="wpmc-scan-resume">' . esc_html__('Continue the scan', 'clearyvo-media-cleanup') . '</button>'
                . '<button type="button" class="button" id="wpmc-scan-cancel">' . esc_html__('Stop and discard', 'clearyvo-media-cleanup') . '</button></div>';
            echo '<p class="wpmc-hint">' . esc_html__('Keep this page open while the scan runs. If you close it, you can continue later.', 'clearyvo-media-cleanup') . '</p>';
        } elseif (!$last) {
            echo '<h2>' . esc_html__('Step 1: scan the images', 'clearyvo-media-cleanup') . '</h2><p>' . esc_html__('The scan only reads files and the database. It takes from a minute to half an hour depending on the number of images. Keep this page open meanwhile.', 'clearyvo-media-cleanup') . '</p>';
            echo '<div class="wpmc-cta"><button type="button" class="button button-primary button-hero" id="wpmc-scan-start">' . esc_html__('Start the scan', 'clearyvo-media-cleanup') . '</button></div>';
        } else {
            $ago = sprintf(/* translators: %s: value */ __('%s ago', 'clearyvo-media-cleanup'), WPSiteChecker_Family::ago((int) $last['ts']));
            echo '<h2>' . esc_html__('Last scan', 'clearyvo-media-cleanup') . '</h2><p>' . esc_html(sprintf(
                /* translators: 1: date, 2: "2 hours ago", 3: file count, 4: size */
                __('%1$s (%2$s): %3$s image files, %4$s in total.', 'clearyvo-media-cleanup'),
                mysql2date('M j, Y' . ' ' . 'H:i', $last['time']), $ago, self::n($last['total'][0]), self::sz($last['total'][1]))) . '</p>';
            if (time() - (int) $last['ts'] > 3 * DAY_IN_SECONDS) {
                echo '<p><strong>' . esc_html__('This scan is more than 3 days old. Scan again before removing anything, so the decisions match the current site.', 'clearyvo-media-cleanup') . '</strong></p>';
            }
            echo '<div class="wpmc-cta"><button type="button" class="button" id="wpmc-scan-start">' . esc_html__('Scan again', 'clearyvo-media-cleanup') . '</button></div>';
        }
        echo '<div class="wpmc-bar" id="wpmc-bar" style="display:none"><div></div></div><p id="wpmc-status" class="wpmc-small" role="status" aria-live="polite"></p>';
        echo '</div>';

        if (!$last || $job) { self::footer_links(); return; }

        $blocked = WPMC_Quarantine::blocked_reason();
        if ($blocked && empty($last['ref_ok'])) {
            echo '<div class="wpmc-panel err"><h2>' . esc_html__('Nothing can be removed after this scan', 'clearyvo-media-cleanup') . '</h2><p>' . esc_html__('The plugin could not check everywhere whether the images are used, so to be safe it does not move anything. The reason:', 'clearyvo-media-cleanup') . '</p><ul style="list-style:disc;margin-left:20px">';
            foreach ($last['incomplete'] as $m) echo '<li>' . esc_html($m) . '</li>';
            echo '</ul></div>';
        }

        // 2. What can be removed
        echo '<div class="wpmc-panel ' . ($safeN + $visual[0] + $orig[0] ? 'act' : 'ok') . '">';
        if ($safeN + $visual[0] + $orig[0] === 0) {
            echo '<h2>' . esc_html__('Nothing to remove', 'clearyvo-media-cleanup') . '</h2><p>' . esc_html__('The scan found no unnecessary image files. There is nothing to do.', 'clearyvo-media-cleanup') . '</p>';
        } else {
            echo '<h2>' . esc_html__('Step 2: what can be removed', 'clearyvo-media-cleanup') . '</h2>';
            echo '<div class="wpmc-big">' . esc_html(self::sz($safeB + $visual[1] + $orig[1])) . ' <small>' . esc_html(sprintf(/* translators: %s: value */ _n('can be freed up in %s file', 'can be freed up in %s files', (int) ($safeN + $visual[0] + $orig[0]), 'clearyvo-media-cleanup'), self::n($safeN + $visual[0] + $orig[0]))) . '</small></div>';
            echo '<p class="wpmc-small">' . esc_html__('Visitors never get these files: none is used in content, settings or the theme, and the copy the site uses always stays.', 'clearyvo-media-cleanup') . '</p>';
            echo '<div class="wpmc-rows">';
            self::row(__('Exact copies', 'clearyvo-media-cleanup'), __('The same file saved again under another name or folder. The original stays.', 'clearyvo-media-cleanup'), $exact, 'exact', __('Show the list', 'clearyvo-media-cleanup'));
            self::row(__('Old resized versions', 'clearyvo-media-cleanup'), __('Leftover smaller versions (e.g. photo-300x200.jpg) that WordPress no longer uses, typically after a theme change.', 'clearyvo-media-cleanup'), $orphan, 'orphan', __('Show the list', 'clearyvo-media-cleanup'));
            self::row(__('Smaller copies of the same picture', 'clearyvo-media-cleanup'), __('The same picture in a smaller or equal size, confirmed by comparing the images. Because this is decided from the picture, open the list, check the files and confirm; each one is compared with the kept copy again right before it is moved.', 'clearyvo-media-cleanup'), $visual, 'visual', __('Review and choose', 'clearyvo-media-cleanup'));
            self::row(__('Full-size originals', 'clearyvo-media-cleanup'), __('WordPress keeps the original of every big upload next to its 2560 px copy. Visitors never get it; it only takes disk space. The 2560 px copy stays and becomes the original.', 'clearyvo-media-cleanup'), $orig, 'orig', __('Show the list', 'clearyvo-media-cleanup'));
            echo '</div>';
            if ($safeN && !$blocked && !self::bulk()) {
                echo '<p class="wpmc-hint">' . esc_html__('Open a list, tick the files you want to remove and move them to quarantine. Before the move every file is checked again against the live site and you confirm. A time to keep them restorable can be chosen in each list.', 'clearyvo-media-cleanup') . '</p>';
                WPMC_Admin_Opt::upsell_line(['bulk_delete', 'auto_select', 'families', 'keep_hint']);
            } elseif ($safeN && !$blocked) {
                WPMC_Bulk::overview_cta($safeN);
            } elseif ($blocked) {
                echo '<p><strong>' . esc_html($blocked) . '</strong></p>';
            }
            echo '<div id="wpmc-q-status" class="wpmc-msg" role="status" aria-live="polite"></div><div id="wpmc-q-log" class="wpmc-log"></div>';
        }
        echo '</div>';

        // 3. Review only
        $sim = self::dec($last, 'similar|similar'); $reg = self::dec($last, 'protected|regdup');
        if ($sim[0] || $reg[0]) {
            echo '<div class="wpmc-panel muted"><h2>' . esc_html__('For your information: the plugin does not touch these', 'clearyvo-media-cleanup') . '</h2>';
            echo '<p class="wpmc-small">' . esc_html__('No action is needed. Look at them only if you want to tidy up the Media Library by hand.', 'clearyvo-media-cleanup') . '</p><div class="wpmc-rows">';
            self::row(__('Similar, but not proven the same', 'clearyvo-media-cleanup'), __('They look alike, but the comparison could not prove they are the same picture (e.g. cropped, edited, or a different photo of the same product).', 'clearyvo-media-cleanup'), $sim, 'similar', __('Show', 'clearyvo-media-cleanup'));
            self::row(__('Uploaded twice to the Media Library', 'clearyvo-media-cleanup'), __('The same picture exists as several Media Library items. If you like, delete the unused one in the Media Library; the list shows which one is used.', 'clearyvo-media-cleanup'), $reg, 'regdup', __('Show', 'clearyvo-media-cleanup'));
            echo '</div></div>';
        }

        self::heavy_panel();
        WPMC_Admin_Opt::overview_panel();

        // 4. Quarantine
        echo '<div class="wpmc-panel ' . ($qn ? 'info' : 'muted') . '"><h2>' . esc_html__('Quarantine', 'clearyvo-media-cleanup') . '</h2>';
        if ($qn) {
            echo '<p>' . esc_html(sprintf(/* translators: %1$s: value, %2$s: value, %3$s: value */ _n('%1$s file (%2$s) is waiting in quarantine. It is deleted for good on %3$s. Until then you can restore it.', '%1$s files (%2$s) are waiting in quarantine. The first ones are deleted for good on %3$s. Until then you can restore any of them.', (int) $qn, 'clearyvo-media-cleanup'),
                self::n($qn), self::sz($q->s), mysql2date('M j, Y', get_date_from_gmt($q->e)))) . '</p>';
            echo '<a class="button" href="' . esc_url(self::url(['view' => 'quarantine'])) . '">' . esc_html__('Open the quarantine', 'clearyvo-media-cleanup') . '</a>';
        } else {
            echo '<p class="wpmc-small">' . esc_html__('Empty. Files you move here can be restored until they are deleted automatically.', 'clearyvo-media-cleanup') . '</p>';
        }
        echo '</div>';

        // Details
        $notes = array_merge($last['incomplete'] ?? [], $last['notes'] ?? []);
        if (!empty($last['missing'])) $notes[] = sprintf(/* translators: %s: value */ __('%s Media Library items point to files that are missing from disk. They were ignored.', 'clearyvo-media-cleanup'), self::n($last['missing']));
        if ($notes) {
            echo '<details><summary>' . esc_html(sprintf(/* translators: %d: number */ __('Notes from the scan (%d)', 'clearyvo-media-cleanup'), count($notes))) . '</summary><ul style="list-style:disc;margin:0 0 14px 20px">';
            foreach ($notes as $m) echo '<li>' . esc_html($m) . '</li>';
            echo '</ul></details>';
        }
        $labels = [
            'original'     => __('Media Library images', 'clearyvo-media-cleanup'),
            'orig_image'   => __('Full-size originals kept by WordPress', 'clearyvo-media-cleanup'),
            'size'         => __('Resized versions WordPress uses', 'clearyvo-media-cleanup'),
            'edit_backup'  => __('Backups of edited images ("Restore image")', 'clearyvo-media-cleanup'),
            'orphan_size'  => __('Old resized versions WordPress no longer lists', 'clearyvo-media-cleanup'),
            'backup_dir'   => __('Files in backup / old / archive folders', 'clearyvo-media-cleanup'),
            'unregistered' => __('Files not in the Media Library', 'clearyvo-media-cleanup'),
            'converted'    => __('WebP/AVIF versions made by plugins', 'clearyvo-media-cleanup'),
            'plugin_dir'   => __('Files in plugin folders (never touched)', 'clearyvo-media-cleanup'),
        ];
        if (!empty($last['timing'])) {
            $tm = $last['timing']; uasort($tm, function ($a, $b) { return $b[0] <=> $a[0]; });
            $work = 0; $req = 0; foreach ($last['timing'] as $x) $work += $x[0];
            echo '<details><summary>' . esc_html(sprintf(/* translators: %s: value */ __('Scan duration: %s', 'clearyvo-media-cleanup'), WPSiteChecker_Family::ago(0, max(1, (int) $last['wall'])))) . '</summary>';
            echo '<p class="wpmc-small">' . esc_html(sprintf(/* translators: %1$f: number, %2$f: number */ __('Work on the server: %1$.0f s. WordPress start-up for each request: %2$.0f s. The rest is network and browser time.', 'clearyvo-media-cleanup'), $work, $last['boot'] ?? 0)) . '</p>';
            echo '<table class="widefat striped" style="margin-bottom:14px"><thead><tr><th>' . esc_html__('Step', 'clearyvo-media-cleanup') . '</th><th>' . esc_html__('Time', 'clearyvo-media-cleanup') . '</th></tr></thead><tbody>';
            foreach ($tm as $ph => $x) {
                if ($x[0] < 0.5) continue;
                echo '<tr><td>' . esc_html(WPMC_Scan::label($ph)) . '</td><td>' . esc_html(sprintf(/* translators: %f: number */ __('%.1f s', 'clearyvo-media-cleanup'), $x[0])) . '</td></tr>';
            }
            echo '</tbody></table></details>';
        }
        echo '<details><summary>' . esc_html__('What is in the uploads folder?', 'clearyvo-media-cleanup') . '</summary><table class="widefat striped" style="margin-bottom:14px"><thead><tr><th>' . esc_html__('Type', 'clearyvo-media-cleanup') . '</th><th>' . esc_html__('Files', 'clearyvo-media-cleanup') . '</th><th>' . esc_html__('Size', 'clearyvo-media-cleanup') . '</th></tr></thead><tbody>';
        foreach ($labels as $k => $label) {
            if (empty($last['roles'][$k])) continue;
            echo '<tr><td>' . esc_html($label) . '</td><td>' . esc_html(self::n($last['roles'][$k][0])) . '</td><td>' . esc_html(self::sz($last['roles'][$k][1])) . '</td></tr>';
        }
        echo '</tbody></table></details>';
        self::footer_links();
    }

    private static function row($title, $desc, $v, $view, $btn) {
        echo '<div class="wpmc-row' . ($v[0] ? '' : ' zero') . '"><div><strong>' . esc_html($title) . '</strong><p>' . esc_html($desc) . '</p></div>'
            . '<div class="num"><b>' . esc_html(sprintf(/* translators: %s: number of files */ _n('%s file', '%s files', (int) $v[0], 'clearyvo-media-cleanup'), self::n($v[0]))) . '</b>' . esc_html(self::sz($v[1])) . '</div><div>';
        if ($v[0]) echo '<a class="button" href="' . esc_url(self::url(['view' => $view])) . '">' . esc_html($btn) . '</a>';
        echo '</div></div>';
    }

    private static function footer_links() {
        echo '<p class="wpmc-small" style="margin-top:20px"><a href="' . esc_url(self::url(['view' => 'settings'])) . '">' . esc_html__('Settings and how the plugin decides', 'clearyvo-media-cleanup') . '</a></p>';
    }


    // ---- full-size originals ---------------------------------------------------------------

    private static function view_originals($last) {
        global $wpdb;
        $t = WPMC_DB::t('files');
        echo '<h2>' . esc_html__('Full-size originals', 'clearyvo-media-cleanup') . '</h2>';
        self::explain(__('When a photo larger than 2560 px is uploaded, WordPress makes a 2560 px copy ("-scaled"), uses that everywhere, and keeps the original only to make new sizes later. Visitors never get the original. Moving it to quarantine frees the space; WordPress then treats the 2560 px copy as the original.', 'clearyvo-media-cleanup'),
            (self::bulk() ? WPMC_Bulk::todo('orig') : __('Tick the originals you want to remove, then use the button in the bar. Restoring a file from the quarantine also restores its place in the Media Library. Keep the originals if you print photos in full resolution from the Media Library.', 'clearyvo-media-cleanup')));
        $agg = $wpdb->get_row($wpdb->prepare("SELECT COUNT(*) c, COALESCE(SUM(size),0) s FROM %i WHERE decision='candidate' AND cat='orig'", $t));
        self::toolbar('orig');
        $per = 50; $page = max(1, absint(self::nav_arg('paged')));
        $total = (int) $agg->c;
        if (!$total) { echo '<p>' . esc_html($last ? __('The list is empty.', 'clearyvo-media-cleanup') : __('Run a scan first.', 'clearyvo-media-cleanup')) . '</p>'; return; }
        $rows = $wpdb->get_results($wpdb->prepare("SELECT o.*, m.path AS main_path, m.size AS main_size, m.w AS mw, m.h AS mh FROM %i o LEFT JOIN %i m ON m.att_id=o.att_id AND m.role='original'
            WHERE o.decision='candidate' AND o.cat='orig' ORDER BY o.size DESC, o.id LIMIT %d OFFSET %d", $t, $t, $per, ($page - 1) * $per));
        self::promo('lists');
        self::pager($total, $per, $page, 'orig');
        $pro = self::bulk();
        WPSiteChecker_Family::out('<table class="widefat striped wpmc-table"><thead><tr><td class="check-column"></td>' . self::preview_head() . '<th>' . esc_html__('Original (moved)', 'clearyvo-media-cleanup') . '</th>' . ($pro ? WPMC_Bulk::keep_head() : '') . '</tr></thead><tbody>');
        foreach ($rows as $r) {
            $dims = ($r->w && $r->h) ? (int) $r->w . '×' . (int) $r->h . ' px · ' : '';
            WPSiteChecker_Family::out('<tr><th class="check-column" style="padding:10px">' . self::pick_box($r) . '</th>'
                . ($pro ? WPMC_Bulk::orig_preview_cell($r) : self::preview_cell($r, true))
                . '<td><code>' . esc_html($r->path) . '</code><div class="wpmc-small">' . esc_html($dims . self::sz($r->size)) . '</div></td>'
                . ($pro ? WPMC_Bulk::keep_cell($r) : '') . '</tr>');
        }
        echo '</tbody></table>';
        self::pager($total, $per, $page, 'orig');
    }

    // ---- list views -------------------------------------------------------------------

    /**
     * What the coloured labels on the cards mean. Shown at the top of the overview and of each list, so
     * "used" is clear before anyone decides anything. $rows: keep, remove, similar, used.
     */
    static function legend(array $rows, $title = true) {
        $items = [
            'keep'    => ['keep', __('KEEP', 'clearyvo-media-cleanup'), __('Stays. Its card says why: it is used on the site (the card lists where, with links), it is the Media Library image, or it is simply the best copy of the picture.', 'clearyvo-media-cleanup')],
            'remove'  => ['candidate', __('CAN BE REMOVED', 'clearyvo-media-cleanup'), __('Not used anywhere and never shown to visitors. A kept copy of the same picture always remains.', 'clearyvo-media-cleanup')],
            'similar' => ['similar', __('NOT VERIFIED', 'clearyvo-media-cleanup'), __('Looks similar, but it is not proven to be the same picture. Never moved.', 'clearyvo-media-cleanup')],
            'used'    => ['keep', __('USED', 'clearyvo-media-cleanup'), __('Only for images uploaded twice: this Media Library item is used; the card lists where. Keep it.', 'clearyvo-media-cleanup')],
            'unused'  => ['candidate', __('NO USE FOUND', 'clearyvo-media-cleanup'), __('Only for images uploaded twice: this Media Library item is not used. The plugin does not touch it; delete it yourself in the Media Library if you want.', 'clearyvo-media-cleanup')],
        ];
        echo '<div class="wpmc-panel muted wpmc-legend">';
        if ($title) echo '<h2>' . esc_html__('How to read the results', 'clearyvo-media-cleanup') . '</h2>';
        echo '<dl>';
        foreach ($rows as $k) {
            if (!isset($items[$k])) continue;
            list($cls, $label, $text) = $items[$k];
            echo '<dt><span class="wpmc-badge ' . esc_attr($cls) . '">' . esc_html($label) . '</span></dt><dd>' . esc_html($text) . '</dd>';
        }
        echo '</dl><p class="wpmc-small"><strong>' . esc_html__('"Used" means:', 'clearyvo-media-cleanup') . '</strong> ' . esc_html__('a post, page, product, setting, the theme or a CSS file refers to the image (by file name, URL or Media Library ID). Image names that plugin code builds on the fly cannot be seen, which is why removed files go to a restorable quarantine first.', 'clearyvo-media-cleanup') . '</p></div>';
    }

    static function explain($what, $todo) {
        echo '<div class="wpmc-panel info wpmc-explain"><div><h3>' . esc_html__('What is this?', 'clearyvo-media-cleanup') . '</h3><p>' . esc_html($what) . '</p></div>'
            . '<div><h3>' . esc_html__('What should I do?', 'clearyvo-media-cleanup') . '</h3><p>' . esc_html($todo) . '</p></div></div>';
    }

    /** Toolbar of a list of proposed files: selection (held on the server across pages), retention, the move button. */
    static function toolbar($cat) {
        $why = WPMC_Quarantine::blocked_reason();
        echo '<div class="wpmc-toolbar">';
        if ($why) {
            echo '<strong>' . esc_html($why) . '</strong>';
        } elseif (!self::bulk()) {
            // Tick files by hand (this page at a time) and move the ticked ones.
            WPSiteChecker_Family::out('<button type="button" class="button" data-wpmc="select-page">' . esc_html__('Select all on this page', 'clearyvo-media-cleanup') . '</button>'
               . '<button type="button" class="button" data-wpmc="clear">' . esc_html__('Clear selection', 'clearyvo-media-cleanup') . '</button>'
               . '<span id="wpmc-count" class="wpmc-small"></span><span class="sp"></span>'
               . self::retention_control()
               . '<button type="button" class="button button-primary" data-wpmc="run">' . esc_html__('Move selected to quarantine', 'clearyvo-media-cleanup') . '</button>');
        } else {
            WPMC_Bulk::toolbar($cat);
        }
        echo '</div><div id="wpmc-q-status" class="wpmc-msg" role="status" aria-live="polite"></div><div id="wpmc-q-log" class="wpmc-log"></div>';
    }

    static function pager($total, $per, $page, $view) {
        $pages = max(1, (int) ceil($total / $per));
        if ($pages < 2) return;
        echo '<div class="wpmc-pager">';
        if ($page > 1) echo '<a class="button" href="' . esc_url(self::url(['view' => $view, 'paged' => $page - 1])) . '">&larr; ' . esc_html__('Previous', 'clearyvo-media-cleanup') . '</a>';
        echo '<span class="wpmc-small">' . esc_html(sprintf(/* translators: %1$d: number, %2$d: number */ __('Page %1$d of %2$d', 'clearyvo-media-cleanup'), $page, $pages)) . '</span>';
        if ($page < $pages) echo '<a class="button" href="' . esc_url(self::url(['view' => $view, 'paged' => $page + 1])) . '">' . esc_html__('Next', 'clearyvo-media-cleanup') . ' &rarr;</a>';
        echo '</div>';
    }

    static function file_url($path) {
        $u = WPMC_Images::uploads();
        return $u['url'] . '/' . implode('/', array_map('rawurlencode', explode('/', $path)));
    }

    /**
     * Where an image is used, as recorded by the scan: [list of [label, url], number of places].
     * For a Media Library image pass its attachment ID: uses of any of its sizes count as well.
     */
    private static function where_used($file_id, $att_id) {
        global $wpdb;
        $t = WPMC_DB::t('files'); $rt = WPMC_DB::t('refs');
        $ids = [(int) $file_id];
        if ($att_id > 0) $ids = array_merge($ids, array_map('intval', $wpdb->get_col($wpdb->prepare('SELECT id FROM %i WHERE att_id=%d', $t, $att_id))));
        $ids = array_values(array_unique(array_filter($ids)) ?: [0]);
        // att_id = -1 never matches: it stands in for "no attachment" so the query keeps one shape.
        $args = array_merge([$rt], $ids, [$att_id > 0 ? (int) $att_id : -1]);
        $total = (int) $wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM (SELECT DISTINCT kind,obj,okey FROM %i WHERE file_id IN (' . implode(',', array_fill(0, count($ids), '%d')) . ') OR att_id=%d) x', $args));
        $rows = $total ? $wpdb->get_results($wpdb->prepare("SELECT DISTINCT kind,obj,okey FROM %i WHERE file_id IN (" . implode(',', array_fill(0, count($ids), '%d')) . ") OR att_id=%d ORDER BY kind='post' DESC, kind='pmeta' DESC, obj LIMIT 5", $args)) : [];
        $out = [];
        foreach ($rows as $r) $out[] = self::place_label($r->kind, (int) $r->obj, $r->okey);
        return [$out, $total];
    }

    private static function place_label($kind, $obj, $key) {
        $post = function ($id) {
            $p = get_post($id);
            if (!$p) return [sprintf(/* translators: %d: number */ __('Deleted item #%d', 'clearyvo-media-cleanup'), $id), '', ''];
            $type = get_post_type_object($p->post_type);
            $title = get_the_title($p); if ($title === '') $title = __('(no title)', 'clearyvo-media-cleanup');
            return [$title, (string) get_edit_post_link($p->ID, 'raw'), $type ? $type->labels->singular_name : $p->post_type];
        };
        switch ($kind) {
            case 'post':
                list($title, $url, $type) = $post($obj);
                return [sprintf(/* translators: %1$s: value, %2$s: value */ __('%1$s: %2$s', 'clearyvo-media-cleanup'), $type, $title), $url];
            case 'pmeta':
                list($title, $url, $type) = $post($obj);
                if ($key === '_thumbnail_id') return [sprintf(/* translators: %1$s: value, %2$s: value */ __('Featured image of %1$s: %2$s', 'clearyvo-media-cleanup'), $type, $title), $url];
                if ($key === '_product_image_gallery') return [sprintf(/* translators: %s: value */ __('Product gallery: %s', 'clearyvo-media-cleanup'), $title), $url];
                return [sprintf(/* translators: %1$s: value, %2$s: value, %3$s: value */ __('%1$s: %2$s (field %3$s)', 'clearyvo-media-cleanup'), $type, $title, $key), $url];
            case 'opt':
                if ($key === 'site_icon') return [__('Site icon', 'clearyvo-media-cleanup'), admin_url('options-general.php')];
                if (strpos($key, 'theme_mods_') === 0) return [__('Theme settings (Customizer)', 'clearyvo-media-cleanup'), admin_url('customize.php')];
                if (strpos($key, 'widget_') === 0 || $key === 'sidebars_widgets') return [__('Widgets', 'clearyvo-media-cleanup'), admin_url('widgets.php')];
                return [sprintf(/* translators: %s: value */ __('Setting: %s', 'clearyvo-media-cleanup'), $key), ''];
            case 'tmeta':
                $term = get_term($obj);
                if (!$term || is_wp_error($term)) return [sprintf(/* translators: %d: number */ __('Deleted term #%d', 'clearyvo-media-cleanup'), $obj), ''];
                $tax = get_taxonomy($term->taxonomy);
                return [sprintf(/* translators: %1$s: value, %2$s: value */ __('%1$s: %2$s', 'clearyvo-media-cleanup'), $tax ? $tax->labels->singular_name : $term->taxonomy, $term->name), (string) get_edit_term_link($term)];
            case 'umeta':
                $u = get_userdata($obj);
                return [sprintf(/* translators: %s: value */ __('User: %s', 'clearyvo-media-cleanup'), $u ? $u->display_name : '#' . $obj), $u ? get_edit_user_link($obj) : ''];
            case 'file':
                return [strpos($key, 'uploads/') === 0 ? sprintf(/* translators: %s: value */ __('CSS file: %s', 'clearyvo-media-cleanup'), $key) : sprintf(/* translators: %s: value */ __('Theme file: %s', 'clearyvo-media-cleanup'), $key), ''];
        }
        return [$kind . ' #' . $obj, ''];
    }

    static function places_html($file_id, $att_id) {
        list($items, $total) = self::where_used($file_id, $att_id);
        if (!$total) return '';
        $h = '<div class="wpmc-where"><strong>' . esc_html__('Used in:', 'clearyvo-media-cleanup') . '</strong><ul>';
        foreach ($items as $it) {
            $h .= '<li>' . ($it[1] !== '' ? '<a href="' . esc_url($it[1]) . '" target="_blank">' . esc_html($it[0]) . '</a>' : esc_html($it[0])) . '</li>';
        }
        if ($total > count($items)) $h .= '<li>' . esc_html(sprintf(/* translators: %d: number */ _n('and %d more place', 'and %d more places', $total - count($items), 'clearyvo-media-cleanup'), $total - count($items))) . '</li>';
        return $h . '</ul></div>';
    }

    private static function view_groups($cat, $last) {
        // Picture families (Plus): the module is not part of the Free package.
        if (!WPMC_Edition::has('families') || !class_exists('WPMC_Admin_Plus', false) || !class_exists('WPMC_Bulk', false)) { self::view_flat($cat, $last); return; }
        WPMC_Admin_Plus::view_groups($cat, $last);
    }

    /** Free: the files of a list one under the other, with a small preview, without picture families or KEEP suggestions. */
    static function view_flat($cat, $last) {
        global $wpdb;
        $t = WPMC_DB::t('files');
        $what = [
            'exact'   => __('Files that are the same, byte for byte, as another file that stays.', 'clearyvo-media-cleanup'),
            'visual'  => __('Files that show the same picture as another file, in a smaller or equal size. The plugin compared the images and found them identical.', 'clearyvo-media-cleanup'),
            'similar' => __('Pictures that look alike, but the strict comparison failed: one may be cropped, edited, or a different shot. The plugin never moves these.', 'clearyvo-media-cleanup'),
            'regdup'  => __('Pictures uploaded more than once, so they exist as several Media Library items. Moving their files would break those items, so the plugin does not touch them.', 'clearyvo-media-cleanup'),
        ];
        $todo = in_array($cat, ['exact', 'visual'], true) ? __('Tick the files you want to remove, then use the button in the bar. Moved files can be restored from the quarantine.', 'clearyvo-media-cleanup')
            : __('Nothing, unless you want to tidy up by hand in the Media Library.', 'clearyvo-media-cleanup');
        self::explain($what[$cat], $todo);
        if (in_array($cat, ['exact', 'visual'], true)) self::toolbar($cat);
        $per = 50; $page = max(1, absint(self::nav_arg('paged')));
        $total = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM %i WHERE cat=%s AND decision IN ('candidate','similar','protected')", $t, $cat));
        if (!$total) { echo '<p>' . esc_html($last ? __('The list is empty.', 'clearyvo-media-cleanup') : __('Run a scan first.', 'clearyvo-media-cleanup')) . '</p>'; return; }
        $rows = $wpdb->get_results($wpdb->prepare("SELECT * FROM %i WHERE cat=%s AND decision IN ('candidate','similar','protected') ORDER BY size DESC, id LIMIT %d OFFSET %d", $t, $cat, $per, ($page - 1) * $per));
        self::promo('lists');
        self::pager($total, $per, $page, $cat);
        $pick = in_array($cat, ['exact', 'visual'], true);
        WPSiteChecker_Family::out('<table class="widefat striped wpmc-table"><thead><tr>' . ($pick ? '<td class="check-column"></td>' : '') . self::preview_head() . '<th>' . esc_html__('File', 'clearyvo-media-cleanup') . '</th><th>' . esc_html__('Size', 'clearyvo-media-cleanup') . '</th><th></th></tr></thead><tbody>');
        foreach ($rows as $r) {
            $dims = ($r->w && $r->h) ? (int) $r->w . '×' . (int) $r->h . ' px' : '';
            $link = (int) $r->att_id > 0 ? get_edit_post_link((int) $r->att_id, 'raw') : '';
            WPSiteChecker_Family::out('<tr>' . ($pick ? '<th class="check-column" style="padding:10px">' . ($r->decision === 'candidate' ? self::pick_box($r) : '') . '</th>' : '')
                . self::preview_cell($r) . '<td><code>' . esc_html($r->path) . '</code><div class="wpmc-small">' . esc_html($dims) . '</div></td><td>' . esc_html(self::sz($r->size)) . '</td>'
                . '<td>' . ($link ? '<a href="' . esc_url($link) . '" target="_blank">' . esc_html__('Open in the Media Library', 'clearyvo-media-cleanup') . '</a>' : '') . '</td></tr>');
        }
        echo '</tbody></table>';
        self::pager($total, $per, $page, $cat);
    }

    private static function view_orphans($last) {
        global $wpdb;
        $t = WPMC_DB::t('files');
        echo '<h2>' . esc_html__('Old resized versions', 'clearyvo-media-cleanup') . '</h2>';
        self::explain(__('When you upload an image, WordPress also saves smaller versions (e.g. photo-300x200.jpg). After a theme change or regenerating thumbnails, older versions stay on disk although WordPress no longer lists or uses them. The original image always stays.', 'clearyvo-media-cleanup'),
            (self::bulk() ? WPMC_Bulk::todo('orphan') : __('Tick the files you want to remove, then use the button in the bar. If a page ever asks for a missing size, WordPress or a thumbnail plugin can create it again.', 'clearyvo-media-cleanup')));
        $agg = $wpdb->get_row($wpdb->prepare("SELECT COUNT(*) c, COALESCE(SUM(size),0) s FROM %i WHERE decision='candidate' AND cat='orphan'", $t));
        self::toolbar('orphan');
        $per = 50; $page = max(1, absint(self::nav_arg('paged')));
        $total = (int) $agg->c;
        if (!$total) { echo '<p>' . esc_html($last ? __('The list is empty.', 'clearyvo-media-cleanup') : __('Run a scan first.', 'clearyvo-media-cleanup')) . '</p>'; return; }
        $rows = $wpdb->get_results($wpdb->prepare("SELECT * FROM %i WHERE decision='candidate' AND cat='orphan' ORDER BY size DESC, id LIMIT %d OFFSET %d", $t, $per, ($page - 1) * $per));
        self::promo('lists');
        self::pager($total, $per, $page, 'orphan');
        WPSiteChecker_Family::out('<table class="widefat striped wpmc-table"><thead><tr><td class="check-column"></td>' . self::preview_head() . '<th>' . esc_html__('File', 'clearyvo-media-cleanup') . '</th><th>' . esc_html__('Size', 'clearyvo-media-cleanup') . '</th></tr></thead><tbody>');
        foreach ($rows as $r) {
            WPSiteChecker_Family::out('<tr><th class="check-column" style="padding:10px">' . self::pick_box($r) . '</th>' . self::preview_cell($r) . '<td><code>' . esc_html($r->path) . '</code></td><td>' . esc_html(self::sz($r->size)) . '</td></tr>');
        }
        echo '</tbody></table>';
        self::pager($total, $per, $page, 'orphan');
    }

    // ---- heavy and oversized images (the checks of the former ImageSizeChecker) ----------------------------

    /** Counts: heavy files, oversized pictures, PNG photos, among the served images of the last scan. */
    static function heavy_stats() {
        global $wpdb;
        $t = WPMC_DB::t('files');
        $r = $wpdb->get_row($wpdb->prepare("SELECT COUNT(*) n,
            COALESCE(SUM(size>%d),0) heavy, COALESCE(SUM(CASE WHEN size>%d THEN size ELSE 0 END),0) heavy_b,
            COALESCE(SUM(GREATEST(w,h)>%d),0) big,
            COALESCE(SUM(LOWER(path) LIKE %s AND size>512000),0) png
            FROM %i WHERE (role IN ('original','size') OR refs>0) AND role NOT IN ('plugin_dir','converted','backup_dir','orig_image')", self::HEAVY_BYTES, self::HEAVY_BYTES, self::MAX_PX, '%' . $wpdb->esc_like('.png'), $t));
        return ['n' => (int) ($r->n ?? 0), 'heavy' => (int) ($r->heavy ?? 0), 'heavy_b' => (int) ($r->heavy_b ?? 0), 'big' => (int) ($r->big ?? 0), 'png' => (int) ($r->png ?? 0)];
    }

    private static function heavy_panel() {
        $h = self::heavy_stats();
        if (!$h['n']) return;
        $any = $h['heavy'] + $h['big'] + $h['png'];
        echo '<div class="wpmc-panel ' . ($any ? 'act' : 'ok') . '"><h2>' . esc_html__('Images that make pages heavy', 'clearyvo-media-cleanup') . '</h2>';
        if (!$any) { echo '<p>' . esc_html__('No served image is heavier than 300 KB or larger than 2560 px.', 'clearyvo-media-cleanup') . '</p></div>'; return; }
        echo '<div class="wpmc-tiles">'
            . '<div class="wpmc-tile"><b>' . esc_html(self::n($h['heavy'])) . '</b><span>' . esc_html(sprintf(/* translators: %s: value */ __('files above 300 KB (%s)', 'clearyvo-media-cleanup'), self::sz($h['heavy_b']))) . '</span></div>'
            . '<div class="wpmc-tile"><b>' . esc_html(self::n($h['big'])) . '</b><span>' . esc_html__('pictures larger than 2560 px', 'clearyvo-media-cleanup') . '</span></div>'
            . '<div class="wpmc-tile"><b>' . esc_html(self::n($h['png'])) . '</b><span>' . esc_html__('large PNG files, probably photos', 'clearyvo-media-cleanup') . '</span></div></div>';
        echo '<div class="wpmc-cta"><a class="button" href="' . esc_url(self::url(['view' => 'heavy'])) . '">' . esc_html__('Show the list', 'clearyvo-media-cleanup') . '</a></div></div>';
    }

    private static function view_heavy($last) {
        global $wpdb;
        $t = WPMC_DB::t('files');
        echo '<h2>' . esc_html__('Heavy and oversized images', 'clearyvo-media-cleanup') . '</h2>';
        $pro = WPMC_Edition::has('compress') && class_exists('WPMC_Optimize', false);
        self::explain(__('Images the site serves that are heavier than 300 KB, larger than 2560 px on their longest side (more than any screen shows), or PNG files above 500 KB, which are usually photos saved in the wrong format. They slow pages down, mostly on mobile.', 'clearyvo-media-cleanup'),
            $pro ? __('Compress them and make WebP/AVIF copies on the Optimisation page. For pictures that are far too large, upload a smaller version.', 'clearyvo-media-cleanup')
                 : __('Upload a smaller version (JPEG or WebP, at most 2560 px), or compress the file before uploading. Clearyvo Pro does this on the server: compression with backups, and WebP/AVIF copies at the same address.', 'clearyvo-media-cleanup'));
        if (!$last) { echo '<p>' . esc_html__('Run a scan first.', 'clearyvo-media-cleanup') . '</p>'; return; }
        $per = 50; $page = max(1, absint(self::nav_arg('paged')));
        $like = '%' . $wpdb->esc_like('.png');
        $total = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM %i WHERE (role IN ('original','size') OR refs>0) AND role NOT IN ('plugin_dir','converted','backup_dir','orig_image') AND (size>%d OR GREATEST(w,h)>%d OR (LOWER(path) LIKE %s AND size>512000))", $t, self::HEAVY_BYTES, self::MAX_PX, $like));
        if (!$total) { echo '<p>' . esc_html__('The list is empty.', 'clearyvo-media-cleanup') . '</p>'; return; }
        $rows = $wpdb->get_results($wpdb->prepare("SELECT * FROM %i WHERE (role IN ('original','size') OR refs>0) AND role NOT IN ('plugin_dir','converted','backup_dir','orig_image') AND (size>%d OR GREATEST(w,h)>%d OR (LOWER(path) LIKE %s AND size>512000)) ORDER BY size DESC, id LIMIT %d OFFSET %d", $t, self::HEAVY_BYTES, self::MAX_PX, $like, $per, ($page - 1) * $per));
        self::promo('heavy');
        self::pager($total, $per, $page, 'heavy');
        WPSiteChecker_Family::out('<table class="widefat striped wpmc-table"><thead><tr>' . self::preview_head() . '<th>' . esc_html__('File', 'clearyvo-media-cleanup') . '</th><th>' . esc_html__('Size', 'clearyvo-media-cleanup') . '</th><th>' . esc_html__('Why', 'clearyvo-media-cleanup') . '</th><th></th></tr></thead><tbody>');
        foreach ($rows as $r) {
            $why = [];
            if ((int) $r->size > self::HEAVY_BYTES) $why[] = __('heavier than 300 KB', 'clearyvo-media-cleanup');
            if (max((int) $r->w, (int) $r->h) > self::MAX_PX) $why[] = sprintf(/* translators: %d: number */ __('%d px wide or high', 'clearyvo-media-cleanup'), max((int) $r->w, (int) $r->h));
            if (preg_match('/\.png$/i', $r->path) && (int) $r->size > 512000) $why[] = __('PNG: probably a photo', 'clearyvo-media-cleanup');
            $dims = ($r->w && $r->h) ? (int) $r->w . '×' . (int) $r->h . ' px' : '';
            $link = (int) $r->att_id > 0 ? get_edit_post_link((int) $r->att_id, 'raw') : '';
            WPSiteChecker_Family::out('<tr>' . self::preview_cell($r, true)
                . '<td><code>' . esc_html($r->path) . '</code><div class="wpmc-small">' . esc_html($dims) . ((int) $r->refs ? ' · ' . esc_html(sprintf(/* translators: %d: number */ _n('used in %d place', 'used in %d places', (int) $r->refs, 'clearyvo-media-cleanup'), (int) $r->refs)) : '') . '</div></td>'
                . '<td>' . esc_html(self::sz($r->size)) . '</td><td>' . esc_html(implode(', ', $why)) . '</td>'
                . '<td>' . ($link ? '<a href="' . esc_url($link) . '" target="_blank">' . esc_html__('Open in the Media Library', 'clearyvo-media-cleanup') . '</a>' : '') . '</td></tr>');
        }
        echo '</tbody></table>';
        self::pager($total, $per, $page, 'heavy');
    }

    private static function view_quarantine() {
        global $wpdb;
        $qt = WPMC_DB::t('quarantine');
        $s = WPMC_DB::settings();
        echo '<h2>' . esc_html__('Quarantine', 'clearyvo-media-cleanup') . '</h2>';
        self::explain(sprintf(/* translators: %d: number */ __('Files moved here are no longer in the uploads folder, but they are not deleted yet. Each one is deleted for good %d days after it was moved (the date is in the last column).', 'clearyvo-media-cleanup'), $s['retention']),
            __('Check the site. If an image is missing somewhere, select it here and click "Restore": it goes back to its original place. Otherwise there is nothing to do; the files are deleted automatically. Delete them sooner only if you need the space now.', 'clearyvo-media-cleanup'));
        $per = 50; $page = max(1, absint(self::nav_arg('paged')));
        $agg = $wpdb->get_row($wpdb->prepare("SELECT COUNT(*) c, COALESCE(SUM(size),0) s FROM %i WHERE status='quarantined'", $qt));
        $total = (int) $agg->c;
        if (!$total) { echo '<p>' . esc_html__('The quarantine is empty.', 'clearyvo-media-cleanup') . '</p>'; return; }
        echo '<p><strong>' . esc_html(sprintf(/* translators: %1$s: value, %2$s: value */ _n('%1$s file, %2$s', '%1$s files, %2$s', (int) ($total), 'clearyvo-media-cleanup'), self::n($total), self::sz($agg->s))) . '</strong></p>';
        echo '<div class="wpmc-toolbar"><button type="button" class="button" data-wpmc="select-page">' . esc_html__('Select all on this page', 'clearyvo-media-cleanup') . '</button><button type="button" class="button" data-wpmc="clear">' . esc_html__('Clear selection', 'clearyvo-media-cleanup') . '</button><span id="wpmc-count" class="wpmc-small"></span><span class="sp"></span>'
            . '<button type="button" class="button button-primary" data-wpmc="restore">' . esc_html__('Restore selected', 'clearyvo-media-cleanup') . '</button><button type="button" class="button button-link-delete" data-wpmc="purge">' . esc_html__('Delete selected now', 'clearyvo-media-cleanup') . '</button></div><div id="wpmc-q-status" class="wpmc-msg" role="status" aria-live="polite"></div>';
        $rows = $wpdb->get_results($wpdb->prepare("SELECT * FROM %i WHERE status='quarantined' ORDER BY created DESC, id DESC LIMIT %d OFFSET %d", $qt, $per, ($page - 1) * $per));
        self::pager($total, $per, $page, 'quarantine');
        echo '<table class="widefat striped wpmc-table"><thead><tr><td class="check-column"></td><th>' . esc_html__('File (original place)', 'clearyvo-media-cleanup') . '</th><th>' . esc_html__('Size', 'clearyvo-media-cleanup') . '</th><th>' . esc_html__('Why it was removed', 'clearyvo-media-cleanup') . '</th><th>' . esc_html__('Moved', 'clearyvo-media-cleanup') . '</th><th>' . esc_html__('Deleted for good', 'clearyvo-media-cleanup') . '</th></tr></thead><tbody>';
        foreach ($rows as $r) {
            WPSiteChecker_Family::out('<tr><th class="check-column" style="padding:10px"><input type="checkbox" class="wpmc-cb" value="' . (int) $r->id . '" aria-label="' . esc_attr(sprintf(/* translators: %s: file path */ __('Select %s', 'clearyvo-media-cleanup'), (string) ($r->rel_path ?? ''))) . '"></th><td><code>' . esc_html($r->rel_path) . '</code>'
                . ($r->keeper_path ? '<div class="wpmc-small">' . esc_html__('kept copy:', 'clearyvo-media-cleanup') . ' ' . esc_html($r->keeper_path) . '</div>' : '') . '</td><td>' . esc_html(self::sz($r->size)) . '</td><td>' . esc_html(self::reason_text($r->reason)) . '</td>'
                . '<td>' . esc_html(get_date_from_gmt($r->created, 'Y-m-d H:i')) . '</td><td>' . esc_html(get_date_from_gmt($r->expires, 'Y-m-d')) . self::days_left($r->expires) . '</td></tr>');
        }
        echo '</tbody></table>';
        self::pager($total, $per, $page, 'quarantine');
    }

    private static function days_left($expires_gmt) {
        $ts = strtotime($expires_gmt . ' UTC');
        if (!$ts) return '';
        $left = $ts - time();
        if ($left <= 0) return '<span class="wpmc-left soon">' . esc_html__('due for deletion', 'clearyvo-media-cleanup') . '</span>';
        return '<span class="wpmc-left' . ($left < 2 * DAY_IN_SECONDS ? ' soon' : '') . '">' . esc_html(sprintf(/* translators: %s: value */ __('in %s', 'clearyvo-media-cleanup'), WPSiteChecker_Family::ago(time(), $ts))) . '</span>';
    }

    private static function view_settings() {
        $s = WPMC_DB::settings();
        if (self::nav_arg('saved') !== '') echo '<div class="notice notice-success inline"><p>' . esc_html__('Settings saved.', 'clearyvo-media-cleanup') . '</p></div>';
        echo '<h2>' . esc_html__('Settings', 'clearyvo-media-cleanup') . '</h2><form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
        wp_nonce_field('wpmc_settings');
        WPSiteChecker_Family::out('<input type="hidden" name="action" value="wpmc_settings"><table class="form-table">'
            . '<tr><th scope="row"><label for="wpmc-ret">' . esc_html__('Keep files in quarantine for', 'clearyvo-media-cleanup') . '</label></th><td><select id="wpmc-ret" name="retention">' . implode('', array_map(function ($d) use ($s) { return '<option value="' . (int) $d . '"' . selected($s['retention'], $d, false) . '>' . esc_html(sprintf(/* translators: %d: number */ _n('%d day', '%d days', $d, 'clearyvo-media-cleanup'), $d)) . '</option>'; }, WPMC_DB::RETENTION)) . '</select><p class="description">' . esc_html__('After this they are deleted for good. Applies to files moved from now on; files already in quarantine keep their date. With 3 days, check the site right after moving.', 'clearyvo-media-cleanup') . '</p></td></tr>'
            . '<tr><th scope="row"><label for="wpmc-grace">' . esc_html__('Never offer files changed in the last', 'clearyvo-media-cleanup') . '</label></th><td><input id="wpmc-grace" type="number" name="grace_days" min="1" max="90" value="' . esc_attr($s['grace_days']) . '" class="small-text"> ' . esc_html__('days', 'clearyvo-media-cleanup') . '<p class="description">' . esc_html__('Protects images you have just uploaded or edited.', 'clearyvo-media-cleanup') . '</p></td></tr>'
            . (WPMC_Edition::has('webp') && class_exists('WPMC_Optimize', false) ? '<tr><th scope="row"><label for="wpmc-wq">' . esc_html__('WebP quality', 'clearyvo-media-cleanup') . '</label></th><td><input id="wpmc-wq" type="number" name="webp_quality" min="50" max="95" value="' . esc_attr(WPMC_Optimize::settings()['quality']) . '" class="small-text"><p class="description">' . esc_html__('50 to 95. 82 keeps photos looking the same at a fraction of the size. Applies to copies made from now on.', 'clearyvo-media-cleanup') . '</p></td></tr>'
                . '<tr><th scope="row">' . esc_html__('AVIF copies', 'clearyvo-media-cleanup') . '</th><td><label><input type="checkbox" name="avif" value="1"' . checked(WPMC_Optimize::settings()['avif'], true, false) . '> ' . esc_html__('Also make AVIF copies (smaller than WebP; browsers that accept AVIF get them first)', 'clearyvo-media-cleanup') . '</label>'
                . '<p><label for="wpmc-aq">' . esc_html__('AVIF quality', 'clearyvo-media-cleanup') . '</label> <input id="wpmc-aq" type="number" name="avif_quality" min="30" max="90" value="' . esc_attr(WPMC_Optimize::settings()['avif_quality']) . '" class="small-text"></p>'
                . '<p class="description">' . esc_html(WPMC_Optimize::avif_supported() ? __('30 to 90. AVIF looks the same as WebP at a lower number; 60 is a good start. Making AVIF takes longer than WebP.', 'clearyvo-media-cleanup') : __('This server cannot write AVIF yet (it needs WordPress 6.5 or newer and AVIF support in GD or Imagick).', 'clearyvo-media-cleanup')) . '</p></td></tr>' : '') . '</table>');
        submit_button(__('Save settings', 'clearyvo-media-cleanup'));
        echo '</form>';
        echo '<h2>' . esc_html(sprintf(/* translators: %s: value */ __('Your edition: %s', 'clearyvo-media-cleanup'), WPMC_Edition::name())) . '</h2>';
        WPMC_Admin_Opt::editions_table();
        echo '<h2>' . esc_html__('How the plugin decides', 'clearyvo-media-cleanup') . '</h2><ul style="list-style:disc;margin-left:20px;max-width:820px">'
            . '<li>' . esc_html__('Files of the same picture form a group. In each group it keeps the copy the site uses and the copy with the best resolution. Only the rest can be removed.', 'clearyvo-media-cleanup') . '</li>'
            . '<li>' . esc_html__('A file is offered only if it is not in the Media Library, not used in posts, pages, settings, the theme or CSS files, not changed recently, and not in a plugin folder.', 'clearyvo-media-cleanup') . '</li>'
            . '<li>' . esc_html__('Smaller copies must pass a strict picture comparison with the kept copy. Those that fail are shown as "not verified" and are never moved.', 'clearyvo-media-cleanup') . '</li>'
            . '<li>' . esc_html__('Before each move the file is checked again against the live site. Media Library images are never moved.', 'clearyvo-media-cleanup') . '</li>'
            . '<li>' . esc_html__('Not checked: plugin code or templates that build image file names on the fly. That is why everything goes to a restorable quarantine first.', 'clearyvo-media-cleanup') . '</li></ul>';
    }
}
