<?php
namespace ASVM;

if (!defined('ABSPATH')) { exit; }

/**
 * Cronless scheduler: triggers processing using multiple reliable signals:
 * - Share on publish (optional)
 * - Admin heartbeat (admin_init, throttled)
 * - Frontend check (init, heavily throttled) which spawns an async AJAX request
 *
 * No recurring WP-Cron is used by default.
 */
final class Scheduler {

    private $openrouter;
    private $media;
    private $creatomate;

    public function __construct(OpenRouter $openrouter, Media $media, Creatomate $creatomate) {
        $this->openrouter = $openrouter;
        $this->media = $media;
        $this->creatomate = $creatomate;

        add_action('transition_post_status', [$this, 'maybe_share_on_publish'], 10, 3);
        add_action('admin_init', [$this, 'admin_heartbeat_check']);
        add_action('init', [$this, 'frontend_check'], 1);

        add_action('wp_ajax_asvm_async_process', [__CLASS__, 'handle_async_process']);
        add_action('wp_ajax_nopriv_asvm_async_process', [__CLASS__, 'handle_async_process']);
    }

    public function maybe_share_on_publish($new_status, $old_status, $post) {
        if ($new_status !== 'publish' || $old_status === 'publish') return;
        if (empty($post) || $post->post_type !== 'post') return;

        $s = Utils::get_settings();
        if (empty($s['share_on_publish'])) return;

        Utils::log("Share-on-publish: creating job for post #{$post->ID}");
        DB::create_job((int)$post->ID);

        // Try running immediately (fast path)
        $this->spawn_async_process();
    }

    public function admin_heartbeat_check() {
        // throttle: 60s
        $last = (int)get_transient('asvm_admin_heartbeat');
        if ($last && time() - $last < 60) return;
        set_transient('asvm_admin_heartbeat', time(), 120);

        $this->maybe_trigger_due_run('admin');
    }

    public function frontend_check() {
        // throttle: 5 min
        $last = (int)get_transient('asvm_frontend_check');
        if ($last) return;
        set_transient('asvm_frontend_check', time(), 300);

        // If overdue by 2x interval, run async (avoid slowing page load)
        $s = Utils::get_settings();
        $interval = max(5, (int)$s['schedule_minutes']) * 60;
        $last_run = (int)get_option(Utils::OPT_LAST_RUN, 0);

        if (time() - $last_run >= ($interval * 2)) {
            Utils::log('Frontend check: overdue -> spawning async');
            $this->spawn_async_process();
        }
    }

    private function maybe_trigger_due_run(string $who) {
        $s = Utils::get_settings();
        $interval = max(5, (int)$s['schedule_minutes']) * 60;
        $last_run = (int)get_option(Utils::OPT_LAST_RUN, 0);

        if (time() - $last_run >= $interval) {
            Utils::log("{$who} heartbeat: due -> spawning async");
            $this->spawn_async_process();
        }
    }

    private function spawn_async_process() {
        $url = admin_url('admin-ajax.php?action=asvm_async_process');

        wp_remote_post($url, [
            'timeout' => 0.01,
            'blocking' => false,
            'sslverify' => false,
            'body' => ['security' => wp_create_nonce('asvm_async')],
        ]);
    }

    public static function handle_async_process() {
        if (!isset($_POST['security']) || !wp_verify_nonce($_POST['security'], 'asvm_async')) {
            wp_die('Invalid request');
        }

        $runner = new Runner(new OpenRouter(), new Media(), new Creatomate());
        $runner->run_once();

        wp_die();
    }

    public static function get_status() : array {
        $last_run = (int)get_option(Utils::OPT_LAST_RUN, 0);
        $s = Utils::get_settings();
        $interval = max(5, (int)$s['schedule_minutes']) * 60;
        $next = $last_run ? ($last_run + $interval) : (time() + $interval);

        return [
            'active' => true,
            'next_run' => $next,
            'last_run' => $last_run,
            'methods' => [
                'share_on_publish' => !empty($s['share_on_publish']),
                'admin_heartbeat' => true,
                'frontend_async' => true,
                'wp_cron' => false,
            ],
        ];
    }
}
