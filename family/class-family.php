<?php
if (!defined('ABSPATH')) exit;

/**
 * Clearyvo family framework 2.0: one "Site Toolkit" menu, one Site health dashboard, one catalog of every checker
 * (names, logos, groups, what is Free and what is Pro) and, with Clearyvo Pro, one license for everything.
 *
 * The newest copy of this folder is loaded once (see loader.php). Plugins join with filters:
 *   wpsitechecker_tools    — [id => ['url' => 'admin.php?page=slug', 'version', 'edition', 'hidden' => bool]]
 *   wpsitechecker_products — [slug => ['name', 'file' => main plugin file, 'version']] (paid add-ons)
 *   wpsitechecker_health   — rows for the Site health dial (see health_rows()).
 * The API of the 1.x copies (add_page, title, promo, hint, logo, icon, health_panel, catalog ids) is kept, so older
 * checker plugins next to newer ones keep working.
 */
final class WPSiteChecker_Family {
    const SLUG = 'wpsitechecker';
    const VERSION = '2.3.1';
    const SITE = 'https://wp-sitechecker.com/';
    const LEGACY_SLUG = 'wp-sitechecker';   // menu slug of Site Toolkit 0.1–0.6 and of the first separate checkers

    static function init() {
        foreach (['admin_menu', 'network_admin_menu'] as $h) {
            add_action($h, [__CLASS__, 'legacy_parent'], 4);
            add_action($h, [__CLASS__, 'menu'], 9);
            add_action($h, [__CLASS__, 'order'], 99);
        }
        add_action('admin_enqueue_scripts', [__CLASS__, 'button_style']);
        add_action('wp_admin_page_not_found', [__CLASS__, 'legacy_redirect']);   // WordPress 7.2+
        add_action('admin_page_access_denied', [__CLASS__, 'legacy_redirect']);
        add_action('rest_api_init', [__CLASS__, 'rest_routes']);
    }

    // ---- read-only REST API for the Clearyvo Site Inspector Mac app ------------------------------------------

    /**
     * GET /wp-json/clearyvo/v1/app/ping and /app/summary. Read-only; an administrator signs in with a WordPress
     * Application Password (Users → Profile). Nothing is changed through these routes.
     */
    static function rest_routes() {
        if (!function_exists('register_rest_route')) return;
        $perm = function () { return current_user_can('manage_options'); };
        register_rest_route('clearyvo/v1', '/app/ping', ['methods' => 'GET', 'callback' => [__CLASS__, 'rest_ping'], 'permission_callback' => $perm]);
        register_rest_route('clearyvo/v1', '/app/summary', ['methods' => 'GET', 'callback' => [__CLASS__, 'rest_summary'], 'permission_callback' => $perm]);
    }

    /** Who and what: the site, the versions and the Clearyvo plugins that run. */
    static function rest_ping() {
        global $wp_version;
        $tools = [];
        foreach (self::catalog() as $id => $c) {
            if (!empty($c['retired']) || !in_array($id, self::active_ids(), true)) continue;
            $v = (string) (self::tools()[$id]['version'] ?? '');
            if ($id === 'sitechecker' && defined('CVSC_VERSION')) $v = CVSC_VERSION;
            $tools[] = ['id' => $id, 'name' => (string) $c['name'], 'version' => $v];
        }
        return rest_ensure_response([
            'api'       => 1,
            'site'      => home_url('/'),
            'name'      => get_bloginfo('name'),
            'wordpress' => (string) $wp_version,
            'php'       => PHP_VERSION,
            'family'    => self::VERSION,
            'multisite' => is_multisite(),
            'pro'       => ['active' => self::pro_active(), 'full' => self::pro_full()],
            'tools'     => $tools,
        ]);
    }

    /** The Site health dial as data: the overall score and one row per active checker. */
    static function rest_summary() {
        if (!function_exists('get_plugins')) require_once ABSPATH . 'wp-admin/includes/plugin.php';
        $got = self::health_rows(); $cat = self::checkers(); $by = self::plugin_files(); $tools = self::tools();
        $rows = []; $scores = [];
        foreach ($cat as $id => $c) {
            list($st) = self::state($id, $by);
            $r = $got[$id] ?? [];
            $score = isset($r['score']) && $r['score'] !== null ? max(0, min(100, (int) $r['score'])) : null;
            if ($st === 'on' && $score !== null) $scores[] = $score;
            $u = !empty($r['url']) ? $r['url'] : (!empty($tools[$id]['url']) ? $tools[$id]['url'] : 'admin.php?page=' . $c['page']);
            $rows[] = [
                'id'       => $id,
                'name'     => (string) $c['name'],
                'group'    => (string) $c['group'],
                'state'    => $st,                              // on | off | installed | missing
                'reports'  => isset($got[$id]),
                'score'    => $score,
                'headline' => wp_strip_all_tags((string) ($r['headline'] ?? '')),
                'todo'     => wp_strip_all_tags((string) ($r['todo'] ?? '')),
                'checked'  => !empty($r['ts']) ? gmdate('c', (int) $r['ts']) : null,
                'url'      => $st === 'on' ? admin_url($u) : '',
                'pro'      => !empty($c['pro']) && is_array($c['pro']) ? array_values($c['pro']) : [],
            ];
        }
        if (!function_exists('wp_get_update_data')) require_once ABSPATH . 'wp-admin/includes/update.php';
        $upd = function_exists('wp_get_update_data') ? wp_get_update_data() : ['counts' => []];
        $groups = []; foreach (self::groups() as $g => $n) $groups[] = ['id' => $g, 'name' => $n];
        return rest_ensure_response([
            'api'     => 1,
            'site'    => home_url('/'),
            'score'   => $scores ? (int) round(array_sum($scores) / count($scores)) : null,
            'checked' => count($scores),
            'groups'  => $groups,
            'rows'    => $rows,
            'updates' => [
                'plugins'   => (int) ($upd['counts']['plugins'] ?? 0),
                'themes'    => (int) ($upd['counts']['themes'] ?? 0),
                'wordpress' => (int) ($upd['counts']['wordpress'] ?? 0),
            ],
            'https'   => 0 === strpos(home_url('/'), 'https://'),
            'admin'   => admin_url('admin.php?page=' . self::SLUG),
        ]);
    }

    /** The family's stylesheet and script, on the screens of the family only (every slug has "checker" in it). */
    static function button_style() {
        $page = isset($_GET['page']) ? sanitize_key(wp_unslash($_GET['page'])) : '';   // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- only picks the stylesheet.
        if ($page === '' || strpos($page, 'checker') === false) return;
        wp_enqueue_style('wpsitechecker-family', plugins_url('assets/family.css', __FILE__), [], self::VERSION);
        wp_enqueue_script('wpsitechecker-family', plugins_url('assets/family.js', __FILE__), [], self::VERSION, true);
    }

    static function shop_url() {
        $u = (string) apply_filters('wpsitechecker_shop_url', defined('WPSITECHECKER_SHOP_URL') ? WPSITECHECKER_SHOP_URL : '');
        return $u !== '' ? $u : self::SITE . 'pro/';
    }

    static function site_url($path = '') { return self::SITE . ltrim((string) $path, '/'); }

    static function tools() { return (array) apply_filters('wpsitechecker_tools', []); }
    static function products() { return (array) apply_filters('wpsitechecker_products', []); }

    /** Tools that have their own screen (a Pro add-on that lives inside another tool is 'hidden'). */
    static function visible_tools() { return array_filter(self::tools(), function ($t) { return empty($t['hidden']); }); }

    /** The Site Toolkit plugin (all checkers as switchable modules) is running. */
    // ---- English formats: the screens are English, so dates, spans, numbers and sizes are too (not the admin's locale) ----

