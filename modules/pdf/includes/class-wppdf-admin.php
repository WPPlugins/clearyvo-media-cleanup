<?php
if (!defined('ABSPATH')) { exit; }

/** The admin screen: what the last scan found, and the cleanup (to a restorable quarantine). */
final class WPPDF_Admin {
    const SLUG     = 'wp-pdfchecker';
    const PER_PAGE = 25;
    private static $hook = '';
    private static $cache = null;

    /** Headline numbers for the Site Toolkit overview (Site health dial). */
    static function health_row($rows) {
        $row = array('id' => 'pdfchecker', 'url' => 'admin.php?page=' . self::SLUG, 'score' => null, 'headline' => __('No scan yet', 'clearyvo-media-cleanup'), 'todo' => __('Run the first scan', 'clearyvo-media-cleanup'),
            'why' => __('Share of PDFs that can be cleaned up (unused, extra copies, file missing). The result is counted against at least 10 PDFs, so a single leftover file does not ruin a small library. 50% or more scores 0.', 'clearyvo-media-cleanup'));
        $res = WPPDF_Scan::result();
        if (!empty($res['time'])) {
            $d = self::data(); $s = $d['stats']; $row['ts'] = (int) $res['time']; $row['todo'] = '';
            if ((int) $s['total'] === 0) { $row['score'] = 100; $row['headline'] = __('No PDFs in the Media Library', 'clearyvo-media-cleanup'); }
            else {
                // Removable ones, plus missing files that pages still link to (unlinked missing ones are already counted).
                $bad = (int) $s['clean'];
                foreach ($d['cand'] as $c) { if ($c['reason'] === 'missing' && $c['blocked']) $bad++; }
                $row['score'] = (int) round(100 * max(0, 1 - 2 * $bad / max(10, (int) $s['total'])));
                $row['headline'] = $bad ? sprintf(/* translators: %s: value */ _n('%s PDF can be cleaned up', '%s PDFs can be cleaned up', $bad, 'clearyvo-media-cleanup'), WPSiteChecker_Family::num($bad)) : __('Nothing to clean up', 'clearyvo-media-cleanup');
                if ($bad) $row['todo'] = __('Review them and move them to the quarantine', 'clearyvo-media-cleanup');
            }
            // Contract v2: every PDF that can be cleaned up (or is missing but still linked), most severe first.
            $counts = array('critical' => 0, 'warning' => 0, 'notice' => 0); $issues = array();
            foreach ($d['cand'] as $id => $c) {
                $r = $d['rows'][$id];
                $sev = $c['blocked'] ? ($c['reason'] === 'missing' ? 'critical' : 'notice') : 'warning';
                $counts[$sev]++;
                $issues[] = array('severity' => $sev, 'title' => $c['reason'] === 'dup' ? __('Extra copy of a PDF', 'clearyvo-media-cleanup') : ($c['reason'] === 'missing' ? __('PDF file missing', 'clearyvo-media-cleanup') : __('PDF with no references', 'clearyvo-media-cleanup')),
                    'detail' => self::cand_reason($c, $d['rows']), 'object_label' => $r['name'] !== '' ? $r['name'] : $r['title'], 'object_url' => (string) get_edit_post_link($id, 'raw'), 'fix_url' => admin_url('admin.php?page=' . self::SLUG . '&status=clean'));
            }
            $counts['notice'] += (int) $s['review'];
            usort($issues, function ($a, $b) { $o = array('critical' => 0, 'warning' => 1, 'notice' => 2); return $o[$a['severity']] - $o[$b['severity']]; });
            $row['counts'] = $counts; $row['issues'] = array_slice($issues, 0, 10);
        }
        $rows[] = $row; return $rows;
    }

    static function init() {
        add_filter('wpsitechecker_health', [__CLASS__, 'health_row']);
        add_action('admin_menu', array(__CLASS__, 'menu'));
        add_action('admin_enqueue_scripts', array(__CLASS__, 'assets'));
        add_action('wp_ajax_wppdf_scan', array(__CLASS__, 'ajax_scan'));
        add_action('admin_post_wppdf_settings', array(__CLASS__, 'save_settings'));
        add_action('admin_post_wppdf_export', array(__CLASS__, 'export'));
        add_filter('plugin_action_links_' . plugin_basename(WPPDF_FILE), function ($links) { array_unshift($links, '<a href="' . esc_url(admin_url('admin.php?page=' . self::SLUG)) . '">' . esc_html__('Open', 'clearyvo-media-cleanup') . '</a>'); return $links; });
        add_filter('wpsitechecker_tools', function ($t) { $t['pdfchecker'] = array('name' => __('PDF Cleanup', 'clearyvo-media-cleanup'), 'url' => 'admin.php?page=' . WPPDF_Admin::SLUG, 'version' => WPPDF_VERSION); return $t; });  // 'name' only for family 1.0/1.1
    }

    static function menu() {
        self::$hook = WPSiteChecker_Family::add_page('pdfchecker', 'manage_options', array(__CLASS__, 'render'), 83);
    }

    static function assets($hook) {
        if ($hook !== self::$hook) { return; }
        wp_enqueue_style('wppdf-admin', WPPDF_URL . 'assets/admin.css', array(), WPPDF_VERSION);
        wp_enqueue_script('wppdf-admin', WPPDF_URL . 'assets/admin.js', array('wpsitechecker-ui'), WPPDF_VERSION, true);
        wp_localize_script('wppdf-admin', 'WPPDF', array(
            'ajax'  => admin_url('admin-ajax.php'),
            'nonce' => wp_create_nonce('wppdf_scan'),
            'after' => admin_url('admin.php?page=' . self::SLUG),
            'quarantine' => admin_url('admin.php?page=' . self::SLUG . '&status=quarantine'),
            'i18n'  => array(
                'keep'    => __('Keep this', 'clearyvo-media-cleanup'),
                'review'  => __('Extra copy', 'clearyvo-media-cleanup'),
                'error'   => __('The scan stopped with an error.', 'clearyvo-media-cleanup'),
                'busy'    => __('Another scan is still running. Try again in a minute.', 'clearyvo-media-cleanup'),
                'stalled' => __('The scan is not moving forward. Press the button again to resume.', 'clearyvo-media-cleanup'),
                'network' => __('The connection to the server was lost. Press the button again to resume.', 'clearyvo-media-cleanup'),
                'starting'=> __('Starting…', 'clearyvo-media-cleanup'),
                'scanning'=> __('Scanning…', 'clearyvo-media-cleanup'),
                /* translators: %1$s: number of files; %2$s: size */
                'selected'=> __('%1$s selected · %2$s', 'clearyvo-media-cleanup'),
                /* translators: %1$s: number of files; %2$s: size */
                'confirm' => __("Move %1\$s PDF file(s), %2\$s, to the quarantine?\n\nThey disappear from the Media Library and the uploads folder now. For 30 days you can put any of them back with one click; after that they are deleted for good.", 'clearyvo-media-cleanup'),
                'moving'  => __('Checking each file again and moving it…', 'clearyvo-media-cleanup'),
                /* translators: %1$s: number of files; %2$s: size */
                'moved'   => __('Done: %1$s files, %2$s, moved to the quarantine.', 'clearyvo-media-cleanup'),
                'skipped' => __('Not moved:', 'clearyvo-media-cleanup'),
                'restoring'=> __('Restoring…', 'clearyvo-media-cleanup'),
                /* translators: %s: number of files */
                'restored'=> __('%s files are back in the Media Library.', 'clearyvo-media-cleanup'),
                'nothing' => __('Tick at least one file.', 'clearyvo-media-cleanup'),
                'kept'    => __('kept copy', 'clearyvo-media-cleanup'),
                'linked'  => __('still linked: not removable', 'clearyvo-media-cleanup'),
                'remove'  => __('Remove', 'clearyvo-media-cleanup'),
                'toQuarantine' => __('Open the quarantine', 'clearyvo-media-cleanup'),
                'notRestored'  => __('Not restored:', 'clearyvo-media-cleanup'),
                'failed'  => __('The server returned an error.', 'clearyvo-media-cleanup'),
            ),
        ));
    }

