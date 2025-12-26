<?php
namespace ASVM;

if (!defined('ABSPATH')) { exit; }

final class Utils {

    const OPT_SETTINGS = 'asvm_settings';
    const OPT_LAST_RUN = 'asvm_last_run_time';
    const OPT_DEBUG_LOG = 'asvm_debug_log';

    public static function get_settings() : array {
        $defaults = [
            // --- OpenRouter ---
            'openrouter_api_key' => '',
            'openrouter_model'   => 'openai/gpt-4o-mini',
            'openrouter_site'    => home_url(),
            'openrouter_app'     => 'AI Social Video Maker',
            'post_language'      => 'en',
            'enable_debug_logs'  => false,

            // --- Scheduler (cronless) ---
            'schedule_minutes'   => 60,
            'max_posts_per_run'  => 1,
            'filter_mode'        => 'all', // all, category, tag
            'filter_terms'       => '',
            'filter_post_age'    => '24h', // 24h, 48h, 7d, 30d, all
            'share_on_publish'   => false,

            // --- Creatomate ---
            'creatomate_api_key' => '',
            'creatomate_template_id' => '',
            // JSON mapping: Creatomate element -> value template (placeholders)
            // Available placeholders:
            // {{headline}}, {{subhead}}, {{location}}, {{date}}, {{ticker}},
            // {{voiceover_url}}, {{video1_url}}, {{video2_url}}, {{video3_url}}, {{image1_url}}, {{post_url}}
            'creatomate_mapping_json' => "{\n  \"Headline.text\": \"{{headline}}\",\n  \"Subhead.text\": \"{{subhead}}\",\n  \"Location.text\": \"{{location}}\",\n  \"Date.text\": \"{{date}}\",\n  \"Ticker.text\": \"{{ticker}}\",\n  \"Video1.source\": \"{{video1_url}}\",\n  \"Video2.source\": \"{{video2_url}}\",\n  \"Video3.source\": \"{{video3_url}}\",\n  \"CoverImage.source\": \"{{image1_url}}\",\n  \"Voiceover.source\": \"{{voiceover_url}}\"\n}",

            // --- Media generation (bring your own endpoints) ---
            // The plugin can call YOUR endpoints (Cloud Run/Functions) that wrap Veo/Nano Banana.
            // Each endpoint should accept POST JSON: {prompt, options} and return JSON: {ok:true, url:"https://..."}
            'media_mode' => 'endpoints', // endpoints | none
            'veo_endpoint' => '',
            'nano_endpoint' => '',
            'endpoint_auth_header' => '', // Optional, e.g. "Authorization: Bearer XXX"
            'generate_videos' => true,
            'generate_images' => true,

            // --- Webhook (optional) ---
            'webhook_secret' => wp_generate_password(24, false, false),
        ];

        $saved = get_option(self::OPT_SETTINGS, []);
        if (!is_array($saved)) $saved = [];
        $merged = array_merge($defaults, $saved);
        return self::validate_settings($merged);
    }

    public static function update_settings(array $new_settings) : bool {
        $current = self::get_settings();
        $merged = array_merge($current, $new_settings);
        $validated = self::validate_settings($merged);
        return update_option(self::OPT_SETTINGS, $validated, false);
    }

    public static function validate_settings(array $settings) : array {
        $settings['schedule_minutes'] = max(5, min(1440, (int)($settings['schedule_minutes'] ?? 60)));
        $settings['max_posts_per_run'] = max(1, min(20, (int)($settings['max_posts_per_run'] ?? 1)));

        $valid_modes = ['all', 'category', 'tag'];
        if (!in_array($settings['filter_mode'] ?? 'all', $valid_modes, true)) {
            $settings['filter_mode'] = 'all';
        }

        $valid_age = ['24h','48h','7d','30d','all'];
        if (!in_array($settings['filter_post_age'] ?? '24h', $valid_age, true)) {
            $settings['filter_post_age'] = '24h';
        }

        $settings['share_on_publish'] = !empty($settings['share_on_publish']);
        $settings['enable_debug_logs'] = !empty($settings['enable_debug_logs']);
        $settings['generate_videos'] = !empty($settings['generate_videos']);
        $settings['generate_images'] = !empty($settings['generate_images']);

        $valid_media = ['endpoints','none'];
        if (!in_array($settings['media_mode'] ?? 'endpoints', $valid_media, true)) {
            $settings['media_mode'] = 'endpoints';
        }

        // Trim strings
        foreach ([
            'openrouter_api_key','openrouter_model','openrouter_site','openrouter_app',
            'creatomate_api_key','creatomate_template_id','filter_terms',
            'veo_endpoint','nano_endpoint','endpoint_auth_header','creatomate_mapping_json','webhook_secret'
        ] as $k) {
            if (isset($settings[$k]) && is_string($settings[$k])) {
                $settings[$k] = trim($settings[$k]);
            }
        }

        return $settings;
    }

