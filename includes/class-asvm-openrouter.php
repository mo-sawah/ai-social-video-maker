<?php
namespace ASVM;

if (!defined('ABSPATH')) { exit; }

final class OpenRouter {

    const ENDPOINT = 'https://openrouter.ai/api/v1/chat/completions';

    public function make_plan(array $post_data) : array {
        $s = Utils::get_settings();
        if (empty($s['openrouter_api_key'])) {
            return ['ok' => false, 'error' => 'OpenRouter API key missing'];
        }

        $lang = $s['post_language'] ?? 'en';

        $system = "You are a senior newsroom producer. Create a short-form vertical news video plan for TikTok/Reels.
Return ONLY valid JSON (no markdown).";

        $user = "ARTICLE INPUT:
Title: {$post_data['title']}
URL: {$post_data['url']}
Content: {$post_data['content']}

TASK:
Create a JSON object with keys:
headline (max 70 chars),
subhead (max 110 chars),
location (short, may be empty),
date (e.g. \"DEC 23\" or \"\" if unknown),
ticker (short repeating style),
voiceover_script (80-120 words),
veo_prompts (array of 3 prompts for 9:16 realistic documentary b-roll; no logos/watermarks/UI),
image_prompts (array of 1 prompt for a 9:16 cover still; no logos).
Language for text fields: {$lang}

Keep prompts safe and generic; do not mention brand names or copyrighted logos.";

        $payload = [
            'model' => $s['openrouter_model'] ?? 'openai/gpt-4o-mini',
            'messages' => [
                ['role' => 'system', 'content' => $system],
                ['role' => 'user', 'content' => $user],
            ],
            'temperature' => 0.6,
            'max_tokens' => 900,
        ];

        $headers = [
            'Content-Type' => 'application/json',
            'Authorization' => 'Bearer ' . $s['openrouter_api_key'],
        ];
        if (!empty($s['openrouter_site'])) $headers['HTTP-Referer'] = $s['openrouter_site'];
        if (!empty($s['openrouter_app'])) $headers['X-Title'] = $s['openrouter_app'];

        $resp = wp_remote_post(self::ENDPOINT, [
            'headers' => $headers,
            'body' => wp_json_encode($payload),
            'timeout' => 60,
        ]);

        if (is_wp_error($resp)) return ['ok' => false, 'error' => $resp->get_error_message()];

        $code = wp_remote_retrieve_response_code($resp);
        $body = wp_remote_retrieve_body($resp);

        $json = json_decode($body, true);
        if ($code < 200 || $code >= 300) {
            return ['ok' => false, 'error' => 'OpenRouter error: ' . $body];
        }

        $content = $json['choices'][0]['message']['content'] ?? '';
        $plan = json_decode($content, true);
        if (!is_array($plan)) {
            // Try to salvage JSON substring
            if (preg_match('/\{.*\}/s', $content, $m)) {
                $plan = json_decode($m[0], true);
            }
        }

        if (!is_array($plan)) {
            return ['ok' => false, 'error' => 'OpenRouter returned non-JSON: ' . substr($content, 0, 400)];
        }

        // Normalize arrays
        if (empty($plan['veo_prompts']) || !is_array($plan['veo_prompts'])) $plan['veo_prompts'] = [];
        if (empty($plan['image_prompts']) || !is_array($plan['image_prompts'])) $plan['image_prompts'] = [];

        $plan['ok'] = true;
        return $plan;
    }
}