    static function ajax_scan() {
        check_ajax_referer('wppdf_scan', 'nonce');
        if (!current_user_can('manage_options')) { wp_send_json_error(__('Access denied.', 'clearyvo-media-cleanup'), 403); }
        wp_send_json_success(WPPDF_Scan::step(!empty($_POST['restart'])));
    }

    // ---- data -------------------------------------------------------------------------------

    /** Why a file name or title deserves a look (empty string: nothing to flag). */
    static function name_issue($title, $name) {
        $stem = strtolower(pathinfo((string) $name, PATHINFO_FILENAME));
        if ($stem !== '') {
            $flat = str_replace(array('-', '_'), '', $stem);
            if (preg_match('/^(?=.*[a-f])(?=.*\d)[a-f0-9]{12,}$/', $flat)) { return __('Name looks like a random code', 'clearyvo-media-cleanup'); }
            if (preg_match('/^(?:document|doc|scan|scanned|untitled|new[ _-]?document|file|download|pdf|image|img|dsc|cam)[ _-]*\(?\d*\)?(?:[ _-]*(?:copy|másolat))?$/', $stem)
                || preg_match('/^(?:img|dsc|scan|doc|pdf)[ _-]?\d{2,}/', $stem)) { return __('Generic file name', 'clearyvo-media-cleanup'); }
        }
        if (trim((string) $title) === '') { return __('Empty title', 'clearyvo-media-cleanup'); }
        return '';
    }

    private static function data() {
        if (self::$cache !== null) { return self::$cache; }
        global $wpdb;
        $res = WPPDF_Scan::result();
        $files = $res['files'] ?? array(); $refs = $res['refs'] ?? array(); $rc = $res['rc'] ?? array(); $hashes = $res['hash'] ?? array();
        $rows = array(); $new = 0;
        $pdfs = (array) $wpdb->get_results($wpdb->prepare("SELECT ID, post_title, post_date FROM %i WHERE post_type='attachment' AND post_mime_type='application/pdf' AND post_status <> 'trash' ORDER BY ID DESC", $wpdb->posts));
        foreach ($pdfs as $p) {
            $id = (int) $p->ID; $f = $files[$id] ?? null;
            if ($f === null) { $new++; }
            $r = array(
                'id' => $id, 'title' => (string) $p->post_title, 'date' => (string) $p->post_date, 'scanned' => $f !== null,
                'size' => (int) ($f['s'] ?? 0), 'exists' => !empty($f['e']), 'name' => (string) ($f['n'] ?? ''), 'big' => !empty($f['b']),
                'rc' => (int) ($rc[$id] ?? 0), 'refs' => $refs[$id] ?? array(), 'hash' => (string) ($hashes[$id] ?? ''), 'issue' => '',
            );
            if ($f !== null && $r['exists']) { $r['issue'] = self::name_issue($r['title'], $r['name']); }
            $rows[$id] = $r;
        }
        $by = array();
        foreach ($rows as $r) { if ($r['hash'] !== '') { $by[$r['hash']][] = $r['id']; } }
        $groups = array(); $dup = array();
        foreach ($by as $h => $ids) {
            if (count($ids) < 2) { continue; }
            sort($ids);
            $groups[$h] = $ids;
            foreach ($ids as $i) { $dup[$i] = true; }
        }
        $s = array('total' => count($rows), 'scanned' => count($rows) - $new, 'new' => $new, 'bytes' => 0, 'unused' => 0, 'dups' => count($dup), 'save' => 0, 'save_n' => 0, 'review' => 0, 'missing' => 0);
        foreach ($rows as $r) {
            if (!$r['scanned']) { continue; }
            $s['bytes'] += $r['size'];
            if ($r['rc'] === 0) { $s['unused']++; }
            if ($r['issue'] !== '') { $s['review']++; }
            if (!$r['exists']) { $s['missing']++; }
        }
        foreach ($groups as $ids) {
            $s['save_n'] += count($ids) - 1;
            $s['save'] += (count($ids) - 1) * $rows[$ids[0]]['size'];
        }
        // What can go: extra copies nobody links to, PDFs with no references, Media Library items whose file is gone.
        $cand = array();
        foreach ($groups as $ids) {
            $keep = self::keep_default($ids, $rows);
            foreach ($ids as $i) {
                if ($i === $keep) { continue; }
                $cand[$i] = array('reason' => 'dup', 'keeper' => $keep, 'blocked' => $rows[$i]['rc'] > 0);
            }
        }
        foreach ($rows as $id => $r) {
            if (!$r['scanned'] || isset($cand[$id]) || isset($dup[$id])) { continue; }
            if (!$r['exists']) { $cand[$id] = array('reason' => 'missing', 'keeper' => 0, 'blocked' => $r['rc'] > 0); }
            elseif ($r['rc'] === 0) { $cand[$id] = array('reason' => 'unused', 'keeper' => 0, 'blocked' => false); }
        }
        $s['clean'] = 0; $s['clean_bytes'] = 0;
        foreach ($cand as $id => $c) { if (!$c['blocked']) { $s['clean']++; $s['clean_bytes'] += $rows[$id]['size']; } }
        $s['quarantine'] = count(WPPDF_Clean::items());
        return self::$cache = array('res' => $res, 'rows' => $rows, 'groups' => $groups, 'dup' => $dup, 'stats' => $s, 'cand' => $cand);
    }

