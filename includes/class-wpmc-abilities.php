<?php
if (!defined('ABSPATH')) exit;

/**
 * Abilities API (WordPress 6.9+): the results of Media Cleanup as read-only abilities, so AI assistants (through
 * the MCP Adapter), automation tools and the REST API (/wp-json/wp-abilities/v1/) can read them.
 *
 * Read-only by design: no ability starts a scan, moves, restores or deletes a file. Those stay in the admin screen,
 * where the check-only pass and the live re-check run before every move. Only administrators (manage_options).
 * On WordPress before 6.9 nothing here runs.
 */
final class WPMC_Abilities {
    const CATEGORY = 'clearyvo';
    const LISTS = ['exact', 'orphan', 'visual', 'orig', 'unused', 'attached', 'similar', 'regdup', 'heavy'];
    const STALE_DAYS = 3;

    static function init() {
        if (!function_exists('wp_register_ability')) return;
        // The Clearyvo framework (2.4+) registers the category; this is the fallback when an older copy of it runs.
        add_action('wp_abilities_api_categories_init', [__CLASS__, 'category'], 20);
        add_action('wp_abilities_api_init', [__CLASS__, 'register']);
    }

    static function category() {
        if (!function_exists('wp_register_ability_category')) return;   // WordPress 6.9+
        if (function_exists('wp_has_ability_category') && wp_has_ability_category(self::CATEGORY)) return;
        wp_register_ability_category(self::CATEGORY, [
            'label'       => 'Clearyvo Site Toolkit',
            'description' => 'Read-only site audits by the Clearyvo checkers: media, SEO, links, database, speed and more.',
        ]);
    }

    /** Annotations and exposure shared by every ability here. */
    private static function meta() {
        return [
            'annotations'  => ['readonly' => true, 'destructive' => false, 'idempotent' => true],
            'show_in_rest' => true,
            'mcp'          => ['public' => true],   // MCP Adapter: listed on its default server
        ];
    }

    static function can() { return current_user_can('manage_options'); }

    private static function no_input() {
        return ['type' => 'object', 'additionalProperties' => false, 'default' => []];
    }

    private static function paging($max_default = 25) {
        return [
            'limit'  => ['type' => 'integer', 'minimum' => 1, 'maximum' => 100, 'default' => $max_default, 'description' => 'Number of files to return (1-100).'],
            'offset' => ['type' => 'integer', 'minimum' => 0, 'default' => 0, 'description' => 'Number of files to skip, for paging.'],
        ];
    }

