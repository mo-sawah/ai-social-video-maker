<?php
namespace ASVM;

if (!defined('ABSPATH')) { exit; }

final class Creatomate {

    const API_BASE = 'https://api.creatomate.com/v2';

    private function headers() : array {
        $s = Utils::get_settings();
        return [
            'Content-Type' => 'application/json',
            'Authorization' => 'Bearer ' . ($s['creatomate_api_key'] ?? ''),
        ];
    }

    public function create_render(string $template_id, array $modifications) : array {
        $resp = wp_remote_post(self::API_BASE . '/renders', [
            'headers' => $this->headers(),
            'body' => wp_json_encode([
                'template_id' => $template_id,
                'modifications' => $modifications,
            ]),
            'timeout' => 60,
        ]);

        if (is_wp_error($resp)) return ['ok' => false, 'error' => $resp->get_error_message()];

        $code = wp_remote_retrieve_response_code($resp);
        $body = wp_remote_retrieve_body($resp);
        $json = json_decode($body, true);

        if ($code < 200 || $code >= 300) {
            return ['ok' => false, 'error' => 'Creatomate create render failed: ' . $body];
        }

        if (!is_array($json)) return ['ok' => false, 'error' => 'Creatomate invalid response'];

        $json['ok'] = true;
        return $json;
    }

    public function get_render(string $render_id) : array {
        $resp = wp_remote_get(self::API_BASE . '/renders/' . rawurlencode($render_id), [
            'headers' => $this->headers(),
            'timeout' => 30,
        ]);
        if (is_wp_error($resp)) return ['ok' => false, 'error' => $resp->get_error_message()];

        $code = wp_remote_retrieve_response_code($resp);
        $body = wp_remote_retrieve_body($resp);
        $json = json_decode($body, true);

        if ($code < 200 || $code >= 300) {
            return ['ok' => false, 'error' => 'Creatomate get render failed: ' . $body];
        }
        if (!is_array($json)) return ['ok' => false, 'error' => 'Creatomate invalid response'];

        $json['ok'] = true;
        return $json;
    }
}
