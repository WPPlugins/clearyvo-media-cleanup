<?php
if (!defined('ABSPATH')) exit;

/**
 * Family 3.6.4: the one-time notice when the menus of the Clearyvo plugins merge into the Clearyvo Hub menu.
 *
 * With two or more separate checkers (or the Site Toolkit plugin, Clearyvo Pro, a Pro add-on) their own top-level
 * menus give way to one "Clearyvo Hub" menu (WPSiteChecker_Family::show()). Users who never installed Site Toolkit
 * thought their plugins had gone, so the first time this happens on a site an administrator sees, on the Plugins screen
 * and the Clearyvo page only (family 3.7.5), until they dismiss it or for 30 days at most: "Your Clearyvo plugins are now together under Clearyvo Hub in the admin menu." with the
 * names of the plugins that moved (owner 2026-11-08, docs/DECISIONS.md).
 *
 * When (once per site; a later split and merge does not show it again):
 * - the site menu is shown and was never recorded as merged on this site, and
 * - a separate checker plugin that is now in the hub had its own top-level menu here before (recorded by this class
 *   while the menus were separate), or nothing was ever recorded (a site that runs family 3.6.4 for the first time, e.g.
 *   an update of plugins that were already merged under the old "Site Toolkit" label) and two or more separate checker
 *   plugins are active. Not on a site where the menu appeared only because the Site Toolkit plugin, Clearyvo Pro or a
 *   Pro add-on was installed and no plugin had a menu of its own before: nothing moved there.
 * - Shown for 30 days after the merge at most, only to users with manage_options, only on admin screens (not in the
 *   network admin), until the user dismisses it (stored per user).
 *
 * State: site option wpsitechecker_hub_merged (autoloaded, a few ids) = ['own' => [catalog ids seen with their own
 * menu], 'merged' => time of the first merge (0 = not yet), 'moved' => [catalog ids named in the notice]]; user meta
 * wpsitechecker_hub_merged = time of the dismissal. Both are removed with the last Clearyvo plugin (uninstall helper:
 * wpsitechecker_uninstall_merged_data()). Filter wpsitechecker_hub_merged_notice (bool $show, array $ids): false = off.
 */
final class WPSiteChecker_Family_Merged {

    const OPTION = 'wpsitechecker_hub_merged';
    const META   = 'wpsitechecker_hub_merged';
    const CAP    = 'manage_options';
    const DAYS   = 30;
    const ACTION = 'wpsitechecker_hub_merged';

    static function init() {
        add_action('admin_menu', [__CLASS__, 'record'], 100);   // after the hub menu is built (WPSiteChecker_Family::order at 99)
        add_action('admin_notices', [__CLASS__, 'notice']);
        add_action('wp_ajax_' . self::ACTION, [__CLASS__, 'dismiss']);
        add_action('admin_post_' . self::ACTION, [__CLASS__, 'dismiss']);
    }

    /** Site state: ['own' => string[], 'merged' => int, 'moved' => string[]], or null when nothing was recorded yet. */
    static function state() {
        $s = get_option(self::OPTION, null);
        if (!is_array($s)) return null;
        $ids = function ($v) { return array_values(array_unique(array_filter(array_map('sanitize_key', array_filter((array) $v, 'is_string'))))); };
        return ['own' => $ids($s['own'] ?? []), 'merged' => (int) ($s['merged'] ?? 0), 'moved' => $ids($s['moved'] ?? [])];
    }

    private static function save($s) { update_option(self::OPTION, $s, true); }

    /** Folders of the active plugins of this site (network-activated ones included). */
    private static function active_folders() {
        $f = [];
        $list = (array) get_option('active_plugins', []);
        if (is_multisite()) $list = array_merge($list, array_keys((array) get_site_option('active_sitewide_plugins', [])));
        foreach ($list as $p) if (is_string($p) && false !== strpos($p, '/')) $f[dirname($p)] = true;
        return $f;
    }