    // ---- small helpers ------------------------------------------------------------------------

    private static function n($x) { return WPSiteChecker_Family::num((int) $x); }
    private static function sz($x) { return WPSiteChecker_Family::size((int) $x, (int) $x >= 1048576 ? 1 : 0) ?: '0 B'; }
    private static function url($args = array()) { return add_query_arg($args, admin_url('admin.php?page=' . self::SLUG)); }
    private static function when($ts) { return WPSiteChecker_Family::date('M j, Y' . ' ' . 'H:i', (int) $ts); }


    /** "Where it is used": posts grouped with the kinds of evidence, then settings. */
    private static function refs_html($r, $titles, $limit = 5) {
        if (!$r['scanned']) { return '<span class="wppdf-muted">' . esc_html__('Not scanned yet', 'clearyvo-media-cleanup') . '</span>'; }
        if (!$r['rc']) { return '<span class="wppdf-muted">' . esc_html__('No references found', 'clearyvo-media-cleanup') . '</span>'; }
        $kinds = WPPDF_Scan::kinds(); $grp = array();
        foreach ($r['refs'] as $e) {
            $key = $e[1] > 0 ? 'p' . $e[1] : 'o' . $e[2];
            $grp[$key]['obj'] = $e[1]; $grp[$key]['label'] = $e[2]; $grp[$key]['k'][$e[0]] = true;
        }
        $out = array(); $i = 0;
        foreach ($grp as $g) {
            if ($i++ >= $limit) { break; }
            $kl = array();
            foreach (array_keys($g['k']) as $k) { $kl[] = $kinds[$k] ?? $k; }
            $possible = isset($g['k']['i']) && count($g['k']) === 1;
            $tag = '<span class="wppdf-kind' . ($possible ? ' possible' : '') . '">' . esc_html(implode(', ', $kl)) . '</span>';
            if ($g['obj'] > 0) {
                $p = $titles[$g['obj']] ?? null;
                $name = $p ? ($p->post_title !== '' ? $p->post_title : '#' . $p->ID) : '#' . $g['obj'];
                $st = ($p && $p->post_status !== 'publish') ? ' <span class="wppdf-st">' . esc_html($p->post_status) . '</span>' : '';
                $link = get_edit_post_link($g['obj'], '');
                $out[] = ($link ? '<a href="' . esc_url($link) . '">' . esc_html($name) . '</a>' : esc_html($name)) . $st . ' ' . $tag;
            } else {
                $out[] = '<code>' . esc_html($g['label']) . '</code> ' . $tag;
            }
        }
        $more = max(0, $r['rc'] - $limit);
        $h = '<ul class="wppdf-where"><li>' . implode('</li><li>', $out) . '</li></ul>';
        /* translators: %s: number of further places */
        if ($more > 0) { $h .= '<span class="wppdf-muted">' . esc_html(sprintf(_n('+ %s more', '+ %s more', $more, 'clearyvo-media-cleanup'), self::n($more))) . '</span>'; }
        return $h;
    }

    private static function post_titles($rows, $limit) {
        global $wpdb;
        $ids = array();
        foreach ($rows as $r) { $i = 0; foreach ($r['refs'] as $e) { if ($e[1] > 0) { $ids[(int) $e[1]] = true; } if (++$i >= $limit + 5) { break; } } }
        $out = array();
        if ($ids) {
            $ids = array_keys($ids);
            foreach ((array) $wpdb->get_results($wpdb->prepare('SELECT ID, post_title, post_status, post_type FROM %i WHERE ID IN (' . implode(',', array_fill(0, count($ids), '%d')) . ')', array_merge(array($wpdb->posts), $ids))) as $p) { $out[(int) $p->ID] = $p; }
        }
        return $out;
    }

    private static function keep_default($ids, $rows) {
        $best = $ids[0]; $bn = -1;
        foreach ($ids as $i) { if ($rows[$i]['rc'] > $bn) { $bn = $rows[$i]['rc']; $best = $i; } }   // most used; on a tie the oldest (ids are sorted)
        return $best;
    }

    // ---- the page (family UI kit) ---------------------------------------------------------------

    const BUTTON = 'Scan PDFs';

    /** Views of the sub-navigation (the old status= parameter): Clean up first, Settings last. */
    private static function views($d) {
        $s = $d['stats']; $ran = (bool) $d['res'];
        $c = function ($label, $n) use ($ran) { return $ran ? array('label' => $label, 'count' => (int) $n) : $label; };
        return array(
            'clean'      => $c(__('Clean up', 'clearyvo-media-cleanup'), $s['clean']),
            'all'        => $c(__('All PDFs', 'clearyvo-media-cleanup'), $s['total']),
            'unused'     => $c(__('No references', 'clearyvo-media-cleanup'), $s['unused']),
            'dups'       => $c(__('Duplicates', 'clearyvo-media-cleanup'), $s['dups']),
            'review'     => $c(__('Names to review', 'clearyvo-media-cleanup'), $s['review']),
            'missing'    => $c(__('Missing', 'clearyvo-media-cleanup'), $s['missing']),
            'quarantine' => array('label' => __('Quarantine', 'clearyvo-media-cleanup'), 'count' => $s['quarantine'] ?: null),
        // The only setting is the CSV separator: with Site Toolkit it lives on Modules → Settings, so no Settings view.
        ) + (WPSiteChecker_UI::csv_setting_on_modules() ? array() : array('settings' => __('Settings', 'clearyvo-media-cleanup')));
    }

    static function render() {
        if (!current_user_can('manage_options')) { wp_die(esc_html__('Access denied.', 'clearyvo-media-cleanup')); }
        $d = self::data();
        $views = self::views($d);
        $view = WPSiteChecker_UI::current_view($views, 'status');
        WPSiteChecker_UI::page_open('pdfchecker', array(
            'version' => WPPDF_VERSION,
            /* translators: %d: days */
            'intro'   => sprintf(__('Every PDF in your Media Library: where it is used, which files are exact copies of each other and which names need a look, and a cleanup of the ones nobody needs. Removed files go to a quarantine first and can be restored for %d days.', 'clearyvo-media-cleanup'), WPPDF_Clean::DAYS),
        ));
        WPSiteChecker_UI::subnav($views, $view, 'status', __('PDF Cleanup views', 'clearyvo-media-cleanup'));
        switch ($view) {
            case 'clean':      self::view_clean($d); break;
            case 'dups':       self::view_dups($d); break;
            case 'quarantine': self::view_quarantine(); break;
            case 'settings':   self::view_settings(); break;
            default:           self::view_list($d, $view);
        }
        WPSiteChecker_UI::page_close('clean' === $view);
    }

