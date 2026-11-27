<?php
if (!defined('ABSPATH')) exit;

/**
 * Clearyvo family framework 2.0: one "Site Toolkit" menu, one Site health dashboard, one catalog of every checker
 * (names, logos, groups, what is Free and what is Pro). Each paid plugin (Clearyvo Pro, Media Cleanup Pro, Clearyvo SEO Pro)
 * has its own license (family 3.4.5).
 *
 * The newest copy of this folder is loaded once (see loader.php). Plugins join with filters:
 *   wpsitechecker_tools    — [id => ['url' => 'admin.php?page=slug', 'version', 'edition', 'hidden' => bool]]
 *   wpsitechecker_products — [slug => ['name', 'file' => main plugin file, 'version']] (paid add-ons)
 *   wpsitechecker_health   — rows for the Site health dial (see health_rows()).
 * The API of the 1.x copies (add_page, title, promo, hint, logo, icon, health_panel, catalog ids) is kept, so older
 * checker plugins next to newer ones keep working.
 *
 * Family 3.0 adds (see the class-family-*.php files): version picking of checker CODE (copies registry), grouped
 * menu with tabs, the "Fix these first" list, garbage-safe health data, site-score opt-out, WooCommerce requirement,
 * modules that start switched off, atomic locks, the uninstall helper and an English-only filter whose domain list
 * comes from the newest copy.
 *
 * Family 3.1 adds the UI kit (class-family-ui.php, assets/ui.css + ui.js): one look and behaviour for every checker.
 *
 * Family 3.4 adds the hub (Site Toolkit 1.0: menu, Site health, Modules and the installer, no checker code; constant
 * CVSC_HUB_VERSION) and the providers registry ($GLOBALS['wpsitechecker_providers']: bundles such as Clearyvo Pro
 * that ship the code and data of several checkers). See docs/FAMILY-UI-API.md → "Providers".
 *
 * Family 3.4.4 adds the WordPress.org review request (class-family-review.php, docs/REVIEW-REQUEST.md).
 *
 * Family 3.5.0 supports more than one hub (docs/WOO-TOOLKIT.md): every catalog entry belongs to a hub ('site' – the
 * Site Toolkit menu and Site health – or 'woo' – the Store Toolkit menu and Store health, for WooCommerce), taken from
 * the entry's 'hub' key or its group (groups_hub()). Menus, scores, "Fix these first", flyouts, Find a checker and the
 * installers list only the entries of their own hub. The installer engine shared by the hubs is in
 * class-family-hub.php (WPSiteChecker_Family_Hub).
 */
final class WPSiteChecker_Family {
    const SLUG = 'wpsitechecker';
    const VERSION = '3.8.8';
    const SITE = 'https://wp-sitechecker.com/';
    const LEGACY_SLUG = 'wp-sitechecker';   // menu slug of Site Toolkit 0.1–0.6 and of the first separate checkers

    static function init() {
        foreach (['copies', 'lock', 'menu', 'health', 'ui', 'review', 'hub', 'merged', 'abilities', 'assistant'] as $f) require_once __DIR__ . '/class-family-' . $f . '.php';
        WPSiteChecker_UI::maybe_alias();   // family 3.1: Clearyvo_UI for ported Core-style code, only when it clashes with nothing
        // English only: the newest copy's domain list (the loader's function is defined by whichever copy came first).
        remove_filter('override_load_textdomain', 'wpsitechecker_english_only', 10);
        add_filter('override_load_textdomain', [__CLASS__, 'english_only'], 10, 2);
        WPSiteChecker_Family_Menu::init();
        WPSiteChecker_Family_Review::init();   // family 3.4.4: the WordPress.org review request (one checker at a time)
        WPSiteChecker_Family_Abilities::init();   // family 3.8.0: AI assistants (Abilities API, MCP) and the activity log
        WPSiteChecker_Family_Assistant::init();   // family 3.8.1: Ask Clearyvo
        WPSiteChecker_Family_Merged::init();   // family 3.6.4: "Your Clearyvo plugins are now together under Clearyvo Hub" (once)
        add_action('admin_notices', [__CLASS__, 'outdated_notice']);
        add_action('network_admin_notices', [__CLASS__, 'outdated_notice']);
        // Checkers that a separate plugin provides start now (priority 0), the newest copy of each.
        WPSiteChecker_Family_Copies::boot_separate();
        foreach (['admin_menu', 'network_admin_menu'] as $h) {
            add_action($h, [__CLASS__, 'legacy_parent'], 4);
            add_action($h, [__CLASS__, 'menu'], 9);
            add_action($h, [__CLASS__, 'order'], 99);
        }
        add_action('admin_enqueue_scripts', [__CLASS__, 'button_style'], 5);   // before the checkers' own scripts, which depend on wpsitechecker-ui
        // Priority 20: a checker that maps an old address to one of its views (SSL Checker's Renewal Checker tabs,
        // Content Checker's Leftovers) redirects at 10; every other old address is handled here.
        add_action('wp_admin_page_not_found', [__CLASS__, 'legacy_redirect'], 20);   // WordPress 7.2+
        add_action('admin_page_access_denied', [__CLASS__, 'legacy_redirect'], 20);
        add_action('admin_notices', [__CLASS__, 'moved_notice']);
        add_filter('removable_query_args', [__CLASS__, 'removable_args']);
        add_action('rest_api_init', [__CLASS__, 'rest_routes']);
        // "Hide for 30 days" on the Pro box / Pro banner (per user, per checker): AJAX from ui.js, form post without JS.
        add_action('wp_ajax_wpsitechecker_pro_hide', [__CLASS__, 'pro_hide']);
        add_action('admin_post_wpsitechecker_pro_hide', [__CLASS__, 'pro_hide']);
        if (function_exists('wp_register_ability')) {   // WordPress 6.9+
            add_action('wp_abilities_api_categories_init', [__CLASS__, 'ability_category']);
            add_action('wp_abilities_api_init', [__CLASS__, 'abilities']);
        }
    }

    // ---- family 3.0: checker copies ------------------------------------------------------------------------

    /** Start a checker (module id: media, ssl, seo...): the newest registered copy, once. */
    static function boot_copy($id) { return WPSiteChecker_Family_Copies::boot($id); }

    /** Is the checker's code running (any copy)? */
    static function copy_running($id) { return WPSiteChecker_Family_Copies::running($id); }

    /** The running copy of a checker: ['version', 'main', 'in_core', 'legacy'] or null. */
    static function running_copy($id) { return WPSiteChecker_Family_Copies::booted($id); }

    /** Another active plugin provides checker $id and wants it running (decides clean-up on deactivation). */
    static function other_provider_active($id, $own_file = '') { return WPSiteChecker_Family_Copies::other_provider_active($id, $own_file); }

    /** Run $cleanup at shutdown when no other active plugin provides checker $id (bulk-deactivation safe). */
    static function cleanup_later($id, $own_file, $cleanup) { WPSiteChecker_Family_Copies::cleanup_later($id, $own_file, $cleanup); }

    /** Catalog id of a module id, or ''. */
    static function id_of($module) { return self::id_of_module($module); }

    /**
     * "Update X": a separate plugin of family 2.x runs its older copy of a checker although a newer copy is installed.
     * Shown on the Plugins screen, Site health and the checker's own page.
     */
    static function outdated_notice() {
        if (!current_user_can('activate_plugins')) return;
        $screen = function_exists('get_current_screen') ? get_current_screen() : null;
        $page   = isset($_GET['page']) ? sanitize_key(wp_unslash($_GET['page'])) : '';   // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display only.
        $is_plugins = $screen && in_array($screen->id, ['plugins', 'plugins-network'], true);
        $here = $is_plugins || in_array($page, [self::SLUG, 'wp-sitechecker-modules'], true);
        $link = $is_plugins ? '' : ' <a href="' . esc_url(self_admin_url('plugins.php')) . '">' . esc_html__('Plugins', 'clearyvo-media-cleanup') . '</a>';
        // 1. Separate plugins of family 2.x that keep an older copy of a checker to themselves: one notice for all.
        $items = []; $where = '';
        foreach (WPSiteChecker_Family_Copies::outdated() as $mod => $x) {
            $id = self::id_of_module($mod); $c = self::catalog()[$id] ?? ['name' => $mod, 'page' => ''];
            if (!$here && $page !== ($c['page'] ?? '')) continue;
            $name = (string) ($c['plugin'] ?? $c['name']);
            // Family 3.4.3: a separate plugin under an earlier name (Clearyvo Plugin Health → Vulnerability Checker) is named as installed.
            if (empty($x['running']['in_core']) && !empty($x['running']['name'])) $name = preg_replace('/\s+[–-]\s.*$/u', '', (string) $x['running']['name']);
            $renamed = empty($x['running']['in_core']) && empty($x['newer']['in_core']) && !empty($c['folder'])
                && basename((string) $x['running']['dir']) !== $c['folder'] && basename(dirname((string) $x['newer']['main'])) === $c['folder']
                && in_array(basename((string) $x['running']['dir']), (array) ($c['alt'] ?? []), true);
            $items[] = '<li>' . esc_html($renamed
                /* translators: 1: earlier plugin name, 2: its version, 3: new plugin name, 4: its version */
                ? sprintf(__('%1$s %2$s: renamed to %3$s %4$s, which replaces it. Deactivate and delete %1$s.', 'clearyvo-media-cleanup'), $name, $x['running']['version'], (string) ($c['plugin'] ?? $c['name']), $x['newer']['version'])
                /* translators: 1: plugin name, 2: its version, 3: newer version */
                : sprintf(__('%1$s %2$s (newer copy: %3$s)', 'clearyvo-media-cleanup'), $name, $x['running']['version'], $x['newer']['version'])) . '</li>';
            $where = $x['newer']['in_core'] ? (self::core_active() ? trim(self::host()['name'] . ' ' . self::host()['version']) : 'Clearyvo Pro') : preg_replace('/\s+[–-]\s.*$/u', '', (string) get_file_data($x['newer']['main'], ['n' => 'Plugin Name'])['n']);   // 3.4.3: without the " – keywords" part
        }
        if ($items) {
            /* translators: %s: plugin that has the newer copies */
            self::out('<div class="notice notice-warning"><p><strong>' . esc_html(_n('Update this Clearyvo plugin:', 'Update these Clearyvo plugins:', count($items), 'clearyvo-media-cleanup')) . '</strong></p><ul style="list-style:disc;margin-left:20px">' . implode('', $items) . '</ul><p>' . esc_html(sprintf(__('They keep their own older copy of a checker, so the newer copy in %s cannot run. Update them, or deactivate them: settings and results are shared and nothing is lost.', 'clearyvo-media-cleanup'), $where)) . $link . '</p></div>');
        }
        // 2. Site Toolkit before 0.14 next to separate plugins of family 3.0: their newer copies run, but its own notice
        //    calls them "older separate checkers". The Toolkit is the plugin to update.
        if ($here && self::core_active() && version_compare(CVSC_VERSION, '0.14.0', '<')) {
            $newer = 0;
            foreach (WPSiteChecker_Family_Copies::ids() as $mod) { $b = WPSiteChecker_Family_Copies::booted($mod); if ($b && empty($b['legacy']) && empty($b['in_core'])) $newer++; }
            if ($newer) {
                /* translators: %s: installed Site Toolkit version */
                self::out('<div class="notice notice-warning"><p><strong>' . esc_html(sprintf(__('Update Site Toolkit (%s).', 'clearyvo-media-cleanup'), CVSC_VERSION)) . '</strong> ' . esc_html(__('Your separate Clearyvo plugins are newer: they run the newest copy of their checkers. This Site Toolkit version does not know that yet and lists them as "older separate checkers" - ignore that notice, or update Site Toolkit to 0.14.0 or later.', 'clearyvo-media-cleanup')) . $link . '</p></div>');
            }
        }
    }

    // ---- family 3.0: English only ---------------------------------------------------------------------------

    /**
     * Text domains of the family: every catalog folder and earlier folder name, and the planned plugins. A plugin that
     * is not in the newest copy's list can add itself with the filter wpsitechecker_english_only_domains.
     */
    static function english_domains() {
        static $d = null;
        if ($d !== null) return $d;
        $d = ['clearyvo-site-toolkit', 'clearyvo-pro', 'clearyvo-site-toolkit-pro', 'clearyvo-media-cleanup-pro', 'clearyvo-seo-pro', 'clearyvo-image-alt-seo-pro',
            // New tools (Core 0.2.x builds and the family versions).
            'clearyvo-accessibility-checker', 'clearyvo-carbon-checker', 'clearyvo-email-checker', 'clearyvo-omnibus-price-history', 'clearyvo-site-handbook',
            'clearyvo-content-decay-checker', 'clearyvo-embed-checker', 'clearyvo-renewal-checker', 'clearyvo-core', 'clearyvo-module-textdomain',
            // Planned separate plugins of today's Site Toolkit-only checkers (owner decision 2026-11-02: every module gets one).
            'clearyvo-video-checker', 'clearyvo-video-embed-checker', 'clearyvo-font-checker', 'clearyvo-security-checker', 'clearyvo-indexing-checker', 'clearyvo-schema-checker',
            'clearyvo-content-checker', 'clearyvo-translation-checker', 'clearyvo-hosting-checker', 'clearyvo-error-log',
            // Family 3.5: the second hub (WooCommerce checkers); clearyvo-woo-toolkit was its working name.
            'clearyvo-store-toolkit', 'clearyvo-woo-toolkit',
            // Family 3.6: the WooCommerce plugins and their first names (productchecker, feedchecker, clearyvo-woo-pro).
            'clearyvo-product-checker', 'clearyvo-feed-checker', 'clearyvo-store-speed-test-for-woocommerce', 'clearyvo-store-pro', 'productchecker', 'feedchecker', 'clearyvo-woo-pro',
            // Earlier names.
            'sitechecker', 'sitechecker-pro', 'wp-sitechecker', 'wp-sitechecker-pro', 'wpsitechecker', 'wp-woochecker', 'wp-woochecker-free', 'wp-imagesizechecker',
            'wp-seochecker-free', 'wp-seochecker-pro', 'image-alt-seo-checker', 'wp-image-alt-seo-checker', 'clearyvo-image-alt-seo'];
        foreach (self::catalog() as $c) {
            foreach ((array) ($c['merged'] ?? []) as $m) if (is_string($m)) $d[] = $m;
            if (!empty($c['folder'])) $d[] = (string) $c['folder'];
            foreach ((array) ($c['alt'] ?? []) as $a) if (is_string($a)) $d[] = $a;
        }
        $d = array_values(array_unique(array_filter((array) apply_filters('wpsitechecker_english_only_domains', $d), 'is_string')));
        return $d;
    }

    /** override_load_textdomain: the family's interface is English only (return false from wpsitechecker_english_only to allow translations). */
    static function english_only($override, $domain) {
        return (is_string($domain) && in_array($domain, self::english_domains(), true) && apply_filters('wpsitechecker_english_only', true)) ? true : $override;
    }

    // ---- Abilities API (WordPress 6.9+): read-only, for AI assistants (MCP Adapter) and automation ------------

    /** One category for every Clearyvo checker; each checker registers its own abilities in it. */
    static function ability_category() {
        if (!function_exists('wp_register_ability_category')) return;   // WordPress 6.9+ (also tells Plugin Check the call is guarded)
        if (function_exists('wp_has_ability_category') && wp_has_ability_category('clearyvo')) return;
        wp_register_ability_category('clearyvo', [
            'label'       => 'Clearyvo Site Toolkit',
            'description' => 'Read-only site audits by the Clearyvo checkers: media, SEO, links, database, speed and more.',
        ]);
    }

    static function abilities() {
        if (function_exists('wp_has_ability') && wp_has_ability('clearyvo/site-health')) return;
        $int_or_null = ['type' => ['integer', 'null']];
        wp_register_ability('clearyvo/site-health', [
            'label'       => 'Clearyvo: site health',
            'description' => 'The Clearyvo Site health score (0-100) and one row per Clearyvo checker: whether it is active, its own score, '
                . 'its headline finding, what to do next and when it last checked the site; plus pending updates and HTTPS. '
                . 'Use it first for a site overview, then the checker-specific clearyvo/* abilities for details. Read-only.',
            'category'    => 'clearyvo',
            'input_schema'  => ['type' => 'object', 'properties' => ['issue_limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 200, 'default' => 25]], 'additionalProperties' => false, 'default' => []],
            'output_schema' => [
                'type' => 'object',
                'properties' => [
                    'site'    => ['type' => 'string'],
                    'score'   => $int_or_null,
                    'checked' => ['type' => 'integer'],
                    'rows'    => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => [
                        'id' => ['type' => 'string'], 'name' => ['type' => 'string'], 'state' => ['type' => 'string'],
                        'score' => $int_or_null, 'headline' => ['type' => 'string'], 'todo' => ['type' => 'string'],
                        'checked' => ['type' => ['string', 'null']], 'url' => ['type' => 'string'],
                    ]]],
                    'not_installed' => ['type' => 'array', 'items' => ['type' => 'string']],
                    'updates' => ['type' => 'object'],
                    'https'   => ['type' => 'boolean'],
                    'admin'   => ['type' => 'string'],
                    'issues'  => ['type' => 'array', 'items' => ['type' => 'object']],
                    'totals'  => ['type' => 'object'],
                ],
            ],
            'permission_callback' => function () { return current_user_can('manage_options'); },
            'execute_callback'    => [__CLASS__, 'ability_site_health'],
            'meta' => [
                'annotations'  => ['readonly' => true, 'destructive' => false, 'idempotent' => true],
                'show_in_rest' => true,
                'mcp'          => ['public' => true],
            ],
        ]);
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
            if ($id === 'sitechecker' && defined('CVSC_HUB_VERSION')) $v = CVSC_HUB_VERSION;
            if ($id === 'storetoolkit' && defined('WPSITECHECKER_STORE_HUB_VERSION')) $v = WPSITECHECKER_STORE_HUB_VERSION;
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
        return rest_ensure_response(self::summary_data());
    }