    public static function clean_text(string $html, int $max_chars = 5000) : string {
        $html = strip_shortcodes($html);
        $text = wp_strip_all_tags($html, true);
        $text = preg_replace('/\s+/', ' ', $text);
        $text = trim($text);

        if (function_exists('mb_substr')) {
            if (mb_strlen($text) > $max_chars) $text = mb_substr($text, 0, $max_chars) . '…';
        } else {
            if (strlen($text) > $max_chars) $text = substr($text, 0, $max_chars) . '…';
        }
        return $text;
    }

    public static function format_time_ago($timestamp) : string {
        if (empty($timestamp)) return 'Never';
        $diff = time() - (int)$timestamp;
        if ($diff < 60) return $diff . ' seconds ago';
        if ($diff < 3600) { $m = floor($diff/60); return $m . ' minute' . ($m!=1?'s':'') . ' ago'; }
        if ($diff < 86400) { $h = floor($diff/3600); return $h . ' hour' . ($h!=1?'s':'') . ' ago'; }
        return date_i18n('M j, Y g:i a', (int)$timestamp);
    }

    public static function is_configured() : array {
        $s = self::get_settings();
        $issues = [];

        if (empty($s['openrouter_api_key'])) $issues[] = 'OpenRouter API key missing';
        if (empty($s['creatomate_api_key'])) $issues[] = 'Creatomate API key missing';
        if (empty($s['creatomate_template_id'])) $issues[] = 'Creatomate template ID missing';

        if (($s['media_mode'] ?? 'endpoints') === 'endpoints') {
            if (!empty($s['generate_videos']) && empty($s['veo_endpoint'])) $issues[] = 'Veo endpoint missing (or disable video generation)';
            if (!empty($s['generate_images']) && empty($s['nano_endpoint'])) $issues[] = 'Nano Banana endpoint missing (or disable image generation)';
        }

        return [
            'configured' => empty($issues),
            'issues' => $issues,
        ];
    }

    public static function log(string $message, string $level = 'info') : void {
        $s = self::get_settings();
        if (empty($s['enable_debug_logs']) && $level !== 'error') return;

        $timestamp = current_time('mysql');
        $entry = "[{$timestamp}] [{$level}] {$message}\n";

        $log = get_option(self::OPT_DEBUG_LOG, '');
        $lines = explode("\n", (string)$log);
        $lines[] = trim($entry);
        $lines = array_slice($lines, -200);
        update_option(self::OPT_DEBUG_LOG, implode("\n", $lines), false);

        if ($level === 'error' && defined('WP_DEBUG') && WP_DEBUG) {
            error_log("ASVM: {$message}");
        }
    }

    public static function clear_log() : void {
        delete_option(self::OPT_DEBUG_LOG);
    }

    public static function show_admin_notice($message, $type = 'info') : void {
        $class = 'notice notice-' . $type;
        echo '<div class="' . esc_attr($class) . '"><p>' . wp_kses_post($message) . '</p></div>';
    }

    public static function parse_mapping_json(string $json) : array {
        $json = trim($json);
        if ($json === '') return [];
        $data = json_decode($json, true);
        if (!is_array($data)) return [];
        // Only keep string values
        $out = [];
        foreach ($data as $k => $v) {
            if (is_string($k) && is_string($v)) $out[$k] = $v;
        }
        return $out;
    }

    public static function render_template_string(string $tpl, array $vars) : string {
        return preg_replace_callback('/\{\{\s*([a-zA-Z0-9_]+)\s*\}\}/', function($m) use ($vars) {
            $key = $m[1];
            return isset($vars[$key]) ? (string)$vars[$key] : '';
        }, $tpl);
    }

    public static function get_date_query_for_age(string $age) : ?array {
        if ($age === 'all') return null;
        $now = current_time('timestamp');
        switch ($age) {
            case '24h': $after = $now - DAY_IN_SECONDS; break;
            case '48h': $after = $now - 2*DAY_IN_SECONDS; break;
            case '7d':  $after = $now - 7*DAY_IN_SECONDS; break;
            case '30d': $after = $now - 30*DAY_IN_SECONDS; break;
            default: return null;
        }
        return [
            'after' => date('Y-m-d H:i:s', $after),
            'inclusive' => true,
        ];
    }
}