    /** "Scan PDFs" (and "Continue the scan" after an interrupted scan), its status line and progress bar. */
    private static function scan_bar($d) {
        $res = $d['res']; $state = WPPDF_Scan::state();
        $buttons = array();
        if ($state) {
            $buttons[] = array('label' => __('Continue the scan', 'clearyvo-media-cleanup'), 'primary' => true, 'attrs' => array('data-wppdf' => 'scan', 'data-restart' => '0'));
        }
        $buttons[] = array('label' => self::BUTTON, 'primary' => !$state, 'attrs' => array('data-wppdf' => 'scan', 'data-restart' => '1'));
        WPSiteChecker_UI::action_bar(array(
            'buttons'   => $buttons,
            'status'    => $state ? __('An earlier scan was interrupted. Continue it or start over.', 'clearyvo-media-cleanup') : WPSiteChecker_UI::last_run_text(!empty($res['time']) ? (int) $res['time'] : 0, 'scan'),
            'status_id' => 'wppdf-status',
            'note'      => __('Reads your posts, pages, blocks, menus, widgets and custom fields once, in small steps; nothing is changed. Safe on a live site; keep this page open while it works.', 'clearyvo-media-cleanup'),
            'progress'  => 'wppdf-progress',
        ));
        if ($res && $d['stats']['new'] > 0) {
            /* translators: %s: number of PDFs */
            WPSiteChecker_UI::notice(sprintf(_n('%s PDF was added after the scan. Scan again to include it.', '%s PDFs were added after the scan. Scan again to include them.', $d['stats']['new'], 'clearyvo-media-cleanup'), self::n($d['stats']['new'])), 'info', false);
        }
    }

    /** Score of the health row, null before the first scan. */
    private static function score($d) {
        $s = $d['stats'];
        if (!$d['res']) { return null; }
        if ((int) $s['total'] === 0) { return 100; }
        $bad = (int) $s['clean'];
        foreach ($d['cand'] as $c) { if ($c['reason'] === 'missing' && $c['blocked']) { $bad++; } }
        return (int) round(100 * max(0, 1 - 2 * $bad / max(10, (int) $s['total'])));
    }

    // ---- Clean up (main view) -----------------------------------------------------------------------

    private static function view_clean($d) {
        $s = $d['stats']; $ran = (bool) $d['res'];
        $u = function ($k) { return self::url(array('status' => $k)); };
        WPSiteChecker_UI::cards(array(
            array('label' => __('Score', 'clearyvo-media-cleanup'), 'value' => self::score($d), 'tone' => 'score'),
            /* translators: %s: size */
            array('label' => __('PDF files', 'clearyvo-media-cleanup'), 'value' => (int) $s['total'], 'tone' => 'neutral', 'url' => $s['total'] ? $u('all') : '', 'hint' => $ran ? sprintf(__('%s in total', 'clearyvo-media-cleanup'), self::sz($s['bytes'])) : ''),
            /* translators: %s: size */
            array('label' => __('Can be cleaned up', 'clearyvo-media-cleanup'), 'value' => $ran ? (int) $s['clean'] : null, 'tone' => 'warning', 'hint' => $ran && $s['clean'] ? sprintf(__('%s to free', 'clearyvo-media-cleanup'), self::sz($s['clean_bytes'])) : ''),
            array('label' => __('No references found', 'clearyvo-media-cleanup'), 'value' => $ran ? (int) $s['unused'] : null, 'tone' => 'warning', 'url' => $ran && $s['unused'] ? $u('unused') : ''),
            /* translators: %s: size */
            array('label' => __('Extra copies', 'clearyvo-media-cleanup'), 'value' => $ran ? (int) $s['save_n'] : null, 'tone' => 'warning', 'url' => $ran && $s['save_n'] ? $u('dups') : '', 'hint' => $ran && $s['save'] ? sprintf(__('%s to free', 'clearyvo-media-cleanup'), self::sz($s['save'])) : ''),
            array('label' => __('Missing files', 'clearyvo-media-cleanup'), 'value' => $ran ? (int) $s['missing'] : null, 'tone' => 'critical', 'url' => $ran && $s['missing'] ? $u('missing') : ''),
        ));
        self::scan_bar($d);
        WPSiteChecker_UI::heading(__('Files to clean up', 'clearyvo-media-cleanup'));
        if (!$ran) {
            WPSiteChecker_UI::empty_not_run(__('PDF Cleanup', 'clearyvo-media-cleanup'), self::BUTTON, 'scan');
        } elseif (!$d['cand']) {
            WPSiteChecker_UI::empty_clean((int) $d['res']['time'], 'scan');
        } else {
            self::clean_list($d);
        }
        WPSiteChecker_UI::pro_box('pdfchecker');
        self::how_it_works();
    }

