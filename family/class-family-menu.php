<?php
if (!defined('ABSPATH')) exit;

/**
 * Family 3.0: one Site Toolkit menu entry per GROUP of checkers, the checkers of a group as tabs.
 *
 * Every checker keeps registering its own page under the Site Toolkit menu with its existing slug (old copies need no
 * change): WordPress routes, checks access and titles those pages exactly as before, and every URL keeps working.
 * Only when the menu is printed (filter parent_file, after the page title was computed) the entries of a group are
 * folded into its first entry the user may open, labelled with the group name; the other checkers of the group are
 * reached through the tab bar printed above their pages, and the group entry stays highlighted on all of them.
 * A group with a single checker keeps the checker's own name.
 *
 * Family 3.4.2: a third menu level. Hovering or focusing a group entry opens a flyout with the checkers of the group
 * (logo + name, each a direct link); on phones and touch screens a small toggle shows them as an indented list under
 * the group instead. The list is computed here (only pages the user may open, i.e. checkers that run) and passed to
 * assets/menu.js as JSON; the script adds the markup to the printed menu. Without JavaScript nothing changes.
 * docs/MENU-FLYOUT.md.
 *
 * Family 3.5: the same for every hub (WPSiteChecker_Family::hubs(): the Site Toolkit and the Store Toolkit menu), each
 * with its own groups, tabs, flyouts and Find a checker.
 */
final class WPSiteChecker_Family_Menu {

    /** @var array hub key => full submenu of that hub's menu (items as WordPress stores them) before folding. */
    private static $full = [];
    /** @var array hub key => [group => [slug => item]] in menu order (only groups that are folded, i.e. with 2+ items). */
    private static $groups = [];
    /** @var array slug => [hub key, group] */
    private static $page_group = [];
    /** @var array hub key => folded already */
    private static $folded = [];

    static function init() {
        add_filter('parent_file', [__CLASS__, 'fold'], 9999);
        add_filter('submenu_file', [__CLASS__, 'highlight'], 9999, 2);
        add_action('all_admin_notices', [__CLASS__, 'tabs'], 1);
        add_action('admin_enqueue_scripts', [__CLASS__, 'flyout_assets'], 20);   // after admin_menu: the groups are known
    }

    /** slug => [group, catalog id] for every grouped page (catalog page, legacy pages, the url a tool registers). */
    private static function page_map() {
        static $map = null;
        if ($map === null) {
            $map = [];
            $tools = WPSiteChecker_Family::tools();
            foreach (WPSiteChecker_Family::catalog() as $id => $c) {
                if (!empty($c['retired']) || ($c['group'] ?? '') === '') continue;
                $map[$c['page']] = [$c['group'], $id];
                $map['admin.php?page=' . $c['page']] = [$c['group'], $id];   // family 3.6.1: the link in another hub's menu
                foreach ((array) ($c['legacy_pages'] ?? []) as $p) if (is_string($p)) $map[$p] = [$c['group'], $id];
                $u = (string) ($tools[$id]['url'] ?? '');
                if (preg_match('/^admin\.php\?page=([^&#]+)/', $u, $m)) $map[$m[1]] = [$c['group'], $id];
            }
        }
        return $map;
    }

    /**
     * Group of an admin page slug (catalog page or the url a tool registers), or ''. Family 3.6.1: with $hub, the group
     * as that hub shows it (a checker of several hubs has a group per hub).
     */
    static function group_of_page($slug, $hub = '') {
        $m = self::page_map()[(string) $slug] ?? null;
        if (!$m) return '';
        return $hub !== '' ? WPSiteChecker_Family::group_in($m[1], $hub) : $m[0];
    }

    /**
     * End of admin_menu (from WPSiteChecker_Family::order()): remember the full submenu of a hub's menu and work out
     * its groups.
     *
     * @param string $hub Hub key (site | woo).
     */
    static function build($hub = 'site') {
        global $submenu;
        $slug = WPSiteChecker_Family::hub($hub)['slug'];
        self::$full[$hub] = isset($submenu[$slug]) && is_array($submenu[$slug]) ? $submenu[$slug] : [];
        self::$groups[$hub] = [];
        foreach (self::$page_group as $p => $hg) if ($hg[0] === $hub) unset(self::$page_group[$p]);
        $by = [];
        foreach (self::$full[$hub] as $item) {
            // Only pages this user may open (a shop manager sees Omnibus, not the administrator checkers), so a group
            // entry never points to a page the user cannot open and the tabs list only what is reachable.
            if (!empty($item[1]) && !current_user_can((string) $item[1])) continue;
            $p = (string) ($item[2] ?? '');
            $g = self::group_of_page($p, $hub);
            if ($g !== '') $by[$g][$p] = $item;
        }
        foreach ($by as $g => $items) {
            if (count($items) < 2) continue;
            self::$groups[$hub][$g] = $items;
            foreach (array_keys($items) as $p) self::$page_group[$p] = [$hub, $g];
        }
        self::$folded[$hub] = false;
    }