    /** "5 mins", "2 days", "1 week" – like human_time_diff(), in English. */
    static function ago($from, $to = null) {
        $to = null === $to ? time() : (int) $to;
        $d = abs((int) $to - (int) $from);
        $units = [[YEAR_IN_SECONDS, 'year'], [MONTH_IN_SECONDS, 'month'], [WEEK_IN_SECONDS, 'week'], [DAY_IN_SECONDS, 'day'], [HOUR_IN_SECONDS, 'hour'], [MINUTE_IN_SECONDS, 'min']];
        foreach ($units as $u) {
            if ($d >= $u[0]) { $n = max(1, (int) round($d / $u[0])); return $n . ' ' . $u[1] . ($n === 1 ? '' : 's'); }
        }
        $n = max(1, $d); return $n . ' second' . ($n === 1 ? '' : 's');
    }

    /** A date in the site's time zone with English month and day names (PHP date format). */
    static function date($format, $ts = null) {
        $dt = new DateTime('@' . (null === $ts ? time() : (int) $ts));
        $dt->setTimezone(wp_timezone());
        return $dt->format($format);
    }

    /** 1,234.5 */
    static function num($n, $decimals = 0) { return number_format((float) $n, (int) $decimals, '.', ','); }

    /** 1.5 MB – like size_format(), in English. */
    static function size($bytes, $decimals = 0) {
        if (!is_numeric($bytes)) return false;
        $bytes = (float) $bytes;
        foreach (['TB' => TB_IN_BYTES, 'GB' => GB_IN_BYTES, 'MB' => MB_IN_BYTES, 'KB' => KB_IN_BYTES] as $unit => $mag) {
            if ($bytes >= $mag) return self::num($bytes / $mag, $decimals) . ' ' . $unit;
        }
        return self::num($bytes) . ' B';
    }

    /**
     * Direct filesystem access through WP_Filesystem (the checkers work on local files only: uploads, wp-content).
     *
     * @return WP_Filesystem_Direct
     */
    static function fs() {
        static $fs = null;
        if ($fs === null) {
            require_once ABSPATH . 'wp-admin/includes/file.php';
            require_once ABSPATH . 'wp-admin/includes/class-wp-filesystem-base.php';
            require_once ABSPATH . 'wp-admin/includes/class-wp-filesystem-direct.php';
            $fs = new WP_Filesystem_Direct(null);
        }
        return $fs;
    }

    /**
     * Allowed HTML for markup the checkers build from escaped parts: post HTML, admin forms and the SVG logos.
     * Used as wp_kses( $html, WPSiteChecker_Family::allowed_html() ) where that markup is printed.
     *
     * @return array
     */
    static function allowed_html() {
        static $a = null;
        if ($a !== null) return $a;
        $common = ['class' => true, 'id' => true, 'style' => true, 'title' => true, 'role' => true, 'hidden' => true, 'aria-label' => true, 'aria-hidden' => true, 'aria-expanded' => true, 'aria-controls' => true, 'data-*' => true, 'tabindex' => true];
        $field = $common + ['name' => true, 'value' => true, 'type' => true, 'checked' => true, 'selected' => true, 'disabled' => true, 'readonly' => true, 'required' => true, 'form' => true, 'min' => true, 'max' => true, 'step' => true, 'size' => true, 'maxlength' => true, 'placeholder' => true, 'autocomplete' => true, 'multiple' => true, 'rows' => true, 'cols' => true, 'formaction' => true];
        $svg = $common + ['xmlns' => true, 'viewbox' => true, 'width' => true, 'height' => true, 'fill' => true, 'stroke' => true, 'stroke-width' => true, 'stroke-linecap' => true, 'stroke-linejoin' => true, 'stroke-dasharray' => true, 'stroke-dashoffset' => true, 'opacity' => true, 'fill-opacity' => true, 'transform' => true, 'd' => true, 'cx' => true, 'cy' => true, 'r' => true, 'rx' => true, 'ry' => true, 'x' => true, 'y' => true, 'x1' => true, 'y1' => true, 'x2' => true, 'y2' => true, 'offset' => true, 'stop-color' => true, 'stop-opacity' => true, 'gradientunits' => true, 'gradienttransform' => true, 'text-anchor' => true, 'font-size' => true, 'font-weight' => true, 'font-family' => true, 'dominant-baseline' => true, 'points' => true, 'preserveaspectratio' => true, 'focusable' => true];
        $a = wp_kses_allowed_html('post');
        foreach (['form' => $common + ['action' => true, 'method' => true, 'enctype' => true, 'target' => true], 'input' => $field, 'select' => $field, 'option' => $field, 'optgroup' => $field + ['label' => true], 'textarea' => $field, 'button' => $field, 'label' => $common + ['for' => true], 'progress' => $common + ['value' => true, 'max' => true], 'details' => $common + ['open' => true], 'summary' => $common] as $t => $at) $a[$t] = $at + ($a[$t] ?? []);
        foreach (['svg', 'g', 'path', 'circle', 'rect', 'ellipse', 'line', 'polyline', 'polygon', 'text', 'tspan', 'defs', 'lineargradient', 'radialgradient', 'stop', 'title', 'use'] as $t) $a[$t] = $svg + ($a[$t] ?? []);
        foreach ($a as $t => $at) if (is_array($at)) $a[$t] += ['style' => true, 'data-*' => true];
        return $a;
    }

    /**
     * Print markup built from escaped parts, filtered once more through wp_kses().
     *
     * @param string $html Markup.
     */
    static function out($html) {
        echo wp_kses((string) $html, self::allowed_html());
    }

    static function core_active() { return defined('CVSC_VERSION') && class_exists('CVSC_Modules', false); }

    /** Clearyvo Pro is running (it unlocks every Pro feature of every checker). */
    static function pro_active() { return defined('SCPRO_VERSION') || isset(self::products()['clearyvo-pro']) || isset(self::products()['sitechecker-pro']) || isset(self::products()['wp-sitechecker-pro']); }

    /** The Pro features of this checker are on (Clearyvo Pro, or the Pro package of this checker). */
    static function pro_for($id) { return (bool) apply_filters('wpsitechecker_pro_for', self::pro_active(), $id); }

    /** Every Pro feature is on (Clearyvo Pro, not only a package of one checker). */
    static function pro_full() { return (bool) apply_filters('wpsitechecker_pro_full', self::pro_active()); }

    /** The Pro package of a checker that is also sold on its own (id => name). */
    static function pro_solo($id) { $m = ['mediachecker' => 'Media Cleanup Pro', 'seochecker' => 'Clearyvo SEO Pro']; return $m[$id] ?? ''; }

    /** The hub menu is shown with the Site Toolkit plugin, with two or more separate checkers, or when a Pro add-on needs its license. */
    static function show() { return self::core_active() || count(self::visible_tools()) >= 2 || (bool) self::products(); }

    /**
     * For family plugins: register the page under the hub when it is shown, else as the plugin's own top-level menu.
     * Form: add_page($id, $cap, $callback, $position). The form of family 1.0/1.1 still works:
     * add_page($title, $menu_title, $cap, $slug, $callback, $icon, $position).
     */
    static function add_page($id, $cap = 'manage_options', $cb = null, $pos = null, ...$old) {
        if (!isset(self::catalog()[$id])) {
            if (!$old) return false;
            list($title, $menu, $cap1, $slug) = [$id, (string) $cap, (string) $cb, (string) $pos];
            $cb1 = $old[0]; $icon = $old[1] ?? ''; $pos1 = $old[2] ?? null;
            if (self::show()) return add_submenu_page(self::SLUG, $title, $menu, $cap1, $slug, $cb1);
            return add_menu_page($title, $menu, $cap1, $slug, $cb1, $icon, $pos1);
        }
        $c = self::catalog()[$id];
        if (self::show()) return add_submenu_page(self::SLUG, $c['name'], $c['menu'] ?? $c['name'], $cap, $c['page'], $cb);
        $label = !empty($c['plugin']) ? $c['plugin'] : $c['name'];
        return add_menu_page($label, $c['name'], $cap, $c['page'], $cb, self::icon($id), $pos);
    }