    private static function clean_list($d) {
        $rows = $d['rows']; $cand = $d['cand'];
        /* translators: %d: days */
        WPSiteChecker_UI::html('<p class="wppdf-hint">' . esc_html(sprintf(__('Files nobody needs are ticked already: extra copies of a PDF that is kept, PDFs nothing links to, and Media Library items whose file is gone. Untick what you want to keep, then press the button. Each file is checked again right before it is moved; moved files wait in the quarantine for %d days.', 'clearyvo-media-cleanup'), WPPDF_Clean::DAYS)) . '</p>');
        WPSiteChecker_UI::filter_bar(array('mode' => 'server', 'label' => __('Export the list', 'clearyvo-media-cleanup'), 'export_url' => WPSiteChecker_UI::export_url('wppdf_export', array('what' => 'clean'))));
        $sections = array(
            'dup'     => __('Extra copies (identical content)', 'clearyvo-media-cleanup'),
            'unused'  => __('No references found', 'clearyvo-media-cleanup'),
            'missing' => __('File missing', 'clearyvo-media-cleanup'),
        );
        $titles = self::post_titles(array_intersect_key($rows, $cand), 3);
        self::action_bar();
        foreach ($sections as $reason => $head) {
            $list = array_filter($cand, function ($c) use ($reason) { return $c['reason'] === $reason; });
            if (!$list) { continue; }
            $sum = 0; $cnt = 0; foreach ($list as $id => $c) { if (!$c['blocked']) { $sum += $rows[$id]['size']; $cnt++; } }
            /* translators: %1$s: number of files; %2$s: size */
            WPSiteChecker_UI::html('<div class="wppdf-clean-group"><p class="wppdf-group-h"><label><input type="checkbox" class="wppdf-all" checked> <strong>' . esc_html($head) . '</strong> · ' . esc_html(sprintf(_n('%1$s file, %2$s', '%1$s files, %2$s', (int) $cnt, 'clearyvo-media-cleanup'), self::n($cnt), self::sz($sum))) . '</label></p>');
            WPSiteChecker_UI::table_open(array('class' => 'widefat striped wppdf-table', 'label' => $head));
            $h = '<thead><tr><td class="check-column"><span class="screen-reader-text">' . esc_html__('Remove', 'clearyvo-media-cleanup') . '</span></td><th scope="col" class="column-severity">' . esc_html__('Severity', 'clearyvo-media-cleanup') . '</th><th scope="col">' . esc_html__('Document', 'clearyvo-media-cleanup') . '</th><th scope="col" class="cvf-nowrap">' . esc_html__('Size', 'clearyvo-media-cleanup') . '</th><th scope="col">' . esc_html__('Details', 'clearyvo-media-cleanup') . '</th><th scope="col" class="column-status">' . esc_html__('Status', 'clearyvo-media-cleanup') . '</th></tr></thead><tbody>';
            foreach ($list as $id => $c) {
                $r = $rows[$id]; $url = wp_get_attachment_url($id);
                $sev = $c['blocked'] ? ($reason === 'missing' ? 'critical' : 'notice') : 'warning';
                $det = esc_html(self::cand_reason($c, $rows));
                if ($c['blocked']) { $det .= '<span class="cvf-detail">' . esc_html__('It is still linked: change these links to the kept copy first, then scan again.', 'clearyvo-media-cleanup') . '</span>' . self::refs_html($r, $titles, 3); }
                $h .= '<tr class="' . ($c['blocked'] ? 'wppdf-blocked' : '') . '"><td class="check-column"><input type="checkbox" class="wppdf-del" value="' . esc_attr($id) . '" data-size="' . esc_attr($r['size']) . '" data-reason="' . esc_attr($reason) . '"' . ($c['blocked'] ? ' disabled' : ' checked') . ' aria-label="' . esc_attr(sprintf(/* translators: %s: file name */ __('Remove %s', 'clearyvo-media-cleanup'), $r['name'] !== '' ? $r['name'] : $r['title'])) . '"></td>'
                    . '<td class="column-severity">' . WPSiteChecker_UI::severity_badge_html($sev) . '</td>'
                    . '<td>' . self::doc_cell($r, $url && $r['exists'] ? $url : '', '') . '</td>'
                    . '<td class="cvf-nowrap">' . ($r['exists'] ? esc_html(self::sz($r['size'])) : WPSiteChecker_UI::none_html(__('File missing', 'clearyvo-media-cleanup'))) . '</td>'
                    . '<td>' . $det . '</td>'
                    . '<td class="column-status">' . ($c['blocked'] ? WPSiteChecker_UI::status_badge_html(__('Still linked', 'clearyvo-media-cleanup'), 'critical') : WPSiteChecker_UI::status_badge_html(__('Can be removed', 'clearyvo-media-cleanup'), 'warning')) . '</td></tr>';
            }
            WPSiteChecker_UI::html($h . '</tbody>');
            WPSiteChecker_UI::table_close();
            WPSiteChecker_UI::html('</div>');
        }
    }

    /** Title, file name and the links of a PDF (a cell). */
    private static function doc_cell($r, $url, $edit) {
        $h = '<strong>' . esc_html($r['title'] !== '' ? $r['title'] : ($r['name'] ?: '#' . $r['id'])) . '</strong>';
        if ($r['name'] !== '') { $h .= '<code class="wppdf-file">' . esc_html($r['name']) . '</code>'; }
        $links = array();
        if ($url) { $links[] = '<a href="' . esc_url($url) . '" target="_blank" rel="noopener noreferrer">' . esc_html__('Open PDF', 'clearyvo-media-cleanup') . '<span class="screen-reader-text"> ' . esc_html__('(opens in a new tab)', 'clearyvo-media-cleanup') . '</span></a>'; }
        if ($edit) { $links[] = '<a href="' . esc_url($edit) . '">' . esc_html__('Edit media', 'clearyvo-media-cleanup') . '</a>'; }
        /* translators: %s: date */
        $links[] = esc_html(sprintf(__('Uploaded %s', 'clearyvo-media-cleanup'), mysql2date('M j, Y', $r['date'])));
        return $h . '<span class="cvf-detail">' . implode(' · ', $links) . '</span>';
    }

    /** The sticky bar with the count of ticked files and the button that moves them. */
    private static function action_bar() {
        WPSiteChecker_UI::html('<div class="wppdf-actionbar" id="wppdf-actionbar"><span id="wppdf-sel" class="wppdf-sel" role="status" aria-live="polite"></span>'
            . WPSiteChecker_UI::button_html(array('label' => __('Move the selected files to the quarantine', 'clearyvo-media-cleanup'), 'primary' => true, 'attrs' => array('data-wppdf' => 'remove')))
            . '<span class="wppdf-small">' . esc_html(sprintf(/* translators: %d: days */ __('Restorable for %d days', 'clearyvo-media-cleanup'), WPPDF_Clean::DAYS)) . '</span></div><div id="wppdf-act-msg" class="wppdf-msg" role="status" aria-live="polite"></div>');
    }

    private static function cand_reason($c, $rows) {
        if ($c['reason'] === 'dup') {
            $k = $rows[$c['keeper']] ?? null;
            /* translators: %s: title of the kept copy */
            return sprintf(__('Extra copy of %s, which is kept', 'clearyvo-media-cleanup'), $k ? ($k['name'] !== '' ? $k['name'] : $k['title']) : '#' . $c['keeper']);
        }
        if ($c['reason'] === 'missing') { return __('The file is missing: only an empty Media Library item is left', 'clearyvo-media-cleanup'); }
        return __('No page, menu, setting or custom field links to it', 'clearyvo-media-cleanup');
    }

    private static function how_it_works() {
        WPSiteChecker_UI::how_it_works(array('items' => array(
            __('What is scanned: content and excerpts of posts, pages and custom post types (drafts, pending and scheduled ones too), reusable blocks, block templates and navigation, file and PDF blocks, shortcodes with the file ID, custom fields and menu items (page builder data too), widgets and settings.', 'clearyvo-media-cleanup'),
            __('Duplicates: PDFs with identical content (SHA-256). The copy to keep is the most used one, then the oldest. Files over 25 MB are not compared.', 'clearyvo-media-cleanup'),
            __('Limits: theme and plugin files, CSS and JavaScript, links from other websites, emails or search engines, and links built by code or stored in custom tables are not seen. "No references found" therefore does not prove that a file is unused: check before removing anything.', 'clearyvo-media-cleanup'),
            /* translators: %d: days */
            sprintf(__('Safety: each file is checked again right before it is moved; if a page links to it now, or it is the last copy, it stays. Removed PDFs wait in a protected quarantine folder for %d days; "Restore" puts the file and its Media Library item back at the same address.', 'clearyvo-media-cleanup'), WPPDF_Clean::DAYS),
            __('Data: the scan result is kept in this site\'s database. No external services.', 'clearyvo-media-cleanup'),
        )));
    }