    /**
     * Checkers of the site hub whose own separate plugin is active (not only Clearyvo Pro or a bundle), in menu order:
     * catalog id => name.
     */
    static function separate() {
        $active = self::active_folders();
        $cat = WPSiteChecker_Family::catalog();
        $out = [];
        foreach (WPSiteChecker_Family::hub_checkers('site') as $id => $c) {
            if (!empty($cat[$id]['core']) || !empty($cat[$id]['addon'])) continue;
            foreach (array_merge([(string) ($cat[$id]['folder'] ?? '')], (array) ($cat[$id]['alt'] ?? [])) as $f) {
                if (is_string($f) && $f !== '' && isset($active[$f])) { $out[$id] = (string) $cat[$id]['name']; break; }
            }
        }
        return $out;
    }

    /** Site-hub checkers that have their own top-level menu in this request (only possible while the hub is not shown). */
    private static function own_menus() {
        global $menu;
        $pages = [];
        foreach (WPSiteChecker_Family::hub_checkers('site') as $id => $c) if (!empty($c['page'])) $pages[(string) $c['page']] = $id;
        $out = [];
        foreach ((array) $menu as $item) {
            $slug = is_array($item) ? (string) ($item[2] ?? '') : '';
            if (isset($pages[$slug])) $out[] = $pages[$slug];
        }
        return $out;
    }

    /**
     * admin_menu 100: while the menus are separate, remember which checkers had their own menu; the first time the site
     * menu is shown, remember the merge and the plugins to name. Writes only when something changed.
     */
    static function record() {
        if (is_network_admin() || wp_doing_ajax()) return;
        $s = self::state();
        if (!WPSiteChecker_Family::show('site')) {
            $own = self::own_menus();
            if (!$own) return;
            $s = $s ?? ['own' => [], 'merged' => 0, 'moved' => []];
            $all = array_values(array_unique(array_merge($s['own'], $own)));
            if (count($all) !== count($s['own'])) { $s['own'] = $all; self::save($s); }
            return;
        }
        if ($s !== null && $s['merged'] > 0) return;
        $now = self::separate();
        if ($s === null) $moved = count($now) >= 2 ? array_keys($now) : [];   // first run of 3.6.4 on this site
        else $moved = array_intersect($s['own'], array_keys($now)) ? array_keys($now) : [];
        $s = $s ?? ['own' => [], 'merged' => 0, 'moved' => []];
        $s['merged'] = time();
        $s['moved'] = $moved;
        self::save($s);
    }

    /** "A", "A and B", "A, B and C". */
    static function names($names) {
        $names = array_values($names);
        if (count($names) < 2) return (string) ($names[0] ?? '');
        $last = array_pop($names);
        /* translators: 1: comma-separated plugin names, 2: the last plugin name */
        return sprintf(__('%1$s and %2$s', 'clearyvo-media-cleanup'), implode(', ', $names), $last);
    }

    /** The plugins to name now: the recorded ones that still run here (catalog id => name), or [] (no notice). */
    static function pending() {
        if (is_network_admin() || !current_user_can(self::CAP) || !WPSiteChecker_Family::show('site')) return [];
        $s = self::state();
        if ($s === null || $s['merged'] <= 0 || !$s['moved'] || time() - $s['merged'] > self::DAYS * DAY_IN_SECONDS) return [];
        if ((int) get_user_meta(get_current_user_id(), self::META, true) > 0) return [];
        $now = self::separate();
        $out = [];
        foreach ($s['moved'] as $id) if (isset($now[$id])) $out[$id] = $now[$id];
        if (!$out || !apply_filters('wpsitechecker_hub_merged_notice', true, array_keys($out))) return [];
        return $out;
    }

