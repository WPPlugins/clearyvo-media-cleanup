<?php
if (!defined('ABSPATH')) { exit; }

/**
 * The scan. It runs in small steps (each admin-ajax request works for about three seconds) so a big
 * site never hits the PHP time or memory limit, and every post is read exactly once:
 *
 *   files   -> size and presence of every PDF
 *   posts   -> content and excerpt of posts, pages, drafts, reusable blocks, templates, navigation ...
 *   meta    -> custom fields that contain a ".pdf" link (page builders, menus, ACF with URLs ...)
 *   ids     -> custom fields that hold the attachment ID itself (ACF file fields, menu items)
 *   options -> widgets, theme settings and other options that contain a ".pdf" link
 *   hash    -> SHA-256, only for files that share their size with another PDF
 *
 * Instead of searching every post for every PDF, each text is scanned once for ".pdf" links and the
 * links are looked up in a path => attachment table, so the work grows with the content, not with
 * content x PDFs. The scan only reads. The result is kept in one option until the next scan.
 */
final class WPPDF_Scan {
    const OPT_STATE  = 'wppdf_state';
    const OPT_WORK   = 'wppdf_work';
    const OPT_RESULT = 'wppdf_result';
    const LOCK       = 'wppdf_lock';
    const BUDGET     = 3.0;          // seconds of work per request
    const HASH_MAX   = 26214400;     // 25 MB: larger files are not compared byte for byte
    const REF_CAP    = 30;           // references kept per PDF (the count keeps going)
    const POST_BATCH = 40;
    const META_BATCH = 25;
    const ID_CHUNK   = 400;
    const SKIP_TYPES = array('attachment', 'revision', 'auto-draft', 'customize_changeset', 'oembed_cache', 'user_request', 'nav_menu_item');
    const WEIGHT     = array('files' => 5, 'posts' => 35, 'meta' => 25, 'ids' => 10, 'options' => 5, 'hash' => 20);
    const SKIP_KEYS  = array('_thumbnail_id', '_edit_last', '_edit_lock', '_wp_old_date', '_wp_trash_meta_time', '_wp_desired_post_slug');

    /** Reference kinds: c link in content, b file block, s shortcode, f custom field link, i ID in a custom field (possible), m menu, o setting/widget. */
    static function kinds() {
        return array(
            'c' => __('link', 'clearyvo-media-cleanup'),
            'b' => __('file block', 'clearyvo-media-cleanup'),
            's' => __('shortcode', 'clearyvo-media-cleanup'),
            'f' => __('custom field', 'clearyvo-media-cleanup'),
            'i' => __('ID in custom field (possible)', 'clearyvo-media-cleanup'),
            'm' => __('menu', 'clearyvo-media-cleanup'),
            'o' => __('setting / widget', 'clearyvo-media-cleanup'),
        );
    }

    static function result() {
        $r = get_option(self::OPT_RESULT);
        return (is_array($r) && isset($r['files'])) ? $r : null;
    }

    /** A scan that was started and not finished (null if none). */
    static function state() {
        $s = get_option(self::OPT_STATE);
        return (is_array($s) && !empty($s['phase'])) ? $s : null;
    }

    static function pdf_ids() {
        global $wpdb;
        return array_map('intval', (array) $wpdb->get_col($wpdb->prepare("SELECT ID FROM %i WHERE post_type='attachment' AND post_mime_type='application/pdf' AND post_status <> 'trash' ORDER BY ID ASC", $wpdb->posts)));
    }

    /** One slice of work. Returns progress for the browser. */
    static function step($restart = false) {
        if (function_exists('set_time_limit')) { @set_time_limit(60); }  // phpcs:ignore Squiz.PHP.DiscouragedFunctions.Discouraged -- one short step; the scan is split into steps of a few seconds.
        if (get_transient(self::LOCK)) { return array('busy' => true); }
        set_transient(self::LOCK, 1, 30);
        try {
            $out = self::run($restart);
        } catch (\Throwable $e) {
            delete_transient(self::LOCK);
            return array('error' => $e->getMessage());
        }
        delete_transient(self::LOCK);
        return $out;
    }