    /** Where the license form is. */
    static function license_url() { return (string) apply_filters('wpsitechecker_license_url', admin_url('admin.php?page=' . self::SLUG)); }

    // ---- catalog ----------------------------------------------------------------------------------------

    /** Groups of the dashboard and the website, in order. (Plain strings: the catalog is read before translations load; the interface is English only.) */
    static function groups() {
        return [
            'media'    => 'Media',
            'speed'    => 'Speed',
            'security' => 'Security and backup',
            'seo'      => 'SEO and content',
            'cleanup'  => 'Cleanup',
            'server'   => 'Server',
            'privacy'  => 'Privacy',
        ];
    }

    /**
     * Every checker, once. Keys are the ids the plugins use.
     *   name   short name (Site Toolkit menu), plugin: name of the separate plugin (flagships only)
     *   page   admin page slug, folder/alt: folder of the separate plugin, module: slug in the Site Toolkit plugin
     *   group, order, color, desc (what the Free version does), pro: what Clearyvo Pro adds (empty: all free)
     */
    static function catalog() {
        static $c = null;
        if ($c !== null) return $c;
        $c = [
            // Media
            'mediachecker'   => ['group' => 'media', 'order' => 10, 'color' => '#1FB394', 'name' => 'Media Cleanup', 'plugin' => 'Clearyvo Media Cleanup', 'page' => 'wp-mediachecker', 'folder' => 'clearyvo-media-cleanup', 'alt' => ['mediachecker', 'wp-mediachecker'], 'module' => 'media',
                'desc' => 'Duplicate, unused and oversized images: find them, see the space they take and move them to a restorable quarantine.',
                'pro'  => ['Image previews and picture families', 'KEEP suggestion with its reason', 'Everything proposed ticked at once, bulk removal', 'WebP and AVIF copies served at the same address', 'JPEG/PNG compression with verified backups', 'Automatic optimisation of new uploads and of the library in the background', 'Optimisation reports with CSV export']],
            'pdfchecker'     => ['group' => 'media', 'order' => 11, 'color' => '#1FB394', 'name' => 'PDF Cleanup', 'plugin' => 'Clearyvo PDF Cleanup', 'page' => 'wp-pdfchecker', 'folder' => 'clearyvo-pdf-cleanup', 'alt' => ['pdfchecker', 'wp-pdfchecker', 'wp-pdfchecker-free'], 'module' => 'pdf',
                'desc' => 'Every PDF: where it is used, exact duplicates, files nobody links to, and a cleanup that can be undone for 30 days.'],
            'video'          => ['group' => 'media', 'order' => 12, 'color' => '#1FB394', 'name' => 'Video Checker', 'page' => 'sitechecker-video', 'module' => 'video',
                'desc' => 'YouTube, Vimeo and self-hosted videos that no longer play, and pages slowed down by many YouTube players.'],
            // Speed
            'speedchecker'   => ['group' => 'speed', 'order' => 20, 'color' => '#3F74F2', 'name' => 'Speed Audit', 'plugin' => 'Clearyvo Speed Audit', 'page' => 'wp-speedchecker', 'folder' => 'clearyvo-speed-audit', 'alt' => ['speedchecker', 'wp-speedchecker'], 'module' => 'speed',
                'desc' => 'Slow pages, the plugins that slow them down, and Core Web Vitals.'],
            'fonts'          => ['group' => 'speed', 'order' => 21, 'color' => '#3F74F2', 'name' => 'Font Checker', 'page' => 'sitechecker-fonts', 'module' => 'fonts',
                'desc' => 'Fonts the pages download: how many, how heavy, formats, font-display and preload.'],
            'admin'          => ['group' => 'speed', 'order' => 22, 'color' => '#3F74F2', 'name' => 'Admin Speed', 'page' => 'sitechecker-admin', 'module' => 'admin',
                'desc' => 'Why the admin is slow: Heartbeat, dashboard widgets, admin notices and heavy screens.'],
            // Security and backup
            'pluginchecker'  => ['group' => 'security', 'order' => 30, 'color' => '#E8506F', 'name' => 'Plugin Health', 'plugin' => 'Clearyvo Plugin Health', 'page' => 'wp-pluginchecker', 'folder' => 'clearyvo-plugin-health', 'alt' => ['pluginchecker', 'wp-pluginchecker'], 'module' => 'plugins',
                'desc' => 'Outdated, abandoned, closed and vulnerable plugins and themes, and a Tidy up for fresh-install leftovers.',
                'pro'  => ['Email alert when a new vulnerability affects an installed plugin or theme, or a plugin is closed']],
            'security'       => ['group' => 'security', 'order' => 31, 'color' => '#E8506F', 'name' => 'Security Checker', 'page' => 'sitechecker-security', 'module' => 'security',
                'desc' => 'Admin accounts, file editing, exposed files, login and REST settings.'],
            'ssl'            => ['group' => 'security', 'order' => 32, 'color' => '#E8506F', 'name' => 'SSL Checker', 'page' => 'sitechecker-ssl', 'module' => 'ssl',
                'desc' => 'Certificate expiry and trust, HTTPS redirects and mixed content.',
                'pro'  => ['Email alert 14 days before the certificate expires']],
            'backupchecker'  => ['group' => 'security', 'order' => 33, 'color' => '#E8506F', 'name' => 'Site Backup', 'plugin' => 'Clearyvo Site Backup', 'page' => 'wp-backupchecker', 'folder' => 'clearyvo-site-backup', 'alt' => ['backupchecker', 'wp-backupchecker', 'wp-backupchecker-free'], 'module' => 'backup',
                'desc' => 'Backups in small, resumable steps, with a size report and a standalone restorer.'],
            // SEO and content
            'seochecker'     => ['group' => 'seo', 'order' => 40, 'color' => '#8D5CF0', 'name' => 'Clearyvo SEO', 'menu' => 'SEO', 'plugin' => 'Clearyvo SEO', 'page' => 'wp-seochecker', 'folder' => 'clearyvo-seo', 'alt' => ['clearyvo-image-alt-seo', 'image-alt-seo-checker', 'wp-image-alt-seo-checker', 'wp-seochecker-free'], 'module' => 'seo',
                'desc' => 'Complete SEO without keyword stuffing: real image ALT texts from page context, titles and descriptions, schema, sitemap, redirects, a full site audit and import from Yoast and Rank Math.',
                'pro'  => ['AI image descriptions with your own Claude or OpenAI key, in the background and on upload', 'Internal link ideas for pages nobody links to', 'Structured data: LocalBusiness and Service', 'Search Console import: keyword conflicts and ideas', 'Image loading fixes: lazy-loaded hero image, missing width and height', 'Scheduled audits by email and a white-label report']],
            'linkchecker'    => ['group' => 'seo', 'order' => 41, 'color' => '#8D5CF0', 'name' => 'Broken Links', 'plugin' => 'Clearyvo Broken Links', 'page' => 'wp-linkchecker', 'folder' => 'clearyvo-broken-links', 'alt' => ['linkchecker', 'wp-linkchecker', 'wp-linkchecker-free'], 'module' => 'links',
                'desc' => 'Broken links, redirects and missing images on every page, menus and footers included, fixed where they are written.'],
            'indexing'       => ['group' => 'seo', 'order' => 42, 'color' => '#8D5CF0', 'name' => 'Indexing Checker', 'page' => 'sitechecker-indexing', 'module' => 'indexing',
                'desc' => 'Sitemap against the real pages, robots.txt, stray noindex and canonical problems.'],
            'schema'         => ['group' => 'seo', 'order' => 43, 'color' => '#8D5CF0', 'name' => 'Schema Checker', 'page' => 'sitechecker-schema', 'module' => 'schema',
                'desc' => 'Structured data on the pages: missing required fields and invalid values.'],
            'content'        => ['group' => 'seo', 'order' => 44, 'color' => '#8D5CF0', 'name' => 'Content Checker', 'page' => 'sitechecker-content', 'module' => 'content',
                'desc' => 'Outdated, thin and forgotten content, old drafts, unused shortcodes, terms and custom fields.'],
            'translation'    => ['group' => 'seo', 'order' => 45, 'color' => '#8D5CF0', 'name' => 'Translation Checker', 'page' => 'sitechecker-translation', 'module' => 'translation',
                'desc' => 'Missing and outdated translations with WPML or Polylang.'],
            // Cleanup
            'junkchecker'    => ['group' => 'cleanup', 'order' => 50, 'color' => '#6C7E99', 'name' => 'Database Cleanup', 'plugin' => 'Clearyvo Database Cleanup', 'page' => 'wp-database-junkchecker', 'folder' => 'clearyvo-database-cleanup', 'alt' => ['database-junkchecker', 'wp-database-junkchecker'], 'module' => 'database',
                'desc' => 'Database junk and the plugin that left it: leftovers, autoload bloat, orphaned data, revisions and transients.'],
            'spacechecker'   => ['group' => 'cleanup', 'order' => 51, 'color' => '#6C7E99', 'name' => 'Disk Space', 'plugin' => 'Clearyvo Disk Space Analyzer', 'page' => 'wp-spacechecker', 'folder' => 'clearyvo-disk-space', 'alt' => ['spacechecker', 'wp-spacechecker', 'wp-spacechecker-free'], 'module' => 'space',
                'desc' => 'What takes up your hosting space: folders, logs, forgotten archives and thumbnails. Read-only.'],
            // Server
            'hosting'        => ['group' => 'server', 'order' => 60, 'color' => '#6C7E99', 'name' => 'Hosting Checker', 'page' => 'sitechecker-hosting', 'module' => 'hosting',
                'desc' => 'PHP version, limits, OPcache and object cache, database server and how well the hosting fits.'],
            'errorlog'       => ['group' => 'server', 'order' => 61, 'color' => '#6C7E99', 'name' => 'Error Log', 'page' => 'sitechecker-errors', 'module' => 'errorlog',
                'desc' => 'PHP errors grouped and explained in plain words, with the plugin that causes them.',
                'pro'  => ['Email alert when a new fatal error appears']],
            'cron'           => ['group' => 'server', 'order' => 62, 'color' => '#6C7E99', 'name' => 'Cron Jobs', 'page' => 'sitechecker-cron', 'module' => 'cron',
                'desc' => 'WP-Cron events that are stuck, late, duplicated or left by removed plugins.'],
            // Privacy
            'privacychecker' => ['group' => 'privacy', 'order' => 70, 'color' => '#E8506F', 'name' => 'Privacy Audit', 'plugin' => 'Clearyvo Privacy Audit', 'page' => 'wp-privacychecker', 'folder' => 'clearyvo-privacy-audit', 'alt' => ['privacychecker', 'wp-privacychecker'], 'module' => 'privacy',
                'desc' => 'Third parties the pages contact before consent, the cookies they set, Consent Mode and the privacy policy page.'],
            // The Site Toolkit plugin and Clearyvo Pro
            'sitechecker'     => ['group' => '', 'order' => 0, 'color' => '#18213A', 'name' => 'Site Toolkit', 'plugin' => 'Clearyvo Site Toolkit', 'page' => self::SLUG, 'folder' => 'clearyvo-site-toolkit', 'alt' => ['sitechecker', 'wp-sitechecker'], 'logo' => 'hub', 'core' => true,
                'desc' => 'All 22 checkers in one plugin. Switch on only the ones you need.'],
            'sitechecker-pro' => ['group' => '', 'order' => 1, 'color' => '#EFA63E', 'name' => 'Clearyvo Pro', 'plugin' => 'Clearyvo Pro', 'page' => self::SLUG, 'folder' => 'clearyvo-pro', 'alt' => ['sitechecker-pro', 'wp-sitechecker-pro'], 'pro' => true, 'addon' => true,
                'desc' => 'One add-on for every Pro feature: image optimisation, AI ALT texts, alerts and reports. One license, updates and support.'],
            // Retired: kept so that older plugins that still register these ids are recognised.
            'seochecker-pro'  => ['group' => '', 'order' => 99, 'color' => '#EFA63E', 'name' => 'Clearyvo SEO Pro', 'page' => 'wp-seochecker', 'folder' => 'wp-seochecker-pro', 'pro' => true, 'addon' => true, 'retired' => 'sitechecker-pro', 'desc' => ''],
            'imagesizechecker' => ['group' => '', 'order' => 99, 'color' => '#1FB394', 'name' => 'ImageSizeChecker', 'page' => 'wp-imagesizechecker', 'folder' => 'wp-imagesizechecker', 'retired' => 'mediachecker', 'logo' => 'mediachecker', 'desc' => ''],
        ];
        return $c;
    }