    // ---- lists: All, No references, Names to review, Missing ----------------------------------------

    /** Severity of a PDF in the lists. */
    private static function sev($r, $dup) {
        if (!$r['scanned']) { return 'notice'; }
        if (!$r['exists']) { return 'critical'; }
        if (isset($dup[$r['id']]) || $r['rc'] === 0) { return 'warning'; }
        return $r['issue'] !== '' ? 'notice' : 'ok';
    }

    /** Status pills of a PDF in the lists. */
    private static function status_html($r, $dup) {
        if (!$r['scanned']) { return WPSiteChecker_UI::status_badge_html(__('Not scanned yet', 'clearyvo-media-cleanup'), 'neutral'); }
        $h = array();
        if (!$r['exists']) { $h[] = WPSiteChecker_UI::status_badge_html(__('File missing or unreadable', 'clearyvo-media-cleanup'), 'critical'); }
        if (isset($dup[$r['id']])) { $h[] = WPSiteChecker_UI::status_badge_html(__('Exact duplicate', 'clearyvo-media-cleanup'), 'warning'); }
        elseif ($r['big']) { $h[] = WPSiteChecker_UI::status_badge_html(__('Same size as another file, over 25 MB: not compared', 'clearyvo-media-cleanup'), 'neutral'); }
        if ($r['exists'] && $r['rc'] === 0) { $h[] = WPSiteChecker_UI::status_badge_html(__('No references', 'clearyvo-media-cleanup'), 'warning'); }
        if ($r['issue'] !== '') { $h[] = WPSiteChecker_UI::status_badge_html($r['issue'], 'notice'); }
        return $h ? implode(' ', $h) : WPSiteChecker_UI::status_badge_html(__('No basic issues', 'clearyvo-media-cleanup'), 'good');
    }

    /** Rows of a list view, with the search applied. */
    private static function list_rows($d, $view, $q) {
        return array_values(array_filter($d['rows'], function ($r) use ($view, $q) {
            if ($q !== '' && stripos($r['title'] . ' ' . $r['name'], $q) === false) { return false; }
            if (!$r['scanned']) { return $view === 'all'; }
            if ($view === 'unused' && $r['rc'] > 0) { return false; }
            if ($view === 'review' && $r['issue'] === '') { return false; }
            if ($view === 'missing' && $r['exists']) { return false; }
            return true;
        }));
    }

    private static function view_list($d, $view) {
        $titles_map = array('all' => __('All PDFs', 'clearyvo-media-cleanup'), 'unused' => __('PDFs with no references', 'clearyvo-media-cleanup'), 'review' => __('Names to review', 'clearyvo-media-cleanup'), 'missing' => __('Missing files', 'clearyvo-media-cleanup'));
        WPSiteChecker_UI::heading($titles_map[$view]);
        if (!$d['res']) { self::scan_bar($d); WPSiteChecker_UI::empty_not_run(__('PDF Cleanup', 'clearyvo-media-cleanup'), self::BUTTON, 'scan'); return; }
        $q = WPSiteChecker_UI::filter_value('s');
        $all = self::list_rows($d, $view, '');
        $list = $q === '' ? $all : self::list_rows($d, $view, $q);
        if (!$all) { WPSiteChecker_UI::empty_clean((int) $d['res']['time'], 'scan'); return; }
        WPSiteChecker_UI::filter_bar(array('mode' => 'server', 'label' => __('Filter the list', 'clearyvo-media-cleanup'),
            'search' => array('value' => $q, 'placeholder' => __('Search name or title…', 'clearyvo-media-cleanup'), 'label' => __('Search name or title', 'clearyvo-media-cleanup')),
            'export_url' => $list ? WPSiteChecker_UI::export_url('wppdf_export', array('what' => $view, 's' => $q)) : ''));
        if (!$list) { WPSiteChecker_UI::empty_filtered(WPSiteChecker_UI::clear_filters_url(array('s'))); return; }
        $pager = array('total' => count($list), 'per_page' => self::PER_PAGE);
        $page = min(WPSiteChecker_UI::current_page_num(), max(1, (int) ceil(count($list) / self::PER_PAGE)));
        $show = array_slice($list, ($page - 1) * self::PER_PAGE, self::PER_PAGE);
        $titles = self::post_titles($show, 5);
        WPSiteChecker_UI::pagination($pager);
        WPSiteChecker_UI::table_open(array('class' => 'widefat striped wppdf-table', 'label' => $titles_map[$view]));
        WPSiteChecker_UI::table_head(array('severity' => __('Severity', 'clearyvo-media-cleanup'), 'document' => __('Document', 'clearyvo-media-cleanup'), 'size' => array('label' => __('Size', 'clearyvo-media-cleanup'), 'class' => 'cvf-num'), 'used' => __('Used in', 'clearyvo-media-cleanup'), 'status' => __('Status', 'clearyvo-media-cleanup')));
        $h = '<tbody>';
        foreach ($show as $r) {
            $h .= '<tr><td class="column-severity">' . WPSiteChecker_UI::severity_badge_html(self::sev($r, $d['dup'])) . '</td>'
                . '<td class="column-document">' . self::doc_cell($r, (string) wp_get_attachment_url($r['id']), (string) get_edit_post_link($r['id'], '')) . '</td>'
                . '<td class="column-size cvf-num">' . ($r['scanned'] && $r['exists'] ? esc_html(self::sz($r['size'])) : WPSiteChecker_UI::none_html()) . '</td>'
                . '<td class="column-used">' . self::refs_html($r, $titles) . '</td>'
                . '<td class="column-status">' . self::status_html($r, $d['dup']) . '</td></tr>';
        }
        WPSiteChecker_UI::html($h . '</tbody>');
        WPSiteChecker_UI::table_close();
        WPSiteChecker_UI::pagination($pager + array('which' => 'bottom'));
    }

    // ---- duplicates -------------------------------------------------------------------------------------

