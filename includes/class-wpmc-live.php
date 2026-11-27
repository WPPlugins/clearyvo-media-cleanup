<?php
if (!defined('ABSPATH')) exit;
/**
 * Live-page check (1.26.3) for "Uploaded to a page, but not shown on it".
 *
 * The scan reads the database; a theme or plugin can still show a page's uploaded images (an automatic gallery, a
 * slider) without writing them anywhere. This check opens each page the way a visitor sees it (and the front page
 * once), collects every image file name in the HTML (src, srcset, data-* attributes, inline styles, JSON) and marks each
 * item:
 * - shown:  one of its files (the original, the -scaled copy, any size or WebP copy) is on the page, which is noted;
 * - absent: none of them is, neither on its page nor on the front page.
 *
 * Results are kept in the option wpmc_live_seen (att_id => [s, u, t]) until the next scan. Items marked "shown" cannot
 * be ticked, and the move to the quarantine refuses them.
 */
final class WPMC_Live {
    const OPTION = 'wpmc_live_seen';
    const BUDGET = 12;   // seconds of work per request

    static function init() {
        add_action('wp_ajax_wpmc_live_check', [__CLASS__, 'ajax']);
    }

    /** @return array att_id => ['s' => 'shown'|'absent', 'u' => url, 't' => time] */
    static function all() {
        $v = get_option(self::OPTION, []);
        return is_array($v) ? $v : [];
    }

    /** '' (not checked) | 'shown' | 'absent' */
    static function state($id) {
        $a = self::all();
        return isset($a[(int) $id]['s']) ? (string) $a[(int) $id]['s'] : '';
    }

    /** Forget the results (a new scan). */
    static function reset() {
        delete_option(self::OPTION);
    }

    /** Parents (posts) of the attached candidates, optionally only one. */
    private static function parents($only) {
        global $wpdb;
        if ($only > 0) return [$only];
        return array_map('intval', $wpdb->get_col($wpdb->prepare("SELECT DISTINCT p.post_parent FROM %i f JOIN %i p ON p.ID=f.att_id WHERE f.decision='candidate' AND f.cat='attached' AND f.role='att' ORDER BY p.post_parent", WPMC_DB::t('files'), $wpdb->posts)));
    }

    /**
     * Image file names in a page as a visitor gets it (lower case, URL-decoded): [names, error].
     *
     * @param string $url Address.
     * @return array
     */
    static function names_in($url) {
        $r = wp_remote_get(add_query_arg('wpmc_live', wp_generate_password(8, false), $url), [
            'timeout'     => 20,
            'redirection' => 3,
            'sslverify'   => apply_filters('https_local_ssl_verify', false), // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress core filter for loopback requests.
            'headers'     => ['Cache-Control' => 'no-cache'],
            'cookies'     => [],
        ]);
        if (is_wp_error($r)) return [[], $r->get_error_message()];
        $code = (int) wp_remote_retrieve_response_code($r);
        if ($code >= 400) return [[], 'HTTP ' . $code];
        $html = rawurldecode(str_replace(['\\/', '&#038;', '&amp;'], ['/', '&', '&'], (string) wp_remote_retrieve_body($r)));
        preg_match_all('#([A-Za-z0-9_\-.%\p{L}]+\.(?:jpe?g|png|gif|webp|avif|bmp|tiff?))#iu', $html, $m);
        $out = [];
        foreach ($m[1] as $n) $out[function_exists('mb_strtolower') ? mb_strtolower($n) : strtolower($n)] = true;
        return [$out, ''];
    }

    /** File names (lower case) of a Media Library item. */
    private static function item_names($id) {
        $out = [];
        foreach (WPMC_Unused::files_of($id) as $rel) {
            $b = basename((string) $rel);
            $out[] = function_exists('mb_strtolower') ? mb_strtolower($b) : strtolower($b);
        }
        return $out;
    }

    /** AJAX: check the next pages. POST: post (one parent or 0), pos (index into the parents). */
    static function ajax() {
        check_ajax_referer('wpmc_nonce', 'nonce');
        if (!current_user_can('manage_options')) wp_send_json_error(['message' => __('Not allowed.', 'clearyvo-media-cleanup')], 403);
        global $wpdb;
        $only = isset($_POST['post']) ? absint(wp_unslash($_POST['post'])) : 0;
        $pos  = isset($_POST['pos']) ? absint(wp_unslash($_POST['pos'])) : 0;
        $list = self::parents($only);
        $seen = self::all();
        $t0   = microtime(true);
        $home = get_transient('wpmc_live_home');
        if (!is_array($home)) {
            $home = self::names_in(home_url('/'))[0];
            set_transient('wpmc_live_home', $home, 10 * MINUTE_IN_SECONDS);
        }
        $notes = [];
        while ($pos < count($list) && microtime(true) - $t0 < self::BUDGET) {
            $pid  = $list[$pos++];
            $post = get_post($pid);
            $url  = $post && get_post_status($post) === 'publish' && is_post_type_viewable($post->post_type) ? (string) get_permalink($post) : '';
            $names = [];
            if ($url !== '') {
                list($names, $err) = self::names_in($url);
                if ($err !== '') {   // the page could not be read: its items stay unchecked
                    /* translators: 1: page title, 2: error */
                    $notes[] = sprintf(__('%1$s could not be opened (%2$s); its images stay unchecked.', 'clearyvo-media-cleanup'), $post ? get_the_title($post) : '#' . $pid, $err);
                    continue;
                }
            }
            $ids = array_map('intval', $wpdb->get_col($wpdb->prepare("SELECT f.att_id FROM %i f JOIN %i p ON p.ID=f.att_id WHERE f.decision='candidate' AND f.cat='attached' AND f.role='att' AND p.post_parent=%d", WPMC_DB::t('files'), $wpdb->posts, $pid)));
            foreach ($ids as $id) {
                $s = 'absent'; $u = '';
                foreach (self::item_names($id) as $n) {
                    if (isset($names[$n])) { $s = 'shown'; $u = $url; break; }
                    if (isset($home[$n])) { $s = 'shown'; $u = home_url('/'); break; }
                }
                $seen[$id] = ['s' => $s, 'u' => $u, 't' => time()];
            }
        }
        update_option(self::OPTION, $seen, false);
        $done = $pos >= count($list);
        if ($done) delete_transient('wpmc_live_home');
        $shown = 0; $absent = 0;
        foreach ($seen as $x) { if (($x['s'] ?? '') === 'shown') $shown++; elseif (($x['s'] ?? '') === 'absent') $absent++; }
        wp_send_json_success(['pos' => $pos, 'total' => count($list), 'done' => $done, 'shown' => $shown, 'absent' => $absent, 'notes' => $notes]);
    }
}
