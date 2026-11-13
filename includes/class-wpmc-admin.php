<?php
if (!defined('ABSPATH')) exit;

/**
 * Admin screen, on the family UI kit (WPSiteChecker_UI): one page with a sub-navigation. Overview first (cards, the
 * "Scan images" action bar, what can be removed, Pro box, How it works), then the file lists, the quarantine and the
 * settings. Every list shows a small preview of each file (all editions, 1.21.7+). Media Cleanup Pro prints its own
 * parts into the same page (picture groups with previews, the selection held
 * across pages, optimisation): the public helpers below (explain, legend, toolbar, pager, retention_control, places_html,
 * pick_box, url, file_url, n, sz, auth, reason_text, badge_text) keep their signatures for it.
 */
final class WPMC_Admin {
    private static $hook = '';   // the screen id WordPress gives the page: it depends on the menu it sits in
    const VIEWS = ['exact', 'orphan', 'visual', 'orig', 'unused', 'attached', 'similar', 'regdup', 'heavy', 'speed', 'reports', 'quarantine', 'settings'];
    /** Lists that are only reviewed (or, for 'attached', lower confidence): not in the score, not in "Fix these first". */
    const REVIEW = ['similar', 'regdup', 'attached'];
    /** Quarantine rows: single files ('quarantined') and whole Media Library items ('q_att', 1.24.0). */
    const Q_LIVE = ['quarantined', 'q_att'];
    const HEAVY_BYTES = 307200;   // a served image above 300 KB is heavy
    const MAX_PX = 2560;          // longest side above WordPress' own big-image threshold
    const BUTTON = 'Scan images';
    const PER_PAGE = 50;
    private static $pagers = 0;   // pager() calls of this request: the first is the top one, the next the bottom one

    /** Live counts of the last scan: files still proposed (moved or restored files are not offered again). */
    private static function live() {
        global $wpdb;
        $out = [];
        foreach ($wpdb->get_results($wpdb->prepare("SELECT decision,cat,COUNT(*) c,COALESCE(SUM(size),0) s FROM %i WHERE decision IN ('candidate','similar','protected') GROUP BY decision,cat", WPMC_DB::t('files'))) as $r)
            $out[$r->decision . '|' . $r->cat] = [(int) $r->c, (int) $r->s];
        return $out;
    }

    /** Headline numbers for the Site Toolkit overview (Site health dial), with counts and issues for "Fix these first". */
    static function health_row($rows) {
        $row = ['id' => 'mediachecker', 'url' => 'admin.php?page=wp-mediachecker', 'score' => null, 'headline' => __('No scan yet', 'clearyvo-media-cleanup'), 'todo' => __('Run the first scan', 'clearyvo-media-cleanup'),
            'why' => __('Share of the image data that is duplicate or not used anywhere. Counted against at least 5 MB of images. 40% or more scores 0.', 'clearyvo-media-cleanup')];
        $l = get_option(WPMC_Scan::LAST);
        if (is_array($l) && !empty($l['ts']) && !empty($l['total'][1])) {
            // Live: files moved to the quarantine since the scan no longer count.
            global $wpdb;
            $live = $wpdb->get_row($wpdb->prepare("SELECT COUNT(*) c, COALESCE(SUM(size),0) s FROM %i WHERE decision='candidate' AND cat<>'attached'", WPMC_DB::t('files')));
            $n = (int) ($live->c ?? 0); $b = (int) ($live->s ?? 0);
            $row['score'] = (int) round(100 * max(0, 1 - 2.5 * $b / max(5242880, (int) $l['total'][1]))); $row['ts'] = (int) $l['ts'];
            // A listed unused Media Library item counts once (one row stands for all its files and their bytes).
            $row['headline'] = $n ? sprintf(/* translators: %1$s: value, %2$s: value */ _n('%1$s file (%2$s) can be removed', '%1$s files (%2$s) can be removed', $n, 'clearyvo-media-cleanup'), WPSiteChecker_Family::num($n), WPSiteChecker_Family::size($b, 1)) : __('No unused or duplicate files', 'clearyvo-media-cleanup');
            $row['todo'] = $n ? __('Check them and move them to the quarantine', 'clearyvo-media-cleanup') : '';
            // Contract v2: one issue per list that has files to decide on.
            $d = self::live(); $hv = self::heavy_total();
            $counts = ['critical' => 0, 'warning' => 0, 'notice' => 0]; $issues = [];
            foreach (self::lists() as $key => $def) {
                if (in_array($key, self::REVIEW, true)) continue;   // review only (or lower confidence): nothing to fix
                $v = $key === 'heavy' ? $hv : ($d[$def['dec'] . '|' . $key] ?? [0, 0]);
                if (!$v[0]) continue;
                $counts[$def['sev']]++;
                /* translators: %s: number of images */
                $what = $key === 'heavy' ? sprintf(_n('%s image', '%s images', $v[0], 'clearyvo-media-cleanup'), WPSiteChecker_Family::num($v[0]))
                    /* translators: %1$s: number of Media Library items, %2$s: size */
                    : ($key === 'unused' ? sprintf(_n('%1$s item, %2$s', '%1$s items, %2$s', $v[0], 'clearyvo-media-cleanup'), WPSiteChecker_Family::num($v[0]), self::sz($v[1]))
                    /* translators: %1$s: number of files, %2$s: size */
                    : sprintf(_n('%1$s file, %2$s', '%1$s files, %2$s', $v[0], 'clearyvo-media-cleanup'), WPSiteChecker_Family::num($v[0]), self::sz($v[1])));
                /* translators: %1$s: list name, %2$s: number of files and their size */
                $issues[] = ['severity' => $def['sev'], 'title' => sprintf(__('%1$s: %2$s', 'clearyvo-media-cleanup'), $def['title'], $what),
                    'detail' => $def['desc'], 'fix_url' => admin_url('admin.php?page=wp-mediachecker&view=' . $key)];
            }
            $row['counts'] = $counts; $row['issues'] = $issues;
        }
        $rows[] = $row; return $rows;
    }

    /**
     * The lists of the scan: key => [title, description, decision of its files, severity in "Fix these first"].
     * Same order as on the Overview.
     */
    private static function lists() {
        return [
            'exact'   => ['title' => __('Exact copies', 'clearyvo-media-cleanup'), 'dec' => 'candidate', 'sev' => 'warning', 'nav' => __('Exact copies', 'clearyvo-media-cleanup'),
                'desc' => __('The same file saved again under another name or folder. The original stays.', 'clearyvo-media-cleanup')],
            'orphan'  => ['title' => __('Old resized versions', 'clearyvo-media-cleanup'), 'dec' => 'candidate', 'sev' => 'warning', 'nav' => __('Old sizes', 'clearyvo-media-cleanup'),
                'desc' => __('Leftover smaller versions (e.g. photo-300x200.jpg) that WordPress no longer uses, typically after a theme change.', 'clearyvo-media-cleanup')],
            'visual'  => ['title' => __('Smaller copies of the same picture', 'clearyvo-media-cleanup'), 'dec' => 'candidate', 'sev' => 'warning', 'nav' => __('Smaller copies', 'clearyvo-media-cleanup'),
                'desc' => __('The same picture in a smaller or equal size, confirmed by comparing the images. Check the files and confirm; each one is compared with the kept copy again right before it is moved.', 'clearyvo-media-cleanup')],
            'orig'    => ['title' => __('Full-size originals', 'clearyvo-media-cleanup'), 'dec' => 'candidate', 'sev' => 'notice', 'nav' => __('Originals', 'clearyvo-media-cleanup'),
                'desc' => __('WordPress keeps the original of every big upload next to its 2560 px copy. Visitors never get it; it only takes disk space. The 2560 px copy stays and becomes the original.', 'clearyvo-media-cleanup')],
            'unused'  => ['title' => __('Unused in the Media Library', 'clearyvo-media-cleanup'), 'dec' => 'candidate', 'sev' => 'warning', 'nav' => __('Unused in Library', 'clearyvo-media-cleanup'),
                'desc' => __('Media Library images that nothing on the site uses: not in any content, featured image, gallery, widget, menu, theme setting, option or page-builder data. Each goes to the quarantine with all its sizes; its Media Library entry is kept, so it can be restored completely.', 'clearyvo-media-cleanup')],
            'attached' => ['title' => __('Attached to a post, but not shown', 'clearyvo-media-cleanup'), 'dec' => 'candidate', 'sev' => 'notice', 'nav' => __('Attached, not shown', 'clearyvo-media-cleanup'),
                'desc' => __('Media Library images uploaded to a post that does not show them, and not used anywhere else. Less certain than the unused list (a theme or plugin may show a post\'s attached images), so nothing is ticked: check them first.', 'clearyvo-media-cleanup')],
            'heavy'   => ['title' => __('Heavy and oversized images', 'clearyvo-media-cleanup'), 'dec' => '', 'sev' => 'warning', 'nav' => __('Heavy images', 'clearyvo-media-cleanup'),
                'desc' => __('Images the site serves that are heavier than 300 KB, larger than 2560 px, or PNG photos. They slow pages down, mostly on mobile.', 'clearyvo-media-cleanup')],
            'similar' => ['title' => __('Similar, but not proven the same', 'clearyvo-media-cleanup'), 'dec' => 'similar', 'sev' => 'notice', 'nav' => __('Similar', 'clearyvo-media-cleanup'),
                'desc' => __('They look alike, but the comparison could not prove they are the same picture (e.g. cropped, edited, or a different photo of the same product). Never moved.', 'clearyvo-media-cleanup')],
            'regdup'  => ['title' => __('Uploaded twice to the Media Library', 'clearyvo-media-cleanup'), 'dec' => 'protected', 'sev' => 'notice', 'nav' => __('Uploaded twice', 'clearyvo-media-cleanup'),
                'desc' => __('The same picture exists as several Media Library items. If you like, delete the unused one in the Media Library; the list shows which one is used. Never moved.', 'clearyvo-media-cleanup')],
        ];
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
        add_action('admin_post_wpmc_export', [__CLASS__, 'export']);
        add_action('admin_notices', [__CLASS__, 'hit_result']);
        add_filter('plugin_action_links_' . plugin_basename(WPMC_FILE), [__CLASS__, 'action_links']);
        add_action('wp_ajax_wpmc_scan_start',  ['WPMC_Scan', 'ajax_start']);
        add_action('wp_ajax_wpmc_scan_step',   ['WPMC_Scan', 'ajax_step']);
        add_action('wp_ajax_wpmc_scan_cancel', ['WPMC_Scan', 'ajax_cancel']);
        add_action('wp_ajax_wpmc_q_run',       ['WPMC_Quarantine', 'ajax_run']);
        add_action('wp_ajax_wpmc_q_restore',   ['WPMC_Quarantine', 'ajax_restore']);
        add_action('wp_ajax_wpmc_q_purge',     ['WPMC_Quarantine', 'ajax_purge']);
        add_action('wp_ajax_wpmc_q_retention', ['WPMC_Quarantine', 'ajax_retention']);
    }

    static function textdomain() {
        // WordPress loads the translations of plugins hosted on WordPress.org by itself (since 4.6).
    }