    /** Full (unfolded) submenu of a hub's menu, for code that lists or looks up pages after the menu was printed. */
    static function full_submenu($hub = 'site') {
        global $submenu;
        return isset(self::$full[$hub]) ? self::$full[$hub] : (array) ($submenu[WPSiteChecker_Family::hub($hub)['slug']] ?? []);
    }

    /** Is an admin page of a hub registered (folded or not; any hub)? */
    static function has_page($slug) {
        foreach (array_keys(WPSiteChecker_Family::hubs()) as $hub) {
            foreach (self::full_submenu($hub) as $item) if (($item[2] ?? '') === $slug) return true;
        }
        return false;
    }

    /** Fold the groups just before WordPress prints the menu. */
    static function fold($parent_file) {
        global $submenu;
        $labels = WPSiteChecker_Family::groups();
        foreach (self::$groups as $hub => $groups) {
            if (!empty(self::$folded[$hub]) || !$groups) continue;
            self::$folded[$hub] = true;
            $slug = WPSiteChecker_Family::hub($hub)['slug'];
            if (empty($submenu[$slug])) continue;
            $first = [];
            foreach ($groups as $g => $items) $first[$g] = array_key_first($items);
            $out = [];
            foreach ($submenu[$slug] as $k => $item) {
                $p = (string) ($item[2] ?? '');
                $g = (self::$page_group[$p][0] ?? '') === $hub ? self::$page_group[$p][1] : '';
                if ($g === '') { $out[$k] = $item; continue; }
                if ($first[$g] !== $p) continue;   // folded into the group entry
                $item[0] = esc_html($labels[$g] ?? $item[0]);
                $out[$k] = $item;
            }
            $submenu[$slug] = $out;   // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- only the hub's own submenu, at print time.
        }
        return $parent_file;
    }

    /** Highlight the group entry on every page of the group. */
    static function highlight($submenu_file, $parent_file = '') {
        global $plugin_page;
        $p = is_string($plugin_page) ? $plugin_page : '';
        if (!isset(self::$page_group[$p])) return $submenu_file;
        list($hub, $g) = self::$page_group[$p];
        return array_key_first(self::$groups[$hub][$g]);
    }

    /** The tab bar of the current page's group (breadcrumb + one tab per checker of the group the user may open). */
    static function tabs() {
        global $plugin_page;
        $p = is_string($plugin_page) ? $plugin_page : '';
        if (!isset(self::$page_group[$p])) return;
        list($hub, $g) = self::$page_group[$p];
        $h = WPSiteChecker_Family::hub($hub);
        $labels = WPSiteChecker_Family::groups();
        $cat = WPSiteChecker_Family::catalog();
        $names = [];
        foreach ($cat as $c) if (!empty($c['page']) && empty($c['retired'])) $names[$c['page']] = (string) ($c['menu'] ?? $c['name']);
        $tabs = '';
        foreach (self::$groups[$hub][$g] as $slug => $item) {
            // Family 3.6.6: a link to a page of another hub's menu (add_hub_links(): slug 'admin.php?page=…') is a URL already;
            // 3.6.1–3.6.5 prefixed it again (admin.php?page=admin.php?page=…, an error page) when its group had a tab bar.
            $link = strpos((string) $slug, '.php') !== false;
            $page = $link && preg_match('/[?&]page=([^&#]+)/', (string) $slug, $m) ? $m[1] : (string) $slug;
            $label = $names[$page] ?? wp_strip_all_tags((string) ($item[0] ?? $slug));
            $cur = $page === $p;
            $tabs .= '<a class="nav-tab' . ($cur ? ' nav-tab-active' : '') . '" href="' . esc_url(WPSiteChecker_Family::admin_url($link ? (string) $slug : 'admin.php?page=' . $slug)) . '"' . ($cur ? ' aria-current="page"' : '') . '>' . esc_html($label) . '</a>';
        }
        $group = (string) ($labels[$g] ?? '');
        $home = WPSiteChecker_Family::hub_label($hub);   // Clearyvo Hub (site, 3.6.4), Clearyvo Store (woo, 3.6.5)
        WPSiteChecker_Family::out('<div class="wpsc-group-nav"><p class="wpsc-crumbs"><a href="' . esc_url(WPSiteChecker_Family::admin_url('admin.php?page=' . $h['slug'])) . '">' . esc_html($home) . '</a> <span aria-hidden="true">/</span> ' . esc_html($group) . '</p>'
            . '<nav class="nav-tab-wrapper wpsc-group-tabs" aria-label="' . esc_attr(sprintf(/* translators: %s: name of a group of checkers */ __('Checkers in %s', 'clearyvo-media-cleanup'), $group)) . '">' . $tabs . '</nav></div>');
    }

