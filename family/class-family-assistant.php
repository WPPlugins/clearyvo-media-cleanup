<?php
/**
 * Clearyvo family 3.8.1: "Ask Clearyvo" – an AI assistant on the Site health page, without the MCP Adapter.
 *
 * Off until an administrator activates it. Then the questions, the conversation and the results of the Clearyvo
 * tools the assistant reads go to the Clearyvo Assistant service (assistant.clearyvo.com), which forwards them to
 * Anthropic's Claude API and returns the answer. The assistant works through the same abilities as other AI
 * assistants (WordPress 6.9 Abilities API), on this site and with the administrator's rights: what only reads runs at
 * once; a change is shown first (dry run) and runs only when the administrator clicks Allow. Changes are logged under
 * Recent changes with Undo. The AI access mode (Full / Read only / Off) applies here too.
 *
 * Free: 30 questions a month per site; with an active Clearyvo Pro licence 300 (counted by the service).
 *
 * @package Clearyvo_Family
 */
if (!defined('ABSPATH')) exit;

if (!class_exists('WPSiteChecker_Family_Assistant', false)) {
    final class WPSiteChecker_Family_Assistant {

        const OPTION    = 'wpsitechecker_assistant';
        const CHALLENGE = 'wpsitechecker_assistant_challenge';
        const AJAX      = 'wpsitechecker_assistant';
        const MAX_STEPS = 8;

        static function init() {
            add_action('init', [__CLASS__, 'verify'], 1);
            if (!is_admin()) return;
            // Family 3.8.5: a question bar at the top of Site health and an "Ask" button with a side panel on every
            // other Clearyvo page (it was a panel under all the reports).
            add_action('wpsitechecker_dashboard_notices', [__CLASS__, 'bar'], 5);
            add_action('admin_footer', [__CLASS__, 'launcher']);
            add_action('admin_post_wpsitechecker_assistant_on', [__CLASS__, 'handle_on']);
            add_action('admin_post_wpsitechecker_assistant_off', [__CLASS__, 'handle_off']);
            add_action('wp_ajax_' . self::AJAX, [__CLASS__, 'ajax']);
        }

        /** Service address (filter wpsitechecker_assistant_api, e.g. for a test worker). */
        static function api() {
            return untrailingslashit((string) apply_filters('wpsitechecker_assistant_api', 'https://assistant.clearyvo.com'));
        }

        static function state() {
            $s = get_option(self::OPTION, []);
            return is_array($s) ? $s + ['key' => '', 'plan' => 'free', 'used' => 0, 'quota' => 0] : ['key' => '', 'plan' => 'free', 'used' => 0, 'quota' => 0];
        }

        static function active() {
            return self::state()['key'] !== '';
        }

        /** The service checks that it talks to this site: the home page answers ?clearyvo_assistant_verify=1 with the challenge. */
        static function verify() {
            if (!isset($_GET['clearyvo_assistant_verify'])) return;   // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- public, read-only verification ping.
            $c = get_transient(self::CHALLENGE);
            if (!is_string($c) || $c === '') return;
            nocache_headers();
            header('Content-Type: text/plain; charset=utf-8');
            echo esc_html($c);
            exit;
        }

        /** The Clearyvo Pro licence key, when Clearyvo Pro is active with a licence (more questions). */
        private static function pro_key() {
            if (!class_exists('CVPRO_Licence', false) || !CVPRO_Licence::active()) return '';
            $l = CVPRO_Licence::licence();
            return is_array($l) ? (string) ($l['key'] ?? '') : '';
        }

        /**
         * A request to the service.
         *
         * @return array|WP_Error
         */
        private static function request($method, $path, array $data = [], $auth = true) {
            $args = ['method' => $method, 'timeout' => 60, 'headers' => ['Content-Type' => 'application/json', 'Accept' => 'application/json']];
            if ($auth) $args['headers']['Authorization'] = 'Bearer ' . self::state()['key'];
            if ($method !== 'GET') $args['body'] = wp_json_encode($data);
            $r = wp_remote_request(self::api() . $path, $args);
            if (is_wp_error($r)) return new WP_Error('cvf_assistant', __('The Clearyvo Assistant service cannot be reached right now.', 'clearyvo-media-cleanup'));
            $code = (int) wp_remote_retrieve_response_code($r);
            $d = json_decode((string) wp_remote_retrieve_body($r), true);
            if ($code >= 400 || !is_array($d)) return new WP_Error('cvf_assistant', is_array($d) && !empty($d['error']) ? (string) $d['error'] : sprintf(
                /* translators: %d: HTTP status code. */
                __('The Clearyvo Assistant service answered HTTP %d.', 'clearyvo-media-cleanup'), $code), ['status' => $code]);
            return $d;
        }

        private static function save_usage(array $d) {
            $s = self::state();
            foreach (['plan', 'used', 'quota'] as $k) if (isset($d[$k])) $s[$k] = is_numeric($d[$k]) ? (int) $d[$k] : sanitize_key((string) $d[$k]);
            update_option(self::OPTION, $s, false);
        }

        static function handle_on() {
            if (!current_user_can('manage_options')) wp_die(esc_html__('You are not allowed to do this.', 'clearyvo-media-cleanup'), 403);
            check_admin_referer('wpsitechecker_assistant_on');
            $challenge = wp_generate_password(40, false, false);
            set_transient(self::CHALLENGE, $challenge, 10 * MINUTE_IN_SECONDS);
            $d = self::request('POST', '/v1/register', ['site_url' => home_url('/'), 'challenge' => $challenge, 'plugin_version' => WPSiteChecker_Family::VERSION], false);
            delete_transient(self::CHALLENGE);
            if (is_wp_error($d)) {
                set_transient('wpsitechecker_assistant_msg_' . get_current_user_id(), $d->get_error_message(), 120);
            } elseif (!empty($d['site_key'])) {
                update_option(self::OPTION, ['key' => sanitize_text_field((string) $d['site_key'])], false);
                self::save_usage($d);
                $pro = self::pro_key();
                if ($pro !== '') {
                    $l = self::request('POST', '/v1/licence', ['licence_key' => $pro]);
                    if (!is_wp_error($l)) self::save_usage($l);
                }
            }
            self::back();
        }

        /** Back to the page the administrator came from (Site health or a checker), else Site health. */
        private static function back() {
            $to = wp_get_referer();
            wp_safe_redirect($to ? $to : WPSiteChecker_Family::admin_url('admin.php?page=' . WPSiteChecker_Family::SLUG));
            exit;
        }

        static function handle_off() {
            if (!current_user_can('manage_options')) wp_die(esc_html__('You are not allowed to do this.', 'clearyvo-media-cleanup'), 403);
            check_admin_referer('wpsitechecker_assistant_off');
            if (self::active()) self::request('POST', '/v1/disconnect');
            delete_option(self::OPTION);
            self::back();
        }

        /**
         * The site's Clearyvo abilities as tools: name clearyvo/x → clearyvo-x. Only those offered to AI assistants now
         * (the AI access mode decides).
         *
         * @return array [tools, map name => ability]
         */
        private static function tools() {
            $tools = []; $map = [];
            if (!function_exists('wp_get_abilities')) return [$tools, $map];
            foreach (wp_get_abilities() as $ab) {
                if (!is_object($ab) || !method_exists($ab, 'get_name')) continue;
                $n = $ab->get_name();
                if (strpos($n, 'clearyvo/') !== 0) continue;
                $meta = method_exists($ab, 'get_meta') ? (array) $ab->get_meta() : [];
                if (isset($meta['show_in_rest']) && !$meta['show_in_rest']) continue;   // AI access off or read only
                $schema = method_exists($ab, 'get_input_schema') ? $ab->get_input_schema() : [];
                $schema = is_array($schema) && ($schema['type'] ?? '') === 'object' ? $schema : ['type' => 'object', 'properties' => new stdClass()];
                unset($schema['default']);
                if (isset($schema['properties']) && is_array($schema['properties'])) {
                    unset($schema['properties']['dry_run']);   // the chat shows the preview itself
                    if (!$schema['properties']) $schema['properties'] = new stdClass();
                } else {
                    $schema['properties'] = new stdClass();
                }
                $tname = str_replace('/', '-', $n);
                $map[$tname] = $n;
                $tools[] = ['name' => $tname, 'description' => mb_substr((string) $ab->get_label() . '. ' . (string) $ab->get_description(), 0, 1400), 'input_schema' => $schema];
            }
            return [$tools, $map];
        }

        /** A text value of the conversation: plain text, at most 20,000 characters. */
        private static function clean_text($v) {
            return is_scalar($v) ? substr(sanitize_textarea_field((string) $v), 0, 20000) : '';
        }

        /** Tool input: strings sanitized, numbers and booleans kept, anything else dropped (the ability then validates it against its input schema). */
        private static function clean_input($v, $depth = 0) {
            if (is_array($v)) {
                if ($depth > 5) return [];
                $out = [];
                foreach (array_slice($v, 0, 200, true) as $k => $x) {
                    $c = self::clean_input($x, $depth + 1);
                    if ($c !== null) $out[is_int($k) ? $k : sanitize_key((string) $k)] = $c;
                }
                return $out;
            }
            if (is_bool($v) || is_int($v) || is_float($v)) return $v;
            if (is_string($v)) return sanitize_textarea_field($v);
            return null;
        }

        /**
         * The conversation sent by the browser, rebuilt from known fields only: role user|assistant; content a text or a
         * list of text, tool_use (id, name, input) and tool_result (tool_use_id, content, is_error) blocks. At most 60
         * messages. Anything else is dropped.
         *
         * @param mixed $in Decoded JSON.
         * @return array
         */
        private static function sanitize_messages($in) {
            if (!is_array($in)) return [];
            $out = [];
            foreach (array_slice(array_values($in), -60) as $m) {
                if (!is_array($m) || !in_array($m['role'] ?? '', ['user', 'assistant'], true)) continue;
                $c = $m['content'] ?? '';
                if (!is_array($c)) {
                    $out[] = ['role' => $m['role'], 'content' => self::clean_text($c)];
                    continue;
                }
                $blocks = [];
                foreach ($c as $b) {
                    $t = is_array($b) ? (string) ($b['type'] ?? '') : '';
                    if ($t === 'text') {
                        $blocks[] = ['type' => 'text', 'text' => self::clean_text($b['text'] ?? '')];
                    } elseif ($t === 'tool_use') {
                        $blocks[] = ['type' => 'tool_use', 'id' => preg_replace('/[^A-Za-z0-9_-]/', '', (string) ($b['id'] ?? '')), 'name' => preg_replace('/[^A-Za-z0-9_-]/', '', (string) ($b['name'] ?? '')), 'input' => self::clean_input(is_array($b['input'] ?? null) ? $b['input'] : [])];
                    } elseif ($t === 'tool_result') {
                        $blocks[] = ['type' => 'tool_result', 'tool_use_id' => preg_replace('/[^A-Za-z0-9_-]/', '', (string) ($b['tool_use_id'] ?? '')), 'content' => self::clean_text($b['content'] ?? '')] + (!empty($b['is_error']) ? ['is_error' => true] : []);
                    }
                }
                $out[] = ['role' => $m['role'], 'content' => $blocks];
            }
            return $out;
        }

        /** Result of a tool for the model (shortened). */
        private static function result_text($r) {
            if (is_wp_error($r)) return 'Error: ' . $r->get_error_message();
            $j = (string) wp_json_encode($r);
            return strlen($j) > 15000 ? substr($j, 0, 15000) . ' …(cut: ask for a smaller list with limit/offset)' : $j;
        }

        /** The chat: one AJAX request runs model steps and read-only tools until an answer, a change to approve, or the step limit. */
        static function ajax() {
            check_ajax_referer(self::AJAX, 'nonce');
            if (!current_user_can('manage_options')) wp_send_json_error(['message' => __('You are not allowed to do this.', 'clearyvo-media-cleanup')], 403);
            if (!self::active()) wp_send_json_error(['message' => __('Ask Clearyvo is not activated.', 'clearyvo-media-cleanup')]);
            // 3.8.7: the conversation is decoded, then rebuilt field by field (sanitize_messages); nothing else of it is used.
            $raw      = isset($_POST['messages']) ? (string) wp_unslash($_POST['messages']) : '[]';   // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- JSON text: every field is sanitized after decoding, in sanitize_messages().
            $messages = self::sanitize_messages(json_decode($raw, true));
            $decision = isset($_POST['decision']) ? sanitize_key(wp_unslash($_POST['decision'])) : '';
            if (!is_array($messages) || !$messages) wp_send_json_error(['message' => 'Empty conversation.']);
            list($tools, $map) = self::tools();
            if (function_exists('set_time_limit')) @set_time_limit(120);   // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, Squiz.PHP.DiscouragedFunctions.Discouraged -- several model steps.
            $mode = class_exists('WPSiteChecker_Family_Abilities', false) && method_exists('WPSiteChecker_Family_Abilities', 'mode') ? WPSiteChecker_Family_Abilities::mode() : 'full';
            for ($step = 0; $step < self::MAX_STEPS; $step++) {
                $last = end($messages);
                // The model asked for tools: run the read-only ones, ask before a change.
                if (is_array($last) && $last['role'] === 'assistant' && is_array($last['content'])) {
                    $uses = array_values(array_filter($last['content'], function ($b) { return is_array($b) && ($b['type'] ?? '') === 'tool_use'; }));
                    if (!$uses) break;
                    // Changes wait for the administrator: all changes of this step are shown together (dry run).
                    if ($decision !== 'allow' && $decision !== 'deny') {
                        $items = [];
                        foreach ($uses as $u) {
                            $name = (string) ($u['name'] ?? '');
                            if (!isset($map[$name]) || WPSiteChecker_Family_Abilities::is_readonly($map[$name])) continue;
                            $ab = wp_get_ability($map[$name]);
                            $in = is_array($u['input'] ?? null) ? $u['input'] : [];
                            $pv = $ab ? $ab->execute(array_merge($in, ['dry_run' => true])) : null;
                            $items[] = ['tool' => $map[$name], 'label' => $ab ? (string) $ab->get_label() : $name, 'input' => $in, 'preview' => is_wp_error($pv) ? $pv->get_error_message() : $pv];
                        }
                        if ($items) wp_send_json_success(['messages' => $messages, 'pending' => $items, 'usage' => self::state()]);
                    }
                    $results = [];
                    foreach ($uses as $u) {
                        $name = (string) ($u['name'] ?? '');
                        $input = is_array($u['input'] ?? null) ? $u['input'] : [];
                        $ability = isset($map[$name]) && function_exists('wp_get_ability') ? wp_get_ability($map[$name]) : null;
                        if (!$ability) { $results[] = ['type' => 'tool_result', 'tool_use_id' => (string) $u['id'], 'content' => 'Error: this tool is not available on this site.', 'is_error' => true]; continue; }
                        $ro = WPSiteChecker_Family_Abilities::is_readonly($map[$name]);
                        if (!$ro && $decision === 'deny') {
                            $results[] = ['type' => 'tool_result', 'tool_use_id' => (string) $u['id'], 'content' => 'The administrator declined this change. Do not try it again; ask what they want instead.'];
                            continue;
                        }
                        $r = $ability->execute($input ? $input : null);
                        $results[] = ['type' => 'tool_result', 'tool_use_id' => (string) $u['id'], 'content' => self::result_text($r)] + (is_wp_error($r) ? ['is_error' => true] : []);
                    }
                    $decision = '';   // one decision answers one pending change
                    $messages[] = ['role' => 'user', 'content' => $results];
                }
                $d = self::request('POST', '/v1/chat', ['messages' => $messages, 'tools' => $tools, 'language' => get_user_locale(), 'mode' => $mode, 'licence_key' => self::pro_key()]);
                if (is_wp_error($d)) wp_send_json_error(['message' => $d->get_error_message(), 'messages' => $messages]);
                self::save_usage($d);
                $messages[] = ['role' => 'assistant', 'content' => is_array($d['content'] ?? null) ? $d['content'] : []];
                if (($d['stop_reason'] ?? '') !== 'tool_use') break;
            }
            wp_send_json_success(['messages' => $messages, 'usage' => self::state()]);
        }

        /** The panel on the Site health page. */
        /** Can the assistant run here (administrator, WordPress 6.9+ with the Abilities API)? */
        private static function usable() {
            return current_user_can('manage_options') && function_exists('wp_get_abilities');
        }

        /** Is this one of the Clearyvo admin pages (any hub)? */
        private static function family_page() {
            $page = isset($_GET['page']) ? sanitize_key(wp_unslash($_GET['page'])) : '';   // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display only.
            if ($page === '') return false;
            if (class_exists('WPSiteChecker_Family_Menu', false) && WPSiteChecker_Family_Menu::has_page($page)) return true;
            /**
             * 3.8.8: admin pages of Clearyvo plugins built without this framework (Clearyvo Translate) that show Ask
             * Clearyvo too, while a Clearyvo plugin with the framework is active.
             *
             * @param string[] $pages Page slugs (?page=).
             */
            return in_array($page, array_map('sanitize_key', (array) apply_filters('wpsitechecker_assistant_pages', [])), true);
        }

        /** The chat (or, when it is off, the switch to turn it on). $where: bar | drawer. */
        private static function chat_html($where) {
            $msg = get_transient('wpsitechecker_assistant_msg_' . get_current_user_id());
            $h = '';
            if ($msg) { delete_transient('wpsitechecker_assistant_msg_' . get_current_user_id()); $h .= '<p class="cvf-ask-err"><strong>' . esc_html((string) $msg) . '</strong></p>'; }
            if (!self::active()) {
                return $h . '<p class="cvf-ask-intro">' . esc_html__('Ask about your site in your own words: what to fix first, why a page is slow, which links are broken. The assistant reads the results of your Clearyvo tools, runs checks and, when you allow it, makes the fixes.', 'clearyvo-media-cleanup') . '</p>'
                    . '<p class="cvf-ask-small">' . esc_html__('Free: 30 questions a month for this site (300 with Clearyvo Pro). When you turn it on, your questions, the conversation and the results of the Clearyvo tools the assistant reads are sent to the Clearyvo Assistant service, which uses Anthropic\'s Claude to answer; the site address is sent once to connect. No visitor data is sent.', 'clearyvo-media-cleanup')
                    . ' <a href="https://clearyvo.com/privacy-policy/" target="_blank" rel="noopener">' . esc_html__('Privacy', 'clearyvo-media-cleanup') . '</a> · <a href="https://clearyvo.com/terms/" target="_blank" rel="noopener">' . esc_html__('Terms', 'clearyvo-media-cleanup') . '</a></p>'
                    . '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '"><input type="hidden" name="action" value="wpsitechecker_assistant_on"><input type="hidden" name="_wpnonce" value="' . esc_attr(wp_create_nonce('wpsitechecker_assistant_on')) . '">'
                    . '<button type="submit" class="button button-primary">' . esc_html__('Turn on Ask Clearyvo', 'clearyvo-media-cleanup') . '</button></form>';
            }
            $s = self::state();
            $sugg = [__('What should I fix first?', 'clearyvo-media-cleanup'), __('Why is my site slow?', 'clearyvo-media-cleanup'), __('Which links are broken?', 'clearyvo-media-cleanup')];
            $chips = '';
            foreach ($sugg as $t) $chips .= '<button type="button" class="cvf-ask-chip" data-q="' . esc_attr($t) . '">' . esc_html($t) . '</button>';
            return $h . '<div class="cvf-chat cvf-chat-' . esc_attr($where) . '" data-nonce="' . esc_attr(wp_create_nonce(self::AJAX)) . '" data-ajax="' . esc_url(admin_url('admin-ajax.php')) . '">'
                . '<div class="cvf-chat-log" aria-live="polite"></div>'
                . '<div class="cvf-chat-pending" hidden></div>'
                . '<form class="cvf-chat-form"><label class="screen-reader-text" for="cvf-chat-q-' . esc_attr($where) . '">' . esc_html__('Your question', 'clearyvo-media-cleanup') . '</label>'
                . '<div class="cvf-ask-row"><textarea id="cvf-chat-q-' . esc_attr($where) . '" rows="1" placeholder="' . esc_attr__('Ask Clearyvo, for example: What should I fix first?', 'clearyvo-media-cleanup') . '"></textarea>'
                . '<button type="submit" class="button button-primary cvf-ask-go">' . esc_html__('Ask', 'clearyvo-media-cleanup') . '</button></div>'
                . '<div class="cvf-ask-chips">' . $chips . '</div>'
                . '<p class="cvf-ask-foot"><span class="cvf-chat-usage">' . esc_html(sprintf(/* translators: 1: used, 2: quota */ __('%1$d of %2$d questions used this month', 'clearyvo-media-cleanup'), (int) $s['used'], (int) $s['quota'])) . '</span>'
                . ' · <button type="button" class="button-link cvf-chat-new">' . esc_html__('New conversation', 'clearyvo-media-cleanup') . '</button>'
                . ' · <button type="button" class="button-link cvf-chat-off">' . esc_html__('Turn off', 'clearyvo-media-cleanup') . '</button></p></form></div>'
                . '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" class="cvf-ask-offform" hidden><input type="hidden" name="action" value="wpsitechecker_assistant_off"><input type="hidden" name="_wpnonce" value="' . esc_attr(wp_create_nonce('wpsitechecker_assistant_off')) . '"></form>';
        }

        /** The question bar at the top of Site health. */
        static function bar() {
            if (!self::usable()) return;
            WPSiteChecker_UI::html('<section id="cvf-assistant" class="cvf-ask-bar"><h2 class="cvf-ask-title"><span class="cvf-ask-spark" aria-hidden="true">✦</span> ' . esc_html__('Ask Clearyvo', 'clearyvo-media-cleanup') . '</h2>' . self::chat_html('bar') . '</section>');
            self::assets();
        }

        /** The "Ask" button and its side panel on the other Clearyvo pages. */
        static function launcher() {
            if (!self::usable() || !self::family_page()) return;
            $page = isset($_GET['page']) ? sanitize_key(wp_unslash($_GET['page'])) : '';   // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display only.
            if ($page === WPSiteChecker_Family::SLUG) return;   // Site health has the bar
            echo '<button type="button" class="cvf-ask-fab" aria-controls="cvf-ask-drawer" aria-expanded="false"><span aria-hidden="true">✦</span> ' . esc_html__('Ask Clearyvo', 'clearyvo-media-cleanup') . '</button>'
                . '<aside id="cvf-ask-drawer" class="cvf-ask-drawer" hidden aria-label="' . esc_attr__('Ask Clearyvo', 'clearyvo-media-cleanup') . '"><div class="cvf-ask-dhead"><strong><span class="cvf-ask-spark" aria-hidden="true">✦</span> ' . esc_html__('Ask Clearyvo', 'clearyvo-media-cleanup') . '</strong>'
                . '<button type="button" class="cvf-ask-close" aria-label="' . esc_attr__('Close', 'clearyvo-media-cleanup') . '">×</button></div><div class="cvf-ask-dbody">';
            WPSiteChecker_UI::html(self::chat_html('drawer'));
            echo '</div></aside>';
            self::assets(true);
        }

        /** Script and styles (inline, once). */
        private static function assets($footer = false) {
            static $done = false;
            if ($done) return;
            $done = true;
            $css = self::css();
            $js = self::js();
            if ($footer) {   // admin_footer: the queue has been printed already
                echo '<style id="wpsitechecker-assistant-css">' . wp_strip_all_tags($css) . '</style>';   // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed CSS.
                wp_print_inline_script_tag($js);
                return;
            }
            wp_register_script('wpsitechecker-assistant', false, [], WPSiteChecker_Family::VERSION, true);
            wp_enqueue_script('wpsitechecker-assistant');
            wp_add_inline_script('wpsitechecker-assistant', $js);
            wp_register_style('wpsitechecker-assistant', false, [], WPSiteChecker_Family::VERSION);
            wp_enqueue_style('wpsitechecker-assistant');
            wp_add_inline_style('wpsitechecker-assistant', $css);
        }

        private static function css() {
            return '.cvf-ask-bar{background:#fff;border:1px solid #d5c6f7;border-radius:12px;padding:16px 20px;margin:12px 0 18px;box-shadow:0 1px 2px rgba(69,34,143,.06)}'
                . '.cvf-ask-title{display:flex;align-items:center;gap:8px;margin:0 0 10px;font-size:16px}.cvf-ask-spark{color:#8d5cf0}'
                . '.cvf-ask-row{display:flex;gap:8px;align-items:flex-start}.cvf-ask-row textarea{flex:1;min-height:40px;resize:vertical;border-radius:8px;padding:8px 12px;font-size:14px}.cvf-ask-go{min-height:40px}'
                . '.cvf-ask-chips{display:flex;flex-wrap:wrap;gap:6px;margin:8px 0 0}.cvf-ask-chip{border:1px solid #d5c6f7;background:#f6f1ff;color:#45228f;border-radius:14px;padding:3px 11px;font-size:12.5px;cursor:pointer}.cvf-ask-chip:hover{background:#ece2ff}'
                . '.cvf-ask-foot{margin:8px 0 0;color:#646970;font-size:12px}.cvf-ask-intro{margin:0 0 6px}.cvf-ask-small{color:#646970;font-size:12.5px;margin:0 0 10px}.cvf-ask-err{color:#b32d2e}'
                . '.cvf-chat-log{max-height:440px;overflow:auto;margin:0 0 10px}.cvf-chat-log:empty{display:none}.cvf-chat-log .m{padding:8px 12px;border-radius:8px;margin:6px 0;white-space:pre-wrap;line-height:1.5}.cvf-chat-log .u{background:#eef4ff;margin-left:15%}.cvf-chat-log .a{background:#f6f7f7}.cvf-chat-log .t{color:#646970;font-size:12px}'
                . '.cvf-chat-pending{border:1px solid #dba617;background:#fcf9e8;padding:10px 12px;border-radius:8px;margin:8px 0}.cvf-chat-pending pre{max-height:220px;overflow:auto;white-space:pre-wrap;font-size:12px}'
                . '.cvf-ask-fab{position:fixed;right:24px;bottom:24px;z-index:9990;display:inline-flex;align-items:center;gap:6px;border:0;border-radius:22px;padding:10px 18px;background:linear-gradient(135deg,#45228f,#8d5cf0);color:#fff;font-size:14px;font-weight:600;cursor:pointer;box-shadow:0 4px 14px rgba(69,34,143,.35)}.cvf-ask-fab:hover{filter:brightness(1.08)}'
                . '.cvf-ask-drawer{position:fixed;top:32px;right:0;bottom:0;z-index:9991;width:440px;max-width:100vw;background:#fff;border-left:1px solid #dcdcde;box-shadow:-6px 0 24px rgba(0,0,0,.12);display:flex;flex-direction:column}.cvf-ask-drawer[hidden]{display:none}'
                . '.cvf-ask-dhead{display:flex;justify-content:space-between;align-items:center;padding:12px 16px;border-bottom:1px solid #f0f0f1;font-size:15px}.cvf-ask-close{border:0;background:none;font-size:22px;line-height:1;cursor:pointer;color:#50575e}'
                . '.cvf-ask-dbody{padding:12px 16px;overflow:auto;flex:1}.cvf-chat-drawer .cvf-chat-log{max-height:none}.cvf-chat-drawer .cvf-ask-row textarea{min-height:64px}'
                . '@media (max-width:782px){.cvf-ask-drawer{top:46px}.cvf-ask-fab{right:12px;bottom:12px}}';
        }

        /** The chat script (no framework): every .cvf-chat on the page shares one conversation (sessionStorage). */
        private static function js() {
            $t = [
                'thinking' => __('Working…', 'clearyvo-media-cleanup'),
                'approve'  => __('The assistant wants to make this change:', 'clearyvo-media-cleanup'),
                'allow'    => __('Allow', 'clearyvo-media-cleanup'),
                'deny'     => __('Do not allow', 'clearyvo-media-cleanup'),
                /* translators: 1: questions used, 2: monthly limit. */
                'used'     => __('%1$d of %2$d questions used this month', 'clearyvo-media-cleanup'),
                'tool'     => __('Used:', 'clearyvo-media-cleanup'),
                'error'    => __('Error:', 'clearyvo-media-cleanup'),
                'off'      => __('Turn off Ask Clearyvo on this site? The conversation is closed; you can turn it on again any time.', 'clearyvo-media-cleanup'),
            ];
            return '(function(){var T=' . wp_json_encode($t) . ';'
                // the side panel of the other pages
                . 'var fab=document.querySelector(".cvf-ask-fab"),dr=document.getElementById("cvf-ask-drawer");'
                . 'function openD(on){if(!dr)return;dr.hidden=!on;fab.setAttribute("aria-expanded",on?"true":"false");fab.style.display=on?"none":"";try{sessionStorage.setItem("cvfAskOpen",on?"1":"")}catch(e){}if(on){var t=dr.querySelector("textarea");if(t)t.focus();var l=dr.querySelector(".cvf-chat-log");if(l)l.scrollTop=l.scrollHeight}}'
                . 'if(fab&&dr){fab.addEventListener("click",function(){openD(true)});dr.querySelector(".cvf-ask-close").addEventListener("click",function(){openD(false)});document.addEventListener("keydown",function(e){if(e.key==="Escape"&&!dr.hidden)openD(false)});try{if(sessionStorage.getItem("cvfAskOpen"))openD(true)}catch(e){}}'
                . 'document.querySelectorAll(".cvf-chat").forEach(function(box){'
                . 'var log=box.querySelector(".cvf-chat-log"),pend=box.querySelector(".cvf-chat-pending"),form=box.querySelector(".cvf-chat-form"),q=box.querySelector("textarea"),usage=box.querySelector(".cvf-chat-usage");'
                . 'function load(){try{return JSON.parse(sessionStorage.getItem("cvfChat")||"[]")}catch(e){return[]}}var msgs=load();'
                . 'function save(){try{sessionStorage.setItem("cvfChat",JSON.stringify(msgs))}catch(e){}}'
                . 'function add(cls,text){var d=document.createElement("div");d.className="m "+cls;d.textContent=text;log.appendChild(d);log.scrollTop=log.scrollHeight;return d}'
                . 'function render(){log.innerHTML="";msgs.forEach(function(m){if(typeof m.content==="string"){add(m.role==="user"?"u":"a",m.content);return}m.content.forEach(function(b){if(b.type==="text"&&b.text)add(m.role==="user"?"u":"a",b.text);if(b.type==="tool_use")add("t",T.tool+" "+b.name.replace(/^clearyvo-/,""))})})}'
                . 'function busy(on){form.querySelectorAll("button").forEach(function(b){b.disabled=on});q.disabled=on}'
                . 'function send(decision){busy(true);var w=add("t",T.thinking);var fd=new FormData();fd.append("action","' . self::AJAX . '");fd.append("nonce",box.dataset.nonce);fd.append("messages",JSON.stringify(msgs));if(decision)fd.append("decision",decision);'
                . 'fetch(box.dataset.ajax,{method:"POST",credentials:"same-origin",body:fd}).then(function(r){return r.json()}).then(function(j){w.remove();var d=j.data||{};if(d.messages){msgs=d.messages;save();render()}'
                . 'if(!j.success){add("t",T.error+" "+(d.message||"?"));busy(false);return}'
                . 'if(d.usage&&usage)usage.textContent=T.used.replace("%1$d",d.usage.used).replace("%2$d",d.usage.quota);'
                . 'if(d.pending){pend.hidden=false;pend.innerHTML="";d.pending.forEach(function(it){var p=document.createElement("p");p.textContent=T.approve+" "+it.label;pend.appendChild(p);var pre=document.createElement("pre");pre.textContent=JSON.stringify(it.preview,null,2);pend.appendChild(pre)});'
                . 'var a=document.createElement("button");a.type="button";a.className="button button-primary";a.textContent=T.allow;a.onclick=function(){pend.hidden=true;send("allow")};var n=document.createElement("button");n.type="button";n.className="button";n.style.marginLeft="6px";n.textContent=T.deny;n.onclick=function(){pend.hidden=true;send("deny")};pend.appendChild(a);pend.appendChild(n);return}'
                . 'busy(false)}).catch(function(e){w.remove();add("t",T.error+" "+e.message);busy(false)})}'
                . 'function ask(v){v=(v||"").trim();if(!v)return;msgs=load();msgs.push({role:"user",content:v});q.value="";save();render();send("")}'
                . 'form.addEventListener("submit",function(e){e.preventDefault();ask(q.value)});'
                . 'q.addEventListener("keydown",function(e){if(e.key==="Enter"&&!e.shiftKey){e.preventDefault();ask(q.value)}});'
                . 'box.querySelectorAll(".cvf-ask-chip").forEach(function(c){c.addEventListener("click",function(){ask(c.dataset.q)})});'
                . 'box.querySelector(".cvf-chat-new").addEventListener("click",function(){msgs=[];save();render();pend.hidden=true;q.focus()});'
                . 'var off=box.querySelector(".cvf-chat-off");if(off)off.addEventListener("click",function(){if(window.confirm(T.off)){var f=box.parentNode.querySelector(".cvf-ask-offform");if(f)f.submit()}});'
                . 'render()})})();';
        }
    }
}
