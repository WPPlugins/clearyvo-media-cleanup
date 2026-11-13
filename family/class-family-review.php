<?php
if (!defined('ABSPATH')) exit;

/**
 * Family 3.4.4: the WordPress.org review request, coordinated across every installed Clearyvo plugin.
 *
 * Rules (owner, docs/DECISIONS.md 2026-11-04; details in docs/REVIEW-REQUEST.md):
 * - A checker asks only when its free separate plugin (catalog 'folder' = WordPress.org slug) is active on this site,
 *   its code runs, it has been in use for 7 days or more (first seen on a Clearyvo admin page, option below) and it has
 *   at least one result (its Site health row has a score or a "last checked" time).
 * - One checker at a time: the eligible one in use longest (then catalog order); it keeps asking the user until they
 *   answer. At most one answered request per user every 30 days, whichever checker it was.
 * - Only on the checker's own page (printed by WPSiteChecker_UI::page_open() under the header), for users with
 *   manage_options, never in the network admin, never for the hub, Clearyvo Pro or the Pro add-ons.
 * - "Rate on WordPress.org" (new tab; never again for that checker), "Later" (30 days), "Don't ask again" (never again
 *   for that checker). No stars are pre-selected, nothing is offered in exchange.
 *
 * State: site option wpsitechecker_review (not autoloaded) = ['since' => [catalog id => first-seen time]];
 * user meta wpsitechecker_review = ['ids' => [id => ['s' => rated|later|never, 't' => time]], 'last' => time of the last
 * answer, 'cur' => id currently asking]. Both are removed with the last Clearyvo plugin (uninstall helper).
 *
 * Filters: wpsitechecker_review_request (bool $on, string $id) – false turns the request off;
 * wpsitechecker_review_since (int $ts, string $id) – the first-seen time (tests use it to travel in time).
 */
final class WPSiteChecker_Family_Review {

    const OPTION     = 'wpsitechecker_review';
    const META       = 'wpsitechecker_review';
    const CAP        = 'manage_options';
    const DAYS_USED  = 7;
    const DAYS_LATER = 30;
    const DAYS_GAP   = 30;
    const ACTION     = 'wpsitechecker_review';

    /** @var array|null Health rows of this request. */
    private static $rows = null;
    /** @var bool The card was printed in this request. */
    private static $printed = false;

    static function init() {
        add_action('admin_init', [__CLASS__, 'record']);
        add_action('wp_ajax_' . self::ACTION, [__CLASS__, 'answer']);
        add_action('admin_post_' . self::ACTION, [__CLASS__, 'answer']);
    }

    /** Checkers that may ask: catalog id => WordPress.org slug (the folder of their free separate plugin). */
    static function slugs() {
        $out = [];
        foreach (WPSiteChecker_Family::checkers() as $id => $c) {
            if (empty($c['folder']) || !is_string($c['folder']) || !empty($c['addon']) || !empty($c['core']) || (isset($c['pro']) && true === $c['pro'])) continue;
            $out[$id] = sanitize_key($c['folder']);
        }
        return $out;
    }

    /** The review form on WordPress.org: no rating parameter, no pre-selected stars. */
    static function review_url($slug) {
        return 'https://wordpress.org/support/plugin/' . rawurlencode((string) $slug) . '/reviews/#new-post';
    }

    /** Folders of the active plugins of this site (network-activated ones included). */
    private static function active_folders() {
        static $f = null;
        if ($f !== null) return $f;
        $f = [];
        $list = (array) get_option('active_plugins', []);
        if (is_multisite()) $list = array_merge($list, array_keys((array) get_site_option('active_sitewide_plugins', [])));
        foreach ($list as $p) if (is_string($p) && false !== strpos($p, '/')) $f[dirname($p)] = true;
        return $f;
    }

    /** The checker runs from its own WordPress.org plugin here (not only from Clearyvo Pro or another bundle). */
    private static function standalone_runs($id) {
        $slugs = self::slugs();
        $c = WPSiteChecker_Family::catalog()[$id] ?? [];
        if (!isset($slugs[$id]) || empty($c['module'])) return false;
        if (!isset(self::active_folders()[$slugs[$id]])) return false;
        return WPSiteChecker_Family::copy_running((string) $c['module']) && WPSiteChecker_Family_Health::requirements_met($id);
    }

    /** Site state: ['since' => [id => ts]]. */
    private static function site() {
        $s = get_option(self::OPTION, []);
        $s = is_array($s) ? $s : [];
        $s['since'] = isset($s['since']) && is_array($s['since']) ? array_map('intval', $s['since']) : [];
        return $s;
    }

