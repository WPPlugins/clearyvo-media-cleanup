<?php
if (!defined('ABSPATH')) exit;

/**
 * Family 3.0: Site health data that is safe against whatever other plugins put into the filters, the site-score
 * opt-out, the WooCommerce requirement and the "Fix these first" list.
 *
 * Health row contract v2 (wpsitechecker_health), every key optional except id; v1 rows keep working:
 *   id, score (0..100|null), ts, headline, todo, why, url,
 *   counts     => ['critical' => int, 'warning' => int, 'notice' => int],
 *   issues     => [['severity' => critical|warning|notice, 'title', 'detail', 'object_label', 'object_url', 'fix_url'], ...],
 *   site_score => false   (shown with its own score, not averaged into the dial; also a catalog field)
 *   hubs       => ['woo' => ['headline', 'todo', 'url', 'issues']]   (family 3.6.1: a checker listed in several hubs
 *                 says something else in one hub's view; the score stays the same)
 * Long lists can come from the filter wpsitechecker_issues ($issues, $id, $limit) instead of the row.
 * A row without issues contributes one issue made from its score, headline and todo, so plugins of family 1.x/2.x
 * appear in "Fix these first" unchanged.
 */
final class WPSiteChecker_Family_Health {

    const SEVERITIES = ['critical' => 0, 'warning' => 1, 'notice' => 2];

    /** Plain one-line text from untrusted data. */
    static function text($v, $max = 300) {
        if (!is_scalar($v)) return '';
        $t = trim(preg_replace('/\s+/u', ' ', wp_strip_all_tags((string) $v)));
        return function_exists('mb_substr') ? mb_substr($t, 0, $max) : substr($t, 0, $max);
    }

    /** A score 0..100, or null. */
    static function score($v) {
        if ($v === null || $v === '' || !is_numeric($v)) return null;
        $f = (float) $v;
        return is_finite($f) ? (int) max(0, min(100, round($f))) : null;
    }

    /** One issue, or null when it is unusable. */
    static function issue($i, $id, $default_url = '') {
        if (!is_array($i)) return null;
        $title = self::text($i['title'] ?? '', 200);
        if ($title === '') return null;
        $sev = is_string($i['severity'] ?? null) && isset(self::SEVERITIES[$i['severity']]) ? $i['severity'] : 'notice';
        $fix = esc_url_raw(self::text($i['fix_url'] ?? '', 2000));
        return [
            'severity'     => $sev,
            'title'        => $title,
            'detail'       => self::text($i['detail'] ?? '', 400),
            'object_label' => self::text($i['object_label'] ?? '', 200),
            'object_url'   => esc_url_raw(self::text($i['object_url'] ?? '', 2000)),
            'fix_url'      => $fix !== '' ? $fix : $default_url,
            'tool'         => (string) $id,
        ];
    }

    /** Health rows keyed by id, every value sanitised; malformed rows are dropped. */
    static function rows() {
        $out = [];
        $raw = apply_filters('wpsitechecker_health', []);
        foreach ((array) $raw as $r) {
            if (!is_array($r) || empty($r['id']) || !is_scalar($r['id'])) continue;
            $id = (string) $r['id'];
            $row = [
                'id'       => $id,
                'score'    => self::score($r['score'] ?? null),
                'ts'       => is_numeric($r['ts'] ?? null) ? max(0, (int) $r['ts']) : 0,
                'headline' => self::text($r['headline'] ?? ''),
                'todo'     => self::text($r['todo'] ?? ''),
                'why'      => self::text($r['why'] ?? '', 1000),
                'url'      => is_string($r['url'] ?? null) ? (string) $r['url'] : '',
            ];
            if (array_key_exists('site_score', $r)) $row['site_score'] = !in_array($r['site_score'], [false, 0, '0', 'false', 'no', 'off'], true);
            if (isset($r['counts']) && is_array($r['counts'])) {
                foreach (array_keys(self::SEVERITIES) as $k) $row['counts'][$k] = is_numeric($r['counts'][$k] ?? null) ? max(0, (int) $r['counts'][$k]) : 0;
            }
            if (isset($r['issues']) && is_array($r['issues'])) $row['issues'] = array_slice($r['issues'], 0, 50);
            // Family 3.6.1: what a checker of several hubs says in one hub's view ('hubs' => [hub => headline, todo, url,
            // issues]); applied by in_view().
            if (isset($r['hubs']) && is_array($r['hubs'])) {
                foreach ($r['hubs'] as $hk => $v) {
                    if (!is_string($hk) || !is_array($v)) continue;
                    $o = [];
                    foreach (['headline', 'todo'] as $k) if (array_key_exists($k, $v)) $o[$k] = self::text($v[$k]);
                    if (isset($v['url']) && is_string($v['url'])) $o['url'] = $v['url'];
                    if (isset($v['issues']) && is_array($v['issues'])) $o['issues'] = array_slice($v['issues'], 0, 50);
                    if ($o) $row['hubs'][sanitize_key($hk)] = $o;
                }
            }
            $out[$id] = $row;
        }
        return $out;
    }