    /** Data of the Site health dial: used by the REST route and by the clearyvo/site-health ability. */
    static function summary_data($issue_limit = 25) {
        if (!function_exists('get_plugins')) require_once ABSPATH . 'wp-admin/includes/plugin.php';
        $got = self::health_rows(); $cat = self::checkers(); $by = self::plugin_files(); $tools = self::tools();
        $rows = []; $scores = []; $store = [];
        $reporting = [];
        foreach ($cat as $id => $c) {
            if (!WPSiteChecker_Family_Health::requirements_met($id)) continue;
            list($st) = self::state($id, $by);
            $r = $got[$id] ?? [];
            $score = $r['score'] ?? null;
            $in = WPSiteChecker_Family_Health::in_site_score($id, $r);
            $hub = self::hub_of($id);   // family 3.5: 'score' is the Site health dial, 'store' the Store health dial
            // Family 3.6.1: a checker of both hubs counts once in each dial.
            if ($st === 'on' && $score !== null && $in) { if (self::in_hub($id, 'woo')) $store[] = $score; if (self::in_hub($id, 'site')) $scores[] = $score; }
            $u = !empty($r['url']) ? $r['url'] : (!empty($tools[$id]['url']) ? $tools[$id]['url'] : 'admin.php?page=' . $c['page']);
            if ($st === 'on' && isset($got[$id]) && self::in_hub($id, 'site')) $reporting[$id] = $r + ['admin_url' => admin_url($u)];
            $rows[] = [
                'id'       => $id,
                'name'     => (string) $c['name'],
                'group'    => (string) $c['group'],
                'hub'      => $hub,
                'hubs'     => self::hubs_of($id),                 // family 3.6.1 (additive): every hub that lists it
                'state'    => $st,                              // on | off | installed | missing
                'reports'  => isset($got[$id]),
                'score'    => $score,
                'headline' => wp_strip_all_tags((string) ($r['headline'] ?? '')),
                'todo'     => wp_strip_all_tags((string) ($r['todo'] ?? '')),
                'checked'  => !empty($r['ts']) ? gmdate('c', (int) $r['ts']) : null,
                'url'      => $st === 'on' ? admin_url($u) : '',
                'pro'      => !empty($c['pro']) && is_array($c['pro']) ? array_values($c['pro']) : [],
                'site_score' => $in,
            ];
        }
        $issues = WPSiteChecker_Family_Health::issues($reporting, $issue_limit);
        if (!function_exists('wp_get_update_data')) require_once ABSPATH . 'wp-admin/includes/update.php';
        $upd = function_exists('wp_get_update_data') ? wp_get_update_data() : ['counts' => []];
        $groups = []; foreach (self::groups() as $g => $n) $groups[] = ['id' => $g, 'name' => $n, 'hub' => self::hub_of_group($g)];
        return [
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
            'issues'  => $issues,                                                   // family 3.0 (additive)
            'totals'  => WPSiteChecker_Family_Health::totals($reporting, $issues),
            // Family 3.5 (additive): the Store health dial of the WooCommerce checkers (Store Toolkit).
            'store'   => ['score' => $store ? (int) round(array_sum($store) / count($store)) : null, 'checked' => count($store), 'admin' => admin_url('admin.php?page=' . self::STORE_SLUG)],
        ];
    }

    /** The Site health data, shortened for an AI assistant: rows of the installed checkers only, the rest by name. */
    static function ability_site_health($input = []) {
        $limit = is_array($input) && isset($input['issue_limit']) && is_numeric($input['issue_limit']) ? max(1, min(200, (int) $input['issue_limit'])) : 25;
        $d = self::summary_data($limit);
        $rows = []; $missing = [];
        foreach ($d['rows'] as $r) {
            if ($r['state'] === 'missing') { $missing[] = $r['name']; continue; }
            unset($r['group'], $r['reports'], $r['pro']);
            $rows[] = $r;
        }
        return [
            'site' => $d['site'], 'score' => $d['score'], 'checked' => $d['checked'], 'rows' => $rows,
            'not_installed' => $missing, 'updates' => $d['updates'], 'https' => $d['https'], 'admin' => $d['admin'],
            'issues' => $d['issues'], 'totals' => $d['totals'],
        ];
    }

    /** The family's stylesheet and script, on the screens of the family only (every slug has "checker" in it). */
    static function button_style() {
        $page = isset($_GET['page']) ? sanitize_key(wp_unslash($_GET['page'])) : '';   // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- only picks the stylesheet.
        if ($page === '' || (strpos($page, 'checker') === false && WPSiteChecker_Family_Menu::group_of_page($page) === '' && !in_array($page, self::pages(), true))) return;
        wp_enqueue_style('wpsitechecker-family', plugins_url('assets/family.css', __FILE__), [], self::VERSION);
        wp_enqueue_script('wpsitechecker-family', plugins_url('assets/family.js', __FILE__), [], self::VERSION, true);
        WPSiteChecker_UI::enqueue();   // family 3.1: the UI kit, on every family page
    }

    static function shop_url() {
        $u = (string) apply_filters('wpsitechecker_shop_url', defined('WPSITECHECKER_SHOP_URL') ? WPSITECHECKER_SHOP_URL : '');
        return $u !== '' ? $u : self::SITE . 'pro/';
    }

    static function site_url($path = '') { return self::SITE . ltrim((string) $path, '/'); }

    /** Tools that run: [id => ['url', 'version', ...]]. Garbage from the filter (non-array entries, odd keys) is dropped. */
    static function tools() {
        $out = [];
        foreach ((array) apply_filters('wpsitechecker_tools', []) as $id => $t) {
            if (!is_string($id) || $id === '' || !is_array($t)) continue;
            foreach (['url', 'version', 'edition', 'name', 'menu', 'cap'] as $k) if (isset($t[$k]) && !is_scalar($t[$k])) unset($t[$k]);
            $out[$id] = $t;
        }
        // Family 3.4: a checker whose code runs (copies registry) is a tool even when it never added itself to the filter
        // (Speed Audit and Plugin Health did not; Site Toolkit up to 0.17 added every module it loaded, which hid that).
        if (class_exists('WPSiteChecker_Family_Copies', false)) {
            foreach (self::catalog() as $id => $c) {
                if (isset($out[$id]) || empty($c['module']) || !empty($c['retired']) || !WPSiteChecker_Family_Copies::running($c['module'])) continue;
                $b = WPSiteChecker_Family_Copies::booted($c['module']);
                $out[$id] = ['url' => 'admin.php?page=' . $c['page'], 'version' => (string) ($b['version'] ?? '')];
            }
        }
        return $out;
    }

    /** Paid add-ons: [slug => ['name', 'file', 'version', 'entitlement']], garbage dropped. */
    static function products() {
        $out = [];
        foreach ((array) apply_filters('wpsitechecker_products', []) as $slug => $p) {
            if (!is_string($slug) || $slug === '' || !is_array($p)) continue;
            foreach (['name', 'file', 'version', 'entitlement'] as $k) $p[$k] = isset($p[$k]) && is_scalar($p[$k]) ? (string) $p[$k] : '';
            $out[$slug] = $p;
        }
        return $out;
    }

    /** Tools that have their own screen (a Pro add-on that lives inside another tool is 'hidden'). */
    static function visible_tools($hub = null) {
        return array_filter(self::tools(), function ($t, $id) use ($hub) { return empty($t['hidden']) && ($hub === null || self::in_hub($id, $hub)); }, ARRAY_FILTER_USE_BOTH);
    }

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
            if (!class_exists('WP_Filesystem_Direct', false)) {
                require_once ABSPATH . 'wp-admin/includes/class-wp-filesystem-base.php';
                require_once ABSPATH . 'wp-admin/includes/class-wp-filesystem-direct.php';
            }
            // WP_Filesystem() normally defines these; the direct class uses them when no mode is given.
            if (!defined('FS_CHMOD_DIR')) define('FS_CHMOD_DIR', (fileperms(ABSPATH) & 0777) | 0755);
            if (!defined('FS_CHMOD_FILE')) define('FS_CHMOD_FILE', (fileperms(ABSPATH . 'index.php') & 0777) | 0644);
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
        $svg = $common + ['xmlns' => true, 'viewbox' => true, 'width' => true, 'height' => true, 'fill' => true, 'stroke' => true, 'stroke-width' => true, 'stroke-linecap' => true, 'stroke-linejoin' => true, 'stroke-dasharray' => true, 'stroke-dashoffset' => true, 'opacity' => true, 'fill-opacity' => true, 'transform' => true, 'd' => true, 'cx' => true, 'cy' => true, 'r' => true, 'rx' => true, 'ry' => true, 'x' => true, 'y' => true, 'x1' => true, 'y1' => true, 'x2' => true, 'y2' => true, 'offset' => true, 'stop-color' => true, 'stop-opacity' => true, 'gradientunits' => true, 'gradienttransform' => true, 'text-anchor' => true, 'font-size' => true, 'font-weight' => true, 'font-family' => true, 'dominant-baseline' => true, 'points' => true, 'preserveaspectratio' => true, 'focusable' => true, 'filter' => true, 'in' => true, 'in2' => true, 'result' => true, 'stddeviation' => true, 'mode' => true, 'filterunits' => true];
        $a = wp_kses_allowed_html('post');
        foreach (['form' => $common + ['action' => true, 'method' => true, 'enctype' => true, 'target' => true], 'input' => $field, 'select' => $field, 'option' => $field, 'optgroup' => $field + ['label' => true], 'textarea' => $field, 'button' => $field, 'label' => $common + ['for' => true], 'progress' => $common + ['value' => true, 'max' => true], 'details' => $common + ['open' => true], 'summary' => $common] as $t => $at) $a[$t] = $at + ($a[$t] ?? []);
        foreach (['svg', 'g', 'path', 'circle', 'rect', 'ellipse', 'line', 'polyline', 'polygon', 'text', 'tspan', 'defs', 'lineargradient', 'radialgradient', 'stop', 'title', 'use', 'filter', 'fegaussianblur', 'femerge', 'femergenode', 'feblend', 'feoffset'] as $t) $a[$t] = $svg + ($a[$t] ?? []);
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

    /** Family 3.4: the Site Toolkit hub (1.0+: menu, Site health, Modules and one-click install; no checker code) is running. */
    static function hub_active() { return defined('CVSC_HUB_VERSION'); }

    // ---- family 3.5: more than one hub ----------------------------------------------------------------------

    /** Top-level menu slug of the Store Toolkit hub (WooCommerce checkers) and of its Store health page. */
    const STORE_SLUG = 'clearyvo-store-toolkit';

    /** Family 3.5: the Store Toolkit hub (WooCommerce checkers: menu, Store health, Checkers, installer) is running. */
    static function store_hub_active() { return defined('WPSITECHECKER_STORE_HUB_VERSION'); }

    /**
     * Family 3.5: the hubs. Each has a top-level menu (slug = its score page), a checkers/installer screen of its hub
     * plugin ('modules'), a catalog entry ('id'), a menu label, a score label, a menu position, the capability of the
     * menu and whether its hub plugin runs. Every catalog entry belongs to exactly one hub (hub_of()).
     *
     * @return array key => ['slug','modules','id','name','score','position','cap','running','requires']
     */
    static function hubs() {
        $woo = class_exists('WooCommerce', false);
        return [
            // Family 3.6.4: the merged site menu is labelled "Clearyvo Hub" (owner 2026-11-08); the product stays Site Toolkit.
            'site' => ['slug' => self::SLUG, 'modules' => 'wp-sitechecker-modules', 'id' => 'sitechecker', 'name' => 'Clearyvo Hub', 'score' => 'Site health',
                'position' => 80, 'cap' => is_network_admin() ? 'manage_network_options' : 'edit_posts', 'running' => self::hub_active(), 'requires' => []],
            // Right after the WooCommerce menu (55.5). Shop managers see it; without WooCommerce (no manage_woocommerce
            // capability) administrators still reach it and see what is missing.
            'woo'  => ['slug' => self::STORE_SLUG, 'modules' => 'cvst-checkers', 'id' => 'storetoolkit', 'name' => 'Clearyvo Store', 'score' => 'Store health',
                'position' => '55.8', 'cap' => $woo ? 'manage_woocommerce' : 'manage_options', 'running' => self::store_hub_active(), 'requires' => ['woocommerce']],
        ];
    }

    /**
     * Family 3.6.4: the label of a hub's merged top-level menu, its Site health page title, page header and breadcrumb:
     * "Clearyvo Hub" for the site hub (owner 2026-11-08: users who never installed Site Toolkit did not recognise a
     * "Site Toolkit" menu and thought their plugins were gone). The WordPress.org product keeps its name, Clearyvo Site
     * Toolkit (host()['name']). The store hub is labelled "Clearyvo Store" (owner 2026-11-08); the product stays Clearyvo Store Toolkit. Slugs and addresses are unchanged.
     *
     * @param string $key Hub key.
     */
    static function hub_label($key = 'site') {
        return $key === 'woo' ? __('Clearyvo Store', 'clearyvo-media-cleanup') : __('Clearyvo Hub', 'clearyvo-media-cleanup');
    }

    /** One hub (unknown keys: the site hub). */
    static function hub($key) { $h = self::hubs(); return $h[$key] ?? $h['site']; }

    /** Is the hub plugin of this hub running (Site Toolkit, Store Toolkit)? */
    static function hub_running($key) { return (bool) self::hub($key)['running']; }

    /** Groups that belong to another hub than the site hub (group => hub key). */
    static function groups_hub() {
        return ['woocommerce' => 'woo', 'woo-products' => 'woo', 'woo-speed' => 'woo', 'woo-cleanup' => 'woo'];
    }

    /** Hub of a group ('' and unknown groups: site). */
    static function hub_of_group($g) { return self::groups_hub()[(string) $g] ?? 'site'; }

    /** Home hub of a catalog entry: its (first) 'hub' key, else its group's hub, else 'site' (also for ids outside the catalog). */
    static function hub_of($id) {
        $c = self::catalog()[$id] ?? null;
        if (!is_array($c)) return 'site';
        foreach ((array) ($c['hub'] ?? []) as $h) if (is_string($h) && isset(self::hubs()[$h])) return $h;
        return self::hub_of_group($c['group'] ?? '');
    }

    /**
     * Family 3.6.1: every hub that lists a catalog entry, home hub first. A further hub only while its requirements
     * are met (Load Manager is listed in Store Toolkit only with WooCommerce).
     *
     * @return string[]
     */
    static function hubs_of($id) {
        $home = self::hub_of($id);
        $out = [$home];
        $c = self::catalog()[$id] ?? null;
        if (is_array($c) && is_array($c['hub'] ?? null)) {
            foreach ($c['hub'] as $h) if (is_string($h) && $h !== $home && isset(self::hubs()[$h]) && !in_array($h, $out, true) && self::hub_ready($h)) $out[] = $h;
        }
        return $out;
    }

    /** Family 3.6.1: is a catalog entry listed in this hub (its home hub, or a further hub of a 'hub' list)? */
    static function in_hub($id, $hub) { return in_array((string) $hub, self::hubs_of($id), true); }

    /** Family 3.6.1: listed in more than one hub right now? */
    static function multi_hub($id) { return count(self::hubs_of($id)) > 1; }

    /** Family 3.6.1: group of a catalog entry in a hub's view ('hub_group' for a further hub, else 'group'). */
    static function group_in($id, $hub) {
        $c = self::catalog()[$id] ?? [];
        $g = $c['hub_group'][$hub] ?? null;
        return is_string($g) && $g !== '' && self::hub_of($id) !== $hub ? $g : (string) ($c['group'] ?? '');
    }

    /** Family 3.6.1: order of a catalog entry in a hub's view ('hub_order' for a further hub, else 'order'). */
    static function order_in($id, $hub) {
        $c = self::catalog()[$id] ?? [];
        $o = $c['hub_order'][$hub] ?? null;
        return is_numeric($o) && self::hub_of($id) !== $hub ? (int) $o : (int) ($c['order'] ?? 900);
    }