    /** admin_notices: the notice, with "Open Clearyvo Hub" and a dismiss button (AJAX; a plain link without JavaScript). */
    static function notice() {
        // Family 3.7.5: only on the Plugins screen and the Clearyvo menu page, never on other admin screens.
        $screen = function_exists('get_current_screen') ? get_current_screen() : null;
        $page   = isset($_GET['page']) ? sanitize_key(wp_unslash($_GET['page'])) : '';   // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read only, to know the screen.
        if (!($screen && in_array($screen->id, ['plugins'], true)) && $page !== WPSiteChecker_Family::SLUG) return;
        $moved = self::pending();
        if (!$moved) return;
        $hub   = WPSiteChecker_Family::hub_label('site');
        $nonce = wp_create_nonce(self::ACTION);
        $here  = isset($_SERVER['REQUEST_URI']) ? esc_url_raw(wp_unslash($_SERVER['REQUEST_URI'])) : '';
        $off   = add_query_arg(['action' => self::ACTION, '_wpnonce' => $nonce, 'back' => rawurlencode($here)], admin_url('admin-post.php'));
        /* translators: %s: label of the merged admin menu (Clearyvo Hub) */
        $head  = sprintf(__('Your Clearyvo plugins are now together under %s in the admin menu.', 'clearyvo-media-cleanup'), $hub);
        $text  = count($moved) > 1
            /* translators: 1: plugin names ("Media Cleanup and Clearyvo SEO"), 2: label of the merged admin menu */
            ? sprintf(__('%1$s moved into the %2$s menu. Their pages, settings and bookmarks keep working.', 'clearyvo-media-cleanup'), self::names($moved), $hub)
            /* translators: 1: plugin name, 2: label of the merged admin menu */
            : sprintf(__('%1$s moved into the %2$s menu. Its pages, settings and bookmarks keep working.', 'clearyvo-media-cleanup'), self::names($moved), $hub);
        WPSiteChecker_Family::out('<div id="wpsc-hub-merged" class="notice notice-info is-dismissible"><p><strong>' . esc_html($head) . '</strong> ' . esc_html($text) . '</p>'
            . '<p><a class="button button-primary" href="' . esc_url(WPSiteChecker_Family::admin_url('admin.php?page=' . WPSiteChecker_Family::SLUG)) . '">'
            /* translators: %s: label of the merged admin menu */
            . esc_html(sprintf(__('Open %s', 'clearyvo-media-cleanup'), $hub)) . '</a> <a class="button-link wpsc-hub-merged-off" style="margin-left:10px" href="' . esc_url($off) . '">' . esc_html__('Dismiss', 'clearyvo-media-cleanup') . '</a></p></div>');
        wp_register_script('wpsitechecker-hub-merged', false, [], WPSiteChecker_Family::VERSION, true);
        wp_enqueue_script('wpsitechecker-hub-merged');
        wp_add_inline_script('wpsitechecker-hub-merged', '(function(){var n=document.getElementById("wpsc-hub-merged");if(!n||!window.fetch)return;var d=' . wp_json_encode(['url' => admin_url('admin-ajax.php'), 'action' => self::ACTION, 'nonce' => $nonce]) . ';function off(){var b=new FormData();b.append("action",d.action);b.append("_wpnonce",d.nonce);fetch(d.url,{method:"POST",body:b,credentials:"same-origin"});}'
            . 'n.addEventListener("click",function(e){var t=e.target;if(t.closest(".notice-dismiss")){off();}else if(t.closest(".wpsc-hub-merged-off")){e.preventDefault();off();n.parentNode&&n.parentNode.removeChild(n);}});})();');
    }

    /** Dismiss for the current user (AJAX from the notice, or admin-post.php without JavaScript). */
    static function dismiss() {
        $ajax = wp_doing_ajax();
        if (!check_ajax_referer(self::ACTION, '_wpnonce', false)) {
            if ($ajax) wp_send_json_error([], 403);
            wp_die(esc_html__('Your session has expired. Please reload the page and try again.', 'clearyvo-media-cleanup'), 403);
        }
        if (!current_user_can(self::CAP)) {
            if ($ajax) wp_send_json_error([], 403);
            wp_die(esc_html__('Not allowed.', 'clearyvo-media-cleanup'), 403);
        }
        update_user_meta(get_current_user_id(), self::META, time());
        if ($ajax) wp_send_json_success();
        $back = isset($_GET['back']) ? esc_url_raw(wp_unslash($_GET['back'])) : '';   // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- the nonce was checked above.
        wp_safe_redirect($back !== '' ? $back : admin_url());
        exit;
    }
}