    static function register() {
        $count = ['type' => 'object', 'properties' => ['files' => ['type' => 'integer'], 'bytes' => ['type' => 'integer']]];
        $int_or_null = ['type' => ['integer', 'null']];
        $str_or_null = ['type' => ['string', 'null']];

        wp_register_ability('clearyvo/media-cleanup-summary', [
            'label'       => 'Media Cleanup: summary',
            'description' => 'Result of the last Media Cleanup scan of the uploads folder: how many image files (and bytes) can be removed safely, '
                . 'split by kind (exact duplicates, old resized versions WordPress no longer uses, verified smaller copies of the same picture, '
                . 'full-size originals next to the 2560 px scaled copy, Media Library images not used anywhere), what only needs a human look '
                . '(also Media Library images attached to a post that does not show them), heavy or oversized images that slow pages down, '
                . 'and what is in the restorable quarantine. Read-only. If the scan is missing or stale, tell the user to run a scan in the admin screen.',
            'category'    => self::CATEGORY,
            'input_schema'  => self::no_input(),
            'output_schema' => [
                'type' => 'object',
                'properties' => [
                    'scanned'        => ['type' => 'boolean'],
                    'scan_time'      => $str_or_null,
                    'scan_age_days'  => $int_or_null,
                    'stale'          => ['type' => 'boolean', 'description' => 'Older than 3 days: files cannot be moved before a new scan.'],
                    'scan_running'   => ['type' => 'boolean'],
                    'complete'       => ['type' => 'boolean', 'description' => 'False if theme files could not be read; moving is disabled until a clean scan.'],
                    'health_score'   => $int_or_null,
                    'total'          => $count,
                    'removable'      => ['type' => 'object', 'properties' => [
                        'files' => ['type' => 'integer'], 'bytes' => ['type' => 'integer'],
                        'by_kind' => ['type' => 'object', 'properties' => ['exact' => $count, 'orphan' => $count, 'visual' => $count, 'orig' => $count,
                            'unused' => ['type' => 'object', 'description' => 'Unused Media Library items: files = number of items, bytes = all their files.', 'properties' => ['files' => ['type' => 'integer'], 'bytes' => ['type' => 'integer']]]]],
                    ]],
                    'review_only'    => ['type' => 'object', 'properties' => ['similar' => $count, 'regdup' => $count, 'attached' => $count]],
                    'heavy'          => ['type' => 'object', 'properties' => [
                        'over_300kb' => ['type' => 'integer'], 'over_300kb_bytes' => ['type' => 'integer'],
                        'over_2560px' => ['type' => 'integer'], 'large_png' => ['type' => 'integer'],
                    ]],
                    'quarantine'     => ['type' => 'object', 'properties' => [
                        'files' => ['type' => 'integer'], 'bytes' => ['type' => 'integer'],
                        'next_deletion' => $str_or_null, 'retention_days' => ['type' => 'integer'],
                    ]],
                    'edition'        => ['type' => 'string'],
                    'version'        => ['type' => 'string'],
                    'admin_url'      => ['type' => 'string'],
                    'note'           => ['type' => 'string'],
                ],
            ],
            'permission_callback' => [__CLASS__, 'can'],
            'execute_callback'    => [__CLASS__, 'summary'],
            'meta'                => self::meta(),
        ]);

        wp_register_ability('clearyvo/media-cleanup-list-files', [
            'label'       => 'Media Cleanup: list files',
            'description' => 'Files of one list from the last Media Cleanup scan, largest first. Lists: '
                . 'exact = byte-identical copies of a file that stays; orphan = old resized versions WordPress no longer lists; '
                . 'visual = verified smaller or equal copies of the same picture; orig = full-size originals next to the 2560 px scaled copy '
                . '(these four can be moved to the quarantine in the admin screen); unused = Media Library images not used anywhere (one item each, '
                . 'bytes = all its files; moved as a whole, its Media Library entry kept and restorable); attached = Media Library images attached to a post '
                . 'that does not show them, not used anywhere else (lower confidence, check first); similar = look-alikes that could not be verified (never moved); '
                . 'regdup = the same picture uploaded more than once to the Media Library (never moved, merge by hand); '
                . 'heavy = served images above 300 KB, above 2560 px, or PNG photos above 500 KB. Paths are relative to the uploads folder. Read-only.',
            'category'    => self::CATEGORY,
            'input_schema' => [
                'type' => 'object',
                'properties' => ['list' => ['type' => 'string', 'enum' => self::LISTS, 'description' => 'Which list to return.']] + self::paging(),
                'required' => ['list'],
                'additionalProperties' => false,
            ],
            'output_schema' => [
                'type' => 'object',
                'properties' => [
                    'list'  => ['type' => 'string'],
                    'total' => ['type' => 'integer'],
                    'items' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => [
                        'path' => ['type' => 'string'], 'bytes' => ['type' => 'integer'],
                        'width' => ['type' => 'integer'], 'height' => ['type' => 'integer'],
                        'used_in' => ['type' => 'integer'], 'status' => ['type' => 'string'], 'reason' => ['type' => 'string'],
                        'attachment_id' => ['type' => 'integer'],
                    ]]],
                    'scan_time' => $str_or_null,
                    'admin_url' => ['type' => 'string'],
                ],
            ],
            'permission_callback' => [__CLASS__, 'can'],
            'execute_callback'    => [__CLASS__, 'list_files'],
            'meta'                => self::meta(),
        ]);

        wp_register_ability('clearyvo/media-cleanup-quarantine', [
            'label'       => 'Media Cleanup: quarantine',
            'description' => 'Image files and whole Media Library items Media Cleanup moved to its quarantine, newest first, with the date each one is deleted for good. '
                . 'Until then each can be restored with one click in the admin screen. Read-only.',
            'category'    => self::CATEGORY,
            'input_schema' => ['type' => 'object', 'properties' => self::paging(), 'additionalProperties' => false, 'default' => []],
            'output_schema' => [
                'type' => 'object',
                'properties' => [
                    'total' => ['type' => 'integer'],
                    'bytes' => ['type' => 'integer'],
                    'items' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => [
                        'path' => ['type' => 'string'], 'bytes' => ['type' => 'integer'], 'reason' => ['type' => 'string'],
                        'moved' => ['type' => 'string'], 'deleted_on' => ['type' => 'string'],
                        'type' => ['type' => 'string', 'description' => 'file, or media_library_item (all its files; the entry is kept and restored with them)'],
                        'attachment_id' => ['type' => 'integer'],
                    ]]],
                    'admin_url' => ['type' => 'string'],
                ],
            ],
            'permission_callback' => [__CLASS__, 'can'],
            'execute_callback'    => [__CLASS__, 'quarantine'],
            'meta'                => self::meta(),
        ]);
    }

    // ---- callbacks ----------------------------------------------------------------------------------------

    private static function admin($view = '') {
        return admin_url('admin.php?page=wp-mediachecker' . ($view !== '' ? '&view=' . rawurlencode($view) : ''));
    }

    private static function iso_gmt($mysql_gmt) {
        $ts = $mysql_gmt ? strtotime($mysql_gmt . ' UTC') : false;
        return $ts ? gmdate('c', $ts) : null;
    }

    private static function pair($a) { return ['files' => (int) ($a[0] ?? 0), 'bytes' => (int) ($a[1] ?? 0)]; }

    static function summary($input = []) {
        global $wpdb;
        WPMC_DB::maybe_install();
        $last = WPMC_Scan::last();
        $job  = WPMC_Scan::job();
        $t = WPMC_DB::t('files');

        // Live counts, as on the overview: files moved or restored since the scan count as they are now.
        $dec = [];
        if ($last) {
            foreach ($wpdb->get_results($wpdb->prepare("SELECT decision,cat,COUNT(*) c,COALESCE(SUM(size),0) s FROM %i WHERE decision IN ('candidate','similar','protected') GROUP BY decision,cat", $t)) as $r) {
                $dec[$r->decision . '|' . $r->cat] = [(int) $r->c, (int) $r->s];
            }
        }
        $kinds = []; $rn = 0; $rb = 0;
        foreach (['exact', 'orphan', 'visual', 'orig', 'unused'] as $k) {
            $kinds[$k] = self::pair($dec['candidate|' . $k] ?? []);
            $rn += $kinds[$k]['files']; $rb += $kinds[$k]['bytes'];
        }

        $ts  = $last ? (int) ($last['ts'] ?? 0) : 0;
        $age = $ts ? (int) floor((time() - $ts) / DAY_IN_SECONDS) : null;
        $stale = $ts ? (time() - $ts) > self::STALE_DAYS * DAY_IN_SECONDS : false;

        $q = $wpdb->get_row($wpdb->prepare("SELECT COUNT(*) c, COALESCE(SUM(size),0) s, MIN(expires) e FROM %i WHERE status IN ('quarantined','q_att')", WPMC_DB::t('quarantine')));
        $h = $last ? WPMC_Admin::heavy_stats() : ['heavy' => 0, 'heavy_b' => 0, 'big' => 0, 'png' => 0];
        $health = WPMC_Admin::health_row([]);

        if (!$last)       $note = 'No scan yet. Ask the user to open Media Cleanup in the WordPress admin and run a scan (it only reads files).';
        elseif ($job)     $note = 'A new scan is in progress or was interrupted; the numbers are from the previous complete scan.';
        elseif ($stale)   $note = 'The scan is more than 3 days old. Numbers may be out of date, and files cannot be moved until the user scans again.';
        elseif ($rn)      $note = 'Removable files are moved to a restorable quarantine from the admin screen, never deleted straight away. A file a Media Library item uses is never moved on its own; an unused Media Library item is moved as a whole, its entry kept and restorable.';
        else              $note = 'No unused or duplicate image files were found.';
        if ($last && empty($last['ref_ok'])) $note .= ' Theme files could not be fully read, so moving is disabled until a clean scan.';

        return [
            'scanned'       => (bool) $last,
            'scan_time'     => $ts ? gmdate('c', $ts) : null,
            'scan_age_days' => $age,
            'stale'         => $stale,
            'scan_running'  => (bool) $job,
            'complete'      => $last ? !empty($last['ref_ok']) : false,
            'health_score'  => isset($health[0]['score']) ? (int) $health[0]['score'] : null,
            'total'         => self::pair($last['total'] ?? []),
            'removable'     => ['files' => $rn, 'bytes' => $rb, 'by_kind' => $kinds],
            'review_only'   => ['similar' => self::pair($dec['similar|similar'] ?? []), 'regdup' => self::pair($dec['protected|regdup'] ?? []), 'attached' => self::pair($dec['candidate|attached'] ?? [])],
            'heavy'         => ['over_300kb' => (int) $h['heavy'], 'over_300kb_bytes' => (int) $h['heavy_b'], 'over_2560px' => (int) $h['big'], 'large_png' => (int) $h['png']],
            'quarantine'    => ['files' => (int) ($q->c ?? 0), 'bytes' => (int) ($q->s ?? 0), 'next_deletion' => self::iso_gmt($q->e ?? ''), 'retention_days' => (int) WPMC_DB::settings()['retention']],
            'edition'       => (string) WPMC_Edition::name(),
            'version'       => (string) WPMC_VERSION,
            'admin_url'     => self::admin(),
            'note'          => $note,
        ];
    }

    static function list_files($input = []) {
        global $wpdb;
        WPMC_DB::maybe_install();
        $input  = is_array($input) ? $input : [];
        $list   = (string) ($input['list'] ?? '');
        if (!in_array($list, self::LISTS, true)) return new WP_Error('wpmc_bad_list', 'Unknown list.');
        $limit  = max(1, min(100, (int) ($input['limit'] ?? 25)));
        $offset = max(0, (int) ($input['offset'] ?? 0));
        $last = WPMC_Scan::last();
        $t = WPMC_DB::t('files');
        $out = ['list' => $list, 'total' => 0, 'items' => [], 'scan_time' => $last && !empty($last['ts']) ? gmdate('c', (int) $last['ts']) : null, 'admin_url' => self::admin($list)];
        if (!$last) return $out;

        if ($list === 'heavy') {
            // Same selection as the "Heavy and oversized images" list in the admin screen.
            $like = '%' . $wpdb->esc_like('.png');
            $out['total'] = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM %i WHERE (role IN ('original','size') OR refs>0) AND role NOT IN ('plugin_dir','converted','backup_dir','orig_image') AND (size>%d OR GREATEST(w,h)>%d OR (LOWER(path) LIKE %s AND size>512000))", $t, WPMC_Admin::HEAVY_BYTES, WPMC_Admin::MAX_PX, $like));
            $rows = $wpdb->get_results($wpdb->prepare("SELECT * FROM %i WHERE (role IN ('original','size') OR refs>0) AND role NOT IN ('plugin_dir','converted','backup_dir','orig_image') AND (size>%d OR GREATEST(w,h)>%d OR (LOWER(path) LIKE %s AND size>512000)) ORDER BY size DESC, id LIMIT %d OFFSET %d", $t, WPMC_Admin::HEAVY_BYTES, WPMC_Admin::MAX_PX, $like, $limit, $offset));
            foreach ((array) $rows as $r) {
                $why = [];
                if ((int) $r->size > WPMC_Admin::HEAVY_BYTES) $why[] = 'heavier than 300 KB';
                if (max((int) $r->w, (int) $r->h) > WPMC_Admin::MAX_PX) $why[] = max((int) $r->w, (int) $r->h) . ' px wide or high';
                if (preg_match('/\.png$/i', $r->path) && (int) $r->size > 512000) $why[] = 'PNG, probably a photo';
                $out['items'][] = self::item($r, 'heavy', implode(', ', $why));
            }
            return $out;
        }

        $decisions = in_array($list, ['exact', 'orphan', 'visual', 'orig', 'unused', 'attached'], true) ? ['candidate'] : ($list === 'similar' ? ['similar'] : ['protected']);
        $out['total'] = (int) $wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM %i WHERE cat=%s AND decision IN (' . implode(',', array_fill(0, count($decisions), '%s')) . ')', array_merge([$t, $list], $decisions)));
        $rows = $wpdb->get_results($wpdb->prepare('SELECT * FROM %i WHERE cat=%s AND decision IN (' . implode(',', array_fill(0, count($decisions), '%s')) . ') ORDER BY size DESC, id LIMIT %d OFFSET %d', array_merge([$t, $list], $decisions, [$limit, $offset])));
        foreach ((array) $rows as $r) {
            $status = $list === 'attached' ? 'attached to a post but not shown: check before removing' : ($r->decision === 'candidate' ? 'can be removed' : ($r->decision === 'similar' ? 'not verified, never moved' : 'left alone'));
            $out['items'][] = self::item($r, $status, wp_strip_all_tags((string) WPMC_Admin::reason_text($r->reason)));
        }
        return $out;
    }

    private static function item($r, $status, $reason) {
        return [
            'path'          => (string) $r->path,
            'bytes'         => (int) $r->size,
            'width'         => (int) $r->w,
            'height'        => (int) $r->h,
            'used_in'       => (int) $r->refs + (int) $r->idrefs,
            'status'        => (string) $status,
            'reason'        => (string) $reason,
            'attachment_id' => (int) $r->att_id,
        ];
    }

    static function quarantine($input = []) {
        global $wpdb;
        WPMC_DB::maybe_install();
        $input  = is_array($input) ? $input : [];
        $limit  = max(1, min(100, (int) ($input['limit'] ?? 25)));
        $offset = max(0, (int) ($input['offset'] ?? 0));
        $qt = WPMC_DB::t('quarantine');
        $agg = $wpdb->get_row($wpdb->prepare("SELECT COUNT(*) c, COALESCE(SUM(size),0) s FROM %i WHERE status IN ('quarantined','q_att')", $qt));
        $items = [];
        foreach ((array) $wpdb->get_results($wpdb->prepare("SELECT rel_path,size,reason,created,expires,status,att_id FROM %i WHERE status IN ('quarantined','q_att') ORDER BY created DESC, id DESC LIMIT %d OFFSET %d", $qt, $limit, $offset)) as $r) {
            $items[] = [
                'path'       => (string) $r->rel_path,
                'bytes'      => (int) $r->size,
                'reason'     => wp_strip_all_tags((string) WPMC_Admin::reason_text($r->reason)),
                'moved'      => (string) self::iso_gmt($r->created),
                'deleted_on' => (string) self::iso_gmt($r->expires),
                'type'       => $r->status === 'q_att' ? 'media_library_item' : 'file',
                'attachment_id' => (int) $r->att_id,
            ];
        }
        return ['total' => (int) ($agg->c ?? 0), 'bytes' => (int) ($agg->s ?? 0), 'items' => $items, 'admin_url' => self::admin('quarantine')];
    }
}