    /**
     * Family 3.6.1: the hub whose menu holds the page of a catalog entry. Entries of one hub: that hub. An entry of
     * several hubs: the first of them whose hub plugin runs, else the first whose menu is shown (home hub first), else
     * its home hub (the page is then the plugin's own top-level menu). The other shown hub menus link to it.
     */
    static function page_hub($id) {
        $hubs = self::hubs_of($id);
        if (count($hubs) < 2) return $hubs[0];
        // A bundle with modules (Site Toolkit 0.x, Clearyvo Pro) hosts the Site Toolkit menu like the hub plugin does.
        foreach ($hubs as $h) if ($h === 'site' ? (self::hub_active() || self::core_active()) : self::hub_running($h)) return $h;
        foreach ($hubs as $h) if (self::show($h)) return $h;
        return $hubs[0];
    }

    /** Hub whose menu holds an admin page slug (the hubs' own pages and the catalog pages), or ''. */
    static function hub_of_page($slug) {
        foreach (self::hubs() as $k => $h) if ($slug === $h['slug'] || $slug === $h['modules']) return $k;
        foreach (self::catalog() as $id => $c) {
            if (!empty($c['retired'])) continue;
            if (($c['page'] ?? '') === $slug || in_array($slug, (array) ($c['legacy_pages'] ?? []), true)) return self::page_hub($id);
        }
        return '';
    }

    /** Groups of one hub, in order. */
    static function hub_groups($hub) {
        $out = [];
        foreach (self::groups() as $g => $n) if (self::hub_of_group($g) === $hub) $out[$g] = $n;
        return $out;
    }

    /**
     * Checkers of one hub (checkers(): no add-ons, no retired entries), in that hub's order. Family 3.6.1: an entry of
     * several hubs is in each of them once, with 'group' and 'order' as that hub shows them (group_in(), order_in()).
     */
    static function hub_checkers($hub) {
        $out = [];
        foreach (self::checkers() as $id => $c) {
            if (!self::in_hub($id, $hub)) continue;
            $c['group'] = self::group_in($id, $hub);
            $c['order'] = self::order_in($id, $hub);
            $out[$id] = $c;
        }
        uasort($out, function ($a, $b) { return $a['order'] <=> $b['order']; });
        return $out;
    }

    /** Are the requirements of a hub met (the Store Toolkit needs WooCommerce)? */
    static function hub_ready($hub) {
        foreach ((array) self::hub($hub)['requires'] as $r) if ($r === 'woocommerce' && !class_exists('WooCommerce', false)) return false;
        return true;
    }

    /** A bundle with checker modules runs (Site Toolkit up to 0.17, or a provider built from the bundle runtime such as Clearyvo Pro). */
    static function bundle_active() { return self::core_active(); }

    /**
     * Family 3.4: providers – plugins that ship the code AND the data of several checkers (Clearyvo Pro, a bundle built
     * with build.sh assemble_modules). Stable contract v1, registration through a global when the plugin file is included:
     *
     *   $GLOBALS['wpsitechecker_providers']['clearyvo-pro'] = array(
     *       'name'       => 'Clearyvo Pro',
     *       'file'       => __FILE__,                       // main plugin file
     *       'version'    => '1.0.0',
     *       'modules'    => array( 'media', 'ssl', ... ),   // module ids it ships (catalog 'module' values)
     *       'manage_url' => 'admin.php?page=...',           // optional: where its checkers are switched on/off
     *       'is_on'      => callable( $module ) : bool,     // optional: the checker is switched on in the provider
     *       'set'        => callable( $module, $on ) : bool, // optional: switch it (the hub's Modules screen offers Turn on/off)
     *   );
     *
     * Returns the entries of ACTIVE plugins only (an inactive plugin's file is never included), sanitised.
     *
     * @return array key => ['name','file','version','modules'=>string[],'manage_url','is_on'|null,'set'|null]
     */
    static function providers() {
        $out = [];
        $all = isset($GLOBALS['wpsitechecker_providers']) && is_array($GLOBALS['wpsitechecker_providers']) ? $GLOBALS['wpsitechecker_providers'] : [];
        foreach ($all as $key => $p) {
            if (!is_string($key) || $key === '' || !is_array($p) || empty($p['file']) || !is_string($p['file'])) continue;
            $mods = [];
            foreach ((array) ($p['modules'] ?? []) as $m) if (is_string($m) && $m !== '') $mods[] = sanitize_key($m);
            $out[$key] = [
                'name'       => is_scalar($p['name'] ?? null) ? (string) $p['name'] : $key,
                'file'       => $p['file'],
                'version'    => is_scalar($p['version'] ?? null) ? (string) $p['version'] : '',
                'modules'    => array_values(array_unique($mods)),
                'manage_url' => is_string($p['manage_url'] ?? null) ? $p['manage_url'] : '',
                'is_on'      => isset($p['is_on']) && is_callable($p['is_on']) ? $p['is_on'] : null,
                'set'        => isset($p['set']) && is_callable($p['set']) ? $p['set'] : null,
            ];
        }
        return $out;
    }

    /**
     * Family 3.4: the product that hosts the Site Toolkit menu, for display and contract checks. Filter wpsitechecker_host
     * (Clearyvo Pro in host mode returns its own name and version). Keys: name, version (display), api (host contract
     * level: the Site Toolkit version whose behaviour it provides, e.g. '0.17.0' for a bundle, '1.0.0' for the hub), kind
     * (hub | bundle | ''). Use api, not CVSC_VERSION, for version checks in new code.
     *
     * @return array{name:string, version:string, api:string, kind:string}
     */
    static function host() {
        $h = ['name' => '', 'version' => '', 'api' => '', 'kind' => ''];
        if (self::hub_active()) $h = ['name' => 'Site Toolkit', 'version' => (string) CVSC_HUB_VERSION, 'api' => (string) CVSC_HUB_VERSION, 'kind' => 'hub'];
        elseif (self::core_active()) $h = ['name' => 'Site Toolkit', 'version' => (string) CVSC_VERSION, 'api' => (string) CVSC_VERSION, 'kind' => 'bundle'];
        $f = apply_filters('wpsitechecker_host', $h);
        if (is_array($f)) foreach ($h as $k => $v) if (isset($f[$k]) && is_scalar($f[$k])) $h[$k] = (string) $f[$k];
        return $h;
    }

    /**
     * Family 3.4: admin pages that get the family styles and the UI kit: the hub's pages, every catalog page and old
     * address, plus what products add through the filter wpsitechecker_pages (e.g. Clearyvo Pro's own screen).
     *
     * @return string[]
     */
    static function pages() {
        $p = [self::SLUG, 'wp-sitechecker-modules', 'cvsc-hub-modules', self::STORE_SLUG, 'cvst-checkers'];
        foreach (self::catalog() as $c) {
            if (!empty($c['page'])) $p[] = (string) $c['page'];
            foreach ((array) ($c['legacy_pages'] ?? []) as $l) if (is_string($l)) $p[] = $l;
        }
        return array_values(array_unique(array_filter((array) apply_filters('wpsitechecker_pages', $p), 'is_string')));
    }

    /**
     * Family 3.4: send a Pro email of a checker (alerts, reminders, summaries) through one place, so Clearyvo Pro can log
     * it without capturing wp_mail: fires do_action('wpsitechecker_pro_mail', $source, $to, $subject, $sent, $message).
     *
     * @param string          $source  Catalog id of the checker (ssl, video...) and optionally a kind: 'ssl/reminder'.
     * @param string|string[] $to      Recipients.
     * @param string          $subject Subject.
     * @param string          $message Body.
     * @param string|string[] $headers Headers.
     * @return bool Sent.
     */
    static function pro_mail($source, $to, $subject, $message, $headers = '') {
        $sent = (bool) wp_mail($to, $subject, $message, $headers);
        do_action('wpsitechecker_pro_mail', (string) $source, $to, (string) $subject, $sent, (string) $message);
        return $sent;
    }

    /** Key of the first active provider that ships checker module $module, or ''. */
    static function provider_of($module) {
        foreach (self::providers() as $key => $p) if (in_array($module, $p['modules'], true)) return $key;
        return '';
    }

    /** Clearyvo Pro (a separate plugin) is running: it adds its own features to the checkers. */
    static function pro_active() { return defined('SCPRO_VERSION') || isset(self::products()['clearyvo-pro']) || isset(self::products()['sitechecker-pro']) || isset(self::products()['wp-sitechecker-pro']); }

    /** The Pro features of this checker are on (Clearyvo Pro, or the Pro package of this checker). */
    static function pro_for($id) { return (bool) apply_filters('wpsitechecker_pro_for', self::pro_active(), $id); }

    /** Clearyvo Pro itself is running (not only the Pro add-on of one checker). */
    static function pro_full() { return (bool) apply_filters('wpsitechecker_pro_full', self::pro_active()); }

    /**
     * Checkers whose Pro add-on Clearyvo Pro includes (family 3.6.3, owner decision 2026-11-07: Clearyvo Pro 2.1.0+
     * includes Media Cleanup Pro and Clearyvo SEO Pro; Clearyvo Store Pro is not included).
     */
    static function pro_included($id) { return in_array((string) $id, ['mediachecker', 'seochecker', 'linkchecker', 'indexing'], true); }

    /**
     * The Pro package of a checker that is also sold on its own (id => name). Family 3.7.0 (owner decision 2026-11-10):
     * Clearyvo Site Backup Pro, Clearyvo Load Manager Pro and Clearyvo Broken Links Pro; Indexing Checker's Pro features
     * come with Clearyvo SEO Pro. All of them are included in Clearyvo Pro 2.2.0+ (pro_included()).
     */
    static function pro_solo($id) {
        $m = ['mediachecker' => 'Media Cleanup Pro', 'seochecker' => 'Clearyvo SEO Pro', 'storespeed' => 'Clearyvo Store Pro',
            'loadmanager' => 'Clearyvo Site Speed Pro', 'pagecache' => 'Clearyvo Site Speed Pro', 'objectcache' => 'Clearyvo Site Speed Pro', 'speedchecker' => 'Clearyvo Site Speed Pro', 'linkchecker' => 'Clearyvo Broken Links Pro', 'indexing' => 'Clearyvo SEO Pro', 'spell' => 'Clearyvo Spell Checker Pro'];
        return $m[$id] ?? '';
    }

    /** Family 3.7.0: the first Clearyvo Pro version that includes the checker's Pro add-on ('' none). */
    static function pro_included_since($id) { return in_array((string) $id, ['mediachecker', 'seochecker'], true) ? '2.1' : (self::pro_included($id) ? '2.2' : ''); }

    /**
     * The Pro product to name for a checker's Pro features: its own Pro add-on where one exists (Media Cleanup Pro,
     * Clearyvo SEO Pro, Clearyvo Store Pro: the cheaper product that has them; the texts add "or Clearyvo Pro" where
     * Clearyvo Pro includes it, see pro_included()), else Clearyvo Pro. Inside a Site Toolkit 0.x bundle (no Clearyvo
     * Pro 2.x) it stays Clearyvo Pro, as before.
     */
    static function pro_offer($id) {
        $solo = self::pro_solo($id);
        if ($solo === '' || (self::core_active() && !defined('CVPRO_VERSION'))) return 'Clearyvo Pro';
        return $solo;
    }

    /** User meta of "Hide for 30 days": [checker id => time until which its Pro box and Pro banner stay hidden]. */
    const PRO_HIDE_META = 'wpsitechecker_pro_hidden';
    const PRO_HIDE_DAYS = 30;

    /** Capability needed to hide a checker's Pro box: the one of its page (catalog 'cap', default manage_options). */
    private static function pro_hide_cap($id) {
        if ($id === 'storehub') return 'manage_woocommerce';   // Store health (family 3.6)
        $c = self::catalog()[$id] ?? null;
        return is_array($c) && !empty($c['cap']) && is_string($c['cap']) ? $c['cap'] : 'manage_options';
    }

    /** The current user hid the Pro box / Pro banner of this checker ('hub': Site health's) less than 30 days ago. */
    static function pro_hidden($id) {
        $uid = get_current_user_id();
        if (!$uid) return false;
        $m = get_user_meta($uid, self::PRO_HIDE_META, true);
        return is_array($m) && isset($m[$id]) && (int) $m[$id] > time();
    }

    /** Ids whose Pro box can be hidden: catalog ids with Pro bullets, and 'hub' (Site health). */
    private static function pro_hide_ok($id) {
        if ($id === 'hub' || $id === 'storehub') return true;   // Site health's and (family 3.6) Store health's Pro box
        $c = self::catalog()[$id] ?? null;
        return is_array($c) && !empty($c['pro']);
    }

    /**
     * The "Hide for 30 days" control of a Pro info box: a one-button form (admin-post without JavaScript; ui.js sends it
     * by AJAX and replaces the box with a short status line). Escaped HTML.
     */
    static function pro_hide_html($id, $what = '') {
        if (!self::pro_hide_ok($id) || !get_current_user_id() || !current_user_can(self::pro_hide_cap($id))) return '';
        $back = isset($_SERVER['REQUEST_URI']) ? esc_url_raw(wp_unslash($_SERVER['REQUEST_URI'])) : '';
        $sr = $what !== '' ? '<span class="screen-reader-text">: ' . esc_html($what) . '</span>' : '';
        return '<form class="wpsc-pro-hide" method="post" action="' . esc_url(admin_url('admin-post.php')) . '" data-cvf-pro-hide="' . esc_attr($id) . '" data-done="' . esc_attr__('Hidden for 30 days. It comes back after that.', 'clearyvo-media-cleanup') . '">'
            . '<input type="hidden" name="action" value="wpsitechecker_pro_hide"><input type="hidden" name="id" value="' . esc_attr($id) . '">'
            . '<input type="hidden" name="_wpnonce" value="' . esc_attr(wp_create_nonce('wpsitechecker_pro_hide')) . '"><input type="hidden" name="back" value="' . esc_attr($back) . '">'
            . '<button type="submit" class="button-link">' . esc_html__('Hide for 30 days', 'clearyvo-media-cleanup') . $sr . '</button></form>';
    }

    /** AJAX / admin-post: hide the Pro box and Pro banner of one checker for the current user, for 30 days. */
    static function pro_hide() {
        $ajax = wp_doing_ajax();
        // Nonce and capability first, before any request data is read.
        if (!check_ajax_referer('wpsitechecker_pro_hide', '_wpnonce', false)) {
            if ($ajax) wp_send_json_error(['message' => __('Your session has expired. Please reload the page and try again.', 'clearyvo-media-cleanup')], 403);
            wp_die(esc_html__('Your session has expired. Please reload the page and try again.', 'clearyvo-media-cleanup'), 403);
        }
        if (!current_user_can('read')) {
            if ($ajax) wp_send_json_error(['message' => __('Not allowed.', 'clearyvo-media-cleanup')], 403);
            wp_die(esc_html__('Not allowed.', 'clearyvo-media-cleanup'), 403);
        }
        $id = isset($_POST['id']) ? sanitize_key(wp_unslash($_POST['id'])) : '';
        if (!self::pro_hide_ok($id) || !current_user_can(self::pro_hide_cap($id))) {
            if ($ajax) wp_send_json_error(['message' => __('Not allowed.', 'clearyvo-media-cleanup')], 403);
            wp_die(esc_html__('Not allowed.', 'clearyvo-media-cleanup'), 403);
        }
        $uid = get_current_user_id();
        $m = get_user_meta($uid, self::PRO_HIDE_META, true);
        $m = is_array($m) ? $m : [];
        foreach ($m as $k => $until) if ((int) $until <= time()) unset($m[$k]);   // forget expired entries
        $m[$id] = time() + self::PRO_HIDE_DAYS * DAY_IN_SECONDS;
        update_user_meta($uid, self::PRO_HIDE_META, $m);
        if ($ajax) wp_send_json_success(['until' => $m[$id]]);
        $back = isset($_POST['back']) ? esc_url_raw(wp_unslash($_POST['back'])) : '';
        wp_safe_redirect($back !== '' ? $back : admin_url());
        exit;
    }

    /**
     * The hub menu is shown with Site Toolkit (the hub, or a bundle with modules), with two or more separate checkers, or
     * when a Pro add-on needs its license. Family 3.5: per hub – the Store Toolkit menu with the Store Toolkit plugin or
     * with two or more separate WooCommerce checkers; checkers of one hub never count for the other.
     */
    static function show($hub = 'site') {
        // Family 3.6.1: Clearyvo Store Pro (it ships Load Manager) shows the Store Toolkit menu, never the Site Toolkit one.
        if ($hub === 'woo') return self::store_hub_active() || count(self::visible_tools('woo')) >= 2 || self::store_pro_active();
        return self::core_active() || self::hub_active() || count(self::visible_tools('site')) >= 2 || (bool) self::site_products();
    }