    /** Checkers (no add-ons, no retired entries), grouped and ordered. */
    static function checkers() {
        $out = array_filter(self::catalog(), function ($c) { return $c['group'] !== '' && empty($c['retired']); });
        uasort($out, function ($a, $b) { return $a['order'] <=> $b['order']; });
        return $out;
    }

    /** Checkers that also come as a separate plugin. */
    static function flagships() { return array_filter(self::checkers(), function ($c) { return !empty($c['folder']); }); }

    /** Catalog id of a Site Toolkit module slug, or ''. */
    static function id_of_module($slug) {
        foreach (self::catalog() as $id => $c) if (($c['module'] ?? '') === $slug) return $id;
        return '';
    }

    static function admin_url($u) {
        if (!is_network_admin()) return admin_url($u);
        // In the network admin only a few checkers have a page; the others open on the main site's admin.
        if (preg_match('/[?&]page=([^&#]+)/', $u, $m)) {
            global $submenu, $admin_page_hooks;
            $here = isset($admin_page_hooks[$m[1]]);
            foreach ((array) $submenu as $items) foreach ((array) $items as $it) if (($it[2] ?? '') === $m[1]) $here = true;
            if (!$here) return get_admin_url(get_main_site_id(), $u);
        }
        return network_admin_url($u);
    }

    static function logo_url($id) {
        $c = self::catalog()[$id] ?? [];
        $f = $c['logo'] ?? $id;
        if (!is_file(__DIR__ . '/logos/' . $f . '.svg')) $f = 'hub';
        return plugins_url('logos/' . $f . '.svg', __FILE__);
    }

    /** The <img> of a tool's logo. */
    static function logo($id, $size = 40) {
        return '<img class="wpsc-fam-logo" src="' . esc_url(self::logo_url($id)) . '" width="' . (int) $size . '" height="' . (int) $size . '" alt="" style="border-radius:' . (int) round($size * .22) . 'px;vertical-align:middle">';
    }

    /** Menu icon: the grey SVG as a data URI (WordPress shows it in the admin menu). */
    static function icon($id) {
        $c = self::catalog()[$id] ?? [];
        $f = __DIR__ . '/logos/menu-' . ($c['logo'] ?? $id) . '.svg';
        return is_readable($f) ? 'data:image/svg+xml;base64,' . base64_encode((string) file_get_contents($f)) : 'dashicons-admin-site-alt3';
    }

    /** Edition label of a tool: Pro when Clearyvo Pro is running and the tool has Pro features. */
    static function edition($id, $fallback = 'Free') {
        $c = self::catalog()[$id] ?? [];
        if (!empty($c['pro']) && is_array($c['pro']) && self::pro_for($id)) return 'Pro';
        return $fallback;
    }

    /** The page title used by every tool: logo, name, version and edition badge. */
    static function title($id, $version, $edition = 'Free') {
        $c = self::catalog()[$id] ?? null;
        if (!$c) return esc_html($id) . ' <small>' . esc_html($version) . '</small>';
        if (strtolower((string) $edition) === 'free') $edition = self::edition($id);
        if (self::core_active() && !empty($c['module'])) $version = '';   // modules of Site Toolkit: the plugin version is on the dashboard
        return self::logo($id, 34) . ' ' . esc_html($c['name']) . ' <small>' . esc_html(trim($version . ' · ' . $edition, ' ·')) . '</small>';
    }