    /**
     * admin_init on a Clearyvo page: remember when each checker that runs from its own plugin was first seen. One
     * read of a non-autoloaded option, a write only when a checker is new.
     */
    static function record() {
        if (wp_doing_ajax() || is_network_admin() || !current_user_can(self::CAP)) return;
        $page = isset($_GET['page']) ? sanitize_key(wp_unslash($_GET['page'])) : '';   // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read only, to know the screen.
        if ($page === '' || !in_array($page, WPSiteChecker_Family::pages(), true)) return;
        $s = self::site(); $new = false;
        foreach (array_keys(self::slugs()) as $id) {
            if (!isset($s['since'][$id]) && self::standalone_runs($id)) { $s['since'][$id] = time(); $new = true; }
        }
        if ($new) update_option(self::OPTION, $s, false);
    }

    /** First-seen time of a checker (0 = never seen), filterable. */
    static function since($id) {
        $s = self::site();
        return (int) apply_filters('wpsitechecker_review_since', (int) ($s['since'][$id] ?? 0), (string) $id);
    }

    /** The checker has at least one result: a score or a "last checked" time in its Site health row. */
    static function has_results($id) {
        if (self::$rows === null) self::$rows = WPSiteChecker_Family_Health::rows();
        $r = self::$rows[$id] ?? null;
        return is_array($r) && (null !== $r['score'] || (int) $r['ts'] > 0);
    }

    /** User state, normalised. */
    private static function user_state($uid) {
        $m = get_user_meta($uid, self::META, true);
        $m = is_array($m) ? $m : [];
        $ids = [];
        foreach ((array) ($m['ids'] ?? []) as $id => $v) {
            if (is_string($id) && is_array($v) && in_array($v['s'] ?? '', ['rated', 'later', 'never'], true)) $ids[$id] = ['s' => $v['s'], 't' => (int) ($v['t'] ?? 0)];
        }
        return ['ids' => $ids, 'last' => (int) ($m['last'] ?? 0), 'cur' => is_string($m['cur'] ?? null) ? $m['cur'] : ''];
    }

    /** May checker $id ask this user now (every rule except the 30-day gap)? */
    private static function eligible($id, array $u) {
        if (!isset(self::slugs()[$id]) || !apply_filters('wpsitechecker_review_request', true, (string) $id)) return false;
        $mine = $u['ids'][$id] ?? null;
        if ($mine && ($mine['s'] !== 'later' || $mine['t'] + self::DAYS_LATER * DAY_IN_SECONDS > time())) return false;
        if (!self::standalone_runs($id)) return false;
        $since = self::since($id);
        if ($since <= 0 || time() - $since < self::DAYS_USED * DAY_IN_SECONDS) return false;
        return self::has_results($id);
    }

    /** The one checker that asks the current user now, or ''. */
    static function current() {
        if (is_network_admin() || !current_user_can(self::CAP)) return '';
        $uid = get_current_user_id();
        if (!$uid) return '';
        $u = self::user_state($uid);
        if ($u['last'] > 0 && time() - $u['last'] < self::DAYS_GAP * DAY_IN_SECONDS) return '';
        if ($u['cur'] !== '' && self::eligible($u['cur'], $u)) return $u['cur'];
        // Deterministic: the checker in use longest, then catalog order.
        $order = [];
        $i = 0;
        foreach (array_keys(self::slugs()) as $id) { $order[$id] = [self::since($id) ?: PHP_INT_MAX, $i++]; }
        uasort($order, function ($a, $b) { return ($a[0] <=> $b[0]) ?: ($a[1] <=> $b[1]); });
        foreach (array_keys($order) as $id) {
            if (!self::eligible($id, $u)) continue;
            if ($u['cur'] !== $id) {
                $m = get_user_meta($uid, self::META, true);
                $m = is_array($m) ? $m : [];
                $m['cur'] = $id;
                update_user_meta($uid, self::META, $m);
            }
            return $id;
        }
        return '';
    }

    /** One button as a form posting to admin-post.php (nonce, capability checked there). */
    private static function form($id, $do, $label, $class, $sr = '', $new_tab = false) {
        $back = isset($_SERVER['REQUEST_URI']) ? esc_url_raw(wp_unslash($_SERVER['REQUEST_URI'])) : '';
        return '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" data-cvf-review-do="' . esc_attr($do) . '"' . ($new_tab ? ' target="_blank" rel="noopener"' : '') . '>'
            . '<input type="hidden" name="action" value="' . esc_attr(self::ACTION) . '"><input type="hidden" name="id" value="' . esc_attr($id) . '"><input type="hidden" name="do" value="' . esc_attr($do) . '">'
            . '<input type="hidden" name="_wpnonce" value="' . esc_attr(wp_create_nonce(self::ACTION)) . '"><input type="hidden" name="back" value="' . esc_attr($back) . '">'
            . '<button type="submit" class="' . esc_attr($class) . '">' . esc_html($label) . ($sr !== '' ? '<span class="screen-reader-text"> ' . esc_html($sr) . '</span>' : '') . '</button></form>';
    }