    /** Family 3.6.1: a row as one hub's view shows it (its 'hubs' entry for that hub replaces headline, todo, url, issues). */
    static function in_view(array $row, $hub) {
        if (empty($row['hubs'][$hub]) || !is_array($row['hubs'][$hub])) return $row;
        return array_merge($row, $row['hubs'][$hub]);
    }

    /** Is this tool averaged into the site score? (catalog field, overridden by its row) */
    static function in_site_score($id, array $row = []) {
        if (array_key_exists('site_score', $row)) return (bool) $row['site_score'];
        $c = WPSiteChecker_Family::catalog()[$id] ?? [];
        return !(isset($c['site_score']) && false === $c['site_score']);
    }

    /** Are the requirements of a catalog tool met (only 'woocommerce' is known)? */
    static function requirements_met($id) {
        $c = WPSiteChecker_Family::catalog()[$id] ?? [];
        foreach ((array) ($c['requires'] ?? []) as $req) {
            if ('woocommerce' === $req && !class_exists('WooCommerce', false)) return false;
        }
        return true;
    }

    /**
     * Issues of the tools that run, most severe first, at most 5 per tool before the rest fill the list.
     *
     * @param array $rows   rows() of the tools that run, keyed by id, with 'url' resolved to an admin URL.
     * @param int   $limit  Max issues.
     */
    static function issues(array $rows, $limit = 10) {
        $limit = max(1, min(200, (int) $limit));
        $all = [];
        foreach ($rows as $id => $r) {
            $url  = (string) ($r['admin_url'] ?? '');
            $list = [];
            $given = isset($r['issues']) && is_array($r['issues']) ? $r['issues'] : null;
            $filtered = apply_filters('wpsitechecker_issues', $given, $id, $limit);
            if (is_array($filtered)) {
                $scored = self::in_site_score($id, $r);
                foreach (array_slice($filtered, 0, 50) as $i) {
                    $x = self::issue($i, $id, $url);
                    // Tools outside the site score (e.g. Site Handbook's readiness checklist) only add critical items:
                    // their warnings are to-dos, not site problems, and must not crowd out real findings.
                    if ($x && ($scored || $x['severity'] === 'critical')) $list[] = $x;
                }
            } elseif (($r['score'] ?? null) !== null && $r['score'] < 90 && ($r['todo'] !== '' || $r['headline'] !== '') && self::in_site_score($id, $r)) {
                // (A tool outside the site score, e.g. Site Handbook's readiness checklist, adds only the issues it lists.)
                // Rows of plugins without an issue list: one issue from the score and the headline. Family 3.1: the
                // kit's score tones (poor < 60 critical, fair < 90 warning), as everywhere else.
                $list[] = self::issue(['severity' => $r['score'] < 60 ? 'critical' : 'warning', 'title' => $r['todo'] !== '' ? $r['todo'] : $r['headline'], 'detail' => $r['todo'] !== '' ? $r['headline'] : '', 'fix_url' => $url], $id, $url);
            }
            foreach ($list as $n => $x) { $x['_o'] = count($all); $all[] = $x; }
        }
        usort($all, function ($a, $b) { return (self::SEVERITIES[$a['severity']] <=> self::SEVERITIES[$b['severity']]) ?: ($a['_o'] <=> $b['_o']); });
        // Balance: at most 5 per tool first, then the remaining places in severity order.
        $picked = []; $rest = []; $per = [];
        foreach ($all as $k => $x) {
            $per[$x['tool']] = ($per[$x['tool']] ?? 0) + 1;
            if ($per[$x['tool']] <= 5) $picked[$k] = $x; else $rest[$k] = $x;
        }
        $picked = array_slice($picked, 0, $limit, true);
        foreach ($rest as $k => $x) { if (count($picked) >= $limit) break; $picked[$k] = $x; }
        ksort($picked);
        return array_map(function ($x) { unset($x['_o']); return $x; }, array_values($picked));
    }