    /**
     * Hidden admin page (registered without a menu entry, e.g. "X is turned off"): give admin-header.php a title and
     * keep the hub's menu open (the menu of the hub of $highlight; Site Toolkit by default). Call with the hook suffix
     * add_submenu_page() returned.
     */
    static function hidden_page($hook, $title, $highlight = '') {
        if (!$hook) return;
        add_action('load-' . $hook, function () use ($title, $highlight) {
            $GLOBALS['title'] = $title;   // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- title of a menu-less page.
            // Access was checked already. menu-header.php calls get_admin_page_parent() once more after the filters: drop
            // the hidden entry so it cannot reset the parent to '' (the Site Toolkit menu then stays open).
            global $plugin_page;
            if (isset($GLOBALS['submenu']['']) && is_array($GLOBALS['submenu'][''])) {
                foreach ($GLOBALS['submenu'][''] as $k => $item) if (($item[2] ?? '') === $plugin_page) unset($GLOBALS['submenu'][''][$k]);   // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
            }
            $hub = $highlight !== '' ? WPSiteChecker_Family::hub_of_page($highlight) : '';
            $parent = WPSiteChecker_Family::hub($hub !== '' ? $hub : 'site')['slug'];
            add_filter('parent_file', function () use ($parent) { return $parent; }, 10000);
            if ($highlight !== '') add_filter('submenu_file', function () use ($highlight) { return $highlight; }, 10000);
        });
    }

    // ---- family 3.4.2: flyout with the checkers of each group --------------------------------------------------

    /**
     * What the flyouts of one hub's menu list: the folded groups (2+ checkers the user may open), each with its
     * checkers in menu order. Pages in $full are registered, so their checker runs; pages the user may not open were
     * left out by build().
     *
     * @param string $hub Hub key.
     * @return array{groups: array, all: array, more: string}
     */
    static function flyout_data($hub = 'site') {
        global $plugin_page;
        $cur = is_string($plugin_page) ? $plugin_page : '';
        $labels = WPSiteChecker_Family::groups();
        $cat = WPSiteChecker_Family::catalog();
        $map = self::page_map();
        $item = function ($slug, $wp_item) use ($cat, $map, $cur) {
            $id = $map[$slug][1] ?? '';
            $c = $cat[$id] ?? [];
            $name = (string) ($c['menu'] ?? ($c['name'] ?? ''));
            if ($name === '') $name = wp_strip_all_tags((string) ($wp_item[0] ?? $slug));
            return [
                'slug' => (string) $slug,
                'name' => $name,
                'url'  => WPSiteChecker_Family::admin_url(strpos((string) $slug, '.php') !== false ? (string) $slug : 'admin.php?page=' . $slug),
                'icon' => $id !== '' ? WPSiteChecker_Family::logo_url($id) : '',
                'current' => $slug === $cur,
            ];
        };
        $more = self::more_url($hub);
        $groups = [];
        foreach ((array) (self::$groups[$hub] ?? []) as $g => $items) {
            $list = [];
            foreach ($items as $slug => $wp_item) $list[] = $item($slug, $wp_item);
            $groups[] = ['key' => (string) $g, 'label' => (string) ($labels[$g] ?? $g), 'first' => (string) array_key_first($items), 'items' => $list, 'more' => $more !== '' && self::group_has_more($g, $hub)];
        }
        // Every checker the user may open, for "Find a checker…" on the hub's score entry (grouped or not).
        $all = [];
        foreach ((array) (self::$full[$hub] ?? []) as $wp_item) {
            $slug = (string) ($wp_item[2] ?? '');
            if (!isset($map[$slug]) || (!empty($wp_item[1]) && !current_user_can((string) $wp_item[1]))) continue;
            $row = $item($slug, $wp_item);
            $row['group'] = (string) ($labels[WPSiteChecker_Family::group_in($map[$slug][1], $hub)] ?? '');
            $all[$slug] = $row;
        }
        return ['groups' => $groups, 'all' => array_values($all), 'more' => $more];
    }

