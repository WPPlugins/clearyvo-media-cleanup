<?php
/**
 * Clearyvo family 3.8.0: AI access and the activity log.
 *
 * AI access: every Clearyvo tool registers its main actions (measure, list, fix, undo, settings) in the WordPress
 * Abilities API (WordPress 6.9+) through the filter wpsitechecker_abilities. The official MCP Adapter plugin turns them
 * into tools for AI assistants (Claude, ChatGPT, Cursor). Without WordPress 6.9 nothing is registered and nothing else
 * changes. Only administrators may call them, the same as the buttons on the admin pages.
 *
 * Activity log: every change a tool makes (from the admin page, an AI assistant or a schedule) is written here with
 * who made it and how to undo it; the Site health page lists the latest changes with an Undo button.
 *
 * @package Clearyvo_Family
 */
if (!defined('ABSPATH')) exit;

if (!class_exists('WPSiteChecker_Family_Abilities', false)) {
    final class WPSiteChecker_Family_Abilities {

        const CAT    = 'clearyvo';
        const OPTION = 'wpsitechecker_ai_access';

        /** @var string Who calls in this request: admin | ai | schedule. */
        private static $via = '';

        static function init() {
            WPSiteChecker_Family_Jobs::init();
            WPSiteChecker_Family_Carried::init();
            add_action('wpsitechecker_dashboard_after', [__CLASS__, 'panel'], 30);
            add_action('admin_post_wpsitechecker_ai_access', [__CLASS__, 'handle_toggle']);
            if (!function_exists('wp_register_ability')) return;   // WordPress before 6.9
            // The category clearyvo and clearyvo/site-health come from WPSiteChecker_Family (3.7.x); the checkers' own
            // read-only abilities from each checker. These add the tool list, the activity log, undo, and the abilities
            // the tools offer through the filter wpsitechecker_abilities (fixes and settings).
            add_action('wp_abilities_api_init', [__CLASS__, 'register'], 20);
            add_filter('wp_register_ability_args', [__CLASS__, 'args'], 10, 2);
        }

        /**
         * AI access mode (3.8.1): 'full' (default), 'read' (only abilities that change nothing) or 'off'. Administrators only
         * either way. Stored as '1' / 'read' / '0' (the 3.8.0 values stay valid).
         *
         * @return string full | read | off
         */
        static function mode() {
            $v = (string) get_option(self::OPTION, '1');
            $m = $v === '0' ? 'off' : ($v === 'read' ? 'read' : 'full');
            $m = (string) apply_filters('wpsitechecker_ai_mode', $m);
            return in_array($m, ['full', 'read', 'off'], true) ? $m : 'full';
        }

        /** AI assistants may call the tools (read-only or full). */
        static function enabled() {
            return (bool) apply_filters('wpsitechecker_ai_access', self::mode() !== 'off');
        }

        /** The API is available on this site. */
        static function available() {
            return function_exists('wp_register_ability');
        }

        /** The MCP Adapter plugin runs (AI assistants can connect). */
        static function mcp_active() {
            return class_exists('WP\\MCP\\Core\\McpAdapter') || defined('WP_MCP_VERSION') || function_exists('wp_mcp_adapter') || (function_exists('is_plugin_active') && is_plugin_active('mcp-adapter/mcp-adapter.php'));
        }

        /** Who makes the current change: an AI assistant (an ability called over REST or MCP), a schedule, or an admin. */
        static function via() {
            if (self::$via !== '') return self::$via;
            if (wp_doing_cron()) return 'schedule';
            // An ability registered without this class (Clearyvo Translate) called over the Abilities REST API or MCP.
            $uri = isset($_SERVER['REQUEST_URI']) ? esc_url_raw(wp_unslash($_SERVER['REQUEST_URI'])) : '';
            if (defined('REST_REQUEST') && REST_REQUEST && preg_match('#/(wp-abilities|mcp)/#', $uri)) return 'ai';
            return 'admin';
        }

        /**
         * Every clearyvo/* ability (also the checkers' own): offered to the MCP Adapter's default server while AI access
         * is on; with AI access off they stay registered for PHP but leave the REST API and MCP.
         *
         * @param array  $args Registration arguments.
         * @param string $name Ability name.
         * @return array
         */
        static function args($args, $name) {
            if (!is_array($args) || strpos((string) $name, 'clearyvo/') !== 0) return $args;
            $args['meta'] = isset($args['meta']) && is_array($args['meta']) ? $args['meta'] : [];
            $readonly = !empty($args['meta']['annotations']['readonly']);
            // Read-only mode: abilities that change something leave the REST API and MCP, and refuse to run.
            $on = self::enabled() && ($readonly || self::mode() === 'full');
            $args['meta']['show_in_rest'] = $on && (!isset($args['meta']['show_in_rest']) || $args['meta']['show_in_rest']);
            $args['meta']['mcp'] = ['public' => $on];
            if (!$readonly && isset($args['permission_callback']) && is_callable($args['permission_callback'])) {
                $perm = $args['permission_callback'];
                $args['permission_callback'] = function ($input = null) use ($perm) {
                    if (self::mode() !== 'full' && self::$via !== 'schedule' && self::via() === 'ai') return false;
                    return call_user_func($perm, $input);
                };
            }
            return $args;
        }

        /**
         * The abilities every copy of the framework brings: Site health, the list of tools, the activity log, undo.
         *
         * @return array name => args
         */
        private static function core() {
            return [
                'clearyvo/list-tools' => [
                    'label'       => 'List the Clearyvo tools on this site',
                    'description' => 'The Clearyvo tools installed and running on this site, their versions, admin pages and the abilities each one offers. Use clearyvo/site-health first for what needs attention.',
                    'readonly'    => true,
                    'output_schema' => ['type' => 'array'],
                    'execute'     => [__CLASS__, 'ability_tools'],
                ],
                'clearyvo/tool-issues' => [
                    'label'       => 'List the findings of one Clearyvo tool',
                    'description' => 'Every finding a Clearyvo tool reported in its last check (what is wrong, where, how serious, what to do, the admin page to fix it), for the tool id from clearyvo/list-tools or clearyvo/site-health (for example linkchecker, seochecker, indexing, ssl, security). Read-only.',
                    'readonly'    => true,
                    'input_schema' => ['type' => 'object', 'properties' => ['tool' => ['type' => 'string', 'description' => 'Tool id.'], 'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 200, 'default' => 50]], 'required' => ['tool']],
                    'output_schema' => ['type' => 'object'],
                    'execute'     => [__CLASS__, 'ability_tool_issues'],
                ],
                'clearyvo/next-actions' => [
                    'label'       => 'What to do next on this site, across every Clearyvo tool',
                    'description' => 'One list of the findings of every Clearyvo tool, most serious first, each with the abilities that can fix it and, where a tool knows it, a ready call (ability + input) and whether it is safe to apply without asking (safe = true: small, logged and undoable). Work through it: apply safe ones, ask the person about the others, then run the checks again (clearyvo/run-check). Read-only.',
                    'readonly'    => true,
                    'input_schema' => ['type' => 'object', 'properties' => ['limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 200, 'default' => 30], 'tool' => ['type' => 'string', 'description' => 'Only this tool.'], 'safe_only' => ['type' => 'boolean', 'default' => false]]],
                    'output_schema' => ['type' => 'object'],
                    'execute'     => [__CLASS__, 'ability_next_actions'],
                ],
                'clearyvo/run-check' => [
                    'label'       => 'Run the check of a Clearyvo tool',
                    'description' => 'Starts the check (scan) of one tool on the server (tools with can_run_check in clearyvo/list-tools, for example linkchecker, mediachecker, indexing, ssl, security). Short checks finish in this call; long ones continue in the background: poll clearyvo/check-status every 20-60 seconds. tool = "all" starts every check one after another.',
                    'readonly'    => false,
                    'destructive' => false,
                    'idempotent'  => true,
                    'input_schema' => ['type' => 'object', 'properties' => ['tool' => ['type' => 'string']], 'required' => ['tool']],
                    'output_schema' => ['type' => 'object'],
                    'execute'     => [__CLASS__, 'ability_run_check'],
                    'preview'     => [__CLASS__, 'preview_run_check'],
                ],
                'clearyvo/check-status' => [
                    'label'       => 'Progress of a Clearyvo check',
                    'description' => 'State of the check started with clearyvo/run-check: running, done or failed, progress 0-100, a message, and when it finished. tool = "all" lists every check. Read-only.',
                    'readonly'    => true,
                    'input_schema' => ['type' => 'object', 'properties' => ['tool' => ['type' => 'string', 'default' => 'all']]],
                    'output_schema' => ['type' => 'object'],
                    'execute'     => [__CLASS__, 'ability_check_status'],
                ],
                'clearyvo/recent-changes' => [
                    'label'       => 'List recent changes made by Clearyvo tools',
                    'description' => 'The latest changes Clearyvo tools made on this site (by an administrator, an AI assistant or a schedule), newest first, with an id to undo each one.',
                    'readonly'    => true,
                    'input_schema' => ['type' => 'object', 'properties' => ['limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 100, 'default' => 20]]],
                    'output_schema' => ['type' => 'array'],
                    'execute'     => [__CLASS__, 'ability_changes'],
                ],
                'clearyvo/undo-change' => [
                    'label'       => 'Undo a change made by a Clearyvo tool',
                    'description' => 'Undoes one change from clearyvo/recent-changes by its id (for example a replaced word, a fixed link, a cache setting), when that change can be undone.',
                    'readonly'    => false,
                    'destructive' => false,
                    'input_schema' => ['type' => 'object', 'properties' => ['id' => ['type' => 'string', 'description' => 'The change id from clearyvo/recent-changes.']], 'required' => ['id']],
                    'output_schema' => ['type' => 'object'],
                    'execute'     => [__CLASS__, 'ability_undo'],
                ],
            ];
        }

        /** Registers the abilities of every running Clearyvo tool. */
        static function register() {
            /**
             * Abilities of the Clearyvo tools: name (clearyvo/<tool>-<action>) => [label, description, readonly, destructive,
             * idempotent, input_schema, output_schema, execute (callable, receives the input), cap (default manage_options)].
             *
             * @param array $abilities Abilities.
             */
            $all = (array) apply_filters('wpsitechecker_abilities', self::core());
            foreach ($all as $name => $a) {
                if (!is_string($name) || !preg_match('#^clearyvo/[a-z0-9-]+$#', $name) || !is_array($a) || empty($a['execute']) || !is_callable($a['execute'])) continue;
                if (function_exists('wp_has_ability') && wp_has_ability($name)) continue;   // another copy registered it
                $cap  = isset($a['cap']) ? (string) $a['cap'] : 'manage_options';
                $exec = $a['execute'];
                $ro   = !empty($a['readonly']);
                $prev = isset($a['preview']) && is_callable($a['preview']) ? $a['preview'] : null;
                $lbl  = (string) ($a['label'] ?? $name);
                $args = [
                    'label'               => (string) ($a['label'] ?? $name),
                    'description'         => (string) ($a['description'] ?? ''),
                    'category'            => self::CAT,
                    'execute_callback'    => function ($input = null) use ($exec, $ro, $prev, $lbl) {
                        $input = is_array($input) ? $input : [];
                        // 3.8.1: dry_run = what would change, nothing is changed.
                        if (!$ro && !empty($input['dry_run'])) {
                            unset($input['dry_run']);
                            $would = $prev ? call_user_func($prev, $input) : null;
                            if (is_wp_error($would)) return $would;
                            return ['dry_run' => true, 'action' => $lbl, 'input' => $input, 'would' => $would !== null ? $would : 'No detailed preview for this action: it would run as described, with this input. Every change is logged and most can be undone.'];
                        }
                        unset($input['dry_run']);
                        $before    = self::$via;
                        self::$via = self::$via === 'schedule' ? 'schedule' : 'ai';
                        try {
                            return call_user_func($exec, $input);
                        } finally {
                            self::$via = $before;
                        }
                    },
                    'permission_callback' => function () use ($cap) { return current_user_can($cap); },
                    'meta'                => [
                        'show_in_rest' => true,
                        'annotations'  => [
                            'readonly'    => isset($a['readonly']) ? (bool) $a['readonly'] : null,
                            'destructive' => isset($a['destructive']) ? (bool) $a['destructive'] : null,
                            'idempotent'  => isset($a['idempotent']) ? (bool) $a['idempotent'] : null,
                        ],
                        'mcp'          => ['public' => true],
                    ],
                ];
                // No input: an empty object, so a caller that sends {} (MCP clients do) is accepted.
                if (empty($a['input_schema'])) $a['input_schema'] = ['type' => 'object', 'properties' => (object) [], 'additionalProperties' => false];
                if (!$ro && isset($a['input_schema']['type']) && $a['input_schema']['type'] === 'object') {
                    $props = isset($a['input_schema']['properties']) ? (array) $a['input_schema']['properties'] : [];
                    $props['dry_run'] = ['type' => 'boolean', 'default' => false, 'description' => 'true = only show what would change; nothing is changed.'];
                    $a['input_schema']['properties'] = $props;
                }
                if (!empty($a['input_schema'])) {
                    $args['input_schema'] = $a['input_schema'];
                    // Optional input: callers may send none (a GET without input, an MCP call without arguments).
                    if (empty($args['input_schema']['required']) && !array_key_exists('default', $args['input_schema'])) $args['input_schema']['default'] = [];
                }
                if (!empty($a['output_schema'])) $args['output_schema'] = $a['output_schema'];
                wp_register_ability($name, $args);
            }
        }

        /**
         * Runs an ability as a schedule (Autopilot, Clearyvo Pro): logged with "schedule" as the maker.
         *
         * @param string $name  Ability name.
         * @param array  $input Input.
         * @return mixed|WP_Error
         */
        static function run_scheduled($name, array $input = []) {
            if (!function_exists('wp_get_ability')) return new WP_Error('cvf_no_api', 'The Abilities API needs WordPress 6.9.');
            $ab = wp_get_ability($name);
            if (!$ab) return new WP_Error('cvf_no_ability', 'No such ability: ' . $name);
            $before    = self::$via;
            self::$via = 'schedule';
            try {
                return $ab->execute($input ? $input : null);
            } finally {
                self::$via = $before;
            }
        }

        /**
         * The tool (catalog id) each clearyvo/* ability belongs to: the longest matching name prefix.
         *
         * @return array ability name => tool id ('' = general)
         */
        static function owners() {
            $tools = WPSiteChecker_Family::tools();
            $cat   = WPSiteChecker_Family::catalog();
            $names = [];
            if (function_exists('wp_get_abilities')) {
                foreach (wp_get_abilities() as $ab) {
                    if (is_object($ab) && method_exists($ab, 'get_name') && strpos($ab->get_name(), 'clearyvo/') === 0) $names[] = $ab->get_name();
                }
            }
            $extra = [
                'pluginchecker' => ['vulnerability-'], 'ssl' => ['renewals-', 'ssl-'], 'seochecker' => ['seo-', 'page-seo', 'ai-visibility'],
                'permalinks' => ['permalink'], 'pagecache' => ['speed-page-cache'], 'objectcache' => ['speed-object-cache'],
                'loadmanager' => ['speed-load-manager'], 'translation' => ['translation-'], 'content' => ['content-'],
                'pdfchecker' => ['pdf-'], 'spacechecker' => ['disk-space-'], 'junkchecker' => ['database-'], 'linkchecker' => ['broken-links-'],
                'mediachecker' => ['media-cleanup-'], 'privacychecker' => ['privacy-'], 'accessibility' => ['accessibility-'], 'handbook' => ['handbook-'],
                'video' => ['video-'],
            ];
            $prefixes = [];
            foreach ($tools as $id => $t) {
                $mod = isset($cat[$id]['module']) ? (string) $cat[$id]['module'] : (string) $id;
                $prefixes[$id] = array_values(array_unique(array_merge([$id . '-', $mod . '-', str_replace('checker', '', $id) . '-'], $extra[$id] ?? [])));
            }
            $owner = [];
            foreach ($names as $n) {
                $short = substr($n, strlen('clearyvo/')); $best = ''; $len = 0;
                foreach ($prefixes as $id => $ps) foreach ($ps as $p) if ($p !== '-' && strpos($short, $p) === 0 && strlen($p) > $len) { $best = (string) $id; $len = strlen($p); }
                $owner[$n] = $best;
            }
            return $owner;
        }

        /**
         * Is ability $name read-only?
         *
         * @param string $name Name.
         * @return bool
         */
        static function is_readonly($name) {
            if (!function_exists('wp_get_ability')) return true;
            $ab = wp_get_ability($name);
            if (!$ab || !method_exists($ab, 'get_meta')) return true;
            $m = (array) $ab->get_meta();
            return !empty($m['annotations']['readonly']);
        }

        // ---- the core abilities --------------------------------------------------------------------------------

        static function ability_tools() {
            $tools = WPSiteChecker_Family::tools();
            $cat   = WPSiteChecker_Family::catalog();
            $owner = self::owners();
            $jobs  = WPSiteChecker_Family_Jobs::all();
            $out   = [];
            foreach ($tools as $id => $t) {
                $out[] = [
                    'tool'      => (string) $id,
                    'name'      => isset($cat[$id]['name']) ? (string) $cat[$id]['name'] : (string) $id,
                    'plugin'    => isset($cat[$id]['plugin']) ? (string) $cat[$id]['plugin'] : '',
                    'version'   => (string) ($t['version'] ?? ''),
                    'page'      => !empty($t['url']) ? WPSiteChecker_Family::admin_url((string) $t['url']) : '',
                    'can_run_check' => isset($jobs[$id]),
                    'abilities' => array_values(array_keys(array_filter($owner, function ($o) use ($id) { return $o === (string) $id; }))),
                ];
            }
            $rest = array_values(array_keys(array_filter($owner, function ($o) { return $o === ''; })));
            if ($rest) $out[] = ['tool' => 'general', 'name' => 'Clearyvo', 'plugin' => '', 'version' => WPSiteChecker_Family::VERSION, 'page' => WPSiteChecker_Family::admin_url('admin.php?page=' . WPSiteChecker_Family::SLUG), 'can_run_check' => false, 'abilities' => $rest];
            return $out;
        }

        static function ability_tool_issues($input) {
            $id   = sanitize_key((string) ($input['tool'] ?? ''));
            $rows = WPSiteChecker_Family::health_rows();
            if ($id === '' || !isset($rows[$id])) {
                return new WP_Error('cvf_no_tool', 'No report from this tool. Tools with a report: ' . implode(', ', array_keys($rows)) . '.');
            }
            $r = $rows[$id];
            return [
                'tool'     => $id,
                'score'    => $r['score'] ?? null,
                'headline' => wp_strip_all_tags((string) ($r['headline'] ?? '')),
                'todo'     => wp_strip_all_tags((string) ($r['todo'] ?? '')),
                'checked'  => !empty($r['ts']) ? gmdate('c', (int) $r['ts']) : null,
                'counts'   => isset($r['counts']) && is_array($r['counts']) ? $r['counts'] : (object) [],
                'issues'   => WPSiteChecker_Family_Health::issues([$id => $r], max(1, min(200, (int) ($input['limit'] ?? 50)))),
            ];
        }

        /**
         * Next actions across the tools.
         *
         * @param array $input Input.
         * @return array
         */
        static function ability_next_actions($input) {
            $rows  = WPSiteChecker_Family::health_rows();
            $only  = isset($input['tool']) ? sanitize_key((string) $input['tool']) : '';
            $limit = max(1, min(200, (int) ($input['limit'] ?? 30)));
            if ($only !== '') $rows = array_intersect_key($rows, [$only => 1]);
            $issues = WPSiteChecker_Family_Health::issues($rows, 200);
            $owner  = self::owners();
            $fixers = [];
            foreach ($owner as $n => $t) if ($t !== '' && !self::is_readonly($n)) $fixers[$t][] = $n;
            $out = [];
            foreach ($issues as $i) {
                $tool = (string) ($i['tool'] ?? ($i['id'] ?? ''));
                $i['abilities'] = $fixers[$tool] ?? [];
                $out[] = $i;
            }
            /**
             * Concrete calls a tool proposes: [['tool','title','severity','ability','input','safe'(bool),'why']].
             *
             * @param array $actions Actions.
             */
            $concrete = (array) apply_filters('wpsitechecker_next_actions', []);
            $actions = [];
            foreach ($concrete as $c) {
                if (!is_array($c) || empty($c['ability'])) continue;
                if ($only !== '' && ($c['tool'] ?? '') !== $only) continue;
                if (!empty($input['safe_only']) && empty($c['safe'])) continue;
                $actions[] = [
                    'tool' => (string) ($c['tool'] ?? ''), 'title' => wp_strip_all_tags((string) ($c['title'] ?? '')), 'severity' => (string) ($c['severity'] ?? 'warning'),
                    'ability' => (string) $c['ability'], 'input' => !empty($c['input']) ? (array) $c['input'] : new stdClass(), 'safe' => !empty($c['safe']), 'why' => wp_strip_all_tags((string) ($c['why'] ?? '')),
                ];
            }
            $rank = ['critical' => 0, 'warning' => 1, 'notice' => 2];
            usort($actions, function ($a, $b) use ($rank) { return ($rank[$a['severity']] ?? 3) <=> ($rank[$b['severity']] ?? 3); });
            $stale = [];
            foreach (WPSiteChecker_Family_Jobs::all() as $t => $j) {
                $st = WPSiteChecker_Family_Jobs::status($t);
                if (empty($st['finished']) || $st['finished'] < time() - 7 * DAY_IN_SECONDS) $stale[] = $t;
            }
            return [
                'actions'        => array_slice($actions, 0, $limit),
                'findings'       => empty($input['safe_only']) ? array_slice($out, 0, $limit) : [],
                'checks_to_run'  => $stale,
                'note'           => $stale ? 'Some checks were not run in the last 7 days: clearyvo/run-check with tool "all" refreshes them.' : '',
            ];
        }

        static function preview_run_check($input) {
            $t = sanitize_key((string) ($input['tool'] ?? ''));
            $jobs = WPSiteChecker_Family_Jobs::all();
            if ($t !== 'all' && !isset($jobs[$t])) return new WP_Error('cvf_no_check', 'No server-side check for this tool. Tools: ' . implode(', ', array_keys($jobs)) . '.');
            return 'Would start the check of ' . ($t === 'all' ? implode(', ', array_keys($jobs)) : $t) . '. A check reads the site and stores the results; it changes no content.';
        }

        static function ability_run_check($input) {
            $t = sanitize_key((string) ($input['tool'] ?? ''));
            return WPSiteChecker_Family_Jobs::start($t);
        }

        static function ability_check_status($input) {
            $t = sanitize_key((string) ($input['tool'] ?? 'all'));
            WPSiteChecker_Family_Jobs::pump(20);   // an "all" run moves on while someone asks (WP-Cron may not run)
            if ($t === '' || $t === 'all') {
                $out = [];
                foreach (array_keys(WPSiteChecker_Family_Jobs::all()) as $id) $out[$id] = WPSiteChecker_Family_Jobs::status($id);
                return ['checks' => $out ? $out : new stdClass()];
            }
            return WPSiteChecker_Family_Jobs::status($t);
        }

        static function ability_changes($input) {
            return WPSiteChecker_Family_Activity::latest(isset($input['limit']) ? (int) $input['limit'] : 20);
        }

        static function ability_undo($input) {
            $r = WPSiteChecker_Family_Activity::undo((string) ($input['id'] ?? ''));
            return is_wp_error($r) ? $r : ['undone' => true, 'id' => (string) $input['id']];
        }

        // ---- the Site health page ------------------------------------------------------------------------------

        static function handle_toggle() {
            if (!current_user_can('manage_options')) wp_die(esc_html__('You are not allowed to do this.', 'clearyvo-media-cleanup'), 403);
            check_admin_referer('wpsitechecker_ai_access');
            $m = isset($_POST['mode']) ? sanitize_key(wp_unslash($_POST['mode'])) : (empty($_POST['on']) ? 'off' : 'full');
            update_option(self::OPTION, $m === 'off' ? '0' : ($m === 'read' ? 'read' : '1'), false);
            wp_safe_redirect(WPSiteChecker_Family::admin_url('admin.php?page=' . WPSiteChecker_Family::hub('site')['slug']) . '#cvf-activity');
            exit;
        }

        /** "Recent changes" and "AI assistants" under the Site health results. */
        static function panel() {
            if (!current_user_can('manage_options')) return;
            WPSiteChecker_UI::panel_open(['title' => __('Recent changes', 'clearyvo-media-cleanup'), 'id' => 'cvf-activity', 'text' => __('What the Clearyvo tools changed on this site, by you, an AI assistant or a schedule. Undo puts it back.', 'clearyvo-media-cleanup')]);
            WPSiteChecker_Family_Activity::render(10);
            $line = '';
            if (!self::available()) {
                $line = __('AI assistants: needs WordPress 6.9 or newer (the Abilities API).', 'clearyvo-media-cleanup');
            } elseif (!self::enabled()) {
                $line = __('AI assistants: off. The Clearyvo tools are not offered to AI assistants.', 'clearyvo-media-cleanup');
            } elseif (self::mode() === 'read') {
                $line = __('AI assistants: read only. They can see every result, but cannot run checks or change anything.', 'clearyvo-media-cleanup');
            } elseif (!self::mcp_active()) {
                $line = __('AI assistants: ready. Install the official MCP Adapter plugin to let Claude, ChatGPT or Cursor use the Clearyvo tools (administrators only, with an application password).', 'clearyvo-media-cleanup');
            } else {
                $line = __('AI assistants: on. Claude, ChatGPT or Cursor can use the Clearyvo tools through the MCP Adapter, with an administrator\'s application password.', 'clearyvo-media-cleanup');
            }
            $h = '<p class="cvf-ai-line" style="margin-top:12px">' . esc_html($line);
            if (self::available() && !self::mcp_active() && self::enabled() && current_user_can('install_plugins')) {
                $h .= ' <a href="' . esc_url(admin_url('plugin-install.php?tab=search&s=' . rawurlencode('MCP Adapter'))) . '">' . esc_html__('Get MCP Adapter', 'clearyvo-media-cleanup') . '</a>';
            }
            $h .= '</p>';
            if (self::available()) {
                $modes = ['full' => __('Full access', 'clearyvo-media-cleanup'), 'read' => __('Read only', 'clearyvo-media-cleanup'), 'off' => __('Off', 'clearyvo-media-cleanup')];
                $h .= '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" class="cvf-ai-toggle"><input type="hidden" name="action" value="wpsitechecker_ai_access">'
                    . '<input type="hidden" name="_wpnonce" value="' . esc_attr(wp_create_nonce('wpsitechecker_ai_access')) . '">'
                    . '<label>' . esc_html__('AI access:', 'clearyvo-media-cleanup') . ' <select name="mode">';
                foreach ($modes as $k => $v) $h .= '<option value="' . esc_attr($k) . '"' . selected(self::mode(), $k, false) . '>' . esc_html($v) . '</option>';
                $h .= '</select></label> <button type="submit" class="button button-small">' . esc_html__('Save', 'clearyvo-media-cleanup') . '</button></form>';
            }
            WPSiteChecker_UI::html($h);
            WPSiteChecker_UI::panel_close();
        }
    }
}

if (!class_exists('WPSiteChecker_Family_Activity', false)) {
    /**
     * The activity log: the latest 300 changes made by the Clearyvo tools, each with what is needed to undo it.
     * A tool logs with log(); it undoes through the filter wpsitechecker_undo_<tool>.
     */
    final class WPSiteChecker_Family_Activity {

        const OPTION = 'wpsitechecker_activity';
        const KEEP   = 300;

        private static function all() {
            $a = get_option(self::OPTION, []);
            return is_array($a) ? $a : [];
        }

        /**
         * Records a change.
         *
         * @param string     $tool    Catalog id (spell, linkchecker, pagecache...).
         * @param string     $action  Short action key (fix, replace, cache-on...).
         * @param string     $summary One line for people: what changed, where.
         * @param array|null $undo    Data the tool needs to undo it (null = cannot be undone).
         * @return string Change id.
         */
        static function log($tool, $action, $summary, $undo = null) {
            $all = self::all();
            $id  = substr(md5(uniqid((string) $tool, true)), 0, 12);
            array_unshift($all, [
                'id'      => $id,
                't'       => time(),
                'user'    => get_current_user_id(),
                'via'     => WPSiteChecker_Family_Abilities::via(),
                'tool'    => sanitize_key($tool),
                'action'  => sanitize_key($action),
                'summary' => wp_strip_all_tags((string) $summary),
                'undo'    => is_array($undo) ? $undo : null,
                'undone'  => 0,
            ]);
            update_option(self::OPTION, array_slice($all, 0, self::KEEP), false);
            /** A change was logged. */
            do_action('wpsitechecker_activity_logged', $id, $tool, $action);
            return $id;
        }

        /**
         * Changes a post's content and logs it with a copy of the previous content (kept in post meta, the 5 latest per
         * post), so it can be undone while the content has not been edited since. kses is not re-run on the unchanged
         * rest of the stored content; a revision is stored as usual.
         *
         * @param string $tool    Catalog id.
         * @param int    $post_id Post ID.
         * @param string $content New content.
         * @param string $summary One line.
         * @param string $action  Action key.
         * @return string|WP_Error Change id.
         */
        static function change_post_content($tool, $post_id, $content, $summary, $action = 'edit') {
            return self::change_post($tool, $post_id, ['post_content' => (string) $content], $summary, $action);
        }

        /**
         * Changes fields of a post (post_title, post_excerpt, post_content) and logs it with a copy of the previous values
         * (post meta, the 5 latest per post), so it can be undone while those fields have not been edited since.
         *
         * @return string|WP_Error Change id.
         */
        static function change_post($tool, $post_id, array $fields, $summary, $action = 'edit') {
            $post = get_post((int) $post_id);
            if (!$post) return new WP_Error('cvf_no_post', 'No such post.');
            $old = []; $set = ['ID' => $post->ID];
            foreach (['post_title', 'post_excerpt', 'post_content'] as $f) {
                if (!array_key_exists($f, $fields) || (string) $post->$f === (string) $fields[$f]) continue;
                $old[$f] = (string) $post->$f;
                $set[$f] = (string) $fields[$f];
            }
            if (!$old) return new WP_Error('cvf_no_change', 'Nothing to change.');
            // Only the given fields change; the rest of the stored content must not be re-filtered (kses would strip
            // embeds etc. for users without unfiltered_html). A revision is stored as usual.
            $kses = has_filter('content_save_pre', 'wp_filter_post_kses');
            if ($kses) kses_remove_filters();
            $r = wp_update_post(wp_slash($set), true);
            if ($kses) kses_init_filters();
            if (is_wp_error($r)) return $r;
            clean_post_cache($post->ID);
            $now = [];
            foreach (array_keys($old) as $f) $now[$f] = md5((string) get_post_field($f, $post->ID, 'raw'));
            $key  = substr(md5(uniqid('c', true)), 0, 10);
            $keep = get_post_meta($post->ID, '_clearyvo_undo', true);
            $keep = is_array($keep) ? $keep : [];
            $keep[$key] = ['old' => $old, 'new' => $now];
            update_post_meta($post->ID, '_clearyvo_undo', array_slice($keep, -5, null, true));
            return self::log($tool, $action, $summary, ['type' => 'post_content', 'post' => $post->ID, 'key' => $key]);
        }

        /**
         * Changes a post meta value (null deletes) and logs it with the previous value.
         *
         * @return string Change id.
         */
        static function change_post_meta($tool, $post_id, $meta_key, $value, $summary, $action = 'edit') {
            $had  = metadata_exists('post', (int) $post_id, $meta_key);
            $prev = $had ? get_post_meta((int) $post_id, $meta_key, true) : null;
            if (null === $value) delete_post_meta((int) $post_id, $meta_key); else update_post_meta((int) $post_id, $meta_key, $value);
            return self::log($tool, $action, $summary, ['type' => 'post_meta', 'post' => (int) $post_id, 'meta' => (string) $meta_key, 'had' => $had, 'prev' => $prev]);
        }

        /**
         * Changes an option (null deletes) and logs it with the previous value.
         *
         * @return string Change id.
         */
        static function change_option($tool, $name, $value, $summary, $action = 'setting') {
            $sentinel = new stdClass();
            $prev     = get_option($name, $sentinel);
            $had      = $prev !== $sentinel;
            if (null === $value) delete_option($name); else update_option($name, $value);
            return self::log($tool, $action, $summary, ['type' => 'option', 'name' => (string) $name, 'had' => $had, 'prev' => $had ? $prev : null]);
        }

        /** Undo of the generic change types; anything else goes to the tool's filter. */
        private static function undo_generic(array $u) {
            switch ($u['type'] ?? '') {
                case 'post_content':
                    $keep = get_post_meta((int) $u['post'], '_clearyvo_undo', true);
                    if (!is_array($keep) || empty($keep[$u['key']])) return new WP_Error('cvf_undo_gone', __('The saved copy is no longer available (only the latest 5 changes per page are kept). Use the page revisions instead.', 'clearyvo-media-cleanup'));
                    $k   = $keep[$u['key']];
                    $old = is_array($k['old']) ? $k['old'] : ['post_content' => (string) $k['old']];
                    $new = is_array($k['new']) ? $k['new'] : ['post_content' => (string) $k['new']];
                    foreach ($new as $f => $h) {
                        if (md5((string) get_post_field($f, (int) $u['post'], 'raw')) !== $h) return new WP_Error('cvf_undo_edited', __('The page was edited after this change. Use the page revisions to go back.', 'clearyvo-media-cleanup'));
                    }
                    $kses = has_filter('content_save_pre', 'wp_filter_post_kses');
                    if ($kses) kses_remove_filters();
                    $r = wp_update_post(wp_slash(['ID' => (int) $u['post']] + $old), true);
                    if ($kses) kses_init_filters();
                    if (is_wp_error($r)) return $r;
                    clean_post_cache((int) $u['post']);
                    unset($keep[$u['key']]);
                    if ($keep) update_post_meta((int) $u['post'], '_clearyvo_undo', $keep); else delete_post_meta((int) $u['post'], '_clearyvo_undo');
                    return true;
                case 'post_meta':
                    if (!get_post((int) $u['post'])) return new WP_Error('cvf_no_post', 'The post no longer exists.');
                    if (empty($u['had'])) delete_post_meta((int) $u['post'], (string) $u['meta']); else update_post_meta((int) $u['post'], (string) $u['meta'], $u['prev']);
                    return true;
                case 'option':
                    if (empty($u['had'])) delete_option((string) $u['name']); else update_option((string) $u['name'], $u['prev']);
                    return true;
            }
            return null;
        }

        /**
         * Latest changes for people and AI assistants.
         *
         * @param int $limit Count.
         * @return array
         */
        static function latest($limit = 20) {
            $out = [];
            foreach (array_slice(self::all(), 0, max(1, min(100, (int) $limit))) as $e) {
                $u     = $e['user'] ? get_userdata((int) $e['user']) : null;
                $out[] = [
                    'id'       => (string) $e['id'],
                    'time'     => gmdate('c', (int) $e['t']),
                    'tool'     => (string) $e['tool'],
                    'by'       => (string) $e['via'] . ($u ? ' (' . $u->user_login . ')' : ''),
                    'change'   => (string) $e['summary'],
                    'undoable' => !empty($e['undo']) && empty($e['undone']),
                    'undone'   => !empty($e['undone']),
                ];
            }
            return $out;
        }

        /**
         * Undoes a change.
         *
         * @param string $id Change id.
         * @return true|WP_Error
         */
        static function undo($id) {
            $all = self::all();
            foreach ($all as $i => $e) {
                if ((string) $e['id'] !== (string) $id) continue;
                if (empty($e['undo'])) return new WP_Error('cvf_undo_none', __('This change cannot be undone here.', 'clearyvo-media-cleanup'));
                if (!empty($e['undone'])) return new WP_Error('cvf_undo_done', __('This change was already undone.', 'clearyvo-media-cleanup'));
                /**
                 * Undo a change of a tool: return true or a WP_Error.
                 *
                 * @param true|WP_Error $result Default: the tool does not run.
                 * @param array         $data   The undo data the tool logged.
                 * @param array         $entry  The log entry.
                 */
                $r = self::undo_generic((array) $e['undo']);
                if (null === $r) $r = apply_filters('wpsitechecker_undo_' . $e['tool'], new WP_Error('cvf_undo_tool', __('The tool that made this change is not active.', 'clearyvo-media-cleanup')), $e['undo'], $e);
                if (is_wp_error($r)) return $r;
                $all[$i]['undone'] = time();
                update_option(self::OPTION, $all, false);
                self::log($e['tool'], 'undo', sprintf(/* translators: %s: the change. */ __('Undone: %s', 'clearyvo-media-cleanup'), $e['summary']));
                return true;
            }
            return new WP_Error('cvf_undo_missing', __('No such change.', 'clearyvo-media-cleanup'));
        }

        /** Handler of the Undo button. */
        static function handle_undo() {
            if (!current_user_can('manage_options')) wp_die(esc_html__('You are not allowed to do this.', 'clearyvo-media-cleanup'), 403);
            check_admin_referer('wpsitechecker_undo');
            $id = isset($_POST['id']) ? sanitize_key(wp_unslash($_POST['id'])) : '';
            $r  = self::undo($id);
            set_transient('wpsitechecker_undo_' . get_current_user_id(), is_wp_error($r) ? $r->get_error_message() : __('Undone.', 'clearyvo-media-cleanup'), 60);
            wp_safe_redirect(wp_get_referer() ? wp_get_referer() : admin_url());
            exit;
        }

        /**
         * The list with Undo buttons (Site health page; a tool page can show its own with $tool).
         *
         * @param int    $limit Rows.
         * @param string $tool  Only this tool ('' = all).
         */
        static function render($limit = 10, $tool = '') {
            $msg = get_transient('wpsitechecker_undo_' . get_current_user_id());
            if ($msg) {
                delete_transient('wpsitechecker_undo_' . get_current_user_id());
                WPSiteChecker_UI::html('<p class="cvf-undo-msg"><strong>' . esc_html((string) $msg) . '</strong></p>');
            }
            $rows = array_values(array_filter(self::all(), function ($e) use ($tool) { return $tool === '' || $e['tool'] === $tool; }));
            if (!$rows) {
                WPSiteChecker_UI::html('<p class="description">' . esc_html__('No changes yet.', 'clearyvo-media-cleanup') . '</p>');
                return;
            }
            $cat = WPSiteChecker_Family::catalog();
            $by  = ['admin' => __('you', 'clearyvo-media-cleanup'), 'ai' => __('AI assistant', 'clearyvo-media-cleanup'), 'schedule' => __('schedule', 'clearyvo-media-cleanup')];
            $h   = '<table class="widefat striped cvf-activity"><thead><tr><th>' . esc_html__('When', 'clearyvo-media-cleanup') . '</th><th>' . esc_html__('Tool', 'clearyvo-media-cleanup') . '</th><th>' . esc_html__('Change', 'clearyvo-media-cleanup') . '</th><th>' . esc_html__('By', 'clearyvo-media-cleanup') . '</th><th></th></tr></thead><tbody>';
            foreach (array_slice($rows, 0, max(1, (int) $limit)) as $e) {
                $u   = $e['user'] ? get_userdata((int) $e['user']) : null;
                $who = ($by[$e['via']] ?? $e['via']) . ($u && $e['via'] !== 'admin' ? ' · ' . $u->display_name : ($u && $e['via'] === 'admin' && (int) $e['user'] !== get_current_user_id() ? ' · ' . $u->display_name : ''));
                $btn = '';
                if (!empty($e['undo']) && empty($e['undone'])) {
                    $btn = '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '"><input type="hidden" name="action" value="wpsitechecker_undo"><input type="hidden" name="id" value="' . esc_attr($e['id']) . '">' . '<input type="hidden" name="_wpnonce" value="' . esc_attr(wp_create_nonce('wpsitechecker_undo')) . '">' . '<button type="submit" class="button button-small">' . esc_html__('Undo', 'clearyvo-media-cleanup') . '</button></form>';
                } elseif (!empty($e['undone'])) {
                    $btn = '<span class="description">' . esc_html__('undone', 'clearyvo-media-cleanup') . '</span>';
                }
                $h .= '<tr><td>' . esc_html(sprintf(/* translators: %s: time. */ __('%s ago', 'clearyvo-media-cleanup'), human_time_diff((int) $e['t']))) . '</td><td>' . esc_html(isset($cat[$e['tool']]['name']) ? $cat[$e['tool']]['name'] : ('translate' === $e['tool'] ? 'Clearyvo Translate' : $e['tool'])) . '</td><td>' . esc_html($e['summary']) . '</td><td>' . esc_html($who) . '</td><td>' . $btn . '</td></tr>';
            }
            WPSiteChecker_UI::html($h . '</tbody></table>');
        }
    }
    add_action('admin_post_wpsitechecker_undo', ['WPSiteChecker_Family_Activity', 'handle_undo']);
}

if (!class_exists('WPSiteChecker_Family_Jobs', false)) {
    /**
     * Family 3.8.1: checks (scans) that run on the server, in slices, so AI assistants, schedules and the Site Inspector
     * app can start them. A tool registers its check through the filter wpsitechecker_scan_jobs:
     *
     *   $jobs['linkchecker'] = ['label' => 'Broken Links scan', 'start' => callable(): array|WP_Error,
     *                           'step' => callable(array $state): array|WP_Error];   // state: done, progress 0-100, message
     *
     * A started check runs for up to 15 seconds in the request that starts it, then on WP-Cron (single events) and on
     * every clearyvo/check-status call, until done. One check per tool at a time (a lock); "all" runs them one by one.
     */
    final class WPSiteChecker_Family_Jobs {

        const OPTION = 'wpsitechecker_jobs';
        const HOOK   = 'wpsitechecker_job_tick';

        static function init() {
            add_action(self::HOOK, [__CLASS__, 'tick'], 10, 2);
        }

        /** Registered checks: tool => [label, start, step]. */
        static function all() {
            $out = [];
            foreach ((array) apply_filters('wpsitechecker_scan_jobs', []) as $id => $j) {
                if (is_string($id) && is_array($j) && isset($j['start'], $j['step']) && is_callable($j['start']) && is_callable($j['step'])) $out[sanitize_key($id)] = $j;
            }
            return $out;
        }

        private static function data() {
            $d = get_option(self::OPTION, []);
            return is_array($d) ? $d : [];
        }

        private static function save_tool($tool, array $j) {
            $d = self::data();
            $d[$tool] = $j;
            update_option(self::OPTION, $d, false);
        }

        /**
         * Status of a check.
         *
         * @param string $tool Tool id.
         * @return array
         */
        static function status($tool) {
            $d = self::data();
            $j = $d[$tool] ?? [];
            // A running check moves on while someone asks about it (sites where WP-Cron rarely runs).
            if (($j['status'] ?? '') === 'running' && (int) ($j['touched'] ?? 0) < time() - 20) {
                self::slice($tool, 10);
                $d = self::data();
                $j = $d[$tool] ?? [];
            }
            $all = self::all();
            return [
                'tool'     => $tool,
                'label'    => isset($all[$tool]['label']) ? (string) $all[$tool]['label'] : $tool,
                'status'   => (string) ($j['status'] ?? 'never'),
                'progress' => (int) ($j['progress'] ?? 0),
                'message'  => (string) ($j['message'] ?? ''),
                'started'  => !empty($j['started']) ? gmdate('c', (int) $j['started']) : null,
                'finished' => (int) ($j['finished'] ?? 0),
                'finished_at' => !empty($j['finished']) ? gmdate('c', (int) $j['finished']) : null,
                'queue'    => array_values((array) ($d['_queue'] ?? [])),
            ];
        }

        /**
         * Starts a check ("all": every check, one after another).
         *
         * @param string $tool Tool id.
         * @return array|WP_Error
         */
        static function start($tool) {
            $all = self::all();
            if ($tool === 'all') {
                $ids = array_keys($all);
                if (!$ids) return new WP_Error('cvf_no_checks', 'No server-side checks are available.');
                $d = self::data();
                $d['_queue'] = array_slice($ids, 1);
                update_option(self::OPTION, $d, false);
                $r = self::start($ids[0]);
                if (is_wp_error($r)) return $r;
                self::pump(20);
                $st = [];
                foreach ($ids as $id) $st[$id] = (string) (self::data()[$id]['status'] ?? 'queued');
                return ['started' => $ids, 'status' => $st, 'note' => 'Checks still queued or running continue in the background; poll clearyvo/check-status.'];
            }
            if (!isset($all[$tool])) return new WP_Error('cvf_no_check', 'No server-side check for this tool. Tools: ' . implode(', ', array_keys($all)) . '.');
            $d = self::data();
            if (($d[$tool]['status'] ?? '') === 'running' && (int) ($d[$tool]['touched'] ?? 0) > time() - 120) return self::status($tool) + ['note' => 'Already running.'];
            if (!get_current_user_id() && !empty($d['_user']) && user_can((int) $d['_user'], 'manage_options')) wp_set_current_user((int) $d['_user']);
            if (get_current_user_id()) { $d['_user'] = get_current_user_id(); update_option(self::OPTION, $d, false); }
            try {
                $state = call_user_func($all[$tool]['start']);
            } catch (Throwable $e) {
                $state = new WP_Error('cvf_check_failed', $e->getMessage());
            }
            if (is_wp_error($state)) {
                self::save_tool($tool, ['status' => 'failed', 'message' => $state->get_error_message(), 'started' => time(), 'finished' => 0, 'touched' => time()]);
                return $state;
            }
            self::save_tool($tool, ['status' => 'running', 'state' => (array) $state, 'progress' => 0, 'message' => '', 'started' => time(), 'finished' => 0, 'touched' => 0, 'n' => 0, 'user' => get_current_user_id()]);
            self::slice($tool, 15);
            return self::status($tool);
        }

        /**
         * Runs steps of a check for up to $budget seconds; schedules the next slice when it is not done.
         *
         * @param string $tool   Tool id.
         * @param int    $budget Seconds.
         */
        static function slice($tool, $budget) {
            $all = self::all();
            if (!isset($all[$tool])) return;
            $lock = 'wpsitechecker_job_lock_' . $tool;
            if (get_transient($lock)) return;
            set_transient($lock, 1, 60);
            $d = self::data();
            $j = $d[$tool] ?? [];
            if (($j['status'] ?? '') !== 'running') { delete_transient($lock); return; }
            $end = microtime(true) + $budget;
            $state = (array) ($j['state'] ?? []);
            // WP-Cron runs without a user: the check runs with the rights of the administrator who started it.
            $restore = null;
            if (!get_current_user_id() && !empty($j['user']) && user_can((int) $j['user'], 'manage_options')) { $restore = 0; wp_set_current_user((int) $j['user']); }
            try {
                do {
                    $state = call_user_func($all[$tool]['step'], $state);
                    if (is_wp_error($state)) break;
                    $state = (array) $state;
                } while (empty($state['done']) && microtime(true) < $end);
            } catch (Throwable $e) {
                $state = new WP_Error('cvf_check_failed', $e->getMessage());
            }
            if (null !== $restore) wp_set_current_user(0);
            $j['touched'] = time();
            if (is_wp_error($state)) {
                $j['status'] = 'failed';
                $j['message'] = $state->get_error_message();
                unset($j['state']);
            } elseif (!empty($state['done'])) {
                $j['status'] = 'done';
                $j['progress'] = 100;
                $j['message'] = (string) ($state['message'] ?? '');
                $j['finished'] = time();
                unset($j['state']);
            } else {
                $j['state'] = $state;
                $j['progress'] = max(0, min(99, (int) ($state['progress'] ?? 0)));
                $j['message'] = (string) ($state['message'] ?? '');
            }
            self::save_tool($tool, $j);
            delete_transient($lock);
            if ($j['status'] === 'running') {
                $n = (int) ($j['n'] ?? 0) + 1;
                $d = self::data(); $d[$tool]['n'] = $n; update_option(self::OPTION, $d, false);
                wp_schedule_single_event(time() + 5, self::HOOK, [$tool, $n]);   // the counter keeps each event unique
            } else {
                self::next_in_queue();
            }
        }

        /**
         * Moves an "all" run on for up to $budget seconds: the running check, then the next ones in the queue.
         *
         * @param int $budget Seconds.
         */
        static function pump($budget) {
            $end = time() + $budget;
            for ($k = 0; $k < 30 && time() < $end; $k++) {
                $d = self::data();
                $running = '';
                foreach ($d as $id => $j) if ($id !== '_queue' && $id !== '_user' && is_array($j) && ($j['status'] ?? '') === 'running') { $running = (string) $id; break; }
                if ($running !== '') {
                    if ((int) ($d[$running]['touched'] ?? 0) > time() - 3 && $k === 0) return;   // another request is on it
                    self::slice($running, max(3, $end - time()));
                    continue;
                }
                $q = array_values((array) ($d['_queue'] ?? []));
                if (!$q) return;
                $next = array_shift($q);
                $d['_queue'] = $q;
                update_option(self::OPTION, $d, false);
                self::start($next);
            }
        }

        /** The next check of an "all" run starts on WP-Cron (or on the next check-status call). */
        private static function next_in_queue() {
            $d = self::data();
            if (empty($d['_queue'])) return;
            wp_schedule_single_event(time() + 2, self::HOOK, ['_pump', time()]);
        }

        /**
         * WP-Cron slice.
         *
         * @param string $tool Tool id (or _start:<id> for the next one in an "all" run).
         * @param int    $n    Counter.
         */
        static function tick($tool, $n = 0) {
            if ($tool === '_pump') {
                $d = self::data();
                if (!get_current_user_id() && !empty($d['_user']) && user_can((int) $d['_user'], 'manage_options')) wp_set_current_user((int) $d['_user']);
                self::pump(25);
                return;
            }
            self::slice(sanitize_key((string) $tool), 20);
        }

        /**
         * Calls an admin-ajax handler of a tool from PHP (a check started by an AI assistant or a schedule): sets the POST
         * fields and a valid nonce, catches the JSON answer of wp_send_json_*() instead of ending the request.
         *
         * @param callable $handler      Handler.
         * @param array    $post         POST fields.
         * @param string   $nonce_action Nonce action.
         * @param string   $nonce_field  Nonce field.
         * @return array|WP_Error The data of a success answer.
         */
        static function call_ajax(callable $handler, array $post = [], $nonce_action = '', $nonce_field = 'nonce') {
            $saved_post = $_POST; $saved_req = $_REQUEST;   // phpcs:ignore WordPress.Security.NonceVerification -- restored below.
            if ($nonce_action !== '') $post[$nonce_field] = wp_create_nonce($nonce_action);
            $_POST = array_merge($_POST, wp_slash($post));
            $_REQUEST = array_merge($_REQUEST, wp_slash($post));
            $ajax = function () { return true; };
            $die  = function () { return [__CLASS__, 'die_handler']; };
            add_filter('wp_doing_ajax', $ajax, 999);
            add_filter('wp_die_ajax_handler', $die, 999);
            $level = ob_get_level();
            ob_start();
            $ret = null; $err = null;
            try {
                $ret = call_user_func($handler);
            } catch (WPSiteChecker_Family_Ajax_End $e) {
                // the handler answered and ended
            } catch (Throwable $e) {
                $err = $e->getMessage();
            }
            $out = '';
            while (ob_get_level() > $level) $out = ob_get_clean() . $out;
            remove_filter('wp_doing_ajax', $ajax, 999);
            remove_filter('wp_die_ajax_handler', $die, 999);
            $_POST = $saved_post; $_REQUEST = $saved_req;
            if ($err !== null) return new WP_Error('cvf_ajax', $err);
            if (is_wp_error($ret)) return $ret;
            $j = json_decode(trim($out), true);
            if (is_array($j) && array_key_exists('success', $j)) {
                if ($j['success']) return is_array($j['data'] ?? null) ? $j['data'] : [];
                $m = is_array($j['data'] ?? null) ? (string) ($j['data']['message'] ?? 'Failed.') : (is_string($j['data'] ?? null) ? $j['data'] : 'Failed.');
                return new WP_Error('cvf_ajax', $m);
            }
            if (is_array($ret)) return $ret;
            if (trim($out) === '-1' || trim($out) === '0') return new WP_Error('cvf_ajax', 'Not allowed (nonce or permission).');
            return [];
        }

        /** wp_die() while a handler runs through call_ajax(): ends the handler only. */
        static function die_handler() {
            throw new WPSiteChecker_Family_Ajax_End();
        }

        /**
         * A check that follows the cursor protocol of the Toolkit modules (an AJAX handler that returns continue / cursor /
         * progress / message): ready-made start and step for wpsitechecker_scan_jobs.
         *
         * @param string   $label   Label.
         * @param callable $handler The ajax_scan method.
         * @param string   $nonce   Nonce action.
         * @return array
         */
        static function cursor_job($label, callable $handler, $nonce = 'cvsc_module') {
            return [
                'label' => $label,
                'start' => function () { return ['cursor' => null, 'progress' => 0]; },
                'step'  => function ($st) use ($handler, $nonce) {
                    $post = isset($st['cursor']) && null !== $st['cursor'] ? ['cursor' => (int) $st['cursor']] : [];
                    $r = self::call_ajax($handler, $post, $nonce);
                    if (is_wp_error($r)) return $r;
                    if (!empty($r['continue'])) return ['cursor' => (int) ($r['cursor'] ?? 0), 'progress' => (int) ($r['progress'] ?? 0), 'message' => wp_strip_all_tags((string) ($r['message'] ?? '')), 'done' => false];
                    return ['done' => true, 'message' => wp_strip_all_tags((string) ($r['message'] ?? 'Check finished.'))];
                },
            ];
        }

        /**
         * Loads a page of this site as an anonymous visitor would.
         *
         * @param string $url Address.
         * @return array [status, final url, html]
         */
        static function fetch($url) {
            $r = wp_remote_get($url, ['timeout' => 20, 'redirection' => 5, 'sslverify' => apply_filters('https_local_ssl_verify', false), 'user-agent' => 'Clearyvo/' . WPSiteChecker_Family::VERSION . ' (site check)', 'limit_response_size' => 3 * MB_IN_BYTES]);
            if (is_wp_error($r)) return [0, '', ''];
            $code = (int) wp_remote_retrieve_response_code($r);
            return [$code, '', (string) wp_remote_retrieve_body($r)];
        }

        /**
         * Helper for tools whose check is a list of items done a batch at a time: state = [items, i, ...].
         *
         * @param array    $state State with 'items' and 'i'.
         * @param int      $batch Items per step.
         * @param callable $each  Called with each item.
         * @return array
         */
        static function walk(array $state, $batch, callable $each) {
            $items = (array) ($state['items'] ?? []);
            $i = (int) ($state['i'] ?? 0);
            $n = count($items);
            for ($k = 0; $k < $batch && $i < $n; $k++, $i++) call_user_func($each, $items[$i]);
            $state['i'] = $i;
            $state['progress'] = $n ? (int) floor($i * 100 / $n) : 100;
            $state['done'] = $i >= $n;
            return $state;
        }
    }
}

if (!class_exists('WPSiteChecker_Family_Carried', false)) {
    /**
     * Family 3.8.1: a separate checker plugin that is now part of a bigger Clearyvo plugin (Indexing Checker in
     * Clearyvo SEO, Cron Checker in SSL & Server Health…) and both are active: one notice on the Plugins screen and the
     * Clearyvo page offers to deactivate the separate ones. Settings and results are shared, nothing is lost.
     */
    final class WPSiteChecker_Family_Carried {

        const ACTION = 'wpsitechecker_carried_off';

        static function init() {
            add_action('admin_notices', [__CLASS__, 'notice']);
            add_action('admin_post_' . self::ACTION, [__CLASS__, 'handle']);
        }

        /**
         * Active separate plugins whose checker an active bigger plugin includes: plugin file => [name, carrier name].
         *
         * @return array
         */
        static function found() {
            if (!function_exists('get_plugins')) require_once ABSPATH . 'wp-admin/includes/plugin.php';
            $active = [];
            foreach ((array) get_option('active_plugins', []) as $f) if (is_string($f)) $active[dirname($f)] = $f;
            $plugins = get_plugins();
            $out = [];
            foreach (WPSiteChecker_Family::catalog() as $id => $c) {
                if (empty($c['carrier']) || empty($c['alt'][0])) continue;
                $old = (string) $c['alt'][0];
                $car = (string) $c['carrier'];
                if (!isset($active[$old]) || !isset($active[$car]) || $old === $car) continue;
                $file = $active[$old];
                $out[$file] = [isset($plugins[$file]['Name']) ? preg_replace('/\s+[–-].*$/u', '', (string) $plugins[$file]['Name']) : $old, (string) ($c['plugin'] ?? $car)];
            }
            return $out;
        }

        static function notice() {
            if (!current_user_can('activate_plugins')) return;
            $screen = function_exists('get_current_screen') ? get_current_screen() : null;
            $page = isset($_GET['page']) ? sanitize_key(wp_unslash($_GET['page'])) : '';   // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display only.
            if (!($screen && $screen->id === 'plugins') && $page !== WPSiteChecker_Family::SLUG) return;
            $f = self::found();
            if (!$f) return;
            $by = [];
            foreach ($f as $x) $by[$x[1]][] = $x[0];
            $parts = [];
            foreach ($by as $car => $names) $parts[] = sprintf(/* translators: 1: plugin names, 2: plugin name */ __('%1$s now part of %2$s', 'clearyvo-media-cleanup'), implode(', ', $names), $car);
            echo '<div class="notice notice-info"><p><strong>' . esc_html__('Clearyvo: these plugins are now included in a bigger one.', 'clearyvo-media-cleanup') . '</strong> '
                . esc_html(implode('; ', $parts)) . '. ' . esc_html__('Settings and results are shared, so the separate plugins can be deactivated and deleted.', 'clearyvo-media-cleanup') . '</p>'
                . '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '"><input type="hidden" name="action" value="' . esc_attr(self::ACTION) . '">' . '<input type="hidden" name="_wpnonce" value="' . esc_attr(wp_create_nonce(self::ACTION)) . '">'
                . '<p><button type="submit" class="button button-primary">' . esc_html(sprintf(/* translators: %d: number */ _n('Deactivate %d plugin', 'Deactivate %d plugins', count($f), 'clearyvo-media-cleanup'), count($f))) . '</button></p></form></div>';
        }

        static function handle() {
            if (!current_user_can('activate_plugins')) wp_die(esc_html__('You are not allowed to do this.', 'clearyvo-media-cleanup'), 403);
            check_admin_referer(self::ACTION);
            $files = array_keys(self::found());
            if ($files) {
                deactivate_plugins($files);
                if (class_exists('WPSiteChecker_Family_Activity', false)) WPSiteChecker_Family_Activity::log('sitechecker', 'deactivate', 'Deactivated plugins now included elsewhere: ' . implode(', ', array_map('dirname', $files)));
            }
            wp_safe_redirect(self_admin_url('plugins.php?deactivate-multi=true'));
            exit;
        }
    }
}

if (!class_exists('WPSiteChecker_Family_Ajax_End', false)) {
    /** Thrown by wp_die() while a tool's AJAX handler runs through WPSiteChecker_Family_Jobs::call_ajax(). */
    class WPSiteChecker_Family_Ajax_End extends Exception {}
}

if (!class_exists('WPSiteChecker_Family_Page', false)) {
    /**
     * Family 3.8.1: reads a page's HTML on the server the way the tools' browser scans do (Clearyvo SEO's audit, Broken
     * Links), so the same checks can run without a browser (AI assistants, schedules, the Site Inspector app).
     */
    final class WPSiteChecker_Family_Page {

        /** @var DOMXPath */
        private $x;
        /** @var DOMDocument */
        private $doc;
        private $base;

        private function __construct($html, $base) {
            $this->doc = new DOMDocument();
            $prev = libxml_use_internal_errors(true);
            $this->doc->loadHTML('<?xml encoding="UTF-8">' . $html, LIBXML_NOERROR | LIBXML_NOWARNING | LIBXML_NONET);
            libxml_clear_errors();
            libxml_use_internal_errors($prev);
            $this->x = new DOMXPath($this->doc);
            $this->base = $base;
            $b = $this->x->query('//base[@href]')->item(0);
            if ($b) $this->base = self::abs($b->getAttribute('href'), $base);
        }

        /** Absolute address of $u on page $base ('' when not http/https). */
        static function abs($u, $base) {
            $u = trim(html_entity_decode((string) $u, ENT_QUOTES, 'UTF-8'));
            if ($u === '' || preg_match('#^(mailto:|tel:|sms:|javascript:|data:|\#|about:|blob:)#i', $u)) return '';
            if (preg_match('#^https?://#i', $u)) $abs = $u;
            elseif (strpos($u, '//') === 0) $abs = (wp_parse_url($base, PHP_URL_SCHEME) ?: 'https') . ':' . $u;
            else {
                $p = wp_parse_url($base);
                if (empty($p['host'])) return '';
                $root = $p['scheme'] . '://' . $p['host'] . (isset($p['port']) ? ':' . $p['port'] : '');
                if ($u[0] === '/') $abs = $root . $u;
                elseif ($u[0] === '?') $abs = $root . ($p['path'] ?? '/') . $u;
                else {
                    $dir = preg_replace('#/[^/]*$#', '/', $p['path'] ?? '/');
                    $abs = $root . $dir . $u;
                }
            }
            $abs = preg_replace('/#.*$/', '', $abs);
            // /a/./b and /a/../b
            $parts = wp_parse_url($abs);
            if (!empty($parts['path']) && preg_match('#/\.\.?(/|$)#', $parts['path'])) {
                $out = [];
                foreach (explode('/', $parts['path']) as $seg) { if ($seg === '..') array_pop($out); elseif ($seg !== '.') $out[] = $seg; }
                $abs = str_replace($parts['path'], implode('/', $out), $abs);
            }
            return preg_match('#^https?://#i', $abs) ? $abs : '';
        }

        private static function text($n) {
            return $n ? trim(preg_replace('/\s+/u', ' ', (string) $n->textContent)) : '';
        }

        /**
         * Region of a node: content, header or footer (a header/footer inside an article or main is content).
         *
         * @param DOMNode $n      Node.
         * @param bool    $navhdr nav counts as header (Broken Links).
         * @return string
         */
        private function region($n, $navhdr = false) {
            $hdr = null; $ftr = null;
            for ($p = $n; $p && $p instanceof DOMElement; $p = $p->parentNode) {
                $tag = strtolower($p->tagName);
                $role = strtolower($p->getAttribute('role'));
                $id = $p->getAttribute('id');
                $cls = ' ' . $p->getAttribute('class') . ' ';
                $el = $p->getAttribute('data-elementor-type');
                if (in_array($tag, ['article', 'main'], true) || $role === 'main' || preg_match('/ (entry-content|entry-header|entry-footer) /', $cls)) return 'content';
                if ($hdr === null && ($tag === 'header' || $role === 'banner' || $id === 'masthead' || strpos($cls, ' site-header ') !== false || $el === 'header' || ($navhdr && $tag === 'nav'))) $hdr = 'header';
                if ($ftr === null && ($tag === 'footer' || $role === 'contentinfo' || $id === 'colophon' || strpos($cls, ' site-footer ') !== false || $el === 'footer')) $ftr = 'footer';
            }
            return $hdr ? $hdr : ($ftr ? $ftr : 'content');
        }

        private function strip() {
            foreach (['//*[@id="wpadminbar"]', '//script[not(@type="application/ld+json")]', '//style', '//noscript', '//template'] as $q) {
                foreach (iterator_to_array($this->x->query($q)) as $n) $n->parentNode->removeChild($n);
            }
        }

        /**
         * What Clearyvo SEO's audit reads from a page (the same keys as its browser scan).
         *
         * @param string $html    HTML.
         * @param string $base    Page address.
         * @param string $uploads Uploads base URL.
         * @return array
         */
        static function seo($html, $base, $uploads = '') {
            $p = new self($html, $base);
            $ld = [];
            foreach ($p->x->query('//script[@type="application/ld+json"]') as $sc) $ld[] = $sc->textContent;
            foreach (iterator_to_array($p->x->query('//script')) as $n) $n->parentNode->removeChild($n);
            $p->strip();
            $meta = function ($q) use ($p) { $m = $p->x->query($q)->item(0); return $m ? ($m->getAttribute('content') ?: $m->getAttribute('href')) : ''; };
            $d = ['title' => self::text($p->x->query('//title')->item(0)), 'desc' => $meta('//meta[@name="description"]'), 'canonical' => $meta('//link[@rel="canonical"]'),
                'robots' => $meta('//meta[@name="robots"]'), 'h' => [], 'links' => [], 'schema' => [], 'imgs' => [0, 0, 0], 'alts' => [], 'firstP' => '', 'words' => 0];
            foreach ($p->x->query('//h1|//h2|//h3|//h4|//h5|//h6') as $h) $d['h'][] = [(int) substr($h->tagName, 1), self::text($h), $p->region($h)];
            $main = $p->x->query('//main|//*[@role="main"]|//*[@id="main"]|//*[@id="content"]|//*[contains(concat(" ",normalize-space(@class)," ")," site-content ")]|//article')->item(0);
            $body = $p->x->query('//body')->item(0);
            foreach ($p->x->query('.//p', $main ? $main : $body) as $para) {
                $t = self::text($para);
                if ($p->region($para) === 'content' && (function_exists('mb_strlen') ? mb_strlen($t) : strlen($t)) >= 30) { $d['firstP'] = function_exists('mb_substr') ? mb_substr($t, 0, 800) : substr($t, 0, 800); break; }
            }
            if ($body) {
                $clone = $body->cloneNode(true);
                $cx = new DOMXPath($p->doc);
                foreach (iterator_to_array($cx->query('.//header|.//footer|.//nav|.//*[@role="banner"]|.//*[@role="contentinfo"]|.//*[@id="masthead"]|.//*[@id="colophon"]', $clone)) as $n) $n->parentNode->removeChild($n);
                $d['words'] = count(preg_split('/\s+/u', self::text($clone), -1, PREG_SPLIT_NO_EMPTY));
            }
            $up = $uploads !== '' ? preg_replace('#^https?://#', '', untrailingslashit($uploads)) . '/' : '';
            foreach ($p->x->query('//img') as $img) {
                if ($p->region($img) !== 'content') continue;
                $src = self::abs($img->getAttribute('data-src') ?: $img->getAttribute('src'), $p->base);
                if ($src === '') continue;
                if (!preg_match('/(?:^|\s)wp-image-\d+/', $img->getAttribute('class')) && !($up !== '' && strpos(preg_replace('#^https?://#', '', $src), $up) === 0)) continue;
                $d['imgs'][0]++;
                if (!$img->hasAttribute('alt')) $d['imgs'][1]++;
                elseif (trim($img->getAttribute('alt')) === '') $d['imgs'][2]++;
                else $d['alts'][] = $img->getAttribute('alt');
            }
            $seen = [];
            foreach ($p->x->query('//a[@href]') as $a) {
                $u = self::abs($a->getAttribute('href'), $p->base);
                if ($u === '') continue;
                $r = $p->region($a);
                if (isset($seen[$u . '|' . $r])) continue;
                $seen[$u . '|' . $r] = 1;
                $t = self::text($a) ?: $a->getAttribute('aria-label');
                $d['links'][] = [$u, function_exists('mb_substr') ? mb_substr($t, 0, 120) : substr($t, 0, 120), $r];
            }
            $types = [];
            $add = function ($o) use (&$add, &$types) {
                if (!is_array($o)) return;
                if (array_keys($o) === range(0, count($o) - 1)) { foreach ($o as $x) $add($x); return; }
                foreach ((array) ($o['@type'] ?? []) as $t) if (is_string($t)) $types[$t] = 1;
                if (isset($o['@graph'])) $add($o['@graph']);
            };
            foreach ($ld as $j) $add(json_decode($j, true));
            $d['schema'] = array_keys($types);
            return $d;
        }

        /**
         * Links and images of a page as Broken Links's browser scan reads them: [url, label, region, kind].
         *
         * @param string $html HTML.
         * @param string $base Page address.
         * @return array
         */
        static function links($html, $base) {
            $p = new self($html, $base);
            $p->strip();
            foreach (iterator_to_array($p->x->query('//script')) as $n) $n->parentNode->removeChild($n);
            $out = []; $seen = [];
            $add = function ($raw, $label, $reg, $kind) use (&$out, &$seen, $p) {
                $u = self::abs($raw, $p->base);
                if ($u === '') return;
                $key = $u . '|' . $reg . '|' . $kind;
                if (isset($seen[$key])) return;
                $seen[$key] = 1;
                $out[] = [$u, function_exists('mb_substr') ? mb_substr((string) $label, 0, 180) : substr((string) $label, 0, 180), $reg, $kind];
            };
            foreach ($p->x->query('//a[@href]') as $a) {
                $img = $p->x->query('.//img[@alt]', $a)->item(0);
                $add($a->getAttribute('href'), self::text($a) ?: ($a->getAttribute('aria-label') ?: ($a->getAttribute('title') ?: ($img ? $img->getAttribute('alt') : ''))), $p->region($a, true), 'link');
            }
            foreach ($p->x->query('//img') as $img) {
                $src = $img->getAttribute('data-src') ?: ($img->getAttribute('data-lazy-src') ?: $img->getAttribute('src'));
                if ($src && stripos($src, 'data:') !== 0) $add($src, $img->getAttribute('alt'), $p->region($img, true), 'image');
            }
            return $out;
        }
    }
}