    // ---- what is installed ------------------------------------------------------------------------------

    private static function plugin_files() {
        $by = [];
        if (!function_exists('get_plugins') && is_admin()) require_once ABSPATH . 'wp-admin/includes/plugin.php';
        foreach ((function_exists('get_plugins') ? get_plugins() : []) as $file => $data) $by[dirname($file)] = $file;
        return $by;
    }

    /** Ids of the tools that are active (a Pro add-on counts as active when its plugin is). */
    static function active_ids() {
        $ids = array_keys(self::tools());
        foreach (self::products() as $slug => $p) foreach (self::catalog() as $id => $c) if (($c['folder'] ?? '') === $slug) $ids[] = $id;
        if (self::core_active()) $ids[] = 'sitechecker';
        return array_values(array_unique($ids));
    }

    /** Where to get a tool: the add-on shop, or the tool's page on the family website (filterable). */
    static function get_url($id) {
        $c = self::catalog()[$id] ?? null;
        if (!$c) return '';
        $u = apply_filters('wpsitechecker_get_url', '', $id, $c);
        if ($u) return (string) $u;
        if (!empty($c['pro'])  && !empty($c['addon'])) return self::shop_url();
        if (!empty($c['core'])) return self::site_url('sitechecker/');
        return self::site_url('tools/' . $id . '/');
    }

    /** State of a tool in this install: on | off (module switched off) | installed (plugin inactive) | missing. Also the plugin file. */
    private static function state($id, $by = null) {
        $c = self::catalog()[$id];
        if (in_array($id, self::active_ids(), true)) return ['on', ''];
        if (self::core_active() && !empty($c['module']) && isset(CVSC_Modules::registry()[$c['module']])) return ['off', ''];
        $by = $by ?? self::plugin_files();
        $file = $by[$c['folder'] ?? ''] ?? '';
        foreach ((array) ($c['alt'] ?? []) as $alt) if ($file === '' && isset($by[$alt])) $file = $by[$alt];   // earlier folder names ("wp-...", "...-free")
        return [$file ? 'installed' : 'missing', $file];
    }

    /** Button that leads to a tool: Open, Turn on, Activate or Get it. */
    private static function goto_button($id, $small = true, $by = null) {
        $c = self::catalog()[$id]; $cls = 'button' . ($small ? ' button-small' : '');
        list($st, $file) = self::state($id, $by);
        $tools = self::tools();
        if ($st === 'on') {
            $u = !empty($tools[$id]['url']) ? $tools[$id]['url'] : 'admin.php?page=' . $c['page'];
            return '<a class="' . $cls . '" href="' . esc_url(self::admin_url($u)) . '">' . esc_html__('Open', 'clearyvo-media-cleanup') . '</a>';
        }
        if ($st === 'off' && current_user_can('manage_options')) return '<a class="' . $cls . '" href="' . esc_url(admin_url('admin.php?page=wp-sitechecker-modules#module-' . $c['module'])) . '">' . esc_html__('Turn on', 'clearyvo-media-cleanup') . '</a>';
        if ($st === 'installed' && current_user_can('activate_plugins')) return '<a class="' . $cls . '" href="' . esc_url(wp_nonce_url(admin_url('plugins.php?action=activate&plugin=' . rawurlencode($file)), 'activate-plugin_' . $file)) . '">' . esc_html__('Activate', 'clearyvo-media-cleanup') . '</a>';
        if ($st === 'missing' && current_user_can('install_plugins') && ($u = self::get_url($id))) return '<a class="' . $cls . '" href="' . esc_url($u) . '" target="_blank" rel="noopener">' . esc_html__('Get it', 'clearyvo-media-cleanup') . '</a>';
        return '';
    }



    /** One card of the "More from Clearyvo" box. */
    private static function card($id, $by) {
        $c = self::catalog()[$id];
        $h = '<div class="wpsc-fam-card" style="border-top-color:' . esc_attr($c['color'] ?? '#2563eb') . '">' . self::logo($id, 44) . '<div class="b"><h3>' . esc_html($c['plugin'] ?? $c['name']) . (!empty($c['addon']) ? '<span class="tag pro">Pro</span>' : '') . '</h3><p>' . esc_html($c['desc']) . '</p>';
        return $h . self::goto_button($id, false, $by) . '</div></div>';
    }

    /**
     * "More from Clearyvo" at the end of a separate checker's page: the Site Toolkit plugin first (it has every
     * checker), then a few separate checkers that are not here yet. Nothing with the Site Toolkit plugin.
     */
    static function promo($current) {
        if (!current_user_can('edit_posts') || self::core_active()) return;
        $by = self::plugin_files(); $cards = ''; $n = 0;
        $ids = array_merge(['sitechecker'], array_keys(self::flagships()));
        foreach ($ids as $id) {
            if ($id === $current) continue;
            list($st) = self::state($id, $by);
            if ($st === 'on') continue;
            $cards .= self::card($id, $by);
            if (++$n >= 4) break;
        }
        if ($cards === '') return;
        echo '<div class="wpsc-fam"><h2>' . esc_html__('More from Clearyvo', 'clearyvo-media-cleanup') . '</h2><p class="sub">' . esc_html__('Each checker is useful on its own. The Site Toolkit plugin has all of them in one place, switched on one by one.', 'clearyvo-media-cleanup') . '</p><div class="wpsc-fam-cards">' . $cards . '</div></div>';   // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built from escaped parts.
    }

    /** A one-line pointer to another tool, in context ("Large image folder? ..."). Returns '' when it makes no sense. */
    static function hint($target, $text) {
        $c = self::catalog()[$target] ?? null; if (!$c) return '';
        $a = self::goto_button($target);
        if ($a === '') return '';
        return '<div class="wpsc-fam-hint">' . self::logo($target, 28) . '<span class="t">' . esc_html($text) . ' <strong>' . esc_html($c['name']) . '</strong></span>' . $a . '</div>';
    }

    /**
     * What Clearyvo Pro adds to this tool. Without Pro: the list and a link to the shop; with Pro: a short
     * confirmation. Nothing for tools that are free in full.
     */
    static function pro_box($id) {
        $c = self::catalog()[$id] ?? null;
        if (!$c || empty($c['pro']) || !is_array($c['pro'])) return '';
        $li = ''; foreach ($c['pro'] as $f) $li .= '<li>' . esc_html($f) . '</li>';
        if (self::pro_for($id)) {
            return '<div class="wpsc-probox on"><h3><span class="wpsc-pro-tag">Pro</span> ' . esc_html__('Pro is active: these features are on', 'clearyvo-media-cleanup') . '</h3><ul>' . $li . '</ul></div>';
        }
        $solo = self::pro_solo($id);
        /* translators: %s: name of a Pro package */
        $alone = $solo !== '' ? ' ' . sprintf(__('Only this checker: %s.', 'clearyvo-media-cleanup'), $solo) : '';
        return '<div class="wpsc-probox"><h3><span class="wpsc-pro-tag">Pro</span> ' . esc_html(sprintf(/* translators: %s: value */ __('What Pro adds to %s', 'clearyvo-media-cleanup'), $c['name'])) . '</h3><ul>' . $li . '</ul>'
            . '<p style="margin:0">' . esc_html__('Clearyvo Pro unlocks the Pro features of every checker.', 'clearyvo-media-cleanup') . esc_html($alone) . ' <a href="' . esc_url(self::shop_url()) . '" target="_blank" rel="noopener">' . esc_html__('See the Pro plans', 'clearyvo-media-cleanup') . '</a></p></div>';
    }