    /** Family 3.6.1: the paid add-ons of the Site Toolkit hub (products() without those of another hub, e.g. Clearyvo Store Pro). */
    static function site_products() {
        $out = [];
        foreach (self::products() as $slug => $p) {
            $id = '';
            foreach (self::catalog() as $cid => $c) if (($c['folder'] ?? '') === $slug || in_array($slug, (array) ($c['alt'] ?? []), true)) { $id = $cid; break; }
            if ($id === '' || self::hub_of($id) === 'site') $out[$slug] = $p;
        }
        return $out;
    }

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
        $hub = self::page_hub($id);   // family 3.5: the checker's page goes under its own hub's menu (3.6.1: of several, page_hub())
        if (self::show($hub)) return add_submenu_page(self::hub($hub)['slug'], $c['name'], $c['menu'] ?? $c['name'], $cap, $c['page'], $cb);
        $label = !empty($c['plugin']) ? $c['plugin'] : $c['name'];
        // On its own: the plugin's own top-level menu; a WooCommerce checker right after the WooCommerce menu.
        if ($hub !== 'site') $pos = self::hub($hub)['position'];
        return add_menu_page($label, $c['name'], $cap, $c['page'], $cb, self::icon($id), $pos);
    }

    /** Where the license form is. */
    static function license_url() { return (string) apply_filters('wpsitechecker_license_url', admin_url('admin.php?page=' . self::SLUG)); }

    // ---- catalog ----------------------------------------------------------------------------------------

    /** Groups of the dashboard and the website, in order. (Plain strings: the catalog is read before translations load; the interface is English only.) */
    static function groups() {
        return [
            'seo'      => 'SEO and content',
            'media'    => 'Media',
            'speed'    => 'Speed',
            'security' => 'Security and backup',
            'cleanup'  => 'Cleanup',
            'server'   => 'Server and email',
            'privacy'  => 'Privacy and compliance',
            'agency'   => 'Agency',
            // Family 3.5: groups of the Store Toolkit hub (groups_hub()). Only groups with a checker are shown.
            'woocommerce'  => 'Prices and compliance',
            'woo-products' => 'Products and feeds',
            'woo-speed'    => 'Store speed',
            'woo-cleanup'  => 'Store cleanup',
        ];
    }

    /**
     * Every checker, once. Keys are the ids the plugins use.
     *   name   short name (Site Toolkit menu), plugin: name of the separate plugin (flagships only)
     *   page   admin page slug, folder/alt: folder of the separate plugin, module: slug in the Site Toolkit plugin
     *   group, order, color, desc (what the Free version does), pro: what Clearyvo Pro adds (empty: all free)
     *   hub    (family 3.5) 'site' | 'woo'; default: the hub of the group (groups_hub()), else 'site'. A new WooCommerce
     *          checker is one entry in a woo group ('requires' => ['woocommerce']) plus its src/standalone wrapper.
     *          Family 3.6.1: a list (['site', 'woo']) lists the checker in several hubs: the first is its home hub
     *          (hub_of(), 'group', 'order'); 'hub_group' / 'hub_order' give its group and order in the other hubs. It
     *          is shown, counted and scored once in each hub's view; its page lives under one menu (page_hub()) and the
     *          other hub menus get a link to it. A hub other than the first needs that hub's requirements (WooCommerce).
     */
    static function catalog() {
        static $c = null;
        if ($c !== null) return $c;
        $c = [
            // Media
            'mediachecker'   => ['group' => 'media', 'order' => 10, 'color' => '#1FB394', 'name' => 'Media Cleanup', 'plugin' => 'Clearyvo Media Cleanup', 'page' => 'wp-mediachecker', 'folder' => 'clearyvo-media-cleanup', 'alt' => ['mediachecker', 'wp-mediachecker'], 'module' => 'media',
                'desc' => 'Duplicate, unused and oversized images: find them, see the space they take and move them to a restorable quarantine.',
                'pro'  => ['Picture families: every copy of a picture grouped together', 'KEEP suggestion with its reason', 'Everything proposed ticked at once, bulk removal', 'WebP and AVIF copies served at the same address', 'JPEG/PNG compression with verified backups', 'Automatic optimisation of new uploads and of the library in the background', 'Optimisation reports with CSV export']],
            'pdfchecker'     => ['group' => 'media', 'order' => 11, 'color' => '#1FB394', 'name' => 'PDF Cleanup', 'plugin' => 'Clearyvo Media Cleanup', 'page' => 'wp-pdfchecker', 'folder' => 'clearyvo-media-cleanup', 'carrier' => 'clearyvo-media-cleanup', 'alt' => ['clearyvo-pdf-cleanup', 'pdfchecker', 'wp-pdfchecker', 'wp-pdfchecker-free'], 'module' => 'pdf',
                'desc' => 'Every PDF: where it is used, exact duplicates, files nobody links to, and a cleanup that can be undone for 30 days.'],
            'video'          => ['group' => 'media', 'order' => 12, 'color' => '#1FB394', 'name' => 'Video & Embed Checker', 'plugin' => 'Clearyvo Lite Video Embeds', 'page' => 'sitechecker-video', 'folder' => 'clearyvo-lite-video-embeds', 'alt' => ['clearyvo-video-embed-checker'], 'carrier' => 'clearyvo-lite-video-embeds', 'module' => 'video', 'merged' => ['clearyvo-embed-checker'], 'legacy_pages' => ['clearyvo-embed-checker'],
                'desc' => 'Videos and embeds that no longer work: deleted, private or blocked YouTube, Vimeo, TikTok, X, Spotify and map embeds, self-hosted videos that do not play, and pages slowed down by many players.',
                // Family 3.7.7: the weekly email summary is free.
            ],
            // Speed
            'speedchecker'   => ['group' => 'speed', 'order' => 20, 'color' => '#3F74F2', 'name' => 'Speed Audit', 'plugin' => 'Clearyvo Site Speed', 'page' => 'wp-speedchecker', 'folder' => 'clearyvo-site-speed', 'carrier' => 'clearyvo-site-speed', 'alt' => ['clearyvo-speed-audit', 'speedchecker', 'wp-speedchecker'], 'module' => 'speed',
                'desc' => 'Slow pages, the plugins that slow them down, and Core Web Vitals.',
                'pro'  => ['Scheduled scans every day or every week', 'An email when the speed score drops or pages build slower, often after an update']],
            'fonts'          => ['group' => 'speed', 'order' => 21, 'color' => '#3F74F2', 'name' => 'Font Checker', 'page' => 'sitechecker-fonts', 'plugin' => 'Clearyvo Site Speed', 'folder' => 'clearyvo-site-speed', 'alt' => ['clearyvo-font-checker'], 'carrier' => 'clearyvo-site-speed', 'module' => 'fonts',
                'desc' => 'Fonts the pages download: how many, how heavy, formats, font-display and preload.'],
            'admin'          => ['group' => 'speed', 'order' => 22, 'color' => '#3F74F2', 'name' => 'Admin Speed', 'plugin' => 'Clearyvo Site Speed', 'page' => 'sitechecker-admin', 'folder' => 'clearyvo-site-speed', 'alt' => ['clearyvo-admin-speed'], 'carrier' => 'clearyvo-site-speed', 'module' => 'admin',
                'desc' => 'Why the admin is slow: screen load times, plugins loading files everywhere, Heartbeat API control and dashboard widgets.'],
            // Family 3.6.1: in both hubs (owner 2026-11-05) – Site Toolkit "Speed" and Store Toolkit "Store speed" (after
            // Store Speed Test). One plugin, one page; the hub that holds the page: page_hub().
            'pagecache'      => ['group' => 'speed', 'order' => 25, 'color' => '#3F74F2', 'name' => 'Page Cache', 'plugin' => 'Clearyvo Site Speed', 'page' => 'sitechecker-page-cache', 'folder' => 'clearyvo-site-speed', 'carrier' => 'clearyvo-site-speed', 'alt' => ['clearyvo-page-cache', 'clearyvo-site-speed'], 'module' => 'pagecache',
                'desc' => 'Stores finished pages as files and serves them to visitors before WordPress starts; safe for WooCommerce and signed-in users.',
                'pro'  => ['Preload: pages are back in the cache right after it is cleared, and every day', 'Cloudflare cleared together with the page cache', 'A separate cache for phones', 'Page lifetimes per page type and address', 'Delayed analytics, ad and chat scripts, pages loaded ahead on hover, minified HTML, CSS and JavaScript, Heartbeat control']],
            'objectcache'    => ['group' => 'speed', 'order' => 26, 'color' => '#3F74F2', 'name' => 'Object Cache', 'plugin' => 'Clearyvo Site Speed', 'page' => 'sitechecker-object-cache', 'folder' => 'clearyvo-site-speed', 'carrier' => 'clearyvo-site-speed', 'alt' => ['clearyvo-object-cache', 'clearyvo-site-speed'], 'module' => 'objectcache',
                'desc' => 'Keeps database results in Redis between requests, so the admin, the cart and signed-in pages load faster too.'],
            'loadmanager'    => ['group' => 'speed', 'order' => 24, 'hub' => ['site', 'woo'], 'hub_group' => ['woo' => 'woo-speed'], 'hub_order' => ['woo' => 86], 'color' => '#3F74F2', 'name' => 'Load Manager', 'plugin' => 'Clearyvo Site Speed', 'page' => 'sitechecker-load-manager', 'folder' => 'clearyvo-site-speed', 'alt' => ['clearyvo-load-manager'], 'module' => 'loadmanager',
                'desc' => 'Measures what each plugin costs on every page type, unloads plugins where they are not used with rules you test first, verifies the saving and rolls back automatically on errors.',
                // Family 3.7.7: URL pattern rules and store pages are free (Load Manager 0.2.4).
                'pro'  => ['Every suggested rule created in Test Mode with one click', 'A weekly re-profile in the background', 'Email alerts: a rule was turned off after errors, and a plugin made pages slower after an update']],
            // Security and backup
            'carbon'         => ['group' => 'speed', 'order' => 23, 'color' => '#3F74F2', 'name' => 'Carbon Checker', 'plugin' => 'Clearyvo Site Speed', 'page' => 'sitechecker-carbon', 'folder' => 'clearyvo-site-speed', 'alt' => ['clearyvo-carbon-checker'], 'carrier' => 'clearyvo-site-speed', 'module' => 'carbon', 'legacy_pages' => ['clearyvo-carbon-checker'],
                'desc' => 'Page weight and the CO2 each page view causes (Sustainable Web Design model), with the fixes that save the most.'],
            'pluginchecker'  => ['group' => 'security', 'order' => 30, 'color' => '#E8506F', 'name' => 'Vulnerability Checker', 'plugin' => 'Clearyvo Security', 'page' => 'wp-pluginchecker', 'folder' => 'clearyvo-security', 'carrier' => 'clearyvo-security', 'alt' => ['clearyvo-vulnerability-checker', 'clearyvo-plugin-health', 'pluginchecker', 'wp-pluginchecker'], 'module' => 'plugins',   // family 3.4.3: renamed from Clearyvo Plugin Health (clearyvo-plugin-health); id, page, options unchanged
                'desc' => 'Outdated, abandoned, closed and vulnerable plugins and themes, and a Tidy up for fresh-install leftovers.',
                'pro'  => ['Email alert when a new vulnerability affects an installed plugin or theme, or a plugin is closed']],
            'security'       => ['group' => 'security', 'order' => 31, 'color' => '#E8506F', 'name' => 'Security Checker', 'page' => 'sitechecker-security', 'plugin' => 'Clearyvo Security', 'folder' => 'clearyvo-security', 'alt' => ['clearyvo-security-checker'], 'carrier' => 'clearyvo-security', 'module' => 'security',
                'desc' => 'Admin accounts, file editing, exposed files, login and REST settings.'],
            'ssl'            => ['group' => 'security', 'order' => 32, 'color' => '#E8506F', 'name' => 'SSL Checker', 'plugin' => 'Clearyvo SSL & Server Health', 'page' => 'sitechecker-ssl', 'folder' => 'clearyvo-ssl-checker', 'module' => 'ssl', 'merged' => ['clearyvo-renewal-checker'], 'legacy_pages' => ['clearyvo-renewal-checker'],
                'desc' => 'Certificate expiry and trust, HTTPS redirects and mixed content, with fixes for http:// links and insecure resources, plus a renewal list for domains, hosting and licences.',
                'pro'  => ['Email alerts before the certificate expires (30, 14, 7 and 1 days ahead by default), also for your other hosts', 'Email reminders before domain, hosting and licence renewals']],
            // SEO and content
            'seochecker'     => ['group' => 'seo', 'order' => 2, 'color' => '#8D5CF0', 'name' => 'Clearyvo SEO', 'menu' => 'SEO', 'plugin' => 'Clearyvo SEO', 'page' => 'wp-seochecker', 'folder' => 'clearyvo-seo', 'alt' => ['clearyvo-image-alt-seo', 'image-alt-seo-checker', 'wp-image-alt-seo-checker', 'wp-seochecker-free'], 'module' => 'seo',
                'desc' => 'Complete SEO without keyword stuffing: real image ALT texts from page context, titles and descriptions, schema, sitemap, redirects, a full site audit and import from Yoast and Rank Math.',
                'pro'  => ['AI image descriptions with your own Claude or OpenAI key, in the background and on upload', 'Internal link ideas for pages nobody links to', 'Structured data: LocalBusiness and Service', 'Search Console import: keyword conflicts and ideas', 'Image loading fixes: lazy-loaded hero image, missing width and height', 'Scheduled audits by email and a white-label report']],
            'linkchecker'    => ['group' => 'seo', 'order' => 3, 'color' => '#8D5CF0', 'name' => 'Broken Links', 'plugin' => 'Clearyvo Broken Links', 'page' => 'wp-linkchecker', 'folder' => 'clearyvo-broken-links', 'alt' => ['linkchecker', 'wp-linkchecker', 'wp-linkchecker-free'], 'module' => 'links',
                'desc' => 'Broken links, redirects and missing images on every page, menus and footers included, fixed where they are written.',
                'pro'  => ['Weekly email of new broken links', 'For a dead link to another site: the latest archived copy (Internet Archive Wayback Machine) and one-click "Replace with the archived copy"']],
            'spell'          => ['group' => 'seo', 'order' => 7, 'color' => '#8D5CF0', 'name' => 'Spell Checker', 'plugin' => 'Clearyvo Spell Checker', 'page' => 'sitechecker-spell', 'folder' => 'clearyvo-spell-checker', 'module' => 'spell',
                'desc' => 'Spelling mistakes on every post and page, checked in your browser with Hunspell dictionaries (US, UK, Canadian and Australian English) and fixed from the list.',
                'pro'  => ['More languages: German, French, Spanish, Italian, Dutch, Polish, Portuguese, Hungarian and more, also per language on multilingual sites', 'Scheduled checks with an email of new mistakes', 'More places: WooCommerce products, SEO titles and descriptions, image ALT text, menus and widgets', 'Replace a misspelled word everywhere at once']],
            'indexing'       => ['group' => 'seo', 'order' => 4, 'color' => '#8D5CF0', 'name' => 'Indexing Checker', 'page' => 'sitechecker-indexing', 'plugin' => 'Clearyvo SEO', 'folder' => 'clearyvo-seo', 'alt' => ['clearyvo-indexing-checker'], 'carrier' => 'clearyvo-seo', 'module' => 'indexing',
                'desc' => 'Sitemap against the real pages, robots.txt, stray noindex and "Discourage search engines", with one-click fixes you can undo, and IndexNow for Bing, Yandex and others.',
                'pro'  => ['Google index status of every sitemap page from the Search Console URL Inspection API: indexed, crawled or discovered but not indexed, noindex, canonical issues and the last crawl', 'Email alert when pages drop out of Google\'s index']],
            'schema'         => ['group' => 'seo', 'order' => 5, 'color' => '#8D5CF0', 'name' => 'Schema Checker', 'page' => 'sitechecker-schema', 'plugin' => 'Clearyvo SEO', 'folder' => 'clearyvo-seo', 'alt' => ['clearyvo-schema-checker'], 'carrier' => 'clearyvo-seo', 'module' => 'schema',
                'desc' => 'Structured data on the pages: missing required fields and invalid values.'],
            'content'        => ['group' => 'seo', 'order' => 6, 'color' => '#8D5CF0', 'name' => 'Content Checker', 'plugin' => 'Clearyvo SEO', 'page' => 'sitechecker-content', 'folder' => 'clearyvo-seo', 'alt' => ['clearyvo-content-checker'], 'carrier' => 'clearyvo-seo', 'module' => 'content', 'merged' => ['clearyvo-content-decay-checker'], 'legacy_pages' => ['cvcd-content-decay', 'clearyvo-content-decay-checker', 'sitechecker-leftovers'],
                'desc' => 'Which posts to refresh first: a freshness score from outdated years, age, thin text, orphan posts and broken internal links, plus near-duplicates, old drafts and leftover shortcodes, terms and custom fields.',
                // Family 3.7.7: the Search Console import is free (WordPress.org guideline 5: no locked features in a free plugin).
            ],
            'permalinks'     => ['group' => 'seo', 'order' => 8, 'color' => '#8D5CF0', 'name' => 'Permalink Checker', 'plugin' => 'Clearyvo Broken Links', 'page' => 'sitechecker-permalinks', 'folder' => 'clearyvo-broken-links', 'alt' => ['clearyvo-permalink-checker'], 'carrier' => 'clearyvo-broken-links', 'module' => 'permalinks',
                'desc' => 'Permalink settings, outdated rewrite rules, pages that return 404, slug conflicts and server rewrite setup.'],
            'translation'    => ['group' => 'seo', 'order' => 7, 'color' => '#8D5CF0', 'name' => 'Translation Checker', 'page' => 'sitechecker-translation', 'plugin' => 'Clearyvo Spell Checker', 'folder' => 'clearyvo-spell-checker', 'alt' => ['clearyvo-translation-checker'], 'carrier' => 'clearyvo-spell-checker', 'module' => 'translation',
                'desc' => 'Missing and outdated translations with WPML or Polylang.'],
            // Cleanup
            'junkchecker'    => ['group' => 'cleanup', 'order' => 50, 'color' => '#6C7E99', 'name' => 'Database Cleanup', 'plugin' => 'Clearyvo Database Cleanup', 'page' => 'wp-database-junkchecker', 'folder' => 'clearyvo-database-cleanup', 'alt' => ['database-junkchecker', 'wp-database-junkchecker'], 'module' => 'database',
                'desc' => 'Database junk and the plugin that left it: Action Scheduler tables, leftovers, autoload bloat, orphaned data, revisions and transients.'],
            'spacechecker'   => ['group' => 'cleanup', 'order' => 51, 'color' => '#6C7E99', 'name' => 'Disk Space', 'plugin' => 'Clearyvo Media Cleanup', 'page' => 'wp-spacechecker', 'folder' => 'clearyvo-media-cleanup', 'carrier' => 'clearyvo-media-cleanup', 'alt' => ['clearyvo-disk-space', 'spacechecker', 'wp-spacechecker', 'wp-spacechecker-free'], 'module' => 'space',
                'desc' => 'What takes up your hosting space: folders, logs, forgotten archives and thumbnails. Read-only.'],
            // Server
            'hosting'        => ['group' => 'server', 'order' => 60, 'color' => '#6C7E99', 'name' => 'Hosting Checker', 'page' => 'sitechecker-hosting', 'plugin' => 'Clearyvo SSL & Server Health', 'folder' => 'clearyvo-ssl-checker', 'alt' => ['clearyvo-hosting-checker'], 'carrier' => 'clearyvo-ssl-checker', 'module' => 'hosting',
                'desc' => 'PHP version, limits, OPcache and object cache, database server and how well the hosting fits.'],
            'errorlog'       => ['group' => 'server', 'order' => 61, 'color' => '#6C7E99', 'name' => 'Error Log', 'page' => 'sitechecker-errors', 'plugin' => 'Clearyvo SSL & Server Health', 'folder' => 'clearyvo-ssl-checker', 'alt' => ['clearyvo-error-log'], 'carrier' => 'clearyvo-ssl-checker', 'module' => 'errorlog',
                'desc' => 'PHP errors grouped and explained in plain words, with the plugin that causes them.',
                'pro'  => ['Email alert when a new fatal error appears']],
            'cron'           => ['group' => 'server', 'order' => 62, 'color' => '#6C7E99', 'name' => 'Cron Checker', 'plugin' => 'Clearyvo SSL & Server Health', 'page' => 'sitechecker-cron', 'folder' => 'clearyvo-ssl-checker', 'alt' => ['clearyvo-cron-checker'], 'carrier' => 'clearyvo-ssl-checker', 'module' => 'cron',
                'desc' => 'Does WP-Cron run at all? Late, stuck and duplicated events, events of removed plugins, and which plugin runs what.'],
            // Privacy
            'email'          => ['group' => 'server', 'order' => 63, 'color' => '#6C7E99', 'name' => 'Email Checker', 'plugin' => 'Clearyvo SSL & Server Health', 'page' => 'sitechecker-email', 'folder' => 'clearyvo-ssl-checker', 'alt' => ['clearyvo-email-checker'], 'carrier' => 'clearyvo-ssl-checker', 'module' => 'email', 'legacy_pages' => ['clearyvo-email-checker'],
                'desc' => 'Why WordPress and WooCommerce emails do not arrive or land in spam: test email, sending plugin, sender address, SPF, DKIM, DMARC and MX.'],
            'privacychecker' => ['group' => 'privacy', 'order' => 70, 'color' => '#D9468F', 'name' => 'Privacy Audit', 'plugin' => 'Clearyvo Privacy Audit', 'page' => 'wp-privacychecker', 'folder' => 'clearyvo-privacy-audit', 'alt' => ['privacychecker', 'wp-privacychecker'], 'module' => 'privacy',
                'desc' => 'Third parties the pages contact before consent, the cookies they set, Consent Mode and the privacy policy page.'],
            // The Site Toolkit plugin and Clearyvo Pro
            'accessibility'  => ['group' => 'privacy', 'order' => 71, 'color' => '#D9468F', 'name' => 'Accessibility Checker', 'plugin' => 'Clearyvo Accessibility Checker', 'page' => 'sitechecker-accessibility', 'folder' => 'clearyvo-accessibility-checker', 'module' => 'accessibility', 'legacy_pages' => ['clearyvo-accessibility-checker'],
                'desc' => 'Automated WCAG 2.1 AA checks for pages, posts and products, with a score per page, to prepare for the European Accessibility Act.'],
            // WooCommerce: the Store Toolkit hub (family 3.5; groups_hub()). Not in Clearyvo Pro (owner 2026-11-05).
            'omnibus'        => ['group' => 'woocommerce', 'hub' => 'woo', 'order' => 80, 'color' => '#7F54B3', 'name' => 'Omnibus Price History', 'plugin' => 'Clearyvo Omnibus Price History', 'page' => 'sitechecker-omnibus', 'folder' => 'clearyvo-omnibus-price-history', 'module' => 'omnibus', 'legacy_pages' => ['clearyvo-omnibus-price-history'],
                'requires' => ['woocommerce'], 'starts_off' => true, 'cap' => 'manage_woocommerce',   // front-end output: switched on by the owner
                'desc' => 'Logs WooCommerce prices and shows the lowest price of the last 30 days next to sale prices (EU Omnibus Directive), with a discount check.'],
            // Family 3.6: the WooCommerce plugins of the other session (docs/WOO-INTEGRATION.md). Page slugs, options, tables
            // and AJAX actions are the ones of their first releases (productchecker 0.1.0, feedchecker 0.1.0, Store Speed Test 0.3.2).
            'productchecker' => ['group' => 'woo-products', 'hub' => 'woo', 'order' => 82, 'color' => '#7F54B3', 'name' => 'Product Checker', 'plugin' => 'Clearyvo Product Checker', 'page' => 'productchecker', 'folder' => 'clearyvo-product-checker', 'alt' => ['productchecker'], 'module' => 'products',
                'requires' => ['woocommerce'], 'cap' => 'manage_woocommerce',
                'desc' => 'Product problems that stop or hurt sales: missing prices, broken variations, stock conflicts, duplicate SKUs, missing images and shipping data, with why each one matters and how to fix it.'],
            'feedchecker'    => ['group' => 'woo-products', 'hub' => 'woo', 'order' => 83, 'color' => '#7F54B3', 'name' => 'Feed Checker', 'plugin' => 'Clearyvo Feed Checker', 'page' => 'feedchecker', 'folder' => 'clearyvo-feed-checker', 'alt' => ['feedchecker'], 'module' => 'feeds',
                'requires' => ['woocommerce'], 'cap' => 'manage_woocommerce',
                'desc' => 'Why Google Merchant Center and Árukereső reject or hide products: missing required data, invalid GTIN and EAN codes, and feed prices or stock that do not match the shop.'],
            'storespeed'     => ['group' => 'woo-speed', 'hub' => 'woo', 'order' => 85, 'color' => '#7F54B3', 'name' => 'Store Speed Test', 'plugin' => 'Clearyvo Store Speed Test for WooCommerce', 'page' => 'clearyvo-store-speed-test', 'folder' => 'clearyvo-store-speed-test-for-woocommerce', 'module' => 'storespeed',
                'requires' => ['woocommerce'], 'cap' => 'manage_woocommerce',
                'desc' => 'Times the shop, product, cart and checkout pages and the checkout steps, shows which plugin slows the store down, checks WooCommerce database bloat and fixes the safe things with one click you can undo.',
                'pro'  => ['WooCommerce scripts and styles removed from pages that are not shop pages, the password meter only where it is needed', 'Fix all safe items in one go, with one before/after measurement', 'Abandoned checkout drafts and old failed, cancelled and unpaid orders moved to the trash, with undo', 'Action Scheduler history cleanup and a 7-day retention', 'Switches for order attribution, WooCommerce Analytics and admin suggestions', 'Product lookup tables and term counts rebuilt', 'Load Manager included, with store rules: cart, checkout, My account and product category pages, "only load on", payment and shipping plugins protected']],
            // Agency
            'handbook'       => ['group' => 'agency', 'order' => 90, 'color' => '#18213A', 'name' => 'Site Handbook', 'plugin' => 'Clearyvo Site Handbook', 'page' => 'sitechecker-handbook', 'folder' => 'clearyvo-site-handbook', 'module' => 'handbook', 'legacy_pages' => ['clearyvo-site-handbook'],
                'site_score' => false,   // a readiness checklist: shown with its own score, not averaged into the dial
                'desc' => 'A branded client handover handbook of the site — pages, menus, plugins, forms, how-to guides — printable as PDF.'],
            'sitechecker'     => ['group' => '', 'order' => 0, 'color' => '#18213A', 'name' => 'Site Toolkit', 'plugin' => 'Clearyvo Site Toolkit', 'page' => self::SLUG, 'folder' => 'clearyvo-site-toolkit', 'alt' => ['sitechecker', 'wp-sitechecker'], 'logo' => 'hub', 'core' => true,
                'desc' => 'One menu, one Site health score and one-click install of every free Clearyvo site checker.'],
            'storetoolkit'    => ['group' => '', 'hub' => 'woo', 'order' => 0, 'color' => '#7F54B3', 'name' => 'Store Toolkit', 'plugin' => 'Clearyvo Store Toolkit', 'page' => self::STORE_SLUG, 'folder' => 'clearyvo-store-toolkit', 'alt' => ['clearyvo-woo-toolkit'], 'logo' => 'storetoolkit', 'core' => true,
                'requires' => ['woocommerce'],
                'desc' => 'One menu, one Store health score and one-click install of every free Clearyvo checker for WooCommerce.'],
            // Family 3.6: the paid add-on of the store checkers (sold outside WordPress.org; was "Clearyvo Woo Pro", clearyvo-woo-pro).
            'storepro'        => ['group' => '', 'hub' => 'woo', 'order' => 1, 'color' => '#EFA63E', 'name' => 'Clearyvo Store Pro', 'plugin' => 'Clearyvo Store Pro', 'page' => 'clearyvo-store-pro', 'folder' => 'clearyvo-store-pro', 'alt' => ['clearyvo-woo-pro'], 'logo' => 'storepro', 'pro' => true, 'addon' => true,
                'requires' => ['woocommerce'],
                'desc' => 'The Pro features of the store checkers for WooCommerce: checkout monitor, order alerts, product safety (GPSR), merchant listing data, feed fixes, checkout accessibility, WooCommerce database cleanup and an EU VAT (OSS) check, plus one-click speed fixes and Load Manager with store rules. Its own licence; not part of Clearyvo Pro.'],
            'sitechecker-pro' => ['group' => '', 'order' => 1, 'color' => '#EFA63E', 'name' => 'Clearyvo Pro', 'plugin' => 'Clearyvo Pro', 'page' => self::SLUG, 'folder' => 'clearyvo-pro', 'alt' => ['sitechecker-pro', 'wp-sitechecker-pro'], 'pro' => true, 'addon' => true,
                'desc' => 'Every site checker in one plugin, plus email alerts and a weekly site health summary, with Media Cleanup Pro and Clearyvo SEO Pro included, one licence, updates and support. The WooCommerce checkers are free in Store Toolkit.'],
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
            $here = isset($admin_page_hooks[$m[1]]) || (class_exists('WPSiteChecker_Family_Menu', false) && WPSiteChecker_Family_Menu::has_page($m[1]));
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
        if (self::core_active() || self::hub_active()) $ids[] = 'sitechecker';
        if (self::store_hub_active()) $ids[] = 'storetoolkit';
        return array_values(array_unique($ids));
    }

    /** Where to get a tool: the add-on shop, or the tool's page on the family website (filterable). */
    static function get_url($id) {
        $c = self::catalog()[$id] ?? null;
        if (!$c) return '';
        $u = apply_filters('wpsitechecker_get_url', '', $id, $c);
        if ($u) return (string) $u;
        if (!empty($c['pro'])  && !empty($c['addon'])) return self::shop_url();
        if (!empty($c['core'])) return self::site_url($id === 'sitechecker' ? 'sitechecker/' : $id . '/');
        return self::site_url('tools/' . $id . '/');
    }

    /** State of a tool in this install: on | off (module switched off) | installed (plugin inactive) | missing. Also the plugin file. */
    private static function state($id, $by = null) {
        $c = self::catalog()[$id];
        if (in_array($id, self::active_ids(), true)) return ['on', ''];
        if (self::core_active() && !empty($c['module']) && isset(CVSC_Modules::registry()[$c['module']])) return ['off', ''];
        if (!empty($c['module']) && self::provider_of($c['module']) !== '') return ['off', ''];   // family 3.4: shipped by an active provider, switched off there
        $by = $by ?? self::plugin_files();
        $file = $by[$c['folder'] ?? ''] ?? '';
        foreach ((array) ($c['alt'] ?? []) as $alt) if ($file === '' && isset($by[$alt])) $file = $by[$alt];   // earlier folder names ("wp-...", "...-free")
        return [$file ? 'installed' : 'missing', $file];
    }

    /** Button that leads to a tool: Open, Turn on, Activate or Get it. */
    /**
     * Family 3.7.3: the free Clearyvo plugins that are already in the WordPress.org directory. Only these are offered
     * ("Install", "Get it") to a site that does not have them; a checker that is not released yet is not pointed to.
     * Each family version lists the plugins released by then (filter wpsitechecker_wporg_live).
     */
    const WPORG_LIVE = ['clearyvo-media-cleanup', 'clearyvo-seo', 'clearyvo-broken-links', 'clearyvo-translate', 'clearyvo-database-cleanup'];

    /** Is the free plugin of this catalog entry in the WordPress.org directory (or a Pro add-on, sold on the site)? */
    static function available($id) {
        $c = self::catalog()[$id] ?? null;
        if (!$c) return false;
        if (!empty($c['addon']) || !empty($c['pro_only'])) return true;
        $live = (array) apply_filters('wpsitechecker_wporg_live', self::WPORG_LIVE);
        return !empty($c['folder']) && in_array($c['folder'], $live, true);
    }

    private static function goto_button($id, $small = true, $by = null) {
        $c = self::catalog()[$id]; $cls = 'button' . ($small ? ' button-small' : '');
        list($st, $file) = self::state($id, $by);
        if ($st === 'missing' && !self::available($id)) return '';   // 3.7.3: not released yet, nothing to offer
        $tools = self::tools();
        if ($st === 'on') {
            $u = !empty($tools[$id]['url']) ? $tools[$id]['url'] : 'admin.php?page=' . $c['page'];
            return '<a class="' . $cls . '" href="' . esc_url(self::admin_url($u)) . '">' . esc_html__('Open', 'clearyvo-media-cleanup') . '</a>';
        }
        if ($st === 'off' && current_user_can('manage_options')) return '<a class="' . $cls . '" href="' . esc_url(admin_url('admin.php?page=wp-sitechecker-modules#module-' . $c['module'])) . '">' . esc_html__('Turn on', 'clearyvo-media-cleanup') . '</a>';
        if ($st === 'installed' && current_user_can('activate_plugins')) return '<a class="' . $cls . '" href="' . esc_url(wp_nonce_url(admin_url('plugins.php?action=activate&plugin=' . rawurlencode($file)), 'activate-plugin_' . $file)) . '">' . esc_html__('Activate', 'clearyvo-media-cleanup') . '</a>';
        // Family 3.4: with the Site Toolkit hub, "Install" opens its Modules screen at the checker's row (one click there
        // installs it from WordPress.org); nothing is ever installed from a link.
        $hub = self::hub(self::hub_of($id));   // family 3.5: the installer of the checker's own hub
        foreach (self::hubs_of($id) as $hk) { if (self::hub_running($hk)) { $hub = self::hub($hk); break; } }   // 3.6.1: of any hub that lists it
        if ($st === 'missing' && $hub['running'] && empty($c['core']) && !empty($c['folder']) && current_user_can('install_plugins')) return '<a class="' . $cls . '" href="' . esc_url(self::admin_url('admin.php?page=' . $hub['modules'] . '#checker-' . $id)) . '">' . esc_html__('Install', 'clearyvo-media-cleanup') . '</a>';
        if ($st === 'missing' && current_user_can('install_plugins') && ($u = self::get_url($id))) return '<a class="' . $cls . '" href="' . esc_url($u) . '" target="_blank" rel="noopener">' . esc_html__('Get it', 'clearyvo-media-cleanup') . '</a>';
        return '';
    }



    /** One card of the "More from Clearyvo" box. */
    private static function card($id, $by) {
        $c = self::catalog()[$id];
        $h = '<div class="wpsc-fam-card" style="border-inline-start-color:' . esc_attr($c['color'] ?? '#2563eb') . '">' . self::logo($id, 44) . '<div class="b"><h3>' . esc_html($c['plugin'] ?? $c['name']) . (!empty($c['addon']) ? '<span class="tag pro">Pro</span>' : '') . '</h3><p>' . esc_html($c['desc']) . '</p>';
        return $h . self::goto_button($id, false, $by) . '</div></div>';
    }

    /**
     * "More from Clearyvo" at the end of a separate checker's page: the Site Toolkit plugin first (it has every
     * checker), then a few separate checkers that are not here yet. Nothing with the Site Toolkit plugin.
     */
    static function promo($current) {
        // Family 3.5: a checker promotes its own hub and the other checkers of that hub (a WooCommerce checker: Store
        // Toolkit and the other store checkers; the others: Site Toolkit and the site checkers).
        $hub = self::hub_of($current);
        if (!current_user_can('edit_posts') || self::hub_running($hub) || ($hub === 'site' && self::core_active())) return;   // the hub lists every checker itself
        $by = self::plugin_files(); $cards = ''; $n = 0;
        $ids = array_merge([self::hub($hub)['id']], array_keys(array_filter(self::flagships(), function ($c, $id) use ($hub) { return self::in_hub($id, $hub); }, ARRAY_FILTER_USE_BOTH)));
        $cat = self::catalog();
        $ids = array_merge(array_filter($ids, function ($i) use ($cat) { return empty($cat[$i]['carrier']); }), array_filter($ids, function ($i) use ($cat) { return !empty($cat[$i]['carrier']); }));   // 3.8.6: a plugin's own entry before its merged modules (stable on PHP 7.4)
        $seen = [];
        if (!empty($cat[$current]['folder'])) $seen[$cat[$current]['folder']] = true;
        foreach ($ids as $id) {
            $f = $cat[$id]['folder'] ?? '';
            if ($f !== '' && isset($seen[$f])) continue;   // 3.8.6: one card per plugin
            if ($f !== '') $seen[$f] = true;
            if ($id === $current || !WPSiteChecker_Family_Health::requirements_met($id)) continue;
            list($st) = self::state($id, $by);
            if ($st === 'on' || ($st === 'missing' && !self::available($id))) continue;   // 3.7.3: only released plugins
            $cards .= self::card($id, $by);
            if (++$n >= 4) break;
        }
        if ($cards === '') return;
        if (!self::available(self::hub($hub)['id'])) $sub = __('Each checker is useful on its own.', 'clearyvo-media-cleanup');   // 3.7.3: the hub is not released yet
        else $sub = $hub === 'woo' ? __('Each checker is useful on its own. Store Toolkit brings the WooCommerce checkers together: one menu, one Store health score, and one-click install of every free store checker.', 'clearyvo-media-cleanup')
            : __('Each checker is useful on its own. Site Toolkit brings them together: one menu, one Site health score, and one-click install of every free checker.', 'clearyvo-media-cleanup');
        self::out('<div class="wpsc-fam"><h2>' . esc_html__('More from Clearyvo', 'clearyvo-media-cleanup') . '</h2><p class="sub">' . esc_html($sub) . '</p><div class="wpsc-fam-cards">' . $cards . '</div></div>');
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
        if (!self::pro_for($id) && self::pro_full()) {
            // Clearyvo Pro is active but its Pro features of this checker do not run. Family 3.6.3: Media Cleanup Pro and
            // Clearyvo SEO Pro are included in Clearyvo Pro 2.1.0+, so here the installed Clearyvo Pro is older (or the
            // checker too old for the Pro part): say that an update turns them on.
            $solo = self::pro_solo($id);
            if ($solo !== '' && self::pro_included($id)) {
                /* translators: %s: name of a Pro add-on */
                return '<div class="wpsc-probox later"><h3><span class="wpsc-pro-tag">Pro</span> ' . esc_html(sprintf(__('Not in your Clearyvo Pro version yet: %s', 'clearyvo-media-cleanup'), $solo)) . '</h3><ul>' . $li . '</ul><p style="margin:0">' . esc_html(sprintf(/* translators: 1: name of a Pro add-on, 2: version of Clearyvo Pro */ __('Clearyvo Pro %2$s and later include %1$s: update Clearyvo Pro (and this checker) to turn these features on with your Clearyvo Pro license.', 'clearyvo-media-cleanup'), $solo, self::pro_included_since($id))) . ' <a href="' . esc_url(self_admin_url('plugins.php')) . '">' . esc_html__('Plugins', 'clearyvo-media-cleanup') . '</a></p></div>';
            }
            if ($solo !== '') {
                /* translators: %s: name of a Pro add-on */
                return '<div class="wpsc-probox later"><h3><span class="wpsc-pro-tag">Pro</span> ' . esc_html(sprintf(__('Not part of Clearyvo Pro: these features come with %s', 'clearyvo-media-cleanup'), $solo)) . '</h3><ul>' . $li . '</ul><p style="margin:0">' . esc_html(sprintf(/* translators: %s: name of a Pro add-on */ __('%s is a separate add-on with its own license; your Clearyvo Pro license does not include it.', 'clearyvo-media-cleanup'), $solo)) . ' <a href="' . esc_url(self::shop_url()) . '" target="_blank" rel="noopener">' . esc_html__('See the Pro plans', 'clearyvo-media-cleanup') . '<span class="screen-reader-text"> ' . esc_html__('(opens in a new tab)', 'clearyvo-media-cleanup') . '</span></a></p></div>';
            }
            return '<div class="wpsc-probox later"><h3><span class="wpsc-pro-tag">Pro</span> ' . esc_html__('Not in your Clearyvo Pro version yet', 'clearyvo-media-cleanup') . '</h3><ul>' . $li . '</ul><p style="margin:0">' . esc_html__('These features are planned for a later Clearyvo Pro version.', 'clearyvo-media-cleanup') . '</p></div>';
        }
        if (self::pro_for($id)) {
            return '<div class="wpsc-probox on"><h3><span class="wpsc-pro-tag">Pro</span> ' . esc_html__('Pro is active: it adds these features', 'clearyvo-media-cleanup') . '</h3><ul>' . $li . '</ul></div>';
        }
        if (self::pro_hidden($id)) return '';   // "Hide for 30 days" (per user)
        $offer = self::pro_offer($id);
        /* translators: %s: name of a Pro package */
        if ($offer === 'Clearyvo Pro') $who = __('These features come with Clearyvo Pro, a separate plugin.', 'clearyvo-media-cleanup');
        /* translators: %1$s: name of a Pro add-on */
        elseif (self::pro_included($id)) $who = sprintf(__('These features come with %1$s or with Clearyvo Pro, which includes %1$s.', 'clearyvo-media-cleanup'), $offer);
        /* translators: %s: name of a Pro package */
        else $who = sprintf(__('These features come with %s, a separate add-on with its own license (not part of Clearyvo Pro).', 'clearyvo-media-cleanup'), $offer);
        /* translators: %s: checker name */
        $hide = self::pro_hide_html($id, sprintf(__('the Pro box of %s', 'clearyvo-media-cleanup'), $c['name']));
        return '<div class="wpsc-probox' . ($hide !== '' ? ' has-hide' : '') . '" data-cvf-pro="' . esc_attr($id) . '"><h3><span class="wpsc-pro-tag">Pro</span> ' . esc_html(sprintf(/* translators: %s: value */ __('What Pro adds to %s', 'clearyvo-media-cleanup'), $c['name'])) . '</h3><ul>' . $li . '</ul>'
            . '<p style="margin:0">' . esc_html($who) . ' <a href="' . esc_url(self::shop_url()) . '" target="_blank" rel="noopener">' . esc_html__('See the Pro plans', 'clearyvo-media-cleanup') . '<span class="screen-reader-text"> ' . esc_html__('(opens in a new tab)', 'clearyvo-media-cleanup') . '</span></a></p>' . $hide . '</div>';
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
        // Family 3.4: Clearyvo Pro is active but does not contain this checker's Pro features yet: no Pro box (as pro_box()).
        if (self::pro_full()) return;
        if (self::pro_hidden($id)) return;   // "Hide for 30 days" (per user, shared with the Pro box)
        $main  = self::pro_offer($id);
        $solo  = $main !== 'Clearyvo Pro' ? $main : '';
        $li = ''; foreach ($points as $f) $li .= '<li>' . esc_html($f) . '</li>';
        $pic = '';
        if ($art === 'previews') {
            $pic = '<div class="wpsc-promo-art" aria-hidden="true">';
            foreach (['#bfdbfe', '#fde68a', '#bbf7d0', '#fecaca'] as $i => $c) $pic .= '<span style="background:' . $c . '"><i class="dashicons dashicons-format-image"></i>' . ($i === 0 ? '<b>KEEP</b>' : '') . '</span>';
            $pic .= '</div>';
        }
        /* translators: %s: name of a Pro package */
        $cta  = sprintf(__('Get %s', 'clearyvo-media-cleanup'), $main);
        // Family 3.6.3: Clearyvo Pro includes Media Cleanup Pro and Clearyvo SEO Pro, so it is the alternative again.
        /* translators: %s: name of a Pro add-on */
        $also = ($solo !== '' && self::pro_included($id)) ? '<span class="wpsc-promo-also">' . esc_html(sprintf(__('or Clearyvo Pro, which includes %s, every site checker and email alerts.', 'clearyvo-media-cleanup'), $solo)) . '</span>' : '';
        $c = self::catalog()[$id] ?? null;
        /* translators: %s: checker name */
        $hide = self::pro_hide_html($id, sprintf(__('the Pro banner of %s', 'clearyvo-media-cleanup'), is_array($c) ? $c['name'] : $id));
        $html = '<div class="wpsc-promo' . ($hide !== '' ? ' has-hide' : '') . '" data-cvf-pro="' . esc_attr($id) . '">' . $pic . '<div class="wpsc-promo-b"><h3><span class="wpsc-pro-tag">Pro</span> ' . esc_html($title) . '</h3><p>' . esc_html($text) . '</p>'
            . ($li ? '<ul>' . $li . '</ul>' : '')
            . '<p class="wpsc-promo-cta"><a class="button button-primary" href="' . esc_url(self::shop_url()) . '" target="_blank" rel="noopener">' . esc_html($cta) . '<span class="screen-reader-text"> ' . esc_html__('(opens in a new tab)', 'clearyvo-media-cleanup') . '</span></a> ' . $also . '</p>' . $hide . '</div></div>';
        self::out($html);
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
        $page = isset($_GET['page']) ? sanitize_key(wp_unslash($_GET['page'])) : '';   // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- redirect only.
        if ($page === '') return;
        if ($page === self::LEGACY_SLUG) {
            if (!self::show()) return;
            wp_safe_redirect(self::admin_url('admin.php?page=' . self::SLUG));
            exit;
        }
        // Family 3.1: catalog legacy_pages (the admin pages of the Clearyvo Core 0.2.x builds, merged tools) open the
        // checker's page with the other query arguments kept. Only reached when no plugin registers that slug any more,
        // so a module that redirects its old slug itself is never redirected twice. A merged tool's page adds a one-time
        // "X is now part of Y" notice (wpsc_moved, removed from the address bar after display).
        foreach (self::catalog() as $id => $c) {
            if (empty($c['legacy_pages']) || empty($c['page']) || !in_array($page, (array) $c['legacy_pages'], true)) continue;
            // Family 3.7.4: names and values sanitised; a name that sanitize_key() changes is dropped, never passed on.
            $args = [];
            foreach ((array) $_GET as $k => $v) {   // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- redirect only, nothing is changed.
                $key = sanitize_key((string) $k);
                if ($key === '' || $key !== (string) $k || $key === 'page' || !is_scalar($v)) continue;
                $args[$key] = sanitize_text_field(wp_unslash((string) $v));
            }
            if (!empty($c['merged'])) $args['wpsc_moved'] = $id;
            wp_safe_redirect(add_query_arg(array_map('rawurlencode', $args), self::admin_url('admin.php?page=' . $c['page'])));
            exit;
        }
    }

    /** Name of a merged tool from its folder: clearyvo-content-decay-checker → Content Decay Checker. */
    static function merged_name($folder) {
        return ucwords(str_replace('-', ' ', preg_replace('/^clearyvo-/', '', (string) $folder)));
    }

    /** The one-time notice after a redirect from a merged tool's old page: "Renewal Checker is now part of SSL Checker." */
    static function moved_notice() {
        $id = isset($_GET['wpsc_moved']) ? sanitize_key(wp_unslash($_GET['wpsc_moved'])) : '';   // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display only.
        $c  = $id !== '' ? (self::catalog()[$id] ?? null) : null;
        if (!$c || empty($c['merged'])) return;
        $old = implode(', ', array_map([__CLASS__, 'merged_name'], (array) $c['merged']));
        /* translators: 1: earlier tool(s), 2: checker */
        self::out('<div class="notice notice-info is-dismissible"><p>' . esc_html(sprintf(__('%1$s is now part of %2$s. Update your bookmarks to this page.', 'clearyvo-media-cleanup'), $old, $c['name'])) . '</p></div>');
    }

    /** removable_query_args: the moved notice shows once. */
    static function removable_args($args) { $args[] = 'wpsc_moved'; return $args; }

    static function menu() {
        if (self::show('site')) {
            $cap = self::hub('site')['cap'];
            // Family 3.6.4: labelled "Clearyvo Hub" (hub_label()), same slug as before, so old links and bookmarks work.
            $label = self::hub_label('site');
            add_menu_page($label, $label, $cap, self::SLUG, [__CLASS__, 'render'], self::icon('hub'), 80);
            add_submenu_page(self::SLUG, $label, __('Site health', 'clearyvo-media-cleanup'), $cap, self::SLUG, [__CLASS__, 'render']);
        }
        // Family 3.5: the Store Toolkit menu (WooCommerce checkers), right after the WooCommerce menu. Not in the network
        // admin: WooCommerce has no network screens.
        if (self::show('woo') && !is_network_admin()) {
            $h = self::hub('woo');
            // Family 3.6.6: labelled "Clearyvo Store" (hub_label('woo'), owner 2026-11-08; 3.6.5 renamed the hub but not this
            // menu entry, which still read "Store Toolkit"). Same slug as before.
            $label = self::hub_label('woo');
            add_menu_page($label, $label, $h['cap'], $h['slug'], [__CLASS__, 'render_store'], self::icon('storetoolkit'), $h['position']);
            add_submenu_page($h['slug'], $label, __('Store health', 'clearyvo-media-cleanup'), $h['cap'], $h['slug'], [__CLASS__, 'render_store']);
        }
    }

    /** Site health first, then the tools in the family's order, then the rest (Modules, settings). Family 3.5: every hub's menu. */
    static function order() {
        global $submenu;
        if (self::show('site')) {
            // Tools of family 1.0/1.1 that keep their own menu elsewhere (e.g. under Media) get a link in the hub too.
            foreach (self::tools() as $t) {
                if (!empty($t['own_menu']) && !empty($t['url'])) add_submenu_page(self::SLUG, (string) ($t['name'] ?? ''), (string) ($t['menu'] ?? ($t['name'] ?? '')), (string) ($t['cap'] ?? 'manage_options'), (string) $t['url']);
            }
            if (!empty($submenu[self::LEGACY_SLUG])) {   // pages of older checkers registered under the old menu slug
                foreach ($submenu[self::LEGACY_SLUG] as $item) if (($item[2] ?? '') !== self::LEGACY_SLUG) $submenu[self::SLUG][] = $item;
                unset($submenu[self::LEGACY_SLUG]);
            }
        }
        $tools = self::tools();
        foreach (self::hubs() as $key => $h) {
            $slug = $h['slug'];
            if (self::show($key) && !empty($submenu[$slug])) self::add_hub_links($key);
            // Positions in this hub's order (family 3.6.1: a checker of several hubs has an order per hub).
            $pos = [];
            foreach (self::hubs() as $hh) $pos[$hh['slug']] = 0;
            foreach (self::catalog() as $id => $c) {
                if (!empty($c['retired'])) continue;
                $o = self::in_hub($id, $key) ? self::order_in($id, $key) : (int) $c['order'];
                if (!isset($pos[$c['page']])) $pos[$c['page']] = $o;
                $pos['admin.php?page=' . $c['page']] = $o;
                if (!empty($tools[$id]['url'])) $pos[$tools[$id]['url']] = $o;
            }
            if (!self::show($key) || empty($submenu[$slug])) { WPSiteChecker_Family_Menu::build($key); continue; }
            $seen = [];
            $submenu[$slug] = array_values(array_filter($submenu[$slug], function ($i) use (&$seen) { $k = $i[2] ?? ''; if (isset($seen[$k])) return false; $seen[$k] = 1; return true; }));   // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- only the hub's own submenu.
            usort($submenu[$slug], function ($a, $b) use ($pos) { return ($pos[$a[2]] ?? 900) <=> ($pos[$b[2]] ?? 900); });
            WPSiteChecker_Family_Menu::build($key);   // groups and tabs (family 3.0)
        }
    }

    /**
     * Family 3.6.1: in a hub's menu, a link to the page of every checker that this hub lists but whose page lives
     * under another hub's menu (page_hub()), e.g. Load Manager in Store Toolkit → Store speed while its page is in the
     * Site Toolkit menu. Same title and capability as the page; WordPress prints a submenu slug with ".php" as a link.
     *
     * @param string $key Hub key.
     */
    private static function add_hub_links($key) {
        global $submenu;
        foreach (self::hub_checkers($key) as $id => $c) {
            if (empty($c['page']) || !self::multi_hub($id)) continue;
            $home = self::page_hub($id);
            if ($home === $key) continue;
            foreach ((array) ($submenu[self::hub($home)['slug']] ?? []) as $item) {
                if (($item[2] ?? '') !== $c['page']) continue;
                add_submenu_page(self::hub($key)['slug'], (string) ($item[3] ?? $c['name']), (string) ($c['menu'] ?? $c['name']), (string) ($item[1] ?? 'manage_options'), 'admin.php?page=' . $c['page']);
                break;
            }
        }
    }

    // ---- site health: one gauge from the headline numbers of every active checker --------------------------

    /** Each tool adds one row: ['id'=>, 'score'=>0..100 or null (not checked yet), 'ts'=>time of its last check, 'headline'=>'3 broken links', 'todo'=>'', 'why'=>'', 'url'=>admin page]. */
    static function health_rows() {
        return WPSiteChecker_Family_Health::rows();   // sanitised (family 3.0): garbage from other plugins cannot break the page
    }

    /** Colour of a score: the kit's tones (good >= 90, fair >= 60, poor), one threshold set for the whole family. */
    static function health_color($score) { return WPSiteChecker_UI::score_color($score); }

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
    static function gauge_svg($score, $word, $hub = 'site') {
        $label = $hub === 'woo' ? __('Store health', 'clearyvo-media-cleanup') : __('Site health', 'clearyvo-media-cleanup');
        $cx = 150; $cy = 138; $R = 112; $n = 60; $gap = 1.1; $span = 270 / $n;
        $P = function ($ang, $r) use ($cx, $cy) { $a = deg2rad($ang); return [round($cx + $r * cos($a), 2), round($cy + $r * sin($a), 2)]; };
        $arc = function ($a0, $a1, $r) use ($P) { $p0 = $P($a0, $r); $p1 = $P($a1, $r); return 'M' . $p0[0] . ' ' . $p0[1] . ' A' . $r . ' ' . $r . ' 0 0 1 ' . $p1[0] . ' ' . $p1[1]; };
        $h = '<svg viewBox="0 0 300 252" class="wpsc-gauge" data-score="' . ($score === null ? '' : (int) $score) . '" role="img" aria-label="' . esc_attr($label . ': ' . ($score === null ? $word : $score . ' / 100')) . '">'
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
            $hot .= '<path class="seg hot" data-v="' . round($v1, 2) . '" d="' . $d . '" stroke="' . $c . '" stroke-width="12" fill="none" opacity="' . ($on ? 1 : 0) . '" filter="url(#wpscGlow)"/>';
        }
        $h .= $dim . $hot;
        for ($v = 0; $v <= 100; $v += 5) {
            $major = $v % 20 === 0; $ang = 135 + $v * 2.7; $p0 = $P($ang, $R - 16); $p1 = $P($ang, $R - ($major ? 27 : 22));
            $h .= '<line x1="' . $p0[0] . '" y1="' . $p0[1] . '" x2="' . $p1[0] . '" y2="' . $p1[1] . '" stroke="' . ($major ? '#94a3b8' : '#334155') . '" stroke-width="' . ($major ? 2 : 1.2) . '" stroke-linecap="round"/>';
            if ($major) { $l = $P($ang, $R - 40); $h .= '<text class="lbl" x="' . $l[0] . '" y="' . ($l[1] + 3.5) . '" text-anchor="middle">' . $v . '</text>'; }
        }
        $rot = $score === null ? -135 : round($score * 2.7 - 135, 2);
        $h .= '<g class="needle" data-cx="' . $cx . '" data-cy="' . $cy . '" transform="rotate(' . $rot . ' ' . $cx . ' ' . $cy . ')"><g transform="translate(' . $cx . ' ' . $cy . ')" filter="url(#wpscGlow)"><path d="M-3.6 6 L0 -' . ($R - 18) . ' L3.6 6 Z" fill="#f8fafc"/></g></g>'
            . '<circle cx="' . $cx . '" cy="' . $cy . '" r="15" fill="url(#wpscHub)" stroke="#475569" stroke-width="1.5"/><circle cx="' . $cx . '" cy="' . $cy . '" r="5" fill="#f8fafc"/>'
            . '<text class="num" x="' . $cx . '" y="' . ($cy + 78) . '" text-anchor="middle">' . ($score === null ? '–' : (int) $score) . '</text>'
            . '<text class="of" x="' . $cx . '" y="' . ($cy + 98) . '" text-anchor="middle">' . esc_html($hub === 'woo' ? __('STORE HEALTH', 'clearyvo-media-cleanup') : __('SITE HEALTH', 'clearyvo-media-cleanup')) . '</text></svg>';
        return $h;
    }

    /** "Get Pro" next to a tool that has Pro features, while Clearyvo Pro is not running. */
    private static function health_pro($id, $c) {
        if (empty($c['pro']) || !is_array($c['pro']) || self::pro_for($id)) return '';
        return '<a class="button button-small wpsc-pro" href="' . esc_url(self::shop_url()) . '" target="_blank" rel="noopener" title="' . esc_attr(implode(' · ', $c['pro'])) . '">' . esc_html__('Pro', 'clearyvo-media-cleanup') . '</a>';
    }

    /** Site health as one block of HTML (gauge, rows, "How is the score calculated?", "Fix these first"); kept for older callers. */
    static function health_panel() {
        $d = self::health_parts();
        $how = '<details class="how"><summary>' . esc_html__('How is the score calculated?', 'clearyvo-media-cleanup') . '</summary><ul>';
        foreach ($d['how'] as $line) $how .= '<li>' . esc_html($line) . '</li>';
        $how .= '</ul></details>';
        return self::fill_panel($d, $how);
    }

    /**
     * The dial panel with "Fix these first" at the top of its right column (family 3.1: next to the dial on wide
     * screens, directly under it on phones, above the long checker list) and the optional "how" block.
     */
    private static function fill_panel(array $d, $how = '') {
        $fix = $d['issues'] ? '<div class="wpsc-fix">' . WPSiteChecker_Family_Health::fix_list_html($d['issues']) . '</div>' : '';
        return str_replace(['<!--fix-->', '<!--how-->'], [$fix, $how], $d['panel']);
    }

    /**
     * The parts of the Site health screen: 'panel' (gauge + rows, escaped HTML with an <!--how--> slot), 'issues'
     * ("Fix these first"), 'how' (plain lines explaining the score).
     */
    private static function health_parts($hub = 'site') {
        $got = self::health_rows(); $tools = self::tools(); $cat = self::hub_checkers($hub); $by = self::plugin_files(); $core = $hub === 'site' && self::core_active();
        $rows = []; $scores = []; $off = 0; $missing = [];
        foreach ($cat as $id => $c) {
            if (!WPSiteChecker_Family_Health::requirements_met($id)) continue;   // e.g. WooCommerce checkers without WooCommerce
            list($st) = self::state($id, $by);
            if ($st !== 'on') { if ($st === 'off') $off++; elseif (!empty($c['folder'])) $missing[$id] = $st; continue; }
            $r = $got[$id] ?? ['id' => $id, 'score' => null, 'headline' => '', 'todo' => '', 'why' => '', 'url' => '', 'ts' => 0];
            $r = WPSiteChecker_Family_Health::in_view($r, $hub);   // family 3.6.1: this hub's wording of a checker of several hubs
            $rows[$id] = $r;
            if (isset($r['score']) && $r['score'] !== null && WPSiteChecker_Family_Health::in_site_score($id, $r)) $scores[] = $r['score'];
        }
        $n = count($scores); $total = count(array_filter(array_keys($rows), function ($id) use ($rows) { return WPSiteChecker_Family_Health::in_site_score($id, $rows[$id]); }));
        $overall = $n ? (int) round(array_sum($scores) / $n) : null;
        $col = $overall === null ? '#94a3b8' : self::health_color($overall);
        $tone = WPSiteChecker_UI::score_tone($overall);   // one threshold set: good >= 90, fair >= 60, poor
        $word = $tone === 'none' ? __('Not checked yet', 'clearyvo-media-cleanup') : ($tone === 'good' ? __('Healthy', 'clearyvo-media-cleanup') : ($tone === 'fair' ? __('Needs attention', 'clearyvo-media-cleanup') : __('Needs work', 'clearyvo-media-cleanup')));
        $url_of = function ($id) use ($rows, $tools, $cat) { $r = $rows[$id]; return self::admin_url(!empty($r['url']) ? $r['url'] : (!empty($tools[$id]['url']) ? $tools[$id]['url'] : 'admin.php?page=' . $cat[$id]['page'])); };
        $reporting = [];
        foreach ($rows as $id => $r) if (isset($got[$id])) $reporting[$id] = $r + ['admin_url' => $url_of($id)];   // (rows in this hub's view)
        $issues = WPSiteChecker_Family_Health::issues($reporting, 10);
        $list = '';
        foreach (self::hub_groups($hub) as $g => $gname) {
            $items = '';
            foreach ($rows as $id => $r) {
                $c = $cat[$id]; if ($c['group'] !== $g) continue;
                $rep = isset($got[$id]); $sc = $r['score'] ?? null;
                $bar = !$rep ? '<span class="nb">' . esc_html__('Update needed', 'clearyvo-media-cleanup') . '</span>' : ($sc === null ? WPSiteChecker_UI::score_html(null)
                    : '<span class="bar" aria-hidden="true"><i style="width:' . (int) $sc . '%;background:' . self::health_color($sc) . '"></i></span>' . WPSiteChecker_UI::score_html($sc));
                $age = !empty($r['ts']) ? WPSiteChecker_Family::ago((int) $r['ts']) : '';
                $stale = !empty($r['ts']) && time() - (int) $r['ts'] > 30 * DAY_IN_SECONDS;
                $sub = !$rep ? ($hub === 'woo' ? __('This version of the plugin does not report to Store health yet. Update it to see its score here.', 'clearyvo-media-cleanup') : __('This version of the plugin does not report to Site health yet. Update it to see its score here.', 'clearyvo-media-cleanup')) : (string) ($r['headline'] ?? '') . ($age ? ' · ' . sprintf($stale ? /* translators: %s: value */ __('checked %s ago (outdated)', 'clearyvo-media-cleanup') : /* translators: %s: value */ __('checked %s ago', 'clearyvo-media-cleanup'), $age) : '');
                $btn = '<a class="button button-small" href="' . esc_url($url_of($id)) . '">' . esc_html($sc === null && $rep ? __('Run check', 'clearyvo-media-cleanup') : __('Open', 'clearyvo-media-cleanup')) . '<span class="screen-reader-text"> ' . esc_html($c['name']) . '</span></a>' . (self::hub_of($id) === $hub ? self::health_pro($id, $c) : '');   // 3.6.1: the Pro link only in the checker's home hub
                $todo = $rep && !empty($r['todo']) ? '<span class="td">&rarr; ' . esc_html($r['todo']) . '</span>' : '';
                $items .= '<li>' . self::logo($id, 26) . '<div class="t"><strong>' . esc_html($c['name']) . '</strong><span>' . esc_html($sub) . '</span>' . $todo . '</div><div class="s">' . $bar . '</div><div class="a">' . $btn . '</div></li>';
            }
            if ($items !== '') $list .= '<li class="grp">' . esc_html($gname) . '</li>' . $items;
        }
        // "Start here": the weakest checked tool with something to do, else the first tool that has not been run
        $start = null; $low = 101;
        // Checkers outside the site score (Site Handbook's readiness checklist) are never the place to start.
        $eligible = function ($id) use ($rows, $got) { return !empty($got[$id]) && WPSiteChecker_Family_Health::in_site_score($id, $rows[$id]); };
        foreach ($rows as $id => $r) { if (!$eligible($id)) continue; if ($r['score'] !== null && !empty($r['todo']) && $r['score'] < $low) { $low = (int) $r['score']; $start = $id; } }
        if ($start === null) foreach ($rows as $id => $r) { if ($eligible($id) && $r['score'] === null && !empty($r['todo'])) { $start = $id; break; } }
        $cov = $total ? sprintf(/* translators: %1$d: number, %2$d: number */ __('%1$d of %2$d checkers checked', 'clearyvo-media-cleanup'), $n, $total) : '';
        if ($start !== null) $st = '<div class="start"><small>' . esc_html__('START HERE', 'clearyvo-media-cleanup') . '</small><b>' . esc_html($cat[$start]['name']) . '</b><span>' . esc_html((string) ($rows[$start]['headline'] ?? '')) . '</span><a class="button button-primary" href="' . esc_url($url_of($start)) . '">' . esc_html((string) $rows[$start]['todo']) . '</a></div>';
        elseif ($n) $st = '<div class="start ok"><small>' . esc_html__('ALL CLEAR', 'clearyvo-media-cleanup') . '</small><span>' . esc_html__('Nothing to do right now. Run the checks again after you add or change content.', 'clearyvo-media-cleanup') . '</span></div>';
        else $st = '';
        $more = '';
        if ($core && $off) {
            $more = '<p class="more">' . esc_html(sprintf(/* translators: %d: number */ _n('%d checker is switched off.', '%d checkers are switched off.', $off, 'clearyvo-media-cleanup'), $off)) . ' <a href="' . esc_url(admin_url('admin.php?page=wp-sitechecker-modules')) . '">' . esc_html__('Manage modules', 'clearyvo-media-cleanup') . '</a></p>';
        } elseif (!$core && self::hub_running($hub)) {
            // Family 3.4: the hub installs the missing checkers (one click on its Modules screen; family 3.5: the Store
            // Toolkit's Checkers screen for WooCommerce checkers).
            $n_missing = count(array_filter($missing, function ($s) { return $s === 'missing'; }));
            $n_inactive = count($missing) - $n_missing;
            $parts = [];
            /* translators: %d: number */
            if ($n_inactive) $parts[] = sprintf(_n('%d checker is installed but not active.', '%d checkers are installed but not active.', $n_inactive, 'clearyvo-media-cleanup'), $n_inactive);
            /* translators: %d: number */
            if ($n_missing) $parts[] = sprintf(_n('%d more free checker is available.', '%d more free checkers are available.', $n_missing, 'clearyvo-media-cleanup'), $n_missing);
            if ($parts && current_user_can('activate_plugins')) $more = '<p class="more">' . esc_html(implode(' ', $parts)) . ' <a href="' . esc_url(self::admin_url('admin.php?page=' . self::hub($hub)['modules'])) . '">' . esc_html__('Manage checkers', 'clearyvo-media-cleanup') . '</a></p>';
        } elseif (!$core) {
            $chips = '';
            $seen = []; foreach ($missing as $id => $stt) { $c = $cat[$id]; $fk = (string) ($c['folder'] ?? $id); if (isset($seen[$fk])) continue; $seen[$fk] = 1; $chips .= '<span class="chip">' . self::logo($id, 18) . ' ' . esc_html(preg_replace('/^Clearyvo /', '', (string) ($c['plugin'] ?? $c['name']))) . ($stt === 'installed' ? ' · ' . esc_html__('inactive', 'clearyvo-media-cleanup') : '') . '</span>'; }
            $pitch = $hub === 'woo'
                ? __('Store Toolkit gives your Clearyvo checkers for WooCommerce one menu and one Store health score, and installs any other free store checker with one click.', 'clearyvo-media-cleanup')
                : __('Site Toolkit gives your Clearyvo checkers one menu and one Site health score, and installs any other free checker with one click.', 'clearyvo-media-cleanup');
            $more = '<div class="more"><p><strong>' . esc_html__('All checkers in one place', 'clearyvo-media-cleanup') . '</strong> ' . esc_html($pitch) . ' ' . self::goto_button(self::hub($hub)['id'], true, $by) . '</p>' . ($chips ? '<p class="chips">' . $chips . '</p>' : '') . '</div>';
        }
        $how = [];
        foreach ($rows as $id => $r) if (!empty($r['why'])) $how[] = $cat[$id]['name'] . ': ' . $r['why'];
        $how[] = __('The big number is the average of the checkers that have been run, each weighted equally. Checkers that are switched off, not installed or not run yet are left out, so the dial only covers what was actually measured.', 'clearyvo-media-cleanup');
        $how[] = __('Every score in the family reads the same way: 90 or more is good, 60 to 89 needs attention, below 60 needs work.', 'clearyvo-media-cleanup');
        $note = $n === 0 ? __('Open a checker and run it to see how your site is doing.', 'clearyvo-media-cleanup')
            : sprintf(/* translators: %1$d: number, %2$d: number */ __('Based on %1$d of %2$d active checkers. The score only covers what they have checked so far.', 'clearyvo-media-cleanup'), $n, $total);
        $vars = $col !== '' && preg_match('/^#[0-9a-f]{6}$/i', $col) ? ' style="--wpsc-col:' . $col . ';--wpsc-col-a:' . $col . '26;--wpsc-col-b:' . $col . '1f;--wpsc-col-c:' . $col . '55"' : '';
        $panel = '<div class="wpsc-health"' . $vars . '><div class="gw">' . self::gauge_svg($overall, $word, $hub) . '<div class="verdict">' . esc_html($word) . '</div><div class="cov">' . esc_html($cov) . '</div>' . $st . '</div><div class="rows"><!--fix--><h2 class="wpsc-rows-title" style="margin:0 0 6px;font-size:15px">' . esc_html__('Checkers', 'clearyvo-media-cleanup') . '</h2><ul>' . ($list !== '' ? $list : '<li>' . esc_html__('No checker is active.', 'clearyvo-media-cleanup') . '</li>') . '</ul><p class="note">' . esc_html($note) . '</p>' . $more . '<!--how--></div></div>';
        return ['panel' => $panel, 'issues' => $issues, 'how' => $how, 'active' => count($rows)];
    }

    /** Free or Pro, in one line, for the dashboard header. */
    private static function edition_line() {
        $own = apply_filters('wpsitechecker_edition_line', null);   // family 3.4: the product supplies its own line (HTML from escaped parts)
        if (is_string($own)) return wp_kses($own, self::allowed_html());
        return self::edition_line_default();
    }

    /** The family's own edition line. */
    private static function edition_line_default() {
        if (self::pro_full()) return '<span class="wpsc-pro-tag">Pro</span> ' . esc_html__('Clearyvo Pro is active.', 'clearyvo-media-cleanup');
        if (self::pro_active()) {
            $names = implode(' + ', (array) apply_filters('wpsitechecker_pro_names', []));
            /* translators: %s: names of the active Pro packages */
            return '<span class="wpsc-pro-tag">Pro</span> ' . esc_html(sprintf(__('%s is active.', 'clearyvo-media-cleanup'), $names !== '' ? $names : 'Pro')) . ' <a href="' . esc_url(self::shop_url()) . '" target="_blank" rel="noopener">' . esc_html__('Clearyvo Pro', 'clearyvo-media-cleanup') . '</a> ' . esc_html__('adds email alerts, a weekly site health summary and Pro features of several other checkers, and includes Media Cleanup Pro and Clearyvo SEO Pro; it has its own license.', 'clearyvo-media-cleanup');
        }
        return esc_html__('Free edition.', 'clearyvo-media-cleanup') . ' <a href="' . esc_url(self::shop_url()) . '" target="_blank" rel="noopener">' . esc_html__('Clearyvo Pro', 'clearyvo-media-cleanup') . '</a> ' . esc_html__('adds email alerts, a weekly site health summary and Pro features of several checkers, and includes Media Cleanup Pro (image optimisation) and Clearyvo SEO Pro (AI ALT texts), which are also sold on their own.', 'clearyvo-media-cleanup');
    }

    /**
     * Family 3.4: the Pro box of the hub's Site health (fixed place: after the results, directly above How it works).
     * Clearyvo Pro on: green confirmation; a Pro package of one checker: what Clearyvo Pro adds on top; else the list.
     */
    static function hub_pro_box() {
        // The product's own edition line (filter wpsitechecker_edition_line, e.g. Clearyvo Pro 2.0: what exactly is on) wins
        // over the family's generic line.
        $own = apply_filters('wpsitechecker_edition_line', null);
        $own = is_string($own) ? trim((string) preg_replace('#^\s*<span class="wpsc-pro-tag">Pro</span>\s*#', '', wp_kses($own, self::allowed_html()))) : null;
        if (self::pro_full()) {
            if ($own !== null && $own !== '') return '<div class="wpsc-probox on"><h3><span class="wpsc-pro-tag">Pro</span> ' . esc_html__('Clearyvo Pro is active', 'clearyvo-media-cleanup') . '</h3><p style="margin:0">' . $own . '</p></div>';
            return '<div class="wpsc-probox on"><h3><span class="wpsc-pro-tag">Pro</span> ' . esc_html__('Clearyvo Pro is active', 'clearyvo-media-cleanup') . '</h3></div>';
        }
        if (self::pro_hidden('hub')) return '';   // "Hide for 30 days" (per user)
        $li = '';
        $points = (array) apply_filters('wpsitechecker_hub_pro_points', [
            __('Email alerts: new vulnerabilities and closed plugins, certificates and renewals about to expire, new fatal errors, new broken links', 'clearyvo-media-cleanup'),
            __('A weekly Site health summary by email', 'clearyvo-media-cleanup'),
            __('Media Cleanup Pro and Clearyvo SEO Pro included: WebP and AVIF copies, compression, bulk cleanup, AI ALT texts, internal link ideas', 'clearyvo-media-cleanup'),
            __('Every site checker in one plugin, with one licence, updates and support', 'clearyvo-media-cleanup'),
        ]);
        foreach ($points as $f) if (is_scalar($f)) $li .= '<li>' . esc_html((string) $f) . '</li>';
        $lead = ($own !== null && $own !== '') ? '<p style="margin:0 0 6px">' . $own . '</p>' : (self::pro_active() ? '<p style="margin:0 0 6px">' . self::edition_line() . '</p>' : '');
        $hide = self::pro_hide_html('hub', __('the Pro box of Site health', 'clearyvo-media-cleanup'));
        return '<div class="wpsc-probox' . ($hide !== '' ? ' has-hide' : '') . '" data-cvf-pro="hub"><h3><span class="wpsc-pro-tag">Pro</span> ' . esc_html__('What Clearyvo Pro adds', 'clearyvo-media-cleanup') . '</h3>' . $lead . '<ul>' . $li . '</ul>'
            . '<p style="margin:0">' . esc_html__('Every checker works without it. Media Cleanup Pro and Clearyvo SEO Pro are included; they are also sold on their own.', 'clearyvo-media-cleanup') . ' <a href="' . esc_url(self::shop_url()) . '" target="_blank" rel="noopener">' . esc_html__('See the Pro plans', 'clearyvo-media-cleanup') . '<span class="screen-reader-text"> ' . esc_html__('(opens in a new tab)', 'clearyvo-media-cleanup') . '</span></a></p>' . $hide . '</div>';
    }

    /**
     * Family 3.6: the Pro box of Store health (fixed place, as on Site health): Clearyvo Store Pro, the paid add-on of the
     * store checkers. Store Pro running: green confirmation. Else what it adds (store_pro_points(), family 3.6.6; before: Store
     * Speed Test's catalog Pro list) and the shop link, with "Hide for 30 days". Clearyvo Pro does not include it (own product,
     * own licence).
     */
    static function store_pro_box() {
        $li = '';
        foreach (self::store_pro_points() as $f) $li .= '<li>' . esc_html($f) . '</li>';
        if (self::store_pro_active()) {
            return '<div class="wpsc-probox on"><h3><span class="wpsc-pro-tag">Pro</span> ' . esc_html__('Clearyvo Store Pro is active', 'clearyvo-media-cleanup') . '</h3><ul>' . $li . '</ul></div>';
        }
        if (self::pro_hidden('storehub')) return '';   // "Hide for 30 days" (per user)
        $hide = self::pro_hide_html('storehub', __('the Pro box of Store health', 'clearyvo-media-cleanup'));
        return '<div class="wpsc-probox' . ($hide !== '' ? ' has-hide' : '') . '" data-cvf-pro="storehub"><h3><span class="wpsc-pro-tag">Pro</span> ' . esc_html__('What Clearyvo Store Pro adds', 'clearyvo-media-cleanup') . '</h3><ul>' . $li . '</ul>'
            . '<p style="margin:0">' . esc_html__('Every store checker works without it. Clearyvo Store Pro is a separate add-on with its own license; Clearyvo Pro does not include it.', 'clearyvo-media-cleanup') . ' <a href="' . esc_url(self::shop_url()) . '" target="_blank" rel="noopener">' . esc_html__('See the Pro plans', 'clearyvo-media-cleanup') . '<span class="screen-reader-text"> ' . esc_html__('(opens in a new tab)', 'clearyvo-media-cleanup') . '</span></a></p>' . $hide . '</div>';
    }

    /**
     * Family 3.6.6: what Clearyvo Store Pro adds (Store health's Pro box, Store Pro's overview): the Store Pro 2.0 features,
     * then one line for the 1.x speed fixes and store rules (their full list stays Store Speed Test's catalog 'pro' bullets).
     * Filter wpsitechecker_store_pro_points. Plain strings.
     */
    static function store_pro_points() {
        $points = (array) apply_filters('wpsitechecker_store_pro_points', [
            __('Checkout monitor: a test purchase every day and after every update, without creating an order, with an email when the checkout breaks', 'clearyvo-media-cleanup'),
            __('Order alerts: an email when orders stop for longer than usual or failed payments pile up', 'clearyvo-media-cleanup'),
            __('Product safety (GPSR): manufacturer, EU responsible person and safety documents on every product, with profiles and bulk fill', 'clearyvo-media-cleanup'),
            __('Merchant listing structured data: shipping costs per zone, delivery times and the return policy in the product data', 'clearyvo-media-cleanup'),
            __('Feed fixes for Feed Checker findings: missing brands, GTINs and promotional titles, with preview and undo', 'clearyvo-media-cleanup'),
            __('Checkout accessibility check of the product, cart and checkout pages (European Accessibility Act)', 'clearyvo-media-cleanup'),
            __('WooCommerce database cleanup: expired sessions, old background tasks and their logs, leftovers of deleted orders', 'clearyvo-media-cleanup'),
            __('EU VAT (OSS) check of your cross-border EU sales against the EUR 10,000 threshold (information, not tax advice)', 'clearyvo-media-cleanup'),
            __('One-click WooCommerce speed fixes with "Fix all safe items"', 'clearyvo-media-cleanup'),
        ]);
        $out = [];
        foreach ($points as $f) if (is_scalar($f) && (string) $f !== '') $out[] = (string) $f;
        return $out;
    }

    /** Family 3.6: Clearyvo Store Pro runs (it declares itself as the paid product clearyvo-store-pro). */
    static function store_pro_active() { return defined('CVSP_VERSION') || isset(self::products()['clearyvo-store-pro']); }

    /**
     * Family 3.5: a small card that points to the other hub, when both hub plugins run (Site Toolkit and Store Toolkit).
     * No Pro box: both are free, and the card only appears when the other one is already installed and active.
     */
    static function hub_crosslink($hub) {
        if (!self::hub_active() || !self::store_hub_active()) return '';
        $other = $hub === 'woo' ? 'site' : 'woo';
        $h = self::hub($other);
        if (!current_user_can($h['cap'])) return '';
        $text = $other === 'woo'
            ? __('The WooCommerce checkers have their own menu and Store health score.', 'clearyvo-media-cleanup')
            : __('The checkers of the whole site have their own menu and Site health score.', 'clearyvo-media-cleanup');
        $name = $other === 'woo' ? __('Clearyvo Store Toolkit', 'clearyvo-media-cleanup') : __('Clearyvo Site Toolkit', 'clearyvo-media-cleanup');
        $open = $other === 'woo' ? __('Open Clearyvo Store', 'clearyvo-media-cleanup') : __('Open Clearyvo Hub', 'clearyvo-media-cleanup');   // 3.6.4: the menu's label
        return '<div class="cvf-hub-link">' . self::logo($h['id'], 28) . '<p><strong>' . esc_html($name) . '</strong> <span>' . esc_html($text) . '</span></p>'
            . '<a class="button button-small" href="' . esc_url(self::admin_url('admin.php?page=' . $h['slug'])) . '">' . esc_html($open) . '</a></div>';
    }

    static function render() { self::render_hub('site'); }

    /** Family 3.5: Store health, the score page of the Store Toolkit menu. */
    static function render_store() { self::render_hub('woo'); }

    /**
     * The score page of a hub: Site health (site) or Store health (woo).
     *
     * @param string $hub Hub key.
     */
    static function render_hub($hub = 'site') {
        $woo = $hub === 'woo';
        if ($woo) {
            // Family 3.6.6: the title is the menu's label, "Clearyvo Store"; with the Store Toolkit plugin the version line
            // names the product ("Store Toolkit 1.0.2"), as Site health does for Site Toolkit.
            $ver = defined('WPSITECHECKER_STORE_HUB_VERSION') ? 'Store Toolkit ' . (string) WPSITECHECKER_STORE_HUB_VERSION : '';
            WPSiteChecker_UI::page_open('storetoolkit', [
                'title'        => self::hub_label('woo'),
                'version'      => $ver,
                'show_version' => $ver !== '',
                'edition'      => 'Free',
                'intro'        => __('Your WooCommerce store checks in one place: one score, what to fix first, and every store checker with its own result.', 'clearyvo-media-cleanup'),
            ]);
        } else {
            $host = self::host();
            $ver = $host['version'];
            // Family 3.6.4: the generic title is "Clearyvo Hub", like the menu. With the Site Toolkit plugin (or a Site
            // Toolkit 0.x bundle) as host, the product and its version follow it ("Site Toolkit 1.0.2"); a host with its
            // own name (Clearyvo Pro) keeps that name as the title.
            $own = $host['name'] !== '' && $host['name'] !== 'Site Toolkit';
            if (!$own && $host['name'] !== '' && $ver !== '') $ver = $host['name'] . ' ' . $ver;
            WPSiteChecker_UI::page_open('sitechecker', [
                'title'        => $own ? $host['name'] : self::hub_label('site'),
                'version'      => $ver,
                'show_version' => $ver !== '',
                'edition'      => self::pro_full() ? 'Pro' : 'Free',
                'intro'        => __('Your site checks in one place: one score, what to fix first, and every checker with its own result.', 'clearyvo-media-cleanup'),
            ]);
        }
        if ($woo && !self::hub_ready('woo')) {
            // Store Toolkit without WooCommerce: say what is missing, nothing else (no fatal, no empty dial).
            WPSiteChecker_UI::empty_state([
                'title' => __('Store Toolkit needs WooCommerce', 'clearyvo-media-cleanup'),
                'text'  => __('Its checkers check a WooCommerce store. Install and activate WooCommerce, then come back here for your Store health score.', 'clearyvo-media-cleanup'),
            ]);
            do_action('wpsitechecker_store_needs_woocommerce');
            WPSiteChecker_UI::page_close(false);
            return;
        }
        $full_cap = $woo ? 'manage_woocommerce' : 'manage_options';
        if (!current_user_can($full_cap)) {
            // Site health and most checkers are for administrators; list only the pages this user may open.
            $li = '';
            foreach (WPSiteChecker_Family_Menu::full_submenu($hub) as $item) {
                if (($item[2] ?? '') === self::hub($hub)['slug'] || empty($item[1]) || !current_user_can($item[1])) continue;
                $li .= '<li><a href="' . esc_url(self::admin_url('admin.php?page=' . $item[2])) . '">' . esc_html(wp_strip_all_tags((string) $item[0])) . '</a></li>';
            }
            WPSiteChecker_UI::panel_open(['title' => __('Your checkers', 'clearyvo-media-cleanup'), 'text' => $woo ? __('Store health is for store managers and administrators.', 'clearyvo-media-cleanup') : __('Site health and most checkers are for administrators.', 'clearyvo-media-cleanup')]);
            if ($li) self::out('<ul class="ul-disc">' . $li . '</ul>');
            WPSiteChecker_UI::panel_close();
            WPSiteChecker_UI::page_close(false);
            return;
        }
        // Hooks of the score page: wpsitechecker_dashboard_* (Site health) and wpsitechecker_store_* (Store health).
        if ($woo) do_action('wpsitechecker_store_notices'); else do_action('wpsitechecker_dashboard_notices');
        if (!$woo && !self::hub_active()) self::out('<p class="cvf-edition">' . self::edition_line() . '</p>');
        $d = self::health_parts($hub);
        $empty = $woo ? 'wpsitechecker_store_empty' : 'wpsitechecker_dashboard_empty';
        if ($d['active'] === 0 && has_action($empty)) {
            // Family 3.4: the hub's "Install your first checkers".
            if ($woo) do_action('wpsitechecker_store_empty'); else do_action('wpsitechecker_dashboard_empty');
        } else {
            self::out(self::fill_panel($d));   // 3.7.5: through wp_kses() with the SVG tags of allowed_html()
        }
        if ($woo) do_action('wpsitechecker_store_after'); else do_action('wpsitechecker_dashboard_after');
        if (!$woo) do_action('wpsitechecker_dashboard_license');   // family 3.6.1: a paid add-on shows its own licence form here
        if (!$woo && self::hub_active()) self::out(self::hub_pro_box());   // UI-SPEC §11: the one Pro box, after the results, above How it works
        if ($woo && (self::store_hub_active() || self::store_pro_active())) self::out(self::store_pro_box());   // family 3.6: Clearyvo Store Pro
        self::out(self::hub_crosslink($hub));   // family 3.5: both hubs installed
        WPSiteChecker_UI::how_it_works(['items' => $d['how']]);
        WPSiteChecker_UI::page_close(false);
    }
}
