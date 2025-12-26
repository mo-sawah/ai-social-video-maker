<?php
namespace ASVM;

if (!defined('ABSPATH')) { exit; }

/**
 * Optional webhook + ping endpoint:
 * - GET /?asvm_ping=1&secret=... => triggers async processing if due (great for UptimeRobot)
 * - REST webhook /wp-json/asvm/v1/creatomate (POST) to mark completed if you enable webhooks in Creatomate (optional)
 */
final class Webhook {

    public function __construct() {
        add_action('init', [$this, 'maybe_handle_ping'], 0);
        add_action('rest_api_init', [$this, 'register_routes']);
    }

    public function maybe_handle_ping() {
        if (empty($_GET['asvm_ping'])) return;

        $s = Utils::get_settings();
        $secret = isset($_GET['secret']) ? sanitize_text_field((string)$_GET['secret']) : '';
        if (!$secret || $secret !== ($s['webhook_secret'] ?? '')) {
            status_header(403);
            echo 'Forbidden';
            exit;
        }

        // Check if due; if due, spawn async
        $interval = max(5, (int)$s['schedule_minutes']) * 60;
        $last_run = (int)get_option(Utils::OPT_LAST_RUN, 0);

        if (time() - $last_run >= $interval) {
            Utils::log('Ping: due -> spawning async');
            wp_remote_post(admin_url('admin-ajax.php?action=asvm_async_process'), [
                'timeout' => 0.01,
                'blocking' => false,
                'sslverify' => false,
                'body' => ['security' => wp_create_nonce('asvm_async')],
            ]);
        }

        status_header(200);
        echo 'OK';
        exit;
    }

    public function register_routes() {
        register_rest_route('asvm/v1', '/creatomate', [
            'methods' => 'POST',
            'callback' => [$this, 'handle_creatomate_webhook'],
            'permission_callback' => '__return_true',
        ]);
    }

    public function handle_creatomate_webhook(\WP_REST_Request $request) {
        $s = Utils::get_settings();
        $secret = $request->get_header('x-asvm-secret');
        if (!$secret || $secret !== ($s['webhook_secret'] ?? '')) {
            return new \WP_REST_Response(['ok' => false, 'error' => 'Forbidden'], 403);
        }

        $payload = $request->get_json_params();
        if (!is_array($payload)) $payload = [];

        // Best-effort webhook support:
        $render_id = (string)($payload['id'] ?? ($payload['render_id'] ?? ''));
        $status = (string)($payload['status'] ?? '');
        $url = (string)($payload['url'] ?? ($payload['result_url'] ?? ''));

        if (!$render_id) {
            return new \WP_REST_Response(['ok' => false, 'error' => 'Missing render id'], 400);
        }

        // Find job by render_id
        global $wpdb;
        $table = DB::table_name();
        $job_id = (int)$wpdb->get_var($wpdb->prepare("SELECT id FROM {$table} WHERE render_id=%s ORDER BY id DESC LIMIT 1", $render_id));
        if (!$job_id) {
            return new \WP_REST_Response(['ok' => true, 'message' => 'No matching job'], 200);
        }

        if (in_array($status, ['succeeded','completed','done','success'], true) && $url) {
            DB::mark_complete($job_id, $url);
            return new \WP_REST_Response(['ok' => true], 200);
        }

        if (in_array($status, ['failed','error'], true)) {
            DB::fail_job($job_id, (string)($payload['error'] ?? 'Render failed'));
            return new \WP_REST_Response(['ok' => true], 200);
        }

        return new \WP_REST_Response(['ok' => true], 200);
    }
}