    private static function run($restart) {
        global $wpdb;
        $st = self::state();
        $work = get_option(self::OPT_WORK);
        if ($restart || !$st || !is_array($work)) {
            $st = array(
                'phase'   => 'files', 'cur' => 0, 'started' => time(),
                'maxpost' => (int) $wpdb->get_var($wpdb->prepare('SELECT MAX(ID) FROM %i', $wpdb->posts)),
                'maxmeta' => (int) $wpdb->get_var($wpdb->prepare('SELECT MAX(meta_id) FROM %i', $wpdb->postmeta)),
                'ids'     => self::pdf_ids(),
            );
            $work = array('files' => array(), 'refs' => array(), 'rc' => array(), 'hash' => array(), 'hq' => array());
        }
        list($map, $depth) = self::rel_map($st['ids']);
        $ctx = array('map' => $map, 'depth' => $depth, 'set' => array_flip($st['ids']));
        $t0 = microtime(true);
        do {
            $fn = 'ph_' . $st['phase'];
            self::$fn($st, $work, $ctx, $t0);
        } while ($st['phase'] !== 'done' && microtime(true) - $t0 < self::BUDGET);

        if ($st['phase'] === 'done') {
            update_option(self::OPT_RESULT, array(
                'time'  => time(), 'secs' => time() - (int) $st['started'],
                'files' => $work['files'], 'refs' => $work['refs'], 'rc' => $work['rc'], 'hash' => $work['hash'],
            ), false);
            delete_option(self::OPT_STATE);
            delete_option(self::OPT_WORK);
            return array('done' => true, 'pct' => 100, 'phase' => 'done', 'pos' => 0, 'label' => __('Done', 'clearyvo-media-cleanup'));
        }
        update_option(self::OPT_STATE, $st, false);
        update_option(self::OPT_WORK, $work, false);
        return array('done' => false, 'pct' => self::pct($st, $work), 'phase' => $st['phase'], 'pos' => (int) $st['cur'], 'label' => self::label($st['phase']));
    }

    static function label($phase) {
        $l = array(
            'files'   => __('Checking the PDF files…', 'clearyvo-media-cleanup'),
            'posts'   => __('Reading posts, pages and blocks…', 'clearyvo-media-cleanup'),
            'meta'    => __('Reading custom fields and menus…', 'clearyvo-media-cleanup'),
            'ids'     => __('Looking for stored attachment IDs…', 'clearyvo-media-cleanup'),
            'options' => __('Reading widgets and settings…', 'clearyvo-media-cleanup'),
            'hash'    => __('Comparing files of the same size…', 'clearyvo-media-cleanup'),
        );
        return $l[$phase] ?? '';
    }

    private static function pct($st, $work) {
        $done = 0.0; $order = array_keys(self::WEIGHT);
        foreach ($order as $ph) {
            if ($ph === $st['phase']) {
                $den = array('files' => count($st['ids']), 'posts' => $st['maxpost'], 'meta' => $st['maxmeta'], 'ids' => count($st['ids']), 'options' => 1, 'hash' => count($work['hq']))[$ph];
                $done += self::WEIGHT[$ph] * min(1, $st['cur'] / max(1, $den));
                break;
            }
            $done += self::WEIGHT[$ph];
        }
        return (int) max(1, min(99, round($done)));
    }

    // ---- path => attachment lookup -------------------------------------------------------

    private static function rel_map(array $ids) {
        global $wpdb;
        $map = array(); $depth = 1;
        foreach (array_chunk($ids, 500) as $chunk) {
            $chunk = array_map('intval', $chunk);
            foreach ((array) $wpdb->get_results($wpdb->prepare("SELECT post_id, meta_value FROM %i WHERE meta_key='_wp_attached_file' AND post_id IN (" . implode(',', array_fill(0, count($chunk), '%d')) . ')', array_merge(array($wpdb->postmeta), $chunk))) as $r) {
                $rel = strtolower(self::fold(ltrim(str_replace('\\', '/', (string) $r->meta_value), '/')));
                if ($rel === '') { continue; }
                $map[$rel] = (int) $r->post_id;
                $depth = max($depth, substr_count($rel, '/') + 1);
            }
        }
        return array($map, $depth);
    }