    private static function view_dups($d) {
        $rows = $d['rows']; $groups = $d['groups'];
        WPSiteChecker_UI::heading(__('Duplicate manager', 'clearyvo-media-cleanup'));
        if (!$d['res']) { self::scan_bar($d); WPSiteChecker_UI::empty_not_run(__('PDF Cleanup', 'clearyvo-media-cleanup'), self::BUTTON, 'scan'); return; }
        if (!$groups) { WPSiteChecker_UI::empty_state(array('title' => __('No issues found', 'clearyvo-media-cleanup'), 'text' => __('No exact duplicates found among the scanned PDFs.', 'clearyvo-media-cleanup'))); return; }
        WPSiteChecker_UI::html('<p class="wppdf-hint">' . esc_html__('Each group holds PDFs with identical content (SHA-256). The copy to keep is chosen already (the most used, then the oldest); the other copies are ticked for removal unless a page still links to them. Pick another copy to keep if you like, then press the button.', 'clearyvo-media-cleanup') . '</p>');
        WPSiteChecker_UI::filter_bar(array('mode' => 'server', 'label' => __('Export the list', 'clearyvo-media-cleanup'), 'export_url' => WPSiteChecker_UI::export_url('wppdf_export', array('what' => 'dups'))));
        $all = array(); foreach ($groups as $ids) { foreach ($ids as $i) { $all[$i] = $rows[$i]; } }
        $titles = self::post_titles($all, 4); $g = 0;
        self::action_bar();
        foreach ($groups as $h => $ids) {
            $g++; $keep = self::keep_default($ids, $rows);
            $size = $rows[$ids[0]]['size']; $total = $size * count($ids);
            $o = '<section class="wppdf-group" data-total="' . esc_attr($total) . '" aria-label="' . esc_attr(sprintf(/* translators: %s: group number */ __('Group %s', 'clearyvo-media-cleanup'), $g)) . '"><div class="wppdf-group-h"><span><strong>' . esc_html(sprintf(/* translators: %s: group number */ __('Group %s', 'clearyvo-media-cleanup'), $g)) . '</strong> · ' . esc_html(sprintf(/* translators: %1$s: number of files; %2$s: size */ __('%1$s identical files, %2$s each', 'clearyvo-media-cleanup'), self::n(count($ids)), self::sz($size))) . '</span>'
                . '<span>' . esc_html__('Extra copies could free', 'clearyvo-media-cleanup') . ' <strong class="wppdf-save">' . esc_html(self::sz($total - $size)) . '</strong></span></div><div class="wppdf-cards">';
            foreach ($ids as $i) {
                $r = $rows[$i]; $on = $i === $keep; $url = wp_get_attachment_url($i); $edit = get_edit_post_link($i, '');
                $o .= '<div class="wppdf-card ' . ($on ? 'keep' : 'candidate') . '" data-size="' . esc_attr($r['size']) . '"><label class="wppdf-pick"><input type="radio" name="keep-' . esc_attr($g) . '" value="' . esc_attr($i) . '"' . checked($on, true, false) . '> ' . esc_html__('Keep this copy', 'clearyvo-media-cleanup') . '</label>'
                    . '<strong>' . esc_html($r['title'] !== '' ? $r['title'] : $r['name']) . '</strong><code>' . esc_html($r['name']) . '</code>'
                    . '<span class="wppdf-meta">' . esc_html(sprintf(/* translators: %s: date */ __('Uploaded %s', 'clearyvo-media-cleanup'), mysql2date('M j, Y', $r['date']))) . '</span>'
                    . '<span class="wppdf-badge ' . ($on ? 'keep' : 'candidate') . '">' . esc_html($on ? __('Keep this', 'clearyvo-media-cleanup') : __('Extra copy', 'clearyvo-media-cleanup')) . '</span>'
                    . '<label class="wppdf-delpick"><input type="checkbox" class="wppdf-del" value="' . esc_attr($i) . '" data-size="' . esc_attr($r['size']) . '" data-reason="dup" data-rc="' . esc_attr($r['rc']) . '"' . ($on || $r['rc'] > 0 ? ' disabled' : ' checked') . '> <span>' . esc_html($on ? __('kept copy', 'clearyvo-media-cleanup') : ($r['rc'] > 0 ? __('still linked: not removable', 'clearyvo-media-cleanup') : __('Remove', 'clearyvo-media-cleanup'))) . '</span></label>'
                    . '<div class="wppdf-meta">' . self::refs_html($r, $titles, 4) . '</div><span class="wppdf-actions">';
                if ($url) { $o .= '<a href="' . esc_url($url) . '" target="_blank" rel="noopener noreferrer">' . esc_html__('Open PDF', 'clearyvo-media-cleanup') . '<span class="screen-reader-text"> ' . esc_html__('(opens in a new tab)', 'clearyvo-media-cleanup') . '</span></a>'; }
                if ($edit) { $o .= ($url ? ' · ' : '') . '<a href="' . esc_url($edit) . '">' . esc_html__('Edit media', 'clearyvo-media-cleanup') . '</a>'; }
                $o .= '</span></div>';
            }
            WPSiteChecker_UI::html($o . '</div></section>');
        }
    }

    // ---- quarantine -------------------------------------------------------------------------------------

    private static function view_quarantine() {
        $q = WPPDF_Clean::items();
        WPSiteChecker_UI::heading(__('Quarantine', 'clearyvo-media-cleanup'));
        /* translators: %d: days */
        WPSiteChecker_UI::html('<p class="wppdf-hint">' . esc_html(sprintf(__('Removed PDFs wait here for %d days, then they are deleted for good. "Restore" puts the file back in its folder and the item back in the Media Library, with the same address.', 'clearyvo-media-cleanup'), WPPDF_Clean::DAYS)) . '</p>');
        if (!$q) { WPSiteChecker_UI::empty_state(array('title' => __('The quarantine is empty', 'clearyvo-media-cleanup'), 'text' => __('PDFs you clean up wait here until they are deleted for good, and can be restored meanwhile.', 'clearyvo-media-cleanup'))); return; }
        uasort($q, function ($a, $b) { return $b['t'] <=> $a['t']; });
        $reasons = array('dup' => __('Extra copy', 'clearyvo-media-cleanup'), 'unused' => __('No references', 'clearyvo-media-cleanup'), 'missing' => __('File missing', 'clearyvo-media-cleanup'));
        WPSiteChecker_UI::html('<div class="wppdf-actionbar">' . WPSiteChecker_UI::button_html(array('label' => __('Restore the selected files', 'clearyvo-media-cleanup'), 'primary' => true, 'attrs' => array('data-wppdf' => 'restore-sel'))) . '</div><div id="wppdf-q-msg" class="wppdf-msg" role="status" aria-live="polite"></div>');
        WPSiteChecker_UI::filter_bar(array('mode' => 'server', 'label' => __('Export the list', 'clearyvo-media-cleanup'), 'export_url' => WPSiteChecker_UI::export_url('wppdf_export', array('what' => 'quarantine'))));
        WPSiteChecker_UI::table_open(array('class' => 'widefat striped wppdf-table', 'label' => __('Quarantine', 'clearyvo-media-cleanup')));
        $h = '<thead><tr><td class="check-column"><input type="checkbox" class="wppdf-qall" aria-label="' . esc_attr__('Select all', 'clearyvo-media-cleanup') . '"></td><th scope="col">' . esc_html__('Document', 'clearyvo-media-cleanup') . '</th><th scope="col" class="cvf-nowrap">' . esc_html__('Size', 'clearyvo-media-cleanup') . '</th><th scope="col" class="column-status">' . esc_html__('Status', 'clearyvo-media-cleanup') . '</th><th scope="col" class="cvf-nowrap">' . esc_html__('Removed', 'clearyvo-media-cleanup') . '</th><th scope="col" class="cvf-nowrap">' . esc_html__('Deleted for good', 'clearyvo-media-cleanup') . '</th><th scope="col" class="column-actions">' . esc_html__('Actions', 'clearyvo-media-cleanup') . '</th></tr></thead><tbody>';
        foreach ($q as $id => $it) {
            $left = max(0, (int) ceil(($it['t'] + WPPDF_Clean::DAYS * DAY_IN_SECONDS - time()) / DAY_IN_SECONDS));
            $h .= '<tr><td class="check-column"><input type="checkbox" class="wppdf-q" value="' . esc_attr($id) . '" aria-label="' . esc_attr(sprintf(/* translators: %s: file name */ __('Select %s', 'clearyvo-media-cleanup'), $it['name'])) . '"></td><td><strong>' . esc_html($it['title'] !== '' ? $it['title'] : $it['name']) . '</strong><code class="wppdf-file">' . esc_html($it['name']) . '</code></td>'
                . '<td class="cvf-nowrap">' . esc_html(self::sz($it['size'])) . '</td><td class="column-status">' . (isset($reasons[$it['reason']]) ? WPSiteChecker_UI::status_badge_html($reasons[$it['reason']], 'neutral') : '') . '</td><td class="cvf-nowrap">' . esc_html(self::when($it['t'])) . '</td>'
                /* translators: %d: days */
                . '<td class="cvf-nowrap">' . esc_html(sprintf(_n('in %d day', 'in %d days', $left, 'clearyvo-media-cleanup'), $left)) . '</td>'
                . '<td class="column-actions">' . WPSiteChecker_UI::button_html(array('label' => __('Restore', 'clearyvo-media-cleanup'), 'small' => true, 'attrs' => array('data-wppdf' => 'restore', 'data-id' => (string) $id))) . '</td></tr>';
        }
        WPSiteChecker_UI::html($h . '</tbody>');
        WPSiteChecker_UI::table_close();
    }