    /**
     * A navigation parameter of the plugin's own admin page (view, page number). Read-only: it only picks what is
     * displayed and never changes data, so it carries no nonce.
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
        wp_enqueue_style('wpmc-admin', plugins_url('assets/admin.css', WPMC_FILE), [], WPMC_VERSION);
        wp_enqueue_script('wpmc-admin', plugins_url('assets/admin.js', WPMC_FILE), ['wpsitechecker-ui'], WPMC_VERSION, true);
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
                'checkingAtt'   => /* translators: %1$d: number, %2$d: number */ __('Checking each Media Library item against the live site (nothing is moved yet)… %1$d checked, %2$d can be moved', 'clearyvo-media-cleanup'),
                'confirmMoveAtt' => /* translators: %1$d: number, %2$s: size, %3$d: days */ __("%1\$d Media Library item(s), %2\$s, passed every check.\n\nMove them to quarantine?\n\nThey disappear from the Media Library now, with all their sizes; their entries stay in the database. They are deleted for good after %3\$d days. Until then you can put any of them back with one click.", 'clearyvo-media-cleanup'),
                'movingAtt'     => /* translators: %1$d: number, %2$s: value */ __('Moving… %1$d Media Library item(s) moved (%2$s)', 'clearyvo-media-cleanup'),
                'doneAtt'       => /* translators: %1$d: number, %2$s: value, %3$d: number */ __('Done: %1$d Media Library item(s), %2$s, moved to quarantine. You can restore them for %3$d days.', 'clearyvo-media-cleanup'),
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
                'openFull'      => __('Open in full size (opens in a new tab)', 'clearyvo-media-cleanup'),
                'cmpStalled'    => __('The number of files left does not go down. Stopped; see the problem list in the report.', 'clearyvo-media-cleanup'),
            ],
        ]);
    }

    static function save_settings() {
        if (!current_user_can('manage_options')) wp_die(esc_html__('Access denied.', 'clearyvo-media-cleanup'), 403);
        check_admin_referer('wpmc_settings');
        $corr = [];
        // Numbers only: sanitized as text here, then validated and cast to int below.
        $post = map_deep(wp_unslash($_POST), 'sanitize_text_field');
        $raw = function ($k) use ($post) { return isset($post[$k]) && is_scalar($post[$k]) ? trim((string) $post[$k]) : ''; };
        $num = function ($label, $value, $def, $min, $max) use (&$corr) {
            if ($value === '') return $def;   // empty field: the default
            if (!preg_match('/^-?\d+$/', $value)) { $corr[] = WPSiteChecker_UI::correction($label, $value, $def, __('not a whole number: default', 'clearyvo-media-cleanup')); return $def; }
            $n = (int) $value;
            if ($n < $min) { $corr[] = WPSiteChecker_UI::correction($label, $value, $min, __('minimum', 'clearyvo-media-cleanup')); return $min; }
            if ($n > $max) { $corr[] = WPSiteChecker_UI::correction($label, $value, $max, __('maximum', 'clearyvo-media-cleanup')); return $max; }
            return $n;
        };
        if (isset($_POST['webp_quality']) && WPMC_Edition::has('webp') && class_exists('WPMC_Optimize', false)) {
            WPMC_Optimize::save_setting('quality', $num(__('WebP quality', 'clearyvo-media-cleanup'), $raw('webp_quality'), 82, 50, 95));
            WPMC_Optimize::save_setting('avif', !empty($_POST['avif']));
            if (isset($_POST['avif_quality'])) WPMC_Optimize::save_setting('avif_quality', $num(__('AVIF quality', 'clearyvo-media-cleanup'), $raw('avif_quality'), 60, 30, 90));
        }
        $ret = $raw('retention') === '' ? 30 : absint($raw('retention'));
        $snap = WPMC_DB::snap_retention($ret);
        if ($snap !== $ret) $corr[] = WPSiteChecker_UI::correction(__('Keep files in quarantine for', 'clearyvo-media-cleanup'), $ret, $snap, __('allowed values: 3, 7, 10 or 30 days', 'clearyvo-media-cleanup'));
        update_option('wpmc_settings', [
            'retention'  => $snap,
            'grace_days' => $num(__('Never offer files changed in the last', 'clearyvo-media-cleanup'), $raw('grace_days'), 7, 1, 90),
            'unused_days' => $num(__('Never offer Media Library items uploaded in the last', 'clearyvo-media-cleanup'), $raw('unused_days'), 30, 1, 365),
        ], false);
        $sep = isset($_POST[WPSiteChecker_UI::CSV_OPTION]) ? sanitize_key(wp_unslash($_POST[WPSiteChecker_UI::CSV_OPTION])) : null;
        $line = WPSiteChecker_UI::save_csv_separator($sep);
        if ($line !== '') $corr[] = $line;
        WPSiteChecker_UI::remember_corrections('mediachecker', $corr);
        wp_safe_redirect(self::url(['view' => 'settings']));
        exit;
    }

    /** Export CSV of a list (the same rows as the view, with its search): exact, orphan, visual, orig, similar, regdup, heavy, quarantine. */
    static function export() {
        if (!current_user_can('manage_options')) wp_die(esc_html__('Access denied.', 'clearyvo-media-cleanup'), 403);
        check_admin_referer('wpmc_export');
        global $wpdb;
        $what = isset($_GET['what']) ? sanitize_key(wp_unslash($_GET['what'])) : '';
        $q = isset($_GET['s']) ? sanitize_text_field(wp_unslash($_GET['s'])) : '';
        $like = '%' . $wpdb->esc_like($q) . '%';
        if ($what === 'quarantine') {
            $rows = function () use ($wpdb, $like) {
                $off = 0;
                do {
                    $chunk = $wpdb->get_results($wpdb->prepare("SELECT * FROM %i WHERE status IN ('quarantined','q_att') AND rel_path LIKE %s ORDER BY created DESC, id DESC LIMIT 500 OFFSET %d", WPMC_DB::t('quarantine'), $like, $off));
                    foreach ($chunk as $r) yield [(string) $r->rel_path, round((int) $r->size / 1024, 1), self::reason_text($r->reason), (string) $r->keeper_path, WPSiteChecker_UI::csv_date((string) $r->created), WPSiteChecker_UI::csv_date((string) $r->expires)];
                    $off += 500;
                } while (count($chunk) === 500);
            };
            WPSiteChecker_UI::csv_download('media-cleanup-quarantine', ['File', 'Size (KB)', 'Why It Was Removed', 'Kept Copy', 'Moved', 'Deleted For Good'], $rows);
        }
        $lp = self::list_params($what);
        if (!$lp) wp_die(esc_html__('Unknown list.', 'clearyvo-media-cleanup'), 400);
        $heavy = $what === 'heavy';
        $rows = function () use ($wpdb, $lp, $like, $heavy) {
            $off = 0;
            do {
                $chunk = $wpdb->get_results($wpdb->prepare("SELECT * FROM %i WHERE ((%s='heavy' AND (role IN ('original','size') OR refs>0) AND role NOT IN ('plugin_dir','converted','backup_dir','orig_image') AND (size>%d OR GREATEST(w,h)>%d OR (LOWER(path) LIKE %s AND size>512000))) OR (%s='cand' AND decision='candidate' AND cat=%s) OR (%s='group' AND cat=%s AND decision IN ('candidate','similar','protected'))) AND path LIKE %s ORDER BY size DESC, id LIMIT 500 OFFSET %d", WPMC_DB::t('files'), $lp[0], $lp[1], $lp[2], $lp[3], $lp[4], $lp[5], $lp[6], $lp[7], $like, $off));
                foreach ($chunk as $r) {
                    $url = (int) $r->att_id > 0 ? (string) get_edit_post_link((int) $r->att_id, 'raw') : '';
                    yield $heavy
                        ? [(string) $r->path, round((int) $r->size / 1024, 1), (int) $r->w, (int) $r->h, implode(', ', self::heavy_why($r)), (int) $r->refs, $url]
                        : [(string) $r->path, round((int) $r->size / 1024, 1), (int) $r->w, (int) $r->h, self::status_label((string) $r->decision), self::reason_text((string) $r->reason), $url];
                }
                $off += 500;
            } while (count($chunk) === 500);
        };
        WPSiteChecker_UI::csv_download('media-cleanup-' . $what, $heavy ? ['File', 'Size (KB)', 'Width', 'Height', 'Why', 'Used In (places)', 'Media Library Item'] : ['File', 'Size (KB)', 'Width', 'Height', 'Status', 'Reason', 'Media Library Item'], $rows);
    }

    /**
     * Values for the fixed list condition used in every list query (see LIST_WHERE in the queries):
     * heavy = heavy and oversized images; cand = removable files of one category; group = duplicate groups of one category.
     * Empty array = unknown list.
     */
    private static function list_params($what) {
        global $wpdb;
        $png = '%' . $wpdb->esc_like('.png');
        if ($what === 'heavy') $mode = 'heavy';
        elseif (in_array($what, ['orphan', 'orig', 'unused', 'attached'], true)) $mode = 'cand';
        elseif (in_array($what, ['exact', 'visual', 'similar', 'regdup'], true)) $mode = 'group';
        else return [];
        $cat = $mode === 'heavy' ? '' : (string) $what;
        return [$mode, self::HEAVY_BYTES, self::MAX_PX, $png, $mode, $cat, $mode, $cat];
    }

    // ---- small helpers ------------------------------------------------------------------

    static function n($x) { return WPSiteChecker_Family::num((int) $x); }
    static function sz($x) { return WPSiteChecker_Family::size((int) $x, (int) $x >= 1048576 ? 1 : 0) ?: '0 B'; }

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
        $off = self::blocked() !== '';   // 1.24.2: nothing can be moved now (outdated scan…): the box cannot be ticked
        if (self::bulk_cat((string) ($r->cat ?? ''))) {   // Media Cleanup Pro: ticked from the start, held across pages
            $h = WPMC_Bulk::pick_box($r);
            /* translators: %s: file path */
            if (strpos($h, 'aria-label') === false) $h = preg_replace('/^<input /', '<input aria-label="' . esc_attr(sprintf(__('Select %s', 'clearyvo-media-cleanup'), (string) ($r->path ?? ''))) . '" ', $h);
            return $off && strpos($h, ' disabled') === false ? preg_replace('/^<input /', '<input disabled ', $h) : $h;
        }
        return '<input type="checkbox" class="wpmc-cb" value="' . (int) $r->id . '" data-size="' . (int) $r->size . '"' . ($off ? ' disabled' : '') . ' aria-label="' . esc_attr(sprintf(/* translators: %s: file path */ __('Select %s', 'clearyvo-media-cleanup'), (string) ($r->path ?? $r->rel_path ?? ''))) . '">';
    }

    // ---- blocked state (1.24.2) ----------------------------------------------------------

    private static $blocked = null;

    /** WPMC_Quarantine::blocked_code() of this request: '' = files can be moved; 'job', 'none', 'ref' or 'old' = not now. */
    static function blocked() {
        if (self::$blocked === null) self::$blocked = (string) WPMC_Quarantine::blocked_code();
        return self::$blocked;
    }

    /**
     * Link of "Scan now" / "Resume the scan": the Overview, where the scan starts at once. The nonce makes sure only a
     * click on this page starts it; the scan itself only reads.
     */
    private static function scan_url($what) {
        return self::url(['wpmc_scan' => $what, '_wpnonce' => wp_create_nonce('wpmc_autoscan')]);
    }

    /** The buttons that end the blocked state: Scan now, or Resume / Cancel for an unfinished scan. */
    private static function blocked_buttons($code) {
        if ($code === 'job') {
            return WPSiteChecker_UI::button_html(['label' => __('Resume the scan', 'clearyvo-media-cleanup'), 'primary' => true, 'url' => self::scan_url('resume'), 'attrs' => ['data-wpmc' => 'scan-resume']])
                . ' ' . WPSiteChecker_UI::button_html(['label' => __('Cancel the scan', 'clearyvo-media-cleanup'), 'attrs' => ['data-wpmc' => 'scan-cancel']]);
        }
        return WPSiteChecker_UI::button_html(['label' => __('Scan now', 'clearyvo-media-cleanup'), 'primary' => true, 'url' => self::scan_url('start'), 'attrs' => ['data-wpmc' => 'scan-now']]);
    }

    /** Prominent notice at the top of the Overview and of every list while nothing can be moved, with the button that ends it. */
    private static function blocked_notice() {
        $code = self::blocked();
        if ($code === '') return;
        $tone = $code === 'ref' ? 'error' : ($code === 'none' ? 'info' : 'warning');
        $list = [];
        if ($code === 'ref') { $last = WPMC_Scan::last(); $list = array_slice(array_map('strval', (array) ($last['incomplete'] ?? [])), 0, 5); }
        if ($code === 'job' && ($job = WPMC_Scan::job())) $list = [WPMC_Scan::message($job)];
        // "inline": stays here, at the top of the view, instead of being moved up to the page header by WordPress.
        $h = '<div class="notice notice-' . esc_attr($tone) . ' inline cvf-notice wpmc-blocked" data-blocked="' . esc_attr($code) . '"><p><strong>' . esc_html(WPMC_Quarantine::blocked_text($code)) . '</strong></p>';
        if ($list) {
            $h .= '<ul class="cvf-notice__list">';
            foreach ($list as $line) $h .= '<li>' . esc_html($line) . '</li>';
            $h .= '</ul>';
        }
        WPSiteChecker_UI::html($h . '<p class="wpmc-blocked__actions">' . self::blocked_buttons($code) . '</p></div>');
    }

    /** Contents of the selection bar of a list while nothing can be moved: the same message and button as the notice (also used by Media Cleanup Pro). */
    static function blocked_bar() {
        $code = self::blocked();
        if ($code === '') return;
        WPSiteChecker_UI::html('<span class="wpmc-blocked-msg"><strong>' . esc_html(WPMC_Quarantine::blocked_text($code)) . '</strong></span><span class="sp"></span>' . self::blocked_buttons($code));
    }

    /**
     * Pro banner above a free list (the family's Pro banner, where Pro replaces that list): what Pro adds. The free
     * plugin works fully without it. "Hide for 30 days" (per user) and the product name come from the family.
     */
    static function promo($kind) {
        if (self::bulk() && $kind !== 'heavy') return;
        if ($kind === 'heavy' && WPMC_Edition::has('compress')) return;
        if (!method_exists('WPSiteChecker_Family', 'pro_banner')) return;
        if ($kind === 'heavy') {
            WPSiteChecker_Family::pro_banner('mediachecker',
                __('Make these images lighter right here', 'clearyvo-media-cleanup'),
                __('No downloading, editing and uploading again: Pro shrinks the images on the server and keeps a verified backup of every original.', 'clearyvo-media-cleanup'),
                [__('JPEG/PNG compression with backups', 'clearyvo-media-cleanup'), __('WebP and AVIF copies at the same address', 'clearyvo-media-cleanup'), __('New uploads optimised automatically', 'clearyvo-media-cleanup'), __('The existing library optimised in the background', 'clearyvo-media-cleanup')]);
            return;
        }
        WPSiteChecker_Family::pro_banner('mediachecker',
            __('Clean up a big library in one step', 'clearyvo-media-cleanup'),
            __('Pro groups every copy of a picture together, tells you which one to keep and why, and moves the whole list to the quarantine at once. The same safety checks run before every move.', 'clearyvo-media-cleanup'),
            [__('Pictures grouped with all their copies', 'clearyvo-media-cleanup'), __('KEEP suggestion with its reason', 'clearyvo-media-cleanup'), __('Everything proposed ticked at once, across all pages', 'clearyvo-media-cleanup'), __('Image compression and WebP/AVIF copies', 'clearyvo-media-cleanup')], 'previews');
    }

    /** Header cell of the preview column. Media Cleanup Pro draws its own (no second preview column). */
    private static function preview_head($label = '') {
        if (self::bulk() && method_exists('WPMC_Bulk', 'preview_head')) return WPMC_Bulk::preview_head();
        return '<th scope="col" class="column-preview cvf-thumb-col">' . esc_html($label !== '' ? $label : __('Preview', 'clearyvo-media-cleanup')) . '</th>';
    }

    /**
     * Preview cell of a listed file (all editions). Media Cleanup Pro draws its own.
     * $small: big files (heavy images, full-size originals) show the Media Library thumbnail of the same picture instead
     * of loading the multi-megabyte file 50 times on one page.
     */
    private static function preview_cell($r, $small = false) {
        if (self::bulk() && method_exists('WPMC_Bulk', 'preview_cell')) return WPMC_Bulk::preview_cell($r);
        return '<td class="column-preview cvf-thumb-col">' . self::preview_html((string) $r->path, (int) $r->att_id, $small) . '</td>';
    }

    /** Lazy 72×54 thumbnail linked to the file in a new tab, or "–" (not an image, unsafe path, or the file is gone). */
    private static function preview_html($rel, $att_id, $small) {
        $full = self::preview_url($rel);
        $src = '';
        if ($full !== '' && $small && $att_id > 0) $src = (string) wp_get_attachment_image_url($att_id, 'thumbnail');
        if ($full !== '' && $src === '') $src = $full;
        if (method_exists('WPSiteChecker_UI', 'thumb_html')) {
            return WPSiteChecker_UI::thumb_html(['src' => $src, 'href' => $full, 'label' => wp_basename($rel), 'none' => __('No preview', 'clearyvo-media-cleanup')]);
        }
        if ($src === '') return WPSiteChecker_UI::none_html(__('No preview', 'clearyvo-media-cleanup'));   // an older family copy runs
        return '<a href="' . esc_url($full) . '" target="_blank" rel="noopener"><img class="wpmc-thumb" src="' . esc_url($src) . '" alt="' . esc_attr(wp_basename($rel)) . '" loading="lazy" decoding="async" width="72" height="54"></a>';
    }

    /** Public URL of an image in uploads, or '' (not an image, unsafe path, or the file is gone). */
    private static function preview_url($rel) {
        if (WPMC_Images::abs_path($rel) === null || WPMC_Images::uploads()['url'] === '') return '';
        return self::file_url($rel);
    }

    /** Clearyvo Pro adds previews, the kept copy and whole-list moves (its code is not part of this plugin). */
    private static function bulk() { return class_exists('WPMC_Bulk', false); }

    /**
     * Does Media Cleanup Pro hold the selection of this list and move it as a whole? Lists it does not know (an older
     * add-on and the unused Media Library items; never the lower-confidence 'attached' list) are ticked by hand.
     */
    private static function bulk_cat($cat) {
        return self::bulk() && $cat !== 'attached' && in_array($cat, (array) WPMC_Bulk::PICK_CATS, true);
    }

    /** Pro's optimisation screens are present and on (the Pro plugin is active). */
    private static function pro_ready() { return class_exists('WPMC_Admin_Pro', false) && (WPMC_Edition::has('compress') || WPMC_Edition::has('webp')); }

    /** [files, bytes] of the "Heavy and oversized images" list (each file once, whatever the number of reasons). */
    private static function heavy_total() {
        global $wpdb;
        $lp = self::list_params('heavy');
        $r = $wpdb->get_row($wpdb->prepare("SELECT COUNT(*) c, COALESCE(SUM(size),0) s FROM %i WHERE ((%s='heavy' AND (role IN ('original','size') OR refs>0) AND role NOT IN ('plugin_dir','converted','backup_dir','orig_image') AND (size>%d OR GREATEST(w,h)>%d OR (LOWER(path) LIKE %s AND size>512000))) OR (%s='cand' AND decision='candidate' AND cat=%s) OR (%s='group' AND cat=%s AND decision IN ('candidate','similar','protected')))", WPMC_DB::t('files'), $lp[0], $lp[1], $lp[2], $lp[3], $lp[4], $lp[5], $lp[6], $lp[7]));
        return [(int) ($r->c ?? 0), (int) ($r->s ?? 0)];
    }

    /** Status pill text of a file of a list. */
    private static function status_label($decision) {
        switch ($decision) {
            case 'keep':        return __('Kept', 'clearyvo-media-cleanup');
            case 'candidate':   return __('Can be removed', 'clearyvo-media-cleanup');
            case 'similar':     return __('Not verified', 'clearyvo-media-cleanup');
            case 'protected':   return __('Left alone', 'clearyvo-media-cleanup');
            case 'quarantined': return __('In quarantine', 'clearyvo-media-cleanup');
        }
        return (string) $decision;
    }

    private static function status_html($decision) {
        if ($decision === 'candidate' && self::blocked() !== '') return WPSiteChecker_UI::status_badge_html(__('Scan again first', 'clearyvo-media-cleanup'), 'neutral');   // 1.24.2
        $tones = ['keep' => 'good', 'candidate' => 'warning', 'similar' => 'notice', 'protected' => 'neutral', 'quarantined' => 'neutral'];
        return WPSiteChecker_UI::status_badge_html(self::status_label($decision), $tones[$decision] ?? 'neutral');
    }

    /** Why an image is listed as heavy. */
    private static function heavy_why($r) {
        $why = [];
        if ((int) $r->size > self::HEAVY_BYTES) $why[] = __('Heavier than 300 KB', 'clearyvo-media-cleanup');
        if (max((int) $r->w, (int) $r->h) > self::MAX_PX) $why[] = sprintf(/* translators: %d: number */ __('%d px wide or high', 'clearyvo-media-cleanup'), max((int) $r->w, (int) $r->h));
        if (preg_match('/\.png$/i', (string) $r->path) && (int) $r->size > 512000) $why[] = __('PNG: probably a photo', 'clearyvo-media-cleanup');
        return $why;
    }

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
            'Unused Media Library item: no reference found' => __('Not found in content, featured images, galleries, widgets, menus, theme settings, options or page-builder data.', 'clearyvo-media-cleanup'),
            'Attached to a post but not shown in it' => __('Attached to a post, but not found in its content, featured image or gallery, nor anywhere else on the site.', 'clearyvo-media-cleanup'),
        ];
        return $map[$reason] ?? $reason;
    }

    static function badge_text($decision) {
        switch ($decision) {
            case 'keep':        return __('KEEP', 'clearyvo-media-cleanup');
            case 'candidate':   return self::blocked() !== '' ? __('SCAN AGAIN FIRST', 'clearyvo-media-cleanup') : __('CAN BE REMOVED', 'clearyvo-media-cleanup');
            case 'similar':     return __('NOT VERIFIED', 'clearyvo-media-cleanup');
            case 'protected':   return __('LEFT ALONE', 'clearyvo-media-cleanup');
            case 'quarantined': return __('IN QUARANTINE', 'clearyvo-media-cleanup');
        }
        return '';
    }

    // ---- page -----------------------------------------------------------------------

    /** Sub-navigation: the main lists always; Optimisation with Clearyvo Pro; the review-only lists and Reports while they are open (linked from the Overview). */
    private static function views($view, $d, $h, $qn) {
        $items = ['overview' => __('Overview', 'clearyvo-media-cleanup')];
        $ran = (bool) WPMC_Scan::last();
        foreach (self::lists() as $key => $def) {
            if (in_array($key, self::REVIEW, true) && $view !== $key) continue;
            $n = $key === 'heavy' ? $h[0] : ($d[$def['dec'] . '|' . $key][0] ?? 0);
            $items[$key] = $ran ? ['label' => $def['nav'], 'count' => $n] : $def['nav'];
        }
        if (self::pro_ready() || $view === 'speed') $items['speed'] = __('Optimisation', 'clearyvo-media-cleanup');
        if ($view === 'reports') $items['reports'] = __('Reports', 'clearyvo-media-cleanup');
        $items['quarantine'] = ['label' => __('Quarantine', 'clearyvo-media-cleanup'), 'count' => $qn ?: null];
        $items['settings'] = __('Settings', 'clearyvo-media-cleanup');
        return $items;
    }

    static function page() {
        if (!current_user_can('manage_options')) wp_die(esc_html__('Access denied.', 'clearyvo-media-cleanup'));
        global $wpdb;
        WPMC_DB::maybe_install();
        $last = WPMC_Scan::last();
        $view = self::nav_arg('view');
        if (!in_array($view, self::VIEWS, true)) $view = '';
        $d = $last ? self::live() : [];
        $h = $last ? self::heavy_total() : [0, 0];
        $qn = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM %i WHERE status IN ('quarantined','q_att')", WPMC_DB::t('quarantine')));
        $s = WPMC_DB::settings();
        self::carry_promo_hide();
        WPSiteChecker_UI::page_open('mediachecker', [
            'version' => WPMC_VERSION, 'edition' => WPMC_Edition::name(), 'class' => 'wpmc',
            /* translators: %d: retention days */
            'intro' => sprintf(__('Finds image files the site does not need: Media Library images that are not used anywhere, exact copies, old resized versions, smaller duplicates of the same picture and full-size originals. Nothing is deleted straight away: files go to a quarantine first, and you can put them back for %d days.', 'clearyvo-media-cleanup'), $s['retention']),
        ]);
        $items = self::views($view, $d, $h, $qn);
        WPSiteChecker_UI::subnav($items, $view === '' ? 'overview' : $view, 'view', __('Media Cleanup views', 'clearyvo-media-cleanup'));
        self::$pagers = 0;
        if ($view === '' || isset(self::lists()[$view])) self::blocked_notice();   // 1.24.2: why nothing can be moved, and the way out
        switch ($view) {
            case '':           self::overview($last, $d, $h, $qn); break;
            case 'orphan':     self::view_orphans($last); break;
            case 'orig':       self::view_originals($last); break;
            case 'heavy':      self::view_heavy($last); break;
            case 'unused':
            case 'attached':   self::view_unused($view, $last); break;
            case 'speed':      self::view_optimize(); break;
            case 'reports':    self::view_reports(); break;
            case 'quarantine': self::view_quarantine(); break;
            case 'settings':   self::view_settings(); break;
            default:           self::view_groups($view, $last);
        }
        WPSiteChecker_UI::page_close($view === '');
    }

    /**
     * 1.21.7–1.21.10 kept "Hide for 30 days" of the Pro banner in the user meta wpmc_promo_hidden. The family's per-user
     * hide (family 3.4.1) takes over: a hide that is still running is carried over once, so the banner and the Pro box
     * stay away until the same date. wpmc_promo_hidden itself is left as it is.
     */
    private static function carry_promo_hide() {
        if (!defined('WPSiteChecker_Family::PRO_HIDE_META')) return;
        $uid = get_current_user_id();
        $until = $uid ? (int) get_user_meta($uid, 'wpmc_promo_hidden', true) : 0;
        if ($until <= time()) return;
        $m = get_user_meta($uid, WPSiteChecker_Family::PRO_HIDE_META, true);
        $m = is_array($m) ? $m : [];
        if (isset($m['mediachecker'])) return;
        $m['mediachecker'] = min($until, time() + 30 * DAY_IN_SECONDS);
        update_user_meta($uid, WPSiteChecker_Family::PRO_HIDE_META, $m);
    }

    /** "Scan images" (or, after an interrupted scan, "Continue the scan" and "Stop and discard"), its status line and progress. */
    private static function scan_bar($last) {
        $job = WPMC_Scan::job();
        if ($job) {   // the notice at the top of the view says so (blocked_notice())
            $buttons = [['label' => __('Continue the scan', 'clearyvo-media-cleanup'), 'primary' => true, 'id' => 'wpmc-scan-resume'], ['label' => __('Stop and discard', 'clearyvo-media-cleanup'), 'id' => 'wpmc-scan-cancel']];
            $note = __('Keep this page open while the scan runs. If you close it, you can continue later.', 'clearyvo-media-cleanup');
        } else {
            $buttons = [['label' => self::BUTTON, 'primary' => true, 'id' => 'wpmc-scan-start']];
            $note = __('Reads the files and the database only; nothing is changed. Takes from a minute to half an hour depending on the number of images. Keep this page open meanwhile.', 'clearyvo-media-cleanup');
        }
        WPSiteChecker_UI::action_bar(['buttons' => $buttons, 'status' => WPSiteChecker_UI::last_run_text($last ? (int) $last['ts'] : 0, 'scan'), 'status_id' => 'wpmc-status', 'note' => $note, 'progress' => 'wpmc-progress']);
    }

    /** Never scanned: the scan bar and the "Not scanned yet" box (list views have no action bar of their own). */
    private static function not_run() {
        self::scan_bar(null);
        WPSiteChecker_UI::empty_not_run(__('Media Cleanup', 'clearyvo-media-cleanup'), self::BUTTON, 'scan');
    }

    // ---- overview ---------------------------------------------------------------------

    private static function overview($last, $d, $h, $qn) {
        global $wpdb;
        $job = WPMC_Scan::job();
        $q = $wpdb->get_row($wpdb->prepare("SELECT COALESCE(SUM(size),0) s, MIN(expires) e FROM %i WHERE status IN ('quarantined','q_att')", WPMC_DB::t('quarantine')));
        $exact = $d['candidate|exact'] ?? [0, 0]; $orphan = $d['candidate|orphan'] ?? [0, 0]; $visual = $d['candidate|visual'] ?? [0, 0]; $orig = $d['candidate|orig'] ?? [0, 0];
        $unused = $d['candidate|unused'] ?? [0, 0];   // 1.24.0: one row per Media Library item, its size = all its files
        $freeN = $exact[0] + $orphan[0] + $visual[0] + $orig[0] + $unused[0]; $freeB = $exact[1] + $orphan[1] + $visual[1] + $orig[1] + $unused[1];
        $score = null;
        if ($last && !empty($last['total'][1])) {
            $cand = $wpdb->get_var($wpdb->prepare("SELECT COALESCE(SUM(size),0) FROM %i WHERE decision='candidate' AND cat<>'attached'", WPMC_DB::t('files')));
            $score = (int) round(100 * max(0, 1 - 2.5 * (int) $cand / max(5242880, (int) $last['total'][1])));
        }
        $hn = $h[0];
        WPSiteChecker_UI::cards([
            ['label' => __('Score', 'clearyvo-media-cleanup'), 'value' => $score, 'tone' => 'score'],
            /* translators: %s: number of files */
            ['label' => __('Space to free', 'clearyvo-media-cleanup'), 'value' => $last ? self::sz($freeB) : null, 'tone' => $freeN ? 'warning' : 'neutral', 'hint' => $last ? ($unused[0]
                /* translators: %1$s: number of files, %2$s: number of Media Library items */
                ? sprintf(__('in %1$s files and %2$s unused Media Library items', 'clearyvo-media-cleanup'), self::n($freeN - $unused[0]), self::n($unused[0]))
                /* translators: %s: number of files */
                : sprintf(_n('in %s file', 'in %s files', $freeN, 'clearyvo-media-cleanup'), self::n($freeN))) : ''],
            ['label' => __('Heavy and oversized images', 'clearyvo-media-cleanup'), 'value' => $last ? $hn : null, 'tone' => 'warning', 'url' => $last && $hn ? self::url(['view' => 'heavy']) : ''],
            /* translators: %s: date */
            ['label' => __('In quarantine', 'clearyvo-media-cleanup'), 'value' => $qn, 'tone' => 'notice', 'url' => $qn ? self::url(['view' => 'quarantine']) : '', 'hint' => $qn ? sprintf(__('%1$s · first deleted on %2$s', 'clearyvo-media-cleanup'), self::sz($q->s), mysql2date('M j, Y', get_date_from_gmt($q->e))) : ''],
            /* translators: %s: size */
            ['label' => __('Image files scanned', 'clearyvo-media-cleanup'), 'value' => $last ? (int) $last['total'][0] : null, 'tone' => 'neutral', 'hint' => $last ? sprintf(__('%s in total', 'clearyvo-media-cleanup'), self::sz($last['total'][1])) : ''],
        ]);
        self::scan_bar($last);
        $auto = self::nav_arg('wpmc_scan');   // "Scan now" / "Resume the scan" of a list: start at once
        if (in_array($auto, ['start', 'resume'], true) && isset($_GET['_wpnonce']) && wp_verify_nonce(sanitize_text_field(wp_unslash($_GET['_wpnonce'])), 'wpmc_autoscan')) WPSiteChecker_UI::html('<div hidden data-wpmc-auto="' . esc_attr($auto) . '"></div>');
        if (!$last) {
            WPSiteChecker_UI::heading(__('What can be removed', 'clearyvo-media-cleanup'), 'wpmc-lists-title');
            WPSiteChecker_UI::empty_not_run(__('Media Cleanup', 'clearyvo-media-cleanup'), $job ? __('Continue the scan', 'clearyvo-media-cleanup') : self::BUTTON, 'scan');
            self::bottom();
            return;
        }
        $blocked = self::blocked() !== '';   // the notice at the top says why (blocked_notice())

        WPSiteChecker_UI::heading(__('What can be removed', 'clearyvo-media-cleanup'), 'wpmc-lists-title');
        if (!isset($last['unused'])) WPSiteChecker_UI::notice(__('New in this version: Media Library images that are not used anywhere. Scan again to find them.', 'clearyvo-media-cleanup'), 'info', false);
        if ($freeN + $hn + ($d['similar|similar'][0] ?? 0) + ($d['protected|regdup'][0] ?? 0) + ($d['candidate|attached'][0] ?? 0) === 0) {
            WPSiteChecker_UI::empty_clean((int) $last['ts'], 'scan');
        } else {
            WPSiteChecker_UI::table_open(['id' => 'wpmc-lists', 'label' => __('What can be removed', 'clearyvo-media-cleanup')]);
            WPSiteChecker_UI::table_head(['severity' => __('Severity', 'clearyvo-media-cleanup'), 'item' => __('Finding', 'clearyvo-media-cleanup'), 'files' => ['label' => __('Files', 'clearyvo-media-cleanup'), 'class' => 'cvf-num'], 'size' => ['label' => __('Size', 'clearyvo-media-cleanup'), 'class' => 'cvf-num'], 'status' => __('Status', 'clearyvo-media-cleanup'), 'actions' => __('Actions', 'clearyvo-media-cleanup')]);
            $rows = '<tbody>';
            foreach (self::lists() as $key => $def) {
                $v = $key === 'heavy' ? $h : ($d[$def['dec'] . '|' . $key] ?? [0, 0]);
                $review = in_array($key, ['similar', 'regdup'], true);
                if (($review || $key === 'attached') && !$v[0]) continue;   // review-only lists appear when they have something
                $sev = $v[0] ? ($review ? 'notice' : $def['sev']) : 'ok';
                if (!$v[0]) $badge = null;
                elseif ($key === 'heavy') $badge = [__('Slows pages down', 'clearyvo-media-cleanup'), 'warning'];
                elseif ($review) $badge = [__('Review only, never moved', 'clearyvo-media-cleanup'), 'neutral'];
                elseif ($blocked) $badge = [__('Scan again first', 'clearyvo-media-cleanup'), 'neutral'];   // 1.24.2: nothing can be moved now
                elseif (in_array($key, ['visual', 'orig', 'unused', 'attached'], true)) $badge = [__('Check, then remove', 'clearyvo-media-cleanup'), 'notice'];
                else $badge = [__('Safe to remove', 'clearyvo-media-cleanup'), 'good'];
                // 1.24.2: the status is a link to the list (the same as the Actions button), so it is not a button that does nothing.
                /* translators: %1$s: status, e.g. "Safe to remove", %2$s: list name */
                $status = $badge ? '<a class="wpmc-status-link" href="' . esc_url(self::url(['view' => $key])) . '" aria-label="' . esc_attr(sprintf(__('%1$s: open the list "%2$s"', 'clearyvo-media-cleanup'), $badge[0], $def['title'])) . '">' . WPSiteChecker_UI::status_badge_html($badge[0], $badge[1]) . '</a>'
                    : WPSiteChecker_UI::none_html(__('Nothing found', 'clearyvo-media-cleanup'));
                $btn = $v[0] ? WPSiteChecker_UI::button_html(['label' => in_array($key, ['visual', 'unused', 'attached'], true) ? __('Review and choose', 'clearyvo-media-cleanup') : __('Show the list', 'clearyvo-media-cleanup'), 'url' => self::url(['view' => $key]), 'small' => true]) : WPSiteChecker_UI::none_html(__('No action', 'clearyvo-media-cleanup'));
                $rows .= '<tr data-list="' . esc_attr($key) . '"><td class="column-severity">' . WPSiteChecker_UI::severity_badge_html($sev) . '</td>'
                    . '<td class="column-item"><strong>' . esc_html($def['title']) . '</strong><span class="cvf-detail">' . esc_html($def['desc']) . '</span></td>'
                    . '<td class="column-files cvf-num">' . esc_html(self::n($v[0])) . (in_array($key, ['unused', 'attached'], true) && $v[0] ? '<span class="cvf-detail">' . esc_html(_n('Library item', 'Library items', $v[0], 'clearyvo-media-cleanup')) . '</span>' : '') . '</td><td class="column-size cvf-num">' . esc_html(self::sz($v[1])) . '</td>'
                    . '<td class="column-status">' . $status . '</td><td class="column-actions">' . $btn . '</td></tr>';
            }
            WPSiteChecker_UI::html($rows . '</tbody>');
            WPSiteChecker_UI::table_close();
        }
        $safeN = $exact[0] + $orphan[0];
        if ($safeN && !$blocked && self::bulk()) {
            WPMC_Bulk::overview_cta($safeN);   // Clearyvo Pro: one button for the exact copies and old sizes, and the restore time
        } elseif ($freeN && !$blocked) {
            WPSiteChecker_UI::html('<p class="wpmc-hint">' . esc_html__('Open a list, tick the files you want to remove and move them to the quarantine. Before the move every file is checked again against the live site and you confirm. The time to keep them restorable can be chosen in each list.', 'clearyvo-media-cleanup') . '</p>');
        }
        WPSiteChecker_UI::html('<div id="wpmc-q-status" class="wpmc-msg" role="status" aria-live="polite"></div><div id="wpmc-q-log" class="wpmc-log"></div>');
        if (self::pro_ready()) WPMC_Admin_Pro::overview_panel();   // Clearyvo Pro: optimisation figures
        self::scan_details($last);
        self::bottom();
    }

    /** Notes of the last scan, its duration and what is in the uploads folder: one closed details card. */
    private static function scan_details($last) {
        $notes = array_merge($last['incomplete'] ?? [], $last['notes'] ?? []);
        /* translators: %s: number of Media Library items */
        if (!empty($last['missing'])) $notes[] = sprintf(__('%s Media Library items point to files that are missing from disk. They were ignored.', 'clearyvo-media-cleanup'), self::n($last['missing']));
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
        /* translators: %d: number of notes */
        $title = $notes ? sprintf(_n('Scan details (%d note)', 'Scan details (%d notes)', count($notes), 'clearyvo-media-cleanup'), count($notes)) : __('Scan details', 'clearyvo-media-cleanup');
        $o = '<details class="cvf-howto wpmc-details"><summary>' . esc_html($title) . '</summary><div class="cvf-howto__body">';
        if ($notes) {
            $o .= '<p><strong>' . esc_html__('Notes from the scan', 'clearyvo-media-cleanup') . '</strong></p><ul>';
            foreach ($notes as $m) $o .= '<li>' . esc_html($m) . '</li>';
            $o .= '</ul>';
        }
        $o .= '<p><strong>' . esc_html__('What is in the uploads folder', 'clearyvo-media-cleanup') . '</strong></p><div class="cvf-table-scroll" role="region" tabindex="0" aria-label="' . esc_attr__('What is in the uploads folder', 'clearyvo-media-cleanup') . '"><table class="widefat striped cvf-table cvf-table--compact"><thead><tr><th scope="col">' . esc_html__('Type', 'clearyvo-media-cleanup') . '</th><th scope="col">' . esc_html__('Files', 'clearyvo-media-cleanup') . '</th><th scope="col">' . esc_html__('Size', 'clearyvo-media-cleanup') . '</th></tr></thead><tbody>';
        foreach ($labels as $k => $label) {
            if (empty($last['roles'][$k])) continue;
            $o .= '<tr><td>' . esc_html($label) . '</td><td>' . esc_html(self::n($last['roles'][$k][0])) . '</td><td>' . esc_html(self::sz($last['roles'][$k][1])) . '</td></tr>';
        }
        $o .= '</tbody></table></div>';
        if (!empty($last['timing'])) {
            $tm = $last['timing']; uasort($tm, function ($a, $b) { return $b[0] <=> $a[0]; });
            $work = 0; foreach ($last['timing'] as $x) $work += $x[0];
            /* translators: %s: duration */
            $o .= '<p><strong>' . esc_html(sprintf(__('Scan duration: %s', 'clearyvo-media-cleanup'), WPSiteChecker_Family::ago(0, max(1, (int) $last['wall'])))) . '</strong><br>';
            /* translators: %1$f: seconds, %2$f: seconds */
            $o .= esc_html(sprintf(__('Work on the server: %1$.0f s. WordPress start-up for each request: %2$.0f s. The rest is network and browser time.', 'clearyvo-media-cleanup'), $work, $last['boot'] ?? 0)) . '</p>';
            $o .= '<div class="cvf-table-scroll" role="region" tabindex="0" aria-label="' . esc_attr__('Scan duration', 'clearyvo-media-cleanup') . '"><table class="widefat striped cvf-table cvf-table--compact"><thead><tr><th scope="col">' . esc_html__('Step', 'clearyvo-media-cleanup') . '</th><th scope="col">' . esc_html__('Time', 'clearyvo-media-cleanup') . '</th></tr></thead><tbody>';
            foreach ($tm as $ph => $x) {
                if ($x[0] < 0.5) continue;
                /* translators: %f: seconds */
                $o .= '<tr><td>' . esc_html(WPMC_Scan::label($ph)) . '</td><td>' . esc_html(sprintf(__('%.1f s', 'clearyvo-media-cleanup'), $x[0])) . '</td></tr>';
            }
            $o .= '</tbody></table></div>';
        }
        WPSiteChecker_UI::html($o . '</div></details>');
    }

    /** Pro box and How it works: the end of the Overview. */
    private static function bottom() {
        $s = WPMC_DB::settings();
        WPSiteChecker_UI::pro_box('mediachecker');
        WPSiteChecker_UI::how_it_works(['items' => [
            __('What is scanned: every image file in the uploads folder, and where the site uses it: posts, pages, products, custom fields and page-builder data, widgets, menus, theme settings and other settings, term and user data, the theme and CSS files (by file name, URL or Media Library ID).', 'clearyvo-media-cleanup'),
            /* translators: %d: days */
            sprintf(__('How it decides: files of the same picture form a group; the copy the site uses and the copy with the best resolution stay. A copy is offered only if it is not a Media Library file, not used anywhere, not changed in the last %d days and not in a plugin folder. Smaller copies must pass a strict picture comparison; those that fail are shown as "not verified" and never moved.', 'clearyvo-media-cleanup'), $s['grace_days']),
            /* translators: %d: days */
            sprintf(__('Unused in Library: a Media Library image is offered only when neither its ID nor any of its files is found anywhere above and it was uploaded more than %d days ago. It goes to the quarantine with all its sizes, and its Media Library entry stays in the database (hidden), so a restore brings it back completely. Images attached to a post that does not show them are listed separately and never ticked for you.', 'clearyvo-media-cleanup'), $s['unused_days']),
            /* translators: %d: days */
            sprintf(__('Safety: before each move every file is checked again against the live site, and you confirm. Moved files wait in the quarantine for %d days and can be put back with one click; then they are deleted for good.', 'clearyvo-media-cleanup'), $s['retention']),
            __('Limits: image names that plugin code or templates build on the fly, plugin files, other database tables and other websites cannot be seen. That is why everything goes to a restorable quarantine first, and if a quarantined file is requested later, you get a notice with the page that asked for it and a Restore button.', 'clearyvo-media-cleanup'),
            __('Data: the scan results are kept in the site\'s own database tables, the quarantine in a protected folder in wp-content. No external services.', 'clearyvo-media-cleanup'),
        ]]);
    }

    // ---- list views -------------------------------------------------------------------

    /** Search of a list (server filter bar); only where moving works on the files ticked on the page. */
    private static function search() {
        return WPSiteChecker_UI::filter_value('s');
    }

    /**
     * Filter bar of a list: the search (when the list moves only what is ticked on the page) and Export CSV.
     * With Clearyvo Pro's selection across pages a search would hide ticked files that still move, so those lists
     * get Export CSV only.
     */
    private static function filters($what, $searchable, $total) {
        $q = $searchable ? self::search() : '';
        $args = ['mode' => 'server', 'label' => __('Filter the list', 'clearyvo-media-cleanup'),
            'export_url' => $total ? WPSiteChecker_UI::export_url('wpmc_export', ['what' => $what, 's' => $q]) : ''];
        if ($searchable) $args['search'] = ['value' => $q, 'placeholder' => __('Search file names…', 'clearyvo-media-cleanup'), 'label' => __('Search file names', 'clearyvo-media-cleanup')];
        WPSiteChecker_UI::filter_bar($args);
    }

    /** "The list is empty", "No matching results" or "Not scanned yet". Returns true when a state was printed. */
    private static function list_empty($last, $total, $searched) {
        if (!$last) { self::not_run(); return true; }
        if ($total) return false;
        if ($searched) WPSiteChecker_UI::empty_filtered(WPSiteChecker_UI::clear_filters_url(['s']));
        else WPSiteChecker_UI::empty_clean((int) $last['ts'], 'scan');
        return true;
    }

    /** Table of files: optional check column, preview, file (path + dimensions), size, status, actions. Media Cleanup Pro draws the preview cells and adds the copy that stays. */
    private static function files_table($rows, $pick, $extra = null) {
        $pro = self::bulk();
        WPSiteChecker_UI::table_open(['class' => 'widefat striped wpmc-table wpmc-files', 'label' => __('Files', 'clearyvo-media-cleanup')]);
        $h = '<thead><tr>' . ($pick ? '<td class="check-column"><span class="screen-reader-text">' . esc_html__('Select', 'clearyvo-media-cleanup') . '</span></td>' : '')
            . self::preview_head()
            . '<th scope="col" class="column-file">' . esc_html($extra === 'orig' ? __('Original (moved)', 'clearyvo-media-cleanup') : __('File', 'clearyvo-media-cleanup')) . '</th>'
            . ($pro && $extra === 'orig' ? WPMC_Bulk::keep_head() : '')
            . '<th scope="col" class="column-size cvf-nowrap">' . esc_html__('Size', 'clearyvo-media-cleanup') . '</th>'
            . '<th scope="col" class="column-status">' . esc_html($extra === 'heavy' ? __('Why', 'clearyvo-media-cleanup') : __('Status', 'clearyvo-media-cleanup')) . '</th>'
            . '<th scope="col" class="column-actions">' . esc_html__('Actions', 'clearyvo-media-cleanup') . '</th></tr></thead><tbody>';
        foreach ($rows as $r) {
            $dims = ($r->w && $r->h) ? (int) $r->w . '×' . (int) $r->h . ' px' : '';
            $link = (int) $r->att_id > 0 ? get_edit_post_link((int) $r->att_id, 'raw') : '';
            if ($extra === 'heavy') {
                $status = '';
                foreach (self::heavy_why($r) as $w) $status .= WPSiteChecker_UI::status_badge_html($w, 'warning') . ' ';
                /* translators: %d: number of places */
                if ((int) $r->refs) $dims .= ' · ' . sprintf(_n('used in %d place', 'used in %d places', (int) $r->refs, 'clearyvo-media-cleanup'), (int) $r->refs);
            } else {
                $status = self::status_html((string) $r->decision);
            }
            $h .= '<tr>' . ($pick ? '<td class="check-column">' . ($r->decision === 'candidate' ? self::pick_box($r) : '') . '</td>' : '')
                . ($pro && $extra === 'orig' ? WPMC_Bulk::orig_preview_cell($r) : self::preview_cell($r, in_array($extra, ['orig', 'heavy'], true)))
                . '<td class="column-file"><code>' . esc_html($r->path) . '</code>' . ($dims !== '' ? '<span class="cvf-detail">' . esc_html($dims) . '</span>' : '') . '</td>'
                . ($pro && $extra === 'orig' ? WPMC_Bulk::keep_cell($r) : '')
                . '<td class="column-size cvf-nowrap">' . esc_html(self::sz($r->size)) . '</td>'
                . '<td class="column-status">' . $status . '</td>'
                . '<td class="column-actions">' . ($link && $extra !== 'orig' ? WPSiteChecker_UI::button_html(['label' => __('Open in the Media Library', 'clearyvo-media-cleanup'), 'url' => $link, 'small' => true, 'new_tab' => true]) : WPSiteChecker_UI::none_html(__('No action', 'clearyvo-media-cleanup'))) . '</td></tr>';
        }
        WPSiteChecker_UI::html($h . '</tbody>');
        WPSiteChecker_UI::table_close();
    }

    private static function view_originals($last) {
        global $wpdb;
        $t = WPMC_DB::t('files');
        WPSiteChecker_UI::heading(__('Full-size originals', 'clearyvo-media-cleanup'));
        self::explain(__('When a photo larger than 2560 px is uploaded, WordPress makes a 2560 px copy ("-scaled"), uses that everywhere, and keeps the original only to make new sizes later. Visitors never get the original. Moving it to quarantine frees the space; WordPress then treats the 2560 px copy as the original.', 'clearyvo-media-cleanup'),
            (self::bulk() ? WPMC_Bulk::todo('orig') : __('Tick the originals you want to remove, then use the button in the bar. Restoring a file from the quarantine also restores its place in the Media Library. Keep the originals if you print photos in full resolution from the Media Library.', 'clearyvo-media-cleanup')));
        if (!$last) { self::not_run(); return; }
        $search = self::bulk() ? '' : self::search();
        $like = '%' . $wpdb->esc_like($search) . '%';
        $all = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM %i WHERE decision='candidate' AND cat='orig'", $t));
        $total = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM %i WHERE decision='candidate' AND cat='orig' AND path LIKE %s", $t, $like));
        if ($all) self::toolbar('orig');
        if ($all) self::filters('orig', !self::bulk(), $all);
        if (self::list_empty($last, $total, $search !== '')) return;
        $page = max(1, absint(self::nav_arg('paged')));
        $rows = $wpdb->get_results($wpdb->prepare("SELECT o.*, m.path AS main_path, m.size AS main_size, m.w AS mw, m.h AS mh FROM %i o LEFT JOIN %i m ON m.att_id=o.att_id AND m.role='original'
            WHERE o.decision='candidate' AND o.cat='orig' AND o.path LIKE %s ORDER BY o.size DESC, o.id LIMIT %d OFFSET %d", $t, $t, $like, self::PER_PAGE, ($page - 1) * self::PER_PAGE));
        self::pager($total, self::PER_PAGE, $page, 'orig');
        self::files_table($rows, true, 'orig');
        self::pager($total, self::PER_PAGE, $page, 'orig');
        self::promo('lists');   // 1.24.2: after the list, so the selection bar with the move button comes first
    }

    /**
     * What the coloured labels on the picture cards mean (Clearyvo Pro shows them above its lists).
     * $rows: keep, remove, similar, used, unused.
     */
    static function legend(array $rows, $title = true) {
        $items = [
            'keep'    => ['keep', __('KEEP', 'clearyvo-media-cleanup'), __('Stays. Its card says why: it is used on the site (the card lists where, with links), it is the Media Library image, or it is simply the best copy of the picture.', 'clearyvo-media-cleanup')],
            'remove'  => ['candidate', __('CAN BE REMOVED', 'clearyvo-media-cleanup'), __('Not used anywhere and never shown to visitors. A kept copy of the same picture always remains.', 'clearyvo-media-cleanup')],
            'similar' => ['similar', __('NOT VERIFIED', 'clearyvo-media-cleanup'), __('Looks similar, but it is not proven to be the same picture. Never moved.', 'clearyvo-media-cleanup')],
            'used'    => ['keep', __('USED', 'clearyvo-media-cleanup'), __('Only for images uploaded twice: this Media Library item is used; the card lists where. Keep it.', 'clearyvo-media-cleanup')],
            'unused'  => ['candidate', __('NO USE FOUND', 'clearyvo-media-cleanup'), __('Only for images uploaded twice: this Media Library item is not used. The plugin does not touch it; delete it yourself in the Media Library if you want.', 'clearyvo-media-cleanup')],
        ];
        WPSiteChecker_UI::panel_open(['title' => $title ? __('How to read the results', 'clearyvo-media-cleanup') : '']);
        $h = '<div class="wpmc-legend"><dl>';
        foreach ($rows as $k) {
            if (!isset($items[$k])) continue;
            list($cls, $label, $text) = $items[$k];
            $h .= '<dt><span class="wpmc-badge ' . esc_attr($cls) . '">' . esc_html($label) . '</span></dt><dd>' . esc_html($text) . '</dd>';
        }
        $h .= '</dl><p class="wpmc-small"><strong>' . esc_html__('"Used" means:', 'clearyvo-media-cleanup') . '</strong> ' . esc_html__('a post, page, product, setting, the theme or a CSS file refers to the image (by file name, URL or Media Library ID). Image names that plugin code builds on the fly cannot be seen, which is why removed files go to a restorable quarantine first.', 'clearyvo-media-cleanup') . '</p></div>';
        WPSiteChecker_UI::html($h);
        WPSiteChecker_UI::panel_close();
    }

    /** "What is this?" and "What should I do?" of a list (also used by Clearyvo Pro). */
    static function explain($what, $todo) {
        WPSiteChecker_UI::panel_open(['title' => __('What is this?', 'clearyvo-media-cleanup'), 'tone' => 'notice']);
        WPSiteChecker_UI::html('<p>' . esc_html($what) . '</p><p class="wpmc-explain__todo"><strong>' . esc_html__('What should I do?', 'clearyvo-media-cleanup') . '</strong> ' . esc_html($todo) . '</p>');
        WPSiteChecker_UI::panel_close();
    }

    /** Selection bar of a list of proposed files: selection, retention, the move button (Clearyvo Pro: held across pages). */
    static function toolbar($cat) {
        echo '<div class="wpmc-toolbar' . (self::blocked() !== '' ? ' wpmc-toolbar--blocked' : '') . '">';
        if (self::blocked() !== '') {
            self::blocked_bar();   // 1.24.2: the message and the way out (Scan now / Resume), not a lone text
        } elseif (!self::bulk_cat($cat)) {
            // Tick files by hand (this page at a time) and move the ticked ones.
            WPSiteChecker_UI::html(WPSiteChecker_UI::button_html(['label' => __('Select all on this page', 'clearyvo-media-cleanup'), 'attrs' => ['data-wpmc' => 'select-page']])
               . WPSiteChecker_UI::button_html(['label' => __('Clear selection', 'clearyvo-media-cleanup'), 'attrs' => ['data-wpmc' => 'clear']])
               . '<span id="wpmc-count" class="wpmc-small" role="status" aria-live="polite"></span><span class="sp"></span>');
            WPSiteChecker_Family::out(self::retention_control());
            WPSiteChecker_UI::button(['label' => __('Move selected to quarantine', 'clearyvo-media-cleanup'), 'primary' => true, 'attrs' => ['data-wpmc' => 'run'] + (in_array($cat, ['unused', 'attached'], true) ? ['data-kind' => 'att'] : [])]);
        } else {
            WPMC_Bulk::toolbar($cat);
        }
        echo '</div><div id="wpmc-q-status" class="wpmc-msg" role="status" aria-live="polite"></div><div id="wpmc-q-log" class="wpmc-log"></div>';
    }

    /** Pagination of a list (the kit's, top then bottom). The wrapper class lets Clearyvo Pro send pending ticks before the page changes. */
    static function pager($total, $per, $page, $view) {
        $which = self::$pagers++ % 2 ? 'bottom' : 'top';
        if ((int) ceil($total / max(1, $per)) < 2) return;
        // .wpmc-pager on the kit's <nav>: Clearyvo Pro listens to clicks on ".wpmc-pager a" (flushes pending ticks).
        WPSiteChecker_UI::pagination(['total' => (int) $total, 'per_page' => (int) $per, 'current' => (int) $page, 'which' => $which, 'class' => 'wpmc-pager']);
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
        // Picture families (Clearyvo Pro): not part of the free plugin.
        if (!WPMC_Edition::has('families') || !class_exists('WPMC_Admin_Plus', false) || !class_exists('WPMC_Bulk', false)) { self::view_flat($cat, $last); return; }
        global $wpdb;
        $lp = self::list_params($cat);
        $total = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM %i WHERE ((%s='heavy' AND (role IN ('original','size') OR refs>0) AND role NOT IN ('plugin_dir','converted','backup_dir','orig_image') AND (size>%d OR GREATEST(w,h)>%d OR (LOWER(path) LIKE %s AND size>512000))) OR (%s='cand' AND decision='candidate' AND cat=%s) OR (%s='group' AND cat=%s AND decision IN ('candidate','similar','protected')))", WPMC_DB::t('files'), $lp[0], $lp[1], $lp[2], $lp[3], $lp[4], $lp[5], $lp[6], $lp[7]));
        if (!$last || !$total) { WPMC_Admin_Plus::view_groups($cat, $last); return; }
        // Clearyvo Pro prints the heading, the explanation and the selection bar, then the picture groups. The filter bar
        // (Export CSV of the files) belongs right above the results: it goes in front of the first pager or group.
        ob_start();
        WPMC_Admin_Plus::view_groups($cat, $last);
        $html = (string) ob_get_clean();
        ob_start();
        self::filters($cat, false, $total);
        $bar = (string) ob_get_clean();
        $at = [];
        foreach (['<nav class="cvf-pagination', '<section class="wpmc-group">'] as $m) { $i = strpos($html, $m); if ($i !== false) $at[] = $i; }
        $i = $at ? min($at) : strlen($html);
        echo substr($html, 0, $i) . $bar . substr($html, $i); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- markup printed (and escaped) by Clearyvo Pro and by the UI kit above.
    }

    /** Free: the files of a list one under the other, with a small preview, without picture families or KEEP suggestions. */
    static function view_flat($cat, $last) {
        global $wpdb;
        $t = WPMC_DB::t('files');
        $def = self::lists()[$cat];
        $what = [
            'exact'   => __('Files that are the same, byte for byte, as another file that stays.', 'clearyvo-media-cleanup'),
            'visual'  => __('Files that show the same picture as another file, in a smaller or equal size. The plugin compared the images and found them identical.', 'clearyvo-media-cleanup'),
            'similar' => __('Pictures that look alike, but the strict comparison failed: one may be cropped, edited, or a different shot. The plugin never moves these.', 'clearyvo-media-cleanup'),
            'regdup'  => __('Pictures uploaded more than once, so they exist as several Media Library items. Moving their files would break those items, so the plugin does not touch them.', 'clearyvo-media-cleanup'),
        ];
        $pick = in_array($cat, ['exact', 'visual'], true);
        $todo = $pick ? __('Tick the files you want to remove, then use the button in the bar. Moved files can be restored from the quarantine.', 'clearyvo-media-cleanup')
            : __('Nothing, unless you want to tidy up by hand in the Media Library.', 'clearyvo-media-cleanup');
        WPSiteChecker_UI::heading($def['title']);
        self::explain($what[$cat], $todo);
        if (!$last) { self::not_run(); return; }
        $search = self::search();
        $like = '%' . $wpdb->esc_like($search) . '%';
        $all = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM %i WHERE cat=%s AND decision IN ('candidate','similar','protected')", $t, $cat));
        $total = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM %i WHERE cat=%s AND decision IN ('candidate','similar','protected') AND path LIKE %s", $t, $cat, $like));
        if ($pick && $all) self::toolbar($cat);
        if ($all) self::filters($cat, true, $all);
        if (self::list_empty($last, $total, $search !== '')) return;
        $page = max(1, absint(self::nav_arg('paged')));
        $rows = $wpdb->get_results($wpdb->prepare("SELECT * FROM %i WHERE cat=%s AND decision IN ('candidate','similar','protected') AND path LIKE %s ORDER BY size DESC, id LIMIT %d OFFSET %d", $t, $cat, $like, self::PER_PAGE, ($page - 1) * self::PER_PAGE));
        self::pager($total, self::PER_PAGE, $page, $cat);
        self::files_table($rows, $pick);
        self::pager($total, self::PER_PAGE, $page, $cat);
        self::promo('lists');   // 1.24.2: after the list, so the selection bar with the move button comes first
    }

    private static function view_orphans($last) {
        global $wpdb;
        $t = WPMC_DB::t('files');
        WPSiteChecker_UI::heading(__('Old resized versions', 'clearyvo-media-cleanup'));
        self::explain(__('When you upload an image, WordPress also saves smaller versions (e.g. photo-300x200.jpg). After a theme change or regenerating thumbnails, older versions stay on disk although WordPress no longer lists or uses them. The original image always stays.', 'clearyvo-media-cleanup'),
            (self::bulk() ? WPMC_Bulk::todo('orphan') : __('Tick the files you want to remove, then use the button in the bar. If a page ever asks for a missing size, WordPress or a thumbnail plugin can create it again.', 'clearyvo-media-cleanup')));
        if (!$last) { self::not_run(); return; }
        $search = self::bulk() ? '' : self::search();
        $like = '%' . $wpdb->esc_like($search) . '%';
        $all = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM %i WHERE decision='candidate' AND cat='orphan'", $t));
        $total = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM %i WHERE decision='candidate' AND cat='orphan' AND path LIKE %s", $t, $like));
        if ($all) self::toolbar('orphan');
        if ($all) self::filters('orphan', !self::bulk(), $all);
        if (self::list_empty($last, $total, $search !== '')) return;
        $page = max(1, absint(self::nav_arg('paged')));
        $rows = $wpdb->get_results($wpdb->prepare("SELECT * FROM %i WHERE decision='candidate' AND cat='orphan' AND path LIKE %s ORDER BY size DESC, id LIMIT %d OFFSET %d", $t, $like, self::PER_PAGE, ($page - 1) * self::PER_PAGE));
        self::pager($total, self::PER_PAGE, $page, 'orphan');
        self::files_table($rows, true);
        self::pager($total, self::PER_PAGE, $page, 'orphan');
        self::promo('lists');   // 1.24.2: after the list, so the selection bar with the move button comes first
    }

    // ---- unused Media Library items (1.24.0) -----------------------------------------------------------------

    /** "Unused in Library" and its lower-confidence companion "Attached to a post, but not shown". */
    private static function view_unused($cat, $last) {
        global $wpdb;
        $t = WPMC_DB::t('files');
        $s = WPMC_DB::settings();
        $att = $cat === 'attached';
        $def = self::lists()[$cat];
        $bulk = self::bulk_cat($cat);
        WPSiteChecker_UI::heading($def['title']);
        self::explain($att
            ? __('These Media Library images were uploaded to a post (they are "attached" to it), but the post does not show them, and nothing else on the site uses them. Some themes and plugins show every image attached to a post (an automatic gallery, a slider), which the scan cannot see. That is why this list is separate and nothing in it is ticked for you.', 'clearyvo-media-cleanup')
            : __('Media Library images that nothing on the site uses: their ID and the names of all their files appear nowhere in content, featured images, galleries, widgets, menus, theme settings, options or page-builder data. Moving one takes the item out of the Media Library and puts all its files (the original and every size) in the quarantine. Its Media Library entry stays in the database, hidden, so a restore brings the item back exactly as it was.', 'clearyvo-media-cleanup'),
            $att ? __('Open the post of each item and check whether its page shows the picture somewhere (a gallery or slider of the theme). Tick only those it does not show, then use the button in the bar.', 'clearyvo-media-cleanup')
                 : ($bulk ? __('All of them are ticked already. Untick any you want to keep, then use the button in the bar. Before the move each item is checked again against the live site, and you confirm.', 'clearyvo-media-cleanup')
                 /* translators: %d: days */
                 : sprintf(__('Look through the previews, tick the items you do not need, then use the button in the bar. Before the move each item is checked again against the live site, and you confirm. Items uploaded in the last %d days are never listed.', 'clearyvo-media-cleanup'), $s['unused_days'])));
        if (!$last) { self::not_run(); return; }
        if (!isset($last['unused'])) {   // the last scan ran before 1.24.0: this list was not built
            self::scan_bar($last);
            WPSiteChecker_UI::empty_state(['title' => __('Scan again to fill this list', 'clearyvo-media-cleanup'), 'text' => __('The last scan was made by an earlier version, which did not look for unused Media Library items.', 'clearyvo-media-cleanup')]);
            return;
        }
        $other = $att ? 'unused' : 'attached';
        $on = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM %i WHERE decision='candidate' AND cat=%s AND role='att'", $t, $other));
        if ($on) {
            $label = $att ? sprintf(/* translators: %s: number */ _n('%s Media Library item is not used anywhere at all', '%s Media Library items are not used anywhere at all', $on, 'clearyvo-media-cleanup'), self::n($on))
                : sprintf(/* translators: %s: number */ _n('%s more item is attached to a post but not shown in it (less certain)', '%s more items are attached to a post but not shown in them (less certain)', $on, 'clearyvo-media-cleanup'), self::n($on));
            WPSiteChecker_UI::html('<p class="wpmc-hint"><a href="' . esc_url(self::url(['view' => $other])) . '">' . esc_html($label) . ' &rarr;</a></p>');
        }
        $search = $bulk ? '' : self::search();
        $like = '%' . $wpdb->esc_like($search) . '%';
        $all = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM %i WHERE decision='candidate' AND cat=%s AND role='att'", $t, $cat));
        $total = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM %i WHERE decision='candidate' AND cat=%s AND role='att' AND path LIKE %s", $t, $cat, $like));
        if ($all) self::toolbar($cat);
        if ($all) self::filters($cat, !$bulk, $all);
        self::where_looked($last);
        if (self::list_empty($last, $total, $search !== '')) return;
        $page = max(1, absint(self::nav_arg('paged')));
        $rows = $wpdb->get_results($wpdb->prepare("SELECT * FROM %i WHERE decision='candidate' AND cat=%s AND role='att' AND path LIKE %s ORDER BY size DESC, id LIMIT %d OFFSET %d", $t, $cat, $like, self::PER_PAGE, ($page - 1) * self::PER_PAGE));
        self::pager($total, self::PER_PAGE, $page, $cat);
        self::unused_table($rows);
        self::pager($total, self::PER_PAGE, $page, $cat);
        if (!$att) self::promo('lists');   // 1.24.2: after the list, so the selection bar with the move button comes first
    }

    /** Table of listed Media Library items: check, preview, item (title, path, files, upload date, post), size, reason, action. */
    private static function unused_table($rows) {
        global $wpdb;
        $ids = array_values(array_filter(array_map(function ($r) { return (int) $r->att_id; }, $rows)));
        $nfiles = [];
        if ($ids) {
            _prime_post_caches($ids, false, false);
            foreach ($wpdb->get_results($wpdb->prepare("SELECT att_id, COUNT(*) c FROM %i WHERE role IN ('original','size','orig_image','edit_backup') AND att_id IN (" . implode(',', array_fill(0, count($ids), '%d')) . ') GROUP BY att_id', array_merge([WPMC_DB::t('files')], $ids))) as $x) $nfiles[(int) $x->att_id] = (int) $x->c;
        }
        WPSiteChecker_UI::table_open(['class' => 'widefat striped wpmc-table wpmc-files wpmc-unused', 'label' => __('Media Library items', 'clearyvo-media-cleanup')]);
        $h = '<thead><tr><td class="check-column"><span class="screen-reader-text">' . esc_html__('Select', 'clearyvo-media-cleanup') . '</span></td>'
            . '<th scope="col" class="column-preview cvf-thumb-col">' . esc_html__('Preview', 'clearyvo-media-cleanup') . '</th>'
            . '<th scope="col" class="column-file">' . esc_html__('Media Library item', 'clearyvo-media-cleanup') . '</th>'
            . '<th scope="col" class="column-size cvf-nowrap">' . esc_html__('Size', 'clearyvo-media-cleanup') . '</th>'
            . '<th scope="col" class="column-reason">' . esc_html__('Reason', 'clearyvo-media-cleanup') . '</th>'
            . '<th scope="col" class="column-actions">' . esc_html__('Actions', 'clearyvo-media-cleanup') . '</th></tr></thead><tbody>';
        foreach ($rows as $r) {
            $id = (int) $r->att_id;
            $p = get_post($id);
            $title = $p ? get_the_title($p) : '';
            $n = $nfiles[$id] ?? 1;
            $bits = [sprintf(/* translators: %d: number of files */ _n('%d file', '%d files', $n, 'clearyvo-media-cleanup'), $n)];
            if ($r->w && $r->h) $bits[] = (int) $r->w . '×' . (int) $r->h . ' px';
            /* translators: %s: date */
            if ($p && strtotime((string) $p->post_date_gmt) > 0 && (string) $p->post_date_gmt !== '0000-00-00 00:00:00') $bits[] = sprintf(__('uploaded %s', 'clearyvo-media-cleanup'), mysql2date('M j, Y', $p->post_date));
            $parent = '';
            if ($p && (int) $p->post_parent > 0 && ($pp = get_post((int) $p->post_parent))) {
                $pt = get_the_title($pp); if ($pt === '') $pt = __('(no title)', 'clearyvo-media-cleanup');
                $pl = (string) get_edit_post_link($pp->ID, 'raw');
                $parent = '<span class="cvf-detail">' . esc_html__('Attached to:', 'clearyvo-media-cleanup') . ' ' . ($pl !== '' ? '<a href="' . esc_url($pl) . '" target="_blank">' . esc_html($pt) . '</a>' : esc_html($pt)) . '</span>';
            }
            $link = $p ? (string) get_edit_post_link($id, 'raw') : '';
            $h .= '<tr><td class="check-column">' . ($r->decision === 'candidate' ? self::pick_box($r) : '') . '</td>'
                . '<td class="column-preview cvf-thumb-col">' . self::preview_html((string) $r->path, $id, true) . '</td>'
                . '<td class="column-file">' . ($title !== '' ? '<strong>' . esc_html($title) . '</strong>' : '') . '<code>' . esc_html($r->path) . '</code><span class="cvf-detail">' . esc_html(implode(' · ', $bits)) . '</span>' . $parent . '</td>'
                . '<td class="column-size cvf-nowrap">' . esc_html(self::sz($r->size)) . '</td>'
                . '<td class="column-reason">' . esc_html(self::reason_text((string) $r->reason)) . '</td>'
                . '<td class="column-actions">' . ($link !== '' ? WPSiteChecker_UI::button_html(['label' => __('Open in the Media Library', 'clearyvo-media-cleanup'), 'url' => $link, 'small' => true, 'new_tab' => true]) : WPSiteChecker_UI::none_html(__('No action', 'clearyvo-media-cleanup'))) . '</td></tr>';
        }
        WPSiteChecker_UI::html($h . '</tbody>');
        WPSiteChecker_UI::table_close();
    }

    /** "Where we looked": every place the scan searched for the items' IDs and file names, with how much it read. */
    private static function where_looked($last) {
        $seen = (array) ($last['seen'] ?? []);
        $u = (array) ($last['unused'] ?? []);
        $s = WPMC_DB::settings();
        $n = function ($k) use ($seen) { return isset($seen[$k]) ? ' (' . self::n($seen[$k]) . ')' : ''; };
        $items = [
            __('Content of every post, page, product, menu item and custom post type, including drafts, scheduled and private ones (not revisions): file names, URLs, image classes (wp-image-ID), image and gallery blocks, [gallery ids] and other shortcodes', 'clearyvo-media-cleanup') . $n('posts'),
            __('Custom fields: featured images, WooCommerce product galleries and variation images, ACF and other field plugins, and page-builder data (Elementor, Beaver Builder, Divi, Bricks, Oxygen and others)', 'clearyvo-media-cleanup') . $n('postmeta'),
            __('Settings: classic and block widgets, theme settings (logo, header and background image), the site icon, and every other option except temporary ones and WooCommerce\'s thumbnail regeneration queue', 'clearyvo-media-cleanup') . $n('options'),
            __('Category and term data, such as WooCommerce category images', 'clearyvo-media-cleanup') . $n('termmeta'),
            __('User data, such as profile pictures', 'clearyvo-media-cleanup') . $n('usermeta'),
            __('The active theme\'s files and CSS files in uploads', 'clearyvo-media-cleanup') . $n('files'),
            __('Every file of an item counts: the original, each size, the -scaled copy and the full-size original, and old sizes or WebP copies of it that are named somewhere.', 'clearyvo-media-cleanup'),
            /* translators: %d: days */
            sprintf(__('Never listed: items uploaded in the last %d days, files in plugin or backup folders, files several items share, files changed recently, and files other than images.', 'clearyvo-media-cleanup'), $s['unused_days']),
            __('Right before a move each item is checked again on the live site: its ID and the names of all its files, in content, custom fields, settings, term and user data.', 'clearyvo-media-cleanup'),
            __('Not visible to any scan: images that plugin code or templates load by name, plugin files, other database tables and links from other websites. If a quarantined file is requested later, a notice names the page and offers Restore.', 'clearyvo-media-cleanup'),
        ];
        $sum = '';
        if ($u) {
            /* translators: %1$s: used, %2$s: recent, %3$s: skipped */
            $sum = '<p>' . esc_html(sprintf(__('Last scan: %1$s Media Library items in use, %2$s too recent to offer, %3$s left alone for other reasons.', 'clearyvo-media-cleanup'), self::n($u['used'] ?? 0), self::n($u['recent'] ?? 0), self::n($u['skipped'] ?? 0))) . '</p>';
        }
        $o = '<details class="cvf-howto wpmc-details wpmc-where-looked"><summary>' . esc_html__('Where we looked', 'clearyvo-media-cleanup') . '</summary><div class="cvf-howto__body"><ul>';
        foreach ($items as $it) $o .= '<li>' . esc_html($it) . '</li>';
        WPSiteChecker_UI::html($o . '</ul>' . $sum . '</div></details>');
    }

    /** After Restore / Dismiss in the "a quarantined file was requested" notice. */
    static function hit_result() {
        $r = isset($_GET['wpmc_hit']) ? sanitize_key(wp_unslash($_GET['wpmc_hit'])) : '';   // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display only.
        if ($r === '' || !current_user_can('manage_options')) return;
        if ($r === 'restored') { WPSiteChecker_UI::notice(__('Restored: the file is back in its place.', 'clearyvo-media-cleanup'), 'success', true); return; }
        if ($r === 'failed') {
            $why = (string) get_transient('wpmc_hit_err_' . get_current_user_id());
            WPSiteChecker_UI::notice(__('The file could not be restored.', 'clearyvo-media-cleanup') . ($why !== '' ? ' ' . $why : ''), 'error', true);
        }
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

    private static function view_heavy($last) {
        global $wpdb;
        $t = WPMC_DB::t('files');
        WPSiteChecker_UI::heading(__('Heavy and oversized images', 'clearyvo-media-cleanup'));
        $pro = WPMC_Edition::has('compress') && class_exists('WPMC_Optimize', false);
        self::explain(__('Images the site serves that are heavier than 300 KB, larger than 2560 px on their longest side (more than any screen shows), or PNG files above 500 KB, which are usually photos saved in the wrong format. They slow pages down, mostly on mobile.', 'clearyvo-media-cleanup'),
            $pro ? __('Compress them and make WebP/AVIF copies in the Optimisation view. For pictures that are far too large, upload a smaller version.', 'clearyvo-media-cleanup')
                 : sprintf(/* translators: %s: name of a Pro package */ __('Upload a smaller version (JPEG or WebP, at most 2560 px), or compress the file before uploading. %s does this on the server: compression with backups, and WebP/AVIF copies at the same address.', 'clearyvo-media-cleanup'), WPMC_Edition::pro_products()));
        if (!$last) { self::not_run(); return; }
        $search = self::search();
        $like = '%' . $wpdb->esc_like($search) . '%';
        $lp = self::list_params('heavy');
        $all = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM %i WHERE ((%s='heavy' AND (role IN ('original','size') OR refs>0) AND role NOT IN ('plugin_dir','converted','backup_dir','orig_image') AND (size>%d OR GREATEST(w,h)>%d OR (LOWER(path) LIKE %s AND size>512000))) OR (%s='cand' AND decision='candidate' AND cat=%s) OR (%s='group' AND cat=%s AND decision IN ('candidate','similar','protected')))", $t, $lp[0], $lp[1], $lp[2], $lp[3], $lp[4], $lp[5], $lp[6], $lp[7]));
        $total = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM %i WHERE ((%s='heavy' AND (role IN ('original','size') OR refs>0) AND role NOT IN ('plugin_dir','converted','backup_dir','orig_image') AND (size>%d OR GREATEST(w,h)>%d OR (LOWER(path) LIKE %s AND size>512000))) OR (%s='cand' AND decision='candidate' AND cat=%s) OR (%s='group' AND cat=%s AND decision IN ('candidate','similar','protected'))) AND path LIKE %s", $t, $lp[0], $lp[1], $lp[2], $lp[3], $lp[4], $lp[5], $lp[6], $lp[7], $like));
        if ($all && !$pro) {
            // 1.24.2: this list has no checkboxes in the free plugin, on purpose: say so where the selection bar would be.
            $prod = WPMC_Edition::pro_product();
            $line = $prod === 'Media Cleanup Pro' ? __('Information only: compressing and converting these images is part of Media Cleanup Pro (also included in Clearyvo Pro).', 'clearyvo-media-cleanup')
                /* translators: %s: name of a Pro package */
                : sprintf(__('Information only: compressing and converting these images is part of %s.', 'clearyvo-media-cleanup'), $prod);
            WPSiteChecker_UI::html('<p class="wpmc-info-only">' . esc_html($line) . '</p>');
        }
        if ($all) self::filters('heavy', true, $all);
        if (self::list_empty($last, $total, $search !== '')) return;
        $page = max(1, absint(self::nav_arg('paged')));
        $rows = $wpdb->get_results($wpdb->prepare("SELECT * FROM %i WHERE ((%s='heavy' AND (role IN ('original','size') OR refs>0) AND role NOT IN ('plugin_dir','converted','backup_dir','orig_image') AND (size>%d OR GREATEST(w,h)>%d OR (LOWER(path) LIKE %s AND size>512000))) OR (%s='cand' AND decision='candidate' AND cat=%s) OR (%s='group' AND cat=%s AND decision IN ('candidate','similar','protected'))) AND path LIKE %s ORDER BY size DESC, id LIMIT %d OFFSET %d", $t, $lp[0], $lp[1], $lp[2], $lp[3], $lp[4], $lp[5], $lp[6], $lp[7], $like, self::PER_PAGE, ($page - 1) * self::PER_PAGE));
        self::promo('heavy');
        self::pager($total, self::PER_PAGE, $page, 'heavy');
        self::files_table($rows, false, 'heavy');
        self::pager($total, self::PER_PAGE, $page, 'heavy');
    }

    /** Optimisation (Clearyvo Pro). Without it: what the view would offer. */
    private static function view_optimize() {
        if (!self::pro_ready()) { self::pro_info(__('Faster pages and smaller files', 'clearyvo-media-cleanup')); return; }
        WPMC_Admin_Pro::view_optimize();
    }

    private static function view_reports() {
        if (!self::pro_ready() || !WPMC_Edition::has('reports')) { self::pro_info(__('Optimisation reports', 'clearyvo-media-cleanup')); return; }
        WPMC_Admin_Pro::view_reports();
    }

    /** A view that only Clearyvo Pro fills: one empty state that says so. */
    private static function pro_info($title) {
        $u = WPMC_Edition::upgrade_url();
        WPSiteChecker_UI::empty_state(['title' => $title,
            /* translators: %s: name of a Pro package */
            'text' => sprintf(__('Compression with verified backups, WebP and AVIF copies at the same address, automatic optimisation of new uploads and reports are part of %s.', 'clearyvo-media-cleanup'), WPMC_Edition::pro_products()),
            'action' => $u !== '' ? ['label' => __('See the Pro plans', 'clearyvo-media-cleanup'), 'url' => $u, 'new_tab' => true] : '']);
    }

    private static function view_quarantine() {
        global $wpdb;
        $qt = WPMC_DB::t('quarantine');
        $s = WPMC_DB::settings();
        WPSiteChecker_UI::heading(__('Quarantine', 'clearyvo-media-cleanup'));
        /* translators: %d: number */
        self::explain(sprintf(__('Files moved here are no longer in the uploads folder, but they are not deleted yet. Each one is deleted for good %d days after it was moved (the date is in the last column).', 'clearyvo-media-cleanup'), $s['retention']),
            __('Check the site. If an image is missing somewhere, select it here and click "Restore selected": it goes back to its original place. Otherwise there is nothing to do; the files are deleted automatically. Delete them sooner only if you need the space now.', 'clearyvo-media-cleanup'));
        $search = self::search();
        $like = '%' . $wpdb->esc_like($search) . '%';
        $agg = $wpdb->get_row($wpdb->prepare("SELECT COUNT(*) c, COALESCE(SUM(size),0) s FROM %i WHERE status IN ('quarantined','q_att')", $qt));
        $all = (int) $agg->c;
        if (!$all) {
            WPSiteChecker_UI::empty_state(['title' => __('The quarantine is empty', 'clearyvo-media-cleanup'), 'text' => __('Files you move here can be restored until they are deleted automatically.', 'clearyvo-media-cleanup')]);
            return;
        }
        $total = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM %i WHERE status IN ('quarantined','q_att') AND rel_path LIKE %s", $qt, $like));
        echo '<div class="wpmc-toolbar">';
        WPSiteChecker_UI::html(WPSiteChecker_UI::button_html(['label' => __('Select all on this page', 'clearyvo-media-cleanup'), 'attrs' => ['data-wpmc' => 'select-page']])
            . WPSiteChecker_UI::button_html(['label' => __('Clear selection', 'clearyvo-media-cleanup'), 'attrs' => ['data-wpmc' => 'clear']])
            /* translators: %1$s: number of files, %2$s: size */
            . '<span class="wpmc-small">' . esc_html(sprintf(_n('%1$s file, %2$s', '%1$s files, %2$s', $all, 'clearyvo-media-cleanup'), self::n($all), self::sz($agg->s))) . '</span>'
            . '<span id="wpmc-count" class="wpmc-small" role="status" aria-live="polite"></span><span class="sp"></span>'
            . WPSiteChecker_UI::button_html(['label' => __('Restore selected', 'clearyvo-media-cleanup'), 'primary' => true, 'attrs' => ['data-wpmc' => 'restore']])
            . WPSiteChecker_UI::button_html(['label' => __('Delete selected now', 'clearyvo-media-cleanup'), 'class' => 'button-link-delete', 'attrs' => ['data-wpmc' => 'purge']]));
        echo '</div><div id="wpmc-q-status" class="wpmc-msg" role="status" aria-live="polite"></div>';
        WPSiteChecker_UI::filter_bar(['mode' => 'server', 'label' => __('Filter the quarantine', 'clearyvo-media-cleanup'),
            'search' => ['value' => $search, 'placeholder' => __('Search file names…', 'clearyvo-media-cleanup'), 'label' => __('Search file names', 'clearyvo-media-cleanup')],
            'export_url' => WPSiteChecker_UI::export_url('wpmc_export', ['what' => 'quarantine', 's' => $search])]);
        if (!$total) { WPSiteChecker_UI::empty_filtered(WPSiteChecker_UI::clear_filters_url(['s'])); return; }
        $page = max(1, absint(self::nav_arg('paged')));
        $rows = $wpdb->get_results($wpdb->prepare("SELECT * FROM %i WHERE status IN ('quarantined','q_att') AND rel_path LIKE %s ORDER BY created DESC, id DESC LIMIT %d OFFSET %d", $qt, $like, self::PER_PAGE, ($page - 1) * self::PER_PAGE));
        $hits = WPMC_Unused::open_hits();
        self::pager($total, self::PER_PAGE, $page, 'quarantine');
        WPSiteChecker_UI::table_open(['class' => 'widefat striped wpmc-table wpmc-files', 'label' => __('Files in the quarantine', 'clearyvo-media-cleanup')]);
        // The moved files sit in the protected quarantine folder (not reachable from the web, on purpose): the preview
        // shows the copy that stayed (its Media Library thumbnail when it has one), or "–" when no copy stayed.
        $kept = [];
        $paths = array_values(array_unique(array_filter(array_map(function ($r) { return (string) $r->keeper_path; }, $rows))));
        if ($paths) {
            foreach ($wpdb->get_results($wpdb->prepare('SELECT path, MAX(att_id) att_id FROM %i WHERE path IN (' . implode(',', array_fill(0, count($paths), '%s')) . ') GROUP BY path', array_merge([WPMC_DB::t('files')], $paths))) as $k) $kept[(string) $k->path] = (int) $k->att_id;
        }
        $h = '<thead><tr><td class="check-column"><span class="screen-reader-text">' . esc_html__('Select', 'clearyvo-media-cleanup') . '</span></td>' . '<th scope="col" class="column-preview cvf-thumb-col">' . esc_html__('Kept copy', 'clearyvo-media-cleanup') . '</th><th scope="col" class="column-file">' . esc_html__('File (original place)', 'clearyvo-media-cleanup') . '</th><th scope="col" class="column-size cvf-nowrap">' . esc_html__('Size', 'clearyvo-media-cleanup') . '</th><th scope="col">' . esc_html__('Why it was removed', 'clearyvo-media-cleanup') . '</th><th scope="col" class="cvf-nowrap">' . esc_html__('Moved', 'clearyvo-media-cleanup') . '</th><th scope="col" class="cvf-nowrap">' . esc_html__('Deleted for good', 'clearyvo-media-cleanup') . '</th></tr></thead><tbody>';
        foreach ($rows as $r) {
            $item = $r->status === 'q_att';   // a whole Media Library item (1.24.0)
            $detail = $r->keeper_path ? '<span class="cvf-detail">' . esc_html__('kept copy:', 'clearyvo-media-cleanup') . ' ' . esc_html($r->keeper_path) . '</span>' : '';
            if ($item) {
                $n = count(WPMC_Unused::row_files($r));
                /* translators: %1$d: Media Library item ID, %2$d: number of files */
                $detail = '<span class="cvf-detail">' . esc_html(sprintf(_n('Media Library item #%1$d with %2$d file. Its entry stays in the database (hidden from the Media Library); a restore brings everything back.', 'Media Library item #%1$d with %2$d files. Its entry stays in the database (hidden from the Media Library); a restore brings everything back.', $n, 'clearyvo-media-cleanup'), (int) $r->att_id, $n)) . '</span>';
            }
            if (isset($hits[(int) $r->id])) $detail .= '<span class="cvf-detail">' . WPSiteChecker_UI::status_badge_html(sprintf(/* translators: %d: number of requests */ _n('Requested %d time since it was moved', 'Requested %d times since it was moved', (int) $hits[(int) $r->id]['n'], 'clearyvo-media-cleanup'), (int) $hits[(int) $r->id]['n']), 'warning') . '</span>';
            $h .= '<tr><td class="check-column"><input type="checkbox" class="wpmc-cb" value="' . (int) $r->id . '" aria-label="' . esc_attr(sprintf(/* translators: %s: file path */ __('Select %s', 'clearyvo-media-cleanup'), (string) ($r->rel_path ?? ''))) . '"></td>'
                . '<td class="column-preview cvf-thumb-col">' . ($item ? WPSiteChecker_UI::none_html(__('In the quarantine', 'clearyvo-media-cleanup')) : ((string) $r->keeper_path !== '' ? self::preview_html((string) $r->keeper_path, (int) $r->att_id > 0 ? (int) $r->att_id : ($kept[(string) $r->keeper_path] ?? 0), true) : WPSiteChecker_UI::none_html(__('No copy stayed', 'clearyvo-media-cleanup')))) . '</td>'
                . '<td class="column-file"><code>' . esc_html($r->rel_path) . '</code>'
                . $detail . '</td><td class="column-size cvf-nowrap">' . esc_html(self::sz($r->size)) . '</td><td>' . esc_html(self::reason_text($r->reason)) . '</td>'
                . '<td class="cvf-nowrap">' . esc_html(get_date_from_gmt($r->created, 'Y-m-d H:i')) . '</td><td class="cvf-nowrap">' . esc_html(get_date_from_gmt($r->expires, 'Y-m-d')) . self::days_left($r->expires) . '</td></tr>';
        }
        WPSiteChecker_UI::html($h . '</tbody>');
        WPSiteChecker_UI::table_close();
        self::pager($total, self::PER_PAGE, $page, 'quarantine');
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
        WPSiteChecker_UI::settings_notices('mediachecker');
        $days = [];
        /* translators: %d: number of days */
        foreach (WPMC_DB::RETENTION as $d) $days[$d] = sprintf(_n('%d day', '%d days', $d, 'clearyvo-media-cleanup'), $d);
        WPSiteChecker_UI::settings_open(['action' => 'wpmc_settings']);
        WPSiteChecker_UI::setting(['type' => 'select', 'name' => 'retention', 'label' => __('Keep files in quarantine for', 'clearyvo-media-cleanup'), 'value' => $s['retention'], 'options' => $days,
            'description' => __('After this they are deleted for good. Applies to files moved from now on; files already in quarantine keep their date. With 3 days, check the site right after moving. Default: 30 days.', 'clearyvo-media-cleanup')]);
        WPSiteChecker_UI::setting(['type' => 'number', 'name' => 'grace_days', 'label' => __('Never offer files changed in the last', 'clearyvo-media-cleanup'), 'value' => $s['grace_days'], 'min' => 1, 'max' => 90,
            'description' => __('Days (1 to 90). Protects images you have just uploaded or edited. Leave empty for the default (7).', 'clearyvo-media-cleanup')]);
        WPSiteChecker_UI::setting(['type' => 'number', 'name' => 'unused_days', 'label' => __('Never offer Media Library items uploaded in the last', 'clearyvo-media-cleanup'), 'value' => $s['unused_days'], 'min' => 1, 'max' => 365,
            'description' => __('Days (1 to 365), for the "Unused in Library" list. A new upload may be meant for a page you have not published yet. Leave empty for the default (30).', 'clearyvo-media-cleanup')]);
        if (WPMC_Edition::has('webp') && class_exists('WPMC_Optimize', false)) {
            $o = WPMC_Optimize::settings();
            WPSiteChecker_UI::setting(['type' => 'number', 'name' => 'webp_quality', 'label' => __('WebP quality', 'clearyvo-media-cleanup'), 'value' => $o['quality'], 'min' => 50, 'max' => 95,
                'description' => __('50 to 95. 82 keeps photos looking the same at a fraction of the size. Applies to copies made from now on. Leave empty for the default (82).', 'clearyvo-media-cleanup')]);
            WPSiteChecker_UI::setting(['type' => 'checkbox', 'name' => 'avif', 'label' => __('AVIF copies', 'clearyvo-media-cleanup'), 'value' => $o['avif'],
                'text' => __('Also make AVIF copies (smaller than WebP; browsers that accept AVIF get them first)', 'clearyvo-media-cleanup'),
                'description' => WPMC_Optimize::avif_supported() ? __('Making AVIF takes longer than WebP.', 'clearyvo-media-cleanup') : __('This server cannot write AVIF yet (it needs WordPress 6.5 or newer and AVIF support in GD or Imagick).', 'clearyvo-media-cleanup')]);
            WPSiteChecker_UI::setting(['type' => 'number', 'name' => 'avif_quality', 'label' => __('AVIF quality', 'clearyvo-media-cleanup'), 'value' => $o['avif_quality'], 'min' => 30, 'max' => 90,
                'description' => __('30 to 90. AVIF looks the same as WebP at a lower number; 60 is a good start. Leave empty for the default (60).', 'clearyvo-media-cleanup')]);
        }
        WPSiteChecker_UI::csv_setting_row();
        WPSiteChecker_UI::settings_close();
    }
}