    /** The hub plugin's installer screen (Modules / Checkers), for "Install more…" (users who may install plugins), or ''. */
    private static function more_url($hub = 'site') {
        $h = WPSiteChecker_Family::hub($hub);
        if (!$h['running'] || !current_user_can('install_plugins') || !self::has_page($h['modules'])) return '';
        return WPSiteChecker_Family::admin_url('admin.php?page=' . $h['modules']);
    }

    /** Does the catalog have a checker of group $g that is not running here (and could run: WooCommerce for Woo checkers)? */
    private static function group_has_more($g, $hub = 'site') {
        $here = [];
        foreach ((array) (self::$full[$hub] ?? []) as $wp_item) $here[(string) ($wp_item[2] ?? '')] = true;
        foreach (WPSiteChecker_Family::catalog() as $id => $c) {
            if (!empty($c['retired']) || !empty($c['addon']) || isset($here[$c['page']]) || isset($here['admin.php?page=' . $c['page']]) || !WPSiteChecker_Family::in_hub($id, $hub) || WPSiteChecker_Family::group_in($id, $hub) !== $g) continue;
            if (in_array('woocommerce', (array) ($c['requires'] ?? []), true) && !class_exists('WooCommerce', false)) continue;
            return true;
        }
        return false;
    }

    /**
     * menu.js + menu.css on every admin screen of a user who sees a hub's menu with at least one folded group. One
     * configuration per hub menu (window.wpsiteCheckerMenus; window.wpsiteCheckerMenu is the first, as before).
     */
    static function flyout_assets() {
        if (!apply_filters('wpsitechecker_menu_flyout', true)) return;
        $cfgs = [];
        $text = [
            /* translators: %s: name of a group of checkers */
            'checkersIn' => __('Checkers in %s', 'clearyvo-media-cleanup'),
            /* translators: %s: name of a group of checkers */
            'show'       => __('Show the checkers in %s', 'clearyvo-media-cleanup'),
            'more'       => __('Install more…', 'clearyvo-media-cleanup'),
            'find'       => __('Find a checker…', 'clearyvo-media-cleanup'),
            'findLabel'  => __('Find a checker', 'clearyvo-media-cleanup'),
            'allLabel'   => __('All checkers', 'clearyvo-media-cleanup'),
            'none'       => __('No checker matches.', 'clearyvo-media-cleanup'),
            /* translators: %d: number of checkers */
            'found'      => __('%d checkers found', 'clearyvo-media-cleanup'),
            'foundOne'   => __('1 checker found', 'clearyvo-media-cleanup'),
        ];
        foreach (array_keys(WPSiteChecker_Family::hubs()) as $hub) {
            if (!isset(self::$full[$hub]) || empty(self::$groups[$hub])) continue;
            $d = self::flyout_data($hub);
            $slug = WPSiteChecker_Family::hub($hub)['slug'];
            $cfgs[] = [
                'menu'   => 'toplevel_page_' . $slug,
                'home'   => $slug,
                'groups' => $d['groups'],
                'all'    => count($d['all']) >= 5 ? $d['all'] : [],
                'more'   => $d['more'],
                'text'   => $text,
            ];
        }
        if (!$cfgs) return;
        $base = plugins_url('assets/', __FILE__);
        wp_enqueue_style('wpsitechecker-menu', $base . 'menu.css', [], WPSiteChecker_Family::VERSION);
        wp_enqueue_script('wpsitechecker-menu', $base . 'menu.js', [], WPSiteChecker_Family::VERSION, true);
        $json = function ($v) { return wp_json_encode($v, JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_SLASHES); };
        wp_add_inline_script('wpsitechecker-menu', 'window.wpsiteCheckerMenus = ' . $json($cfgs) . '; window.wpsiteCheckerMenu = window.wpsiteCheckerMenus[0];', 'before');
    }
}