    // ---- settings and export --------------------------------------------------------------------------

    private static function view_settings() {
        WPSiteChecker_UI::settings_notices('pdfchecker');
        WPSiteChecker_UI::settings_open(array('action' => 'wppdf_settings'));
        WPSiteChecker_UI::csv_setting_row();
        WPSiteChecker_UI::settings_close();
        /* translators: %d: days */
        WPSiteChecker_UI::html('<p class="wppdf-hint">' . esc_html(sprintf(__('The scan and the cleanup have no settings of their own: PDFs in the quarantine are kept for %d days.', 'clearyvo-media-cleanup'), WPPDF_Clean::DAYS)) . '</p>');
    }

    static function save_settings() {
        if (!current_user_can('manage_options')) { wp_die(esc_html__('Access denied.', 'clearyvo-media-cleanup'), 403); }
        check_admin_referer('wppdf_settings');
        $corr = array();
        $line = WPSiteChecker_UI::save_csv_separator(isset($_POST[WPSiteChecker_UI::CSV_OPTION]) ? sanitize_key(wp_unslash($_POST[WPSiteChecker_UI::CSV_OPTION])) : null);
        if ($line !== '') { $corr[] = $line; }
        WPSiteChecker_UI::remember_corrections('pdfchecker', $corr);
        wp_safe_redirect(self::url(array('status' => 'settings')));
        exit;
    }

    /** Export CSV: what = clean | all | unused | review | missing | dups | quarantine (the rows of that view, with its search). */
    static function export() {
        if (!current_user_can('manage_options')) { wp_die(esc_html__('Access denied.', 'clearyvo-media-cleanup'), 403); }
        check_admin_referer('wppdf_export');
        $what = isset($_GET['what']) ? sanitize_key(wp_unslash($_GET['what'])) : '';
        $q = isset($_GET['s']) ? trim(sanitize_text_field(wp_unslash($_GET['s']))) : '';
        if ($what === 'quarantine') {
            $out = array();
            foreach (WPPDF_Clean::items() as $it) {
                $out[] = array((string) $it['title'], (string) $it['name'], round((int) $it['size'] / 1024, 1), (string) $it['reason'], WPSiteChecker_UI::csv_date((int) $it['t']), WPSiteChecker_UI::csv_date((int) $it['t'] + WPPDF_Clean::DAYS * DAY_IN_SECONDS));
            }
            WPSiteChecker_UI::csv_download('pdf-cleanup-quarantine', array('Title', 'File', 'Size (KB)', 'Reason', 'Removed', 'Deleted For Good'), $out);
        }
        $d = self::data();
        if ($what === 'clean') {
            $rows = array();
            foreach ($d['cand'] as $id => $c) { $rows[] = $d['rows'][$id] + array('_why' => self::cand_reason($c, $d['rows']), '_st' => $c['blocked'] ? 'Still linked' : 'Can be removed'); }
        } elseif ($what === 'dups') {
            $rows = array();
            foreach ($d['groups'] as $ids) { $keep = self::keep_default($ids, $d['rows']); foreach ($ids as $i) { $rows[] = $d['rows'][$i] + array('_why' => $i === $keep ? 'Kept copy' : 'Extra copy', '_st' => $i === $keep ? 'Keep' : ($d['rows'][$i]['rc'] > 0 ? 'Still linked' : 'Can be removed')); } }
        } elseif (in_array($what, array('all', 'unused', 'review', 'missing'), true)) {
            $rows = self::list_rows($d, $what, $q);
        } else {
            wp_die(esc_html__('Unknown list.', 'clearyvo-media-cleanup'), 400);
        }
        $labels = WPSiteChecker_UI::severity_labels();
        $out = array();
        foreach ($rows as $r) {
            $st = isset($r['_st']) ? $r['_st'] : wp_strip_all_tags(str_replace('</span> <span', '</span>, <span', self::status_html($r, $d['dup'])));
            $out[] = array($labels[self::sev($r, $d['dup'])] ?? '', (string) $r['title'], (string) $r['name'], $r['scanned'] && $r['exists'] ? round($r['size'] / 1024, 1) : null, (int) $r['rc'], $st, isset($r['_why']) ? $r['_why'] : (string) $r['issue'], WPSiteChecker_UI::csv_date((string) get_gmt_from_date($r['date'])), (string) wp_get_attachment_url($r['id']));
        }
        WPSiteChecker_UI::csv_download('pdf-cleanup-' . $what, array('Severity', 'Title', 'File', 'Size (KB)', 'References', 'Status', 'Details', 'Uploaded', 'URL'), $out);
    }
}