    /**
     * The card, printed by WPSiteChecker_UI::page_open() under the page header of checker $id, when $id is the one that
     * asks and the screen is its own page. Escaped HTML is echoed.
     */
    static function card($id) {
        if (self::$printed || !is_admin() || !is_string($id) || !isset(self::slugs()[$id])) return;
        $c = WPSiteChecker_Family::catalog()[$id];
        $page = isset($_GET['page']) ? sanitize_key(wp_unslash($_GET['page'])) : '';   // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read only, to know the screen.
        $own = array_merge([(string) $c['page']], array_filter((array) ($c['legacy_pages'] ?? []), 'is_string'));
        if (!in_array($page, $own, true) || self::current() !== $id) return;
        self::$printed = true;
        $name = (string) (!empty($c['plugin']) ? $c['plugin'] : $c['name']);
        $tid = 'cvf-review-' . sanitize_html_class($id);
        /* translators: %s: plugin name */
        $q = sprintf(__('Is %s useful?', 'clearyvo-media-cleanup'), $name);
        $html = '<div class="cvf-review" data-cvf-review="' . esc_attr($id) . '" role="region" aria-labelledby="' . esc_attr($tid) . '"'
            . ' data-done-rate="' . esc_attr__('Thank you. It will not ask again.', 'clearyvo-media-cleanup') . '"'
            . ' data-done-later="' . esc_attr__('Hidden. It may ask again in 30 days.', 'clearyvo-media-cleanup') . '"'
            . ' data-done-never="' . esc_attr__('Hidden. It will not ask again.', 'clearyvo-media-cleanup') . '">'
            . '<p class="cvf-review__text"><strong id="' . esc_attr($tid) . '">' . esc_html($q) . '</strong> ' . esc_html__('A short review on WordPress.org helps others find it.', 'clearyvo-media-cleanup') . '</p>'
            . '<div class="cvf-review__actions">'
            . self::form($id, 'rate', __('Rate on WordPress.org', 'clearyvo-media-cleanup'), 'button', __('(opens in a new tab)', 'clearyvo-media-cleanup'), true)
            . self::form($id, 'later', __('Later', 'clearyvo-media-cleanup'), 'button')
            . self::form($id, 'never', __('Don\'t ask again', 'clearyvo-media-cleanup'), 'button-link cvf-review__never')
            . '</div></div>';
        echo $html; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built from escaped parts above.
    }

    /** Allow the redirect to WordPress.org's review form (the "Rate" form post). */
    static function allow_wporg($hosts) { $hosts[] = 'wordpress.org'; return $hosts; }

    /** AJAX / admin-post: Rate, Later or Don't ask again, for the current user. */
    static function answer() {
        $ajax = wp_doing_ajax();
        $deny = function ($msg) use ($ajax) {
            if ($ajax) wp_send_json_error(['message' => $msg], 403);
            wp_die(esc_html($msg), 403);
        };
        if (!check_ajax_referer(self::ACTION, '_wpnonce', false)) $deny(__('Your session has expired. Please reload the page and try again.', 'clearyvo-media-cleanup'));
        if (!current_user_can(self::CAP)) $deny(__('Not allowed.', 'clearyvo-media-cleanup'));   // before any request data is read
        $id = isset($_POST['id']) ? sanitize_key(wp_unslash($_POST['id'])) : '';
        $do = isset($_POST['do']) ? sanitize_key(wp_unslash($_POST['do'])) : '';
        $slugs = self::slugs();
        if (!current_user_can(self::CAP) || !isset($slugs[$id]) || !in_array($do, ['rate', 'later', 'never'], true)) $deny(__('Not allowed.', 'clearyvo-media-cleanup'));
        $uid = get_current_user_id();
        $m = get_user_meta($uid, self::META, true);
        $m = is_array($m) ? $m : [];
        $m['ids'] = isset($m['ids']) && is_array($m['ids']) ? $m['ids'] : [];
        $m['ids'][$id] = ['s' => $do === 'rate' ? 'rated' : $do, 't' => time()];
        $m['last'] = time();
        unset($m['cur']);
        update_user_meta($uid, self::META, $m);
        $url = self::review_url($slugs[$id]);
        if ($ajax) wp_send_json_success($do === 'rate' ? ['url' => $url] : []);
        if ($do === 'rate') {
            add_filter('allowed_redirect_hosts', [__CLASS__, 'allow_wporg']);
            wp_safe_redirect($url);
            exit;
        }
        $back = isset($_POST['back']) ? esc_url_raw(wp_unslash($_POST['back'])) : '';
        wp_safe_redirect($back !== '' ? $back : admin_url());
        exit;
    }
}