    /**
     * Upgrade banner above a list that Pro shows better (previews, bulk actions...). Nothing when Pro is on for this
     * checker. Inside Site Toolkit it offers Clearyvo Pro; in a separate plugin its own Pro package first.
     *
     * @param string   $id     Catalog id (mediachecker, seochecker...).
     * @param string   $title  Headline.
     * @param string   $text   One or two sentences.
     * @param string[] $points Short feature list.
     * @param string   $art    'previews' draws placeholder thumbnails, '' nothing.
     * Prints the banner (escaped HTML and the family's style block).
     */
    static function pro_banner($id, $title, $text, array $points = [], $art = '') {
        if (self::pro_for($id)) return;
        $solo  = class_exists('CVSC_Modules', false) ? '' : self::pro_solo($id);
        $main  = $solo !== '' ? $solo : 'Clearyvo Pro';
        $li = ''; foreach ($points as $f) $li .= '<li>' . esc_html($f) . '</li>';
        $pic = '';
        if ($art === 'previews') {
            $pic = '<div class="wpsc-promo-art" aria-hidden="true">';
            foreach (['#bfdbfe', '#fde68a', '#bbf7d0', '#fecaca'] as $i => $c) $pic .= '<span style="background:' . $c . '"><i class="dashicons dashicons-format-image"></i>' . ($i === 0 ? '<b>KEEP</b>' : '') . '</span>';
            $pic .= '</div>';
        }
        /* translators: %s: name of a Pro package */
        $cta  = sprintf(__('Get %s', 'clearyvo-media-cleanup'), $main);
        $also = $solo !== '' ? '<span class="wpsc-promo-also">' . esc_html__('or Clearyvo Pro: the Pro features of every checker, one license.', 'clearyvo-media-cleanup') . '</span>' : '';
        $html = '<div class="wpsc-promo">' . $pic . '<div class="wpsc-promo-b"><h3><span class="wpsc-pro-tag">Pro</span> ' . esc_html($title) . '</h3><p>' . esc_html($text) . '</p>'
            . ($li ? '<ul>' . $li . '</ul>' : '')
            . '<p class="wpsc-promo-cta"><a class="button button-primary" href="' . esc_url(self::shop_url()) . '" target="_blank" rel="noopener">' . esc_html($cta) . '</a> ' . $also . '</p></div></div>';
        echo $html; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- every part is escaped above; the style block is a constant.
    }

    // ---- the hub menu -----------------------------------------------------------------------------------

    /**
     * Older checkers (and Site Toolkit 0.x) put their pages under a "wp-sitechecker" menu. With this menu present they
     * must not create a second one: mark that slug as taken (same hook name) and move their entries over in order().
     */
    static function legacy_parent() {
        global $admin_page_hooks;
        if (!self::show()) return;
        if (empty($admin_page_hooks[self::LEGACY_SLUG])) $admin_page_hooks[self::LEGACY_SLUG] = 'sitechecker';
    }

    /** Old bookmarks of the Site Toolkit 0.x dashboard open the new one. */
    static function legacy_redirect() {
        if (!isset($_GET['page']) || sanitize_key(wp_unslash($_GET['page'])) !== self::LEGACY_SLUG) return;   // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- redirect only.
        if (!self::show()) return;
        wp_safe_redirect(self::admin_url('admin.php?page=' . self::SLUG));
        exit;
    }

    static function menu() {
        if (!self::show()) return;
        $cap = is_network_admin() ? 'manage_network_options' : 'edit_posts';
        add_menu_page(__('Site Toolkit', 'clearyvo-media-cleanup'), __('Site Toolkit', 'clearyvo-media-cleanup'), $cap, self::SLUG, [__CLASS__, 'render'], self::icon('hub'), 80);
        add_submenu_page(self::SLUG, __('Site Toolkit', 'clearyvo-media-cleanup'), __('Site health', 'clearyvo-media-cleanup'), $cap, self::SLUG, [__CLASS__, 'render']);
    }

    /** Site health first, then the tools in the family's order, then the rest (Modules, settings). */
    static function order() {
        global $submenu;
        if (!self::show()) return;
        // Tools of family 1.0/1.1 that keep their own menu elsewhere (e.g. under Media) get a link in the hub too.
        foreach (self::tools() as $t) {
            if (!empty($t['own_menu']) && !empty($t['url'])) add_submenu_page(self::SLUG, (string) ($t['name'] ?? ''), (string) ($t['menu'] ?? ($t['name'] ?? '')), (string) ($t['cap'] ?? 'manage_options'), (string) $t['url']);
        }
        if (!empty($submenu[self::LEGACY_SLUG])) {   // pages of older checkers registered under the old menu slug
            foreach ($submenu[self::LEGACY_SLUG] as $item) if (($item[2] ?? '') !== self::LEGACY_SLUG) $submenu[self::SLUG][] = $item;
            unset($submenu[self::LEGACY_SLUG]);
        }
        if (empty($submenu[self::SLUG])) return;
        $pos = [self::SLUG => 0];
        foreach (self::catalog() as $id => $c) { if (!empty($c['retired'])) continue; if ($c['page'] !== self::SLUG) $pos[$c['page']] = $c['order']; $t = self::tools()[$id] ?? null; if ($t && !empty($t['url'])) $pos[$t['url']] = $c['order']; }
        $seen = [];
        $submenu[self::SLUG] = array_values(array_filter($submenu[self::SLUG], function ($i) use (&$seen) { $k = $i[2] ?? ''; if (isset($seen[$k])) return false; $seen[$k] = 1; return true; }));
        usort($submenu[self::SLUG], function ($a, $b) use ($pos) { return ($pos[$a[2]] ?? 900) <=> ($pos[$b[2]] ?? 900); });
    }

    // ---- site health: one gauge from the headline numbers of every active checker --------------------------

    /** Each tool adds one row: ['id'=>, 'score'=>0..100 or null (not checked yet), 'ts'=>time of its last check, 'headline'=>'3 broken links', 'todo'=>'', 'why'=>'', 'url'=>admin page]. */
    static function health_rows() {
        $rows = []; foreach ((array) apply_filters('wpsitechecker_health', []) as $r) if (is_array($r) && !empty($r['id'])) $rows[$r['id']] = $r;
        return $rows;
    }

    static function health_color($score) { return $score >= 80 ? '#16a34a' : ($score >= 50 ? '#eab308' : '#dc2626'); }

    /** Colour on the health scale (red - orange - yellow - lime - green) for a value 0..100. */
    static function scale_color($v) {
        static $st = [[0, [239, 68, 68]], [30, [249, 115, 22]], [55, [234, 179, 8]], [80, [132, 204, 22]], [100, [34, 197, 94]]];
        $v = max(0, min(100, $v));
        for ($i = 1; $i < count($st); $i++) if ($v <= $st[$i][0]) {
            $a = $st[$i - 1]; $b = $st[$i]; $k = ($v - $a[0]) / max(1, $b[0] - $a[0]);
            return sprintf('#%02x%02x%02x', $a[1][0] + ($b[1][0] - $a[1][0]) * $k, $a[1][1] + ($b[1][1] - $a[1][1]) * $k, $a[1][2] + ($b[1][2] - $a[1][2]) * $k);
        }
        return '#22c55e';
    }