    /**
     * Attachment IDs of the PDFs linked from $text. Walks the ".pdf" occurrences once (no regex that
     * can backtrack on huge texts) and looks the longest path ending up in the map.
     */
    static function urls($text, $ctx) {
        $found = array();
        if ($text === '' || stripos($text, '.pdf') === false) { return $found; }
        $text = str_replace(array('\\/', '\\u002F', '\\u002f'), '/', $text);
        // JSON-encoded content (page builders, block attributes) writes "á" as \u00e1; page text may use &#225; or &amp;.
        if (strpos($text, '\\u') !== false) {
            $text = preg_replace_callback('~\\\\u([0-9a-fA-F]{4})~', function ($m) { return html_entity_decode('&#x' . $m[1] . ';', ENT_QUOTES, 'UTF-8'); }, $text);
        }
        if (strpos($text, '&') !== false) { $text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8'); }
        $len = strlen($text); $pos = 0; $delims = " \t\r\n\"'<>()\\=,;|[]{}"; $loose = "\t\r\n\"'<>()\\=,;|[]{}";
        while (($p = stripos($text, '.pdf', $pos)) !== false) {
            $end = $p + 4; $pos = $end;
            if ($end < $len && (preg_match('/[A-Za-z0-9_]/', $text[$end]))) { continue; }   // ".pdfx" is not a PDF
            $start = $p; $lim = max(0, $p - 400);
            while ($start > $lim && strpos($delims, $text[$start - 1]) === false) { $start--; }
            $id = self::lookup(substr($text, $start, $end - $start), $ctx);
            if (!$id && $start > $lim && $text[$start - 1] === ' ') {
                // A file name with spaces written as-is ("my file.pdf"): read on to the quote or bracket in front of the link.
                $s2 = $start;
                while ($s2 > $lim && strpos($loose, $text[$s2 - 1]) === false) { $s2--; }
                $id = self::lookup(substr($text, $s2, $end - $s2), $ctx);
            }
            if ($id) { $found[$id] = 'c'; }
        }
        return $found;
    }

    /** The attachment ID for a link (longest path at the end of it that is in the table), or 0. */
    private static function lookup($tok, $ctx) {
        $tok = self::fold(rawurldecode($tok));
        $segs = explode('/', strtolower(str_replace('\\', '/', $tok)));
        $n = count($segs);
        for ($k = min($n, $ctx['depth']); $k >= 1; $k--) {
            $cand = implode('/', array_slice($segs, $n - $k));
            if (isset($ctx['map'][$cand])) { return $ctx['map'][$cand]; }
        }
        return 0;
    }

    /** Same letters, same bytes: "á" typed as one character or as "a" + accent (macOS) must be equal. */
    private static function fold($t) {
        if (class_exists('Normalizer') && preg_match('/[^\x00-\x7F]/', $t)) {
            $n = Normalizer::normalize($t, Normalizer::FORM_C);
            if (is_string($n)) { return $n; }
        }
        return $t;
    }

    /** File blocks and PDF/download blocks of other plugins that store the attachment ID, and ID-style shortcodes. */
    static function ids_in($text, $ctx) {
        $found = array();
        if (strpos($text, 'wp:') !== false && preg_match_all('~<!--\s*wp:(?:file|[a-z0-9_-]+/[a-z0-9_-]*(?:pdf|download|file)[a-z0-9_-]*)\s+\{[^}]{0,2000}?"(?:id|mediaId|attachmentId|fileId|pdfId)"\s*:\s*"?(\d+)~i', $text, $m)) {
            foreach ($m[1] as $id) { if (isset($ctx['set'][(int) $id])) { $found[(int) $id] = 'b'; } }
        }
        if (strpos($text, '[') !== false && preg_match_all('~\[[a-z0-9_-]*(?:pdf|file|download|embed)[a-z0-9_-]*\s[^\]]{0,500}?\b(?:id|attachment_id|file_id|pdf_id)\s*=\s*["\']?(\d+)~i', $text, $m)) {
            foreach ($m[1] as $id) { if (isset($ctx['set'][(int) $id]) && !isset($found[(int) $id])) { $found[(int) $id] = 's'; } }
        }
        return $found;
    }

    private static function add(&$work, $att, $kind, $obj, $label = '') {
        $work['rc'][$att] = ($work['rc'][$att] ?? 0) + 1;
        $list = $work['refs'][$att] ?? array();
        foreach ($list as $e) { if ($e[0] === $kind && $e[1] === (int) $obj && ($e[2] ?? '') === $label) { $work['rc'][$att]--; return; } }
        if (count($list) < self::REF_CAP) { $list[] = array($kind, (int) $obj, $label); $work['refs'][$att] = $list; }
    }

    // ---- phases ---------------------------------------------------------------------------

    private static function ph_files(&$st, &$work, $ctx, $t0) {
        $ids = $st['ids']; $n = count($ids); $end = min($n, $st['cur'] + 200);
        for ($i = $st['cur']; $i < $end; $i++) {
            $id = $ids[$i];
            $f = get_attached_file($id);
            $ok = $f && is_file($f) && is_readable($f);
            $work['files'][$id] = array('s' => $ok ? (int) filesize($f) : 0, 'e' => $ok ? 1 : 0, 'n' => $f ? basename($f) : '');
        }
        $st['cur'] = $end;
        if ($end < $n) { return; }
        $by = array();
        foreach ($work['files'] as $id => $f) { if ($f['e'] && $f['s'] > 0) { $by[$f['s']][] = $id; } }
        foreach ($by as $size => $group) {
            if (count($group) < 2) { continue; }
            if ($size <= self::HASH_MAX) { foreach ($group as $id) { $work['hq'][] = $id; } }
            else { foreach ($group as $id) { $work['files'][$id]['b'] = 1; } }
        }
        $st['phase'] = 'posts'; $st['cur'] = 0;
    }

    private static function ph_posts(&$st, &$work, $ctx, $t0) {
        global $wpdb;
        $skip = self::SKIP_TYPES;
        $rows = (array) $wpdb->get_results($wpdb->prepare(
            "SELECT ID, post_content, post_excerpt FROM %i WHERE ID > %d AND post_status IN ('publish','private','draft','pending','future') AND post_type NOT IN (" . implode(',', array_fill(0, count($skip), '%s')) . ') ORDER BY ID ASC LIMIT %d',
            array_merge(array($wpdb->posts, (int) $st['cur']), $skip, array(self::POST_BATCH))));
        foreach ($rows as $r) {
            $text = (string) $r->post_content . "\n" . (string) $r->post_excerpt;
            $hits = self::urls($text, $ctx);
            foreach (self::ids_in($text, $ctx) as $id => $k) { $hits[$id] = $k; }   // a block or shortcode is the stronger evidence
            foreach ($hits as $att => $kind) { self::add($work, $att, $kind, (int) $r->ID); }
            $st['cur'] = (int) $r->ID;
        }
        if (count($rows) < self::POST_BATCH) { $st['phase'] = 'meta'; $st['cur'] = 0; }
    }

    private static function ph_meta(&$st, &$work, $ctx, $t0) {
        global $wpdb;
        $rows = (array) $wpdb->get_results($wpdb->prepare(
            "SELECT m.meta_id, m.post_id, m.meta_key, m.meta_value, p.post_type FROM %i m INNER JOIN %i p ON p.ID = m.post_id WHERE m.meta_id > %d AND p.post_type NOT IN ('attachment','revision') AND p.post_status <> 'trash' AND m.meta_value LIKE %s ORDER BY m.meta_id ASC LIMIT %d",
            $wpdb->postmeta, $wpdb->posts, $st['cur'], '%' . $wpdb->esc_like('.pdf') . '%', self::META_BATCH));
        foreach ($rows as $r) {
            $kind = $r->post_type === 'nav_menu_item' ? 'm' : 'f';
            $val = (string) $r->meta_value;
            foreach (self::urls($val, $ctx) as $att => $k) { self::add($work, $att, $kind, (int) $r->post_id, $kind === 'f' ? substr((string) $r->meta_key, 0, 40) : ''); }
            $st['cur'] = (int) $r->meta_id;
        }
        if (count($rows) < self::META_BATCH) { $st['phase'] = 'ids'; $st['cur'] = 0; }
    }

    private static function ph_ids(&$st, &$work, $ctx, $t0) {
        global $wpdb;
        $chunk = array_slice($st['ids'], $st['cur'], self::ID_CHUNK);
        if ($chunk) {
            $vals = array_map('strval', array_map('intval', $chunk));   // meta_value is text: compare as text, so the index is used
            $skipk = self::SKIP_KEYS;
            $rows = (array) $wpdb->get_results($wpdb->prepare(
                'SELECT m.post_id, m.meta_key, m.meta_value, p.post_type FROM %i m INNER JOIN %i p ON p.ID = m.post_id WHERE m.meta_value IN (' . implode(',', array_fill(0, count($vals), '%s')) . ')'
                . ' AND m.meta_key NOT IN (' . implode(',', array_fill(0, count($skipk), '%s')) . ") AND m.meta_key NOT LIKE %s AND p.post_type NOT IN ('attachment','revision') AND p.post_status <> 'trash' LIMIT 5000",
                array_merge(array($wpdb->postmeta, $wpdb->posts), $vals, $skipk, array($wpdb->esc_like('_wp_attach') . '%'))));
            foreach ($rows as $r) {
                $att = (int) $r->meta_value;
                if (!isset($ctx['set'][$att])) { continue; }
                $menu = $r->post_type === 'nav_menu_item';
                self::add($work, $att, $menu ? 'm' : 'i', (int) $r->post_id, $menu ? '' : substr((string) $r->meta_key, 0, 40));
            }
        }
        $st['cur'] += self::ID_CHUNK;
        if ($st['cur'] >= count($st['ids'])) { $st['phase'] = 'options'; $st['cur'] = 0; }
    }

    private static function ph_options(&$st, &$work, $ctx, $t0) {
        global $wpdb;
        $rows = (array) $wpdb->get_results($wpdb->prepare(
            "SELECT option_name, option_value FROM %i WHERE option_value LIKE %s AND option_name NOT LIKE %s AND option_name NOT LIKE %s AND option_name NOT LIKE %s LIMIT 400",
            $wpdb->options, '%' . $wpdb->esc_like('.pdf') . '%', $wpdb->esc_like('_transient') . '%', $wpdb->esc_like('_site_transient') . '%', $wpdb->esc_like('wppdf_') . '%'));
        foreach ($rows as $r) {
            foreach (self::urls((string) $r->option_value, $ctx) as $att => $k) { self::add($work, $att, 'o', 0, substr((string) $r->option_name, 0, 60)); }
        }
        $st['phase'] = 'hash'; $st['cur'] = 0;
    }

    private static function ph_hash(&$st, &$work, $ctx, $t0) {
        $n = count($work['hq']);
        while ($st['cur'] < $n) {
            $id = $work['hq'][$st['cur']];
            $f = get_attached_file($id);
            $h = ($f && is_readable($f)) ? @hash_file('sha256', $f) : false;
            if ($h) { $work['hash'][$id] = $h; }
            $st['cur']++;
            if (microtime(true) - $t0 >= self::BUDGET) { break; }
        }
        if ($st['cur'] >= $n) { $st['phase'] = 'done'; }
    }
}