    /** Totals of the counts the tools report (and of the issues of tools that report no counts). */
    static function totals(array $rows, array $issues) {
        $t = ['critical' => 0, 'warning' => 0, 'notice' => 0];
        $counted = [];
        foreach ($rows as $id => $r) {
            if (!isset($r['counts'])) continue;
            $counted[$id] = true;
            foreach ($t as $k => $v) $t[$k] += $r['counts'][$k];
        }
        foreach ($issues as $i) if (!isset($counted[$i['tool']])) $t[$i['severity']]++;
        return $t;
    }

    /** The "Fix these first" box as escaped HTML (older callers), '' when there is nothing to fix. */
    static function fix_list_html(array $issues) {
        if (!$issues) return '';
        ob_start();
        self::fix_list($issues);
        return (string) ob_get_clean();
    }

    /**
     * "Fix these first" on Site health (family 3.1: the kit's results table – Severity · Issue · Checker · Actions).
     * Prints nothing when there is nothing to fix.
     */
    static function fix_list(array $issues) {
        if (!$issues) return;
        $cat = WPSiteChecker_Family::catalog();
        WPSiteChecker_UI::heading(__('Fix these first', 'clearyvo-media-cleanup'), 'wpsc-fix-title');
        WPSiteChecker_UI::table_open(['id' => 'wpsc-fix', 'label' => __('Fix these first', 'clearyvo-media-cleanup'), 'class' => 'widefat striped wpsc-fix-table cvf-table--stack']);
        WPSiteChecker_UI::table_head(['severity' => __('Severity', 'clearyvo-media-cleanup'), 'item' => __('Issue', 'clearyvo-media-cleanup'), 'tool' => __('Checker', 'clearyvo-media-cleanup'), 'actions' => ['label' => __('Actions', 'clearyvo-media-cleanup')]]);
        $h = '<tbody>';
        foreach ($issues as $i) {
            $tool = isset($cat[$i['tool']]) ? (string) $cat[$i['tool']]['name'] : $i['tool'];
            $obj  = $i['object_label'] !== '' ? ($i['object_url'] !== '' ? ' <a href="' . esc_url($i['object_url']) . '">' . esc_html($i['object_label']) . '</a>' : ' ' . esc_html($i['object_label'])) : '';
            $h   .= '<tr><td class="column-severity">' . WPSiteChecker_UI::severity_badge_html($i['severity']) . '</td>'
                . '<td><strong>' . esc_html($i['title']) . '</strong>' . $obj . ($i['detail'] !== '' ? '<span class="cvf-detail">' . esc_html($i['detail']) . '</span>' : '') . '</td>'
                . '<td>' . esc_html($tool) . '</td>'
                . '<td class="column-actions">' . ($i['fix_url'] !== '' ? '<a class="button button-small" href="' . esc_url($i['fix_url']) . '">' . esc_html__('Fix', 'clearyvo-media-cleanup') . '<span class="screen-reader-text">: ' . esc_html($i['title']) . '</span></a>' : WPSiteChecker_UI::none_html(__('No action', 'clearyvo-media-cleanup'))) . '</td></tr>';
        }
        WPSiteChecker_UI::html($h . '</tbody>');
        WPSiteChecker_UI::table_close();
    }
}