    /** The dial: 270 degree scale, smooth colour arc, ticks, glowing needle. The page script sweeps it up from 0; without JS it is drawn at its final value. */
    static function gauge_svg($score, $word) {
        $cx = 150; $cy = 138; $R = 112; $n = 60; $gap = 1.1; $span = 270 / $n;
        $P = function ($ang, $r) use ($cx, $cy) { $a = deg2rad($ang); return [round($cx + $r * cos($a), 2), round($cy + $r * sin($a), 2)]; };
        $arc = function ($a0, $a1, $r) use ($P) { $p0 = $P($a0, $r); $p1 = $P($a1, $r); return 'M' . $p0[0] . ' ' . $p0[1] . ' A' . $r . ' ' . $r . ' 0 0 1 ' . $p1[0] . ' ' . $p1[1]; };
        $h = '<svg viewBox="0 0 300 252" class="wpsc-gauge" data-score="' . ($score === null ? '' : (int) $score) . '" role="img" aria-label="' . esc_attr(sprintf(/* translators: %s: value */ __('Site health: %s', 'clearyvo-media-cleanup'), $score === null ? $word : $score . ' / 100')) . '">'
            . '<defs><filter id="wpscGlow" x="-50%" y="-50%" width="200%" height="200%"><feGaussianBlur stdDeviation="3.2" result="b"/><feMerge><feMergeNode in="b"/><feMergeNode in="SourceGraphic"/></feMerge></filter>'
            . '<radialGradient id="wpscHub" cx="35%" cy="30%" r="80%"><stop offset="0" stop-color="#334155"/><stop offset="1" stop-color="#0b1220"/></radialGradient></defs>'
            . '<path d="' . $arc(135, 405 - 0.01, $R + 11) . '" stroke="#1e293b" stroke-width="1" fill="none"/>'
            . '<path d="' . $arc(135, 405 - 0.01, $R - 11) . '" stroke="#1e293b" stroke-width="1" fill="none"/>';
        $dim = ''; $hot = '';
        for ($i = 0; $i < $n; $i++) {
            $a0 = 135 + $i * $span + $gap / 2; $a1 = 135 + ($i + 1) * $span - $gap / 2; $v0 = $i * 100 / $n; $v1 = ($i + 1) * 100 / $n; $c = self::scale_color(($v0 + $v1) / 2);
            $d = $arc($a0, $a1, $R);
            $dim .= '<path d="' . $d . '" stroke="' . $c . '" stroke-width="12" fill="none" opacity=".16"/>';
            $on = $score !== null && $v1 <= $score + 100 / $n / 2;
            $hot .= '<path class="seg hot" data-v="' . round($v1, 2) . '" d="' . $d . '" stroke="' . $c . '" stroke-width="12" fill="none" style="opacity:' . ($on ? 1 : 0) . '" filter="url(#wpscGlow)"/>';
        }
        $h .= $dim . $hot;
        for ($v = 0; $v <= 100; $v += 5) {
            $major = $v % 20 === 0; $ang = 135 + $v * 2.7; $p0 = $P($ang, $R - 16); $p1 = $P($ang, $R - ($major ? 27 : 22));
            $h .= '<line x1="' . $p0[0] . '" y1="' . $p0[1] . '" x2="' . $p1[0] . '" y2="' . $p1[1] . '" stroke="' . ($major ? '#94a3b8' : '#334155') . '" stroke-width="' . ($major ? 2 : 1.2) . '" stroke-linecap="round"/>';
            if ($major) { $l = $P($ang, $R - 40); $h .= '<text class="lbl" x="' . $l[0] . '" y="' . ($l[1] + 3.5) . '" text-anchor="middle">' . $v . '</text>'; }
        }
        $rot = $score === null ? -135 : round($score * 2.7 - 135, 2);
        $h .= '<g class="needle" style="transform:rotate(' . $rot . 'deg);transform-origin:' . $cx . 'px ' . $cy . 'px"><g transform="translate(' . $cx . ' ' . $cy . ')" filter="url(#wpscGlow)"><path d="M-3.6 6 L0 -' . ($R - 18) . ' L3.6 6 Z" fill="#f8fafc"/></g></g>'
            . '<circle cx="' . $cx . '" cy="' . $cy . '" r="15" fill="url(#wpscHub)" stroke="#475569" stroke-width="1.5"/><circle cx="' . $cx . '" cy="' . $cy . '" r="5" fill="#f8fafc"/>'
            . '<text class="num" x="' . $cx . '" y="' . ($cy + 78) . '" text-anchor="middle">' . ($score === null ? '–' : (int) $score) . '</text>'
            . '<text class="of" x="' . $cx . '" y="' . ($cy + 98) . '" text-anchor="middle">' . esc_html__('SITE HEALTH', 'clearyvo-media-cleanup') . '</text></svg>';
        return $h;
    }

    /** "Get Pro" next to a tool that has Pro features, while Clearyvo Pro is not running. */
    private static function health_pro($id, $c) {
        if (empty($c['pro']) || !is_array($c['pro']) || self::pro_for($id)) return '';
        return '<a class="button button-small wpsc-pro" href="' . esc_url(self::shop_url()) . '" target="_blank" rel="noopener" title="' . esc_attr(implode(' · ', $c['pro'])) . '">' . esc_html__('Pro', 'clearyvo-media-cleanup') . '</a>';
    }

