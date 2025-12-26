<?php
namespace ASVM;

if (!defined('ABSPATH')) { exit; }

final class Media {

    /**
     * Call a user-provided endpoint (Cloud Run/Functions) that wraps Veo or Nano Banana.
     * Expected response: { "ok": true, "url": "https://..." } OR { "url": "https://..." }
     */
    private function call_endpoint(string $endpoint, string $prompt, array $options = []) : array {
        $s = Utils::get_settings();
        if (empty($endpoint)) return ['ok' => false, 'error' => 'Endpoint missing'];

        $headers = [
            'Content-Type' => 'application/json',
        ];

        // Optional single header line, e.g. "Authorization: Bearer XXX"
        if (!empty($s['endpoint_auth_header']) && strpos($s['endpoint_auth_header'], ':') !== false) {
            [$hk, $hv] = array_map('trim', explode(':', $s['endpoint_auth_header'], 2));
            if ($hk && $hv) $headers[$hk] = $hv;
        }

        $resp = wp_remote_post($endpoint, [
            'headers' => $headers,
            'body' => wp_json_encode([
                'prompt' => $prompt,
                'options' => $options,
            ]),
            'timeout' => 120,
        ]);

        if (is_wp_error($resp)) return ['ok' => false, 'error' => $resp->get_error_message()];

        $code = wp_remote_retrieve_response_code($resp);
        $body = wp_remote_retrieve_body($resp);
        $json = json_decode($body, true);

        if ($code < 200 || $code >= 300) {
            return ['ok' => false, 'error' => 'Endpoint error: ' . $body];
        }

        if (is_array($json)) {
            $url = $json['url'] ?? ($json['data']['url'] ?? '');
            if ($url) return ['ok' => true, 'url' => $url];
            if (!empty($json['ok']) && !empty($json['error'])) return ['ok' => false, 'error' => $json['error']];
        }

        return ['ok' => false, 'error' => 'Invalid endpoint response: ' . substr($body, 0, 300)];
    }

    public function generate_videos(array $prompts) : array {
        $s = Utils::get_settings();

        if (($s['media_mode'] ?? 'endpoints') === 'none' || empty($s['generate_videos'])) {
            return ['ok' => true, 'urls' => []];
        }

        $endpoint = $s['veo_endpoint'] ?? '';
        $urls = [];
        foreach ($prompts as $idx => $p) {
            $p = trim((string)$p);
            if ($p === '') continue;

            Utils::log("Veo video gen #" . ($idx+1) . ": " . substr($p, 0, 80));
            $res = $this->call_endpoint($endpoint, $p, [
                'aspect' => '9:16',
                'seconds' => 7,
            ]);
            if (!$res['ok']) return $res;
            $urls[] = $res['url'];
        }

        return ['ok' => true, 'urls' => $urls];
    }

    public function generate_images(array $prompts) : array {
        $s = Utils::get_settings();

        if (($s['media_mode'] ?? 'endpoints') === 'none' || empty($s['generate_images'])) {
            return ['ok' => true, 'urls' => []];
        }

        $endpoint = $s['nano_endpoint'] ?? '';
        $urls = [];
        foreach ($prompts as $idx => $p) {
            $p = trim((string)$p);
            if ($p === '') continue;

            Utils::log("Nano image gen #" . ($idx+1) . ": " . substr($p, 0, 80));
            $res = $this->call_endpoint($endpoint, $p, [
                'aspect' => '9:16',
            ]);
            if (!$res['ok']) return $res;
            $urls[] = $res['url'];
        }

        return ['ok' => true, 'urls' => $urls];
    }

    /**
     * Optional: Use WP featured image as fallback.
     */
    public function get_featured_image_url(int $post_id) : string {
        $thumb_id = get_post_thumbnail_id($post_id);
        if (!$thumb_id) return '';
        $src = wp_get_attachment_image_src($thumb_id, 'full');
        return !empty($src[0]) ? $src[0] : '';
    }
}