    static function health_panel() {
        $got = self::health_rows(); $tools = self::tools(); $cat = self::checkers(); $by = self::plugin_files(); $core = self::core_active();
        $rows = []; $scores = []; $off = 0; $missing = [];
        foreach ($cat as $id => $c) {
            list($st) = self::state($id, $by);
            if ($st !== 'on') { if ($st === 'off') $off++; elseif (!empty($c['folder'])) $missing[$id] = $st; continue; }
            $r = $got[$id] ?? ['id' => $id, 'score' => null];
            $rows[$id] = $r;
            if (isset($r['score']) && $r['score'] !== null) $scores[] = max(0, min(100, (int) $r['score']));
        }
        $n = count($scores); $total = count($rows);
        $overall = $n ? (int) round(array_sum($scores) / $n) : null;
        $col = $overall === null ? '#94a3b8' : self::health_color($overall);
        $word = $overall === null ? __('Not checked yet', 'clearyvo-media-cleanup') : ($overall >= 80 ? __('Healthy', 'clearyvo-media-cleanup') : ($overall >= 50 ? __('Needs attention', 'clearyvo-media-cleanup') : __('Needs work', 'clearyvo-media-cleanup')));
        $url_of = function ($id) use ($rows, $tools, $cat) { $r = $rows[$id]; return self::admin_url(!empty($r['url']) ? $r['url'] : (!empty($tools[$id]['url']) ? $tools[$id]['url'] : 'admin.php?page=' . $cat[$id]['page'])); };
        $list = '';
        foreach (self::groups() as $g => $gname) {
            $items = '';
            foreach ($rows as $id => $r) {
                $c = $cat[$id]; if ($c['group'] !== $g) continue;
                $rep = isset($got[$id]); $sc = $r['score'] ?? null;
                $bar = !$rep ? '<span class="nb">' . esc_html__('Update needed', 'clearyvo-media-cleanup') . '</span>' : ($sc === null ? '<span class="nb">' . esc_html__('Not checked yet', 'clearyvo-media-cleanup') . '</span>'
                    : '<span class="bar"><i style="width:' . (int) $sc . '%;background:' . self::health_color($sc) . '"></i></span><b style="color:' . self::health_color($sc) . '">' . (int) $sc . '</b>');
                $age = !empty($r['ts']) ? WPSiteChecker_Family::ago((int) $r['ts']) : '';
                $stale = !empty($r['ts']) && time() - (int) $r['ts'] > 30 * DAY_IN_SECONDS;
                $sub = !$rep ? __('This version of the plugin does not report to Site health yet. Update it to see its score here.', 'clearyvo-media-cleanup') : (string) ($r['headline'] ?? '') . ($age ? ' · ' . sprintf($stale ? /* translators: %s: value */ __('checked %s ago (outdated)', 'clearyvo-media-cleanup') : /* translators: %s: value */ __('checked %s ago', 'clearyvo-media-cleanup'), $age) : '');
                $btn = '<a class="button button-small" href="' . esc_url($url_of($id)) . '">' . esc_html($sc === null && $rep ? __('Run check', 'clearyvo-media-cleanup') : __('Open', 'clearyvo-media-cleanup')) . '</a>' . self::health_pro($id, $c);
                $todo = $rep && !empty($r['todo']) ? '<span class="td">&rarr; ' . esc_html($r['todo']) . '</span>' : '';
                $items .= '<li>' . self::logo($id, 26) . '<div class="t"><strong>' . esc_html($c['name']) . '</strong><span>' . esc_html($sub) . '</span>' . $todo . '</div><div class="s">' . $bar . '</div><div class="a">' . $btn . '</div></li>';
            }
            if ($items !== '') $list .= '<li class="grp">' . esc_html($gname) . '</li>' . $items;
        }
        // "Start here": the weakest checked tool with something to do, else the first tool that has not been run
        $start = null; $low = 101;
        foreach ($rows as $id => $r) { if (empty($got[$id])) continue; if ($r['score'] !== null && !empty($r['todo']) && $r['score'] < $low) { $low = (int) $r['score']; $start = $id; } }
        if ($start === null) foreach ($rows as $id => $r) { if (!empty($got[$id]) && $r['score'] === null && !empty($r['todo'])) { $start = $id; break; } }
        $cov = $total ? sprintf(/* translators: %1$d: number, %2$d: number */ __('%1$d of %2$d checkers checked', 'clearyvo-media-cleanup'), $n, $total) : '';
        if ($start !== null) $st = '<div class="start"><small>' . esc_html__('START HERE', 'clearyvo-media-cleanup') . '</small><b>' . esc_html($cat[$start]['name']) . '</b><span>' . esc_html((string) ($rows[$start]['headline'] ?? '')) . '</span><a class="button button-primary" href="' . esc_url($url_of($start)) . '">' . esc_html((string) $rows[$start]['todo']) . '</a></div>';
        elseif ($n) $st = '<div class="start ok"><small>' . esc_html__('ALL CLEAR', 'clearyvo-media-cleanup') . '</small><span>' . esc_html__('Nothing to do right now. Run the checks again after you add or change content.', 'clearyvo-media-cleanup') . '</span></div>';
        else $st = '';
        $more = '';
        if ($core && $off) {
            $more = '<p class="more">' . esc_html(sprintf(/* translators: %d: number */ _n('%d checker is switched off.', '%d checkers are switched off.', $off, 'clearyvo-media-cleanup'), $off)) . ' <a href="' . esc_url(admin_url('admin.php?page=wp-sitechecker-modules')) . '">' . esc_html__('Manage modules', 'clearyvo-media-cleanup') . '</a></p>';
        } elseif (!$core) {
            $chips = '';
            foreach ($missing as $id => $stt) { $c = $cat[$id]; $chips .= '<span class="chip">' . self::logo($id, 18) . ' ' . esc_html($c['name']) . ($stt === 'installed' ? ' · ' . esc_html__('inactive', 'clearyvo-media-cleanup') : '') . '</span>'; }
            $more = '<div class="more"><p><strong>' . esc_html__('All checkers in one plugin', 'clearyvo-media-cleanup') . '</strong> ' . esc_html__('Site Toolkit has every checker of the family as a module, plus font, admin speed, security, SSL, indexing, schema, hosting, error log and cron checks.', 'clearyvo-media-cleanup') . ' ' . self::goto_button('sitechecker', true, $by) . '</p>' . ($chips ? '<p class="chips">' . $chips . '</p>' : '') . '</div>';
        }
        $how = '<details class="how"><summary>' . esc_html__('How is the score calculated?', 'clearyvo-media-cleanup') . '</summary><ul>';
        foreach ($rows as $id => $r) if (!empty($r['why'])) $how .= '<li><b>' . esc_html($cat[$id]['name']) . ':</b> ' . esc_html($r['why']) . '</li>';
        $how .= '</ul><p>' . esc_html__('The big number is the average of the checkers that have been run, each weighted equally. Checkers that are switched off, not installed or not run yet are left out, so the dial only covers what was actually measured.', 'clearyvo-media-cleanup') . '</p></details>';
        $note = $n === 0 ? __('Open a checker and run it to see how your site is doing.', 'clearyvo-media-cleanup')
            : sprintf(/* translators: %1$d: number, %2$d: number */ __('Based on %1$d of %2$d active checkers. The score only covers what they have checked so far.', 'clearyvo-media-cleanup'), $n, $total);
        $vars = $col !== '' && preg_match('/^#[0-9a-f]{6}$/i', $col) ? ' style="--wpsc-col:' . $col . ';--wpsc-col-a:' . $col . '26;--wpsc-col-b:' . $col . '1f;--wpsc-col-c:' . $col . '55"' : '';
        return '<div class="wpsc-health"' . $vars . '><div class="gw">' . self::gauge_svg($overall, $word) . '<div class="verdict">' . esc_html($word) . '</div><div class="cov">' . esc_html($cov) . '</div>' . $st . '</div><div class="rows"><h2 style="margin:0 0 6px;font-size:15px">' . esc_html__('Site health', 'clearyvo-media-cleanup') . '</h2><ul>' . ($list !== '' ? $list : '<li>' . esc_html__('No checker is active.', 'clearyvo-media-cleanup') . '</li>') . '</ul><p class="note">' . esc_html($note) . '</p>' . $more . $how . '</div></div>';
    }

    /** Free or Pro, in one line, for the dashboard header. */
    private static function edition_line() {
        if (self::pro_full()) return '<span class="wpsc-pro-tag">Pro</span> ' . esc_html__('Clearyvo Pro is active: every Pro feature is on.', 'clearyvo-media-cleanup');
        if (self::pro_active()) {
            $names = implode(' + ', (array) apply_filters('wpsitechecker_pro_names', []));
            /* translators: %s: names of the active Pro packages */
            return '<span class="wpsc-pro-tag">Pro</span> ' . esc_html(sprintf(__('%s is active.', 'clearyvo-media-cleanup'), $names !== '' ? $names : 'Pro')) . ' <a href="' . esc_url(self::shop_url()) . '" target="_blank" rel="noopener">' . esc_html__('Clearyvo Pro', 'clearyvo-media-cleanup') . '</a> ' . esc_html__('adds the Pro features of every other checker, alerts by email and white-label reports.', 'clearyvo-media-cleanup');
        }
        return esc_html__('Free edition.', 'clearyvo-media-cleanup') . ' <a href="' . esc_url(self::shop_url()) . '" target="_blank" rel="noopener">' . esc_html__('Clearyvo Pro', 'clearyvo-media-cleanup') . '</a> ' . esc_html__('adds image optimisation (WebP, AVIF, compression), AI ALT texts, alerts by email and white-label reports, for every checker, with one license.', 'clearyvo-media-cleanup');
    }

    static function render() {
        $ver = self::core_active() ? CVSC_VERSION : '';
        echo '<div class="wrap"><h1>' . self::logo('hub', 34) . ' ' . esc_html__('Site Toolkit', 'clearyvo-media-cleanup') . ($ver ? ' <small>' . esc_html($ver) . '</small>' : '') . '</h1>';   // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built from escaped parts.
        if (!current_user_can('manage_options')) {
            // Site health and most checkers are for administrators; list only the pages this user may open.
            global $submenu;
            $li = '';
            foreach ((array) ($submenu[self::SLUG] ?? []) as $item) {
                if (($item[2] ?? '') === self::SLUG || empty($item[1]) || !current_user_can($item[1])) continue;
                $li .= '<li><a href="' . esc_url(self::admin_url('admin.php?page=' . $item[2])) . '">' . esc_html(wp_strip_all_tags((string) $item[0])) . '</a></li>';
            }
            self::out('<p>' . esc_html__('Site health and most checkers are for administrators.', 'clearyvo-media-cleanup') . '</p>' . ($li ? '<ul style="list-style:disc;margin-left:20px">' . $li . '</ul>' : ''));
            echo '</div>';
            return;
        }
        do_action('wpsitechecker_dashboard_notices');
        self::out('<p>' . esc_html__('Your site checks in one place.', 'clearyvo-media-cleanup') . ' ' . self::edition_line() . '</p>');
        echo self::health_panel(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built from escaped parts in health_panel(); SVG markup that wp_kses() would remove.

        do_action('wpsitechecker_dashboard_after');
        if (self::products() && class_exists('WPSiteChecker_Family_License')) { echo '<div class="wpsitechecker">'; WPSiteChecker_Family_License::box(); echo '</div>'; }
        echo '</div>';
    }
}
