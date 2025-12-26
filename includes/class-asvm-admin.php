<?php
namespace ASVM;

if (!defined('ABSPATH')) { exit; }

final class Admin {

    public function __construct() {
        add_action('admin_menu', [$this, 'menu']);
        add_action('admin_init', [$this, 'register_settings']);
        add_action('admin_post_asvm_run_now', [$this, 'run_now']);
        add_action('admin_post_asvm_clear_log', [$this, 'clear_log']);
    }

    public function menu() : void {
        add_options_page(
            'AI Social Video Maker',
            'AI Social Video Maker',
            'manage_options',
            'ai-social-video-maker',
            [$this, 'render']
        );
    }

    public function register_settings() : void {
        register_setting('asvm_settings_group', Utils::OPT_SETTINGS, [
            'type' => 'array',
            'sanitize_callback' => function($value) {
                return Utils::validate_settings(is_array($value) ? $value : []);
            }
        ]);
    }

    public function run_now() {
        if (!current_user_can('manage_options')) wp_die('Forbidden');
        check_admin_referer('asvm_run_now');

        // Trigger async run
        wp_remote_post(admin_url('admin-ajax.php?action=asvm_async_process'), [
            'timeout' => 0.01,
            'blocking' => false,
            'sslverify' => false,
            'body' => ['security' => wp_create_nonce('asvm_async')],
        ]);

        wp_redirect(admin_url('options-general.php?page=ai-social-video-maker&asvm_notice=run'));
        exit;
    }

    public function clear_log() {
        if (!current_user_can('manage_options')) wp_die('Forbidden');
        check_admin_referer('asvm_clear_log');
        Utils::clear_log();
        wp_redirect(admin_url('options-general.php?page=ai-social-video-maker&tab=debug&asvm_notice=cleared'));
        exit;
    }

    public function render() : void {
        if (!current_user_can('manage_options')) return;

        $s = Utils::get_settings();
        $tab = isset($_GET['tab']) ? sanitize_key($_GET['tab']) : 'status';
        $tabs = [
            'status' => 'Status',
            'general' => 'OpenRouter',
            'media' => 'Media (Veo/Nano)',
            'creatomate' => 'Creatomate',
            'scheduler' => 'Scheduler',
            'jobs' => 'Jobs',
            'debug' => 'Debug',
        ];

        echo '<div class="wrap"><h1>AI Social Video Maker</h1>';

        $cfg = Utils::is_configured();
        if (!$cfg['configured']) {
            Utils::show_admin_notice('<strong>Configuration incomplete:</strong> ' . esc_html(implode(', ', $cfg['issues'])), 'warning');
        }

        if (!empty($_GET['asvm_notice']) && $_GET['asvm_notice'] === 'run') {
            Utils::show_admin_notice('Run triggered. Refresh in a minute to see job updates.', 'success');
        }
        if (!empty($_GET['asvm_notice']) && $_GET['asvm_notice'] === 'cleared') {
            Utils::show_admin_notice('Debug log cleared.', 'success');
        }

        // Tabs
        echo '<h2 class="nav-tab-wrapper">';
        foreach ($tabs as $k => $label) {
            $active = ($tab === $k) ? ' nav-tab-active' : '';
            echo '<a class="nav-tab' . $active . '" href="' . esc_url(admin_url('options-general.php?page=ai-social-video-maker&tab=' . $k)) . '">' . esc_html($label) . '</a>';
        }
        echo '</h2>';

        switch ($tab) {
            case 'general': $this->render_general($s); break;
            case 'media': $this->render_media($s); break;
            case 'creatomate': $this->render_creatomate($s); break;
            case 'scheduler': $this->render_scheduler($s); break;
            case 'jobs': $this->render_jobs(); break;
            case 'debug': $this->render_debug($s); break;
            default: $this->render_status($s); break;
        }

        echo '</div>';
    }

    private function render_status(array $s) {
        $status = Scheduler::get_status();
        $last = (int)get_option(Utils::OPT_LAST_RUN, 0);
        $stats = get_option('asvm_last_run_stats', []);

        echo '<div style="margin-top:18px; padding:16px; background:#fff; border:1px solid #e5e7eb; border-radius:10px;">';
        echo '<h2 style="margin-top:0;">System</h2>';

        echo '<p><strong>Last run:</strong> ' . esc_html(Utils::format_time_ago($last)) . '</p>';
        echo '<p><strong>Next run:</strong> ' . esc_html(date_i18n('M j, g:i a', (int)$status['next_run'])) . '</p>';
        echo '<p><strong>Interval:</strong> Every ' . (int)$s['schedule_minutes'] . ' minutes</p>';
        echo '<p><strong>Batch size:</strong> ' . (int)$s['max_posts_per_run'] . '</p>';

        if (!empty($stats) && is_array($stats)) {
            echo '<p><strong>Last stats:</strong> Processed ' . (int)($stats['processed'] ?? 0)
                . ', Completed ' . (int)($stats['completed'] ?? 0)
                . ', Errors ' . (int)($stats['errors'] ?? 0)
                . ', Duration ' . number_format((float)($stats['duration'] ?? 0), 2) . 's</p>';
        }

        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
        echo '<input type="hidden" name="action" value="asvm_run_now">';
        wp_nonce_field('asvm_run_now');
        submit_button('Run Now (Async)', 'primary', 'submit', false);
        echo '</form>';

        echo '</div>';

        echo '<div style="margin-top:18px; padding:16px; background:#fff; border:1px solid #e5e7eb; border-radius:10px;">';
        echo '<h2 style="margin-top:0;">Optional: External Ping (Most Reliable)</h2>';
        echo '<p>If you want true reliability without WP-Cron, use an external monitor (UptimeRobot, cron-job.org) to ping this URL every 5-15 minutes:</p>';
        $ping = add_query_arg(['asvm_ping' => 1, 'secret' => $s['webhook_secret']], home_url('/'));
        echo '<code style="display:block; padding:10px; background:#111827; color:#e5e7eb; border-radius:8px; overflow:auto;">' . esc_html($ping) . '</code>';
        echo '<p>That ping will trigger processing if the schedule is due.</p>';
        echo '</div>';
    }

    private function render_general(array $s) {
        echo '<form method="post" action="options.php">';
        settings_fields('asvm_settings_group');

        echo '<div style="margin-top:18px; padding:16px; background:#fff; border:1px solid #e5e7eb; border-radius:10px;">';
        echo '<h2 style="margin-top:0;">OpenRouter</h2>';
        echo '<table class="form-table">';
        echo '<tr><th scope="row">API Key</th><td><input type="password" name="' . Utils::OPT_SETTINGS . '[openrouter_api_key]" value="' . esc_attr($s['openrouter_api_key']) . '" class="regular-text" autocomplete="off"></td></tr>';
        echo '<tr><th scope="row">Model</th><td><input type="text" name="' . Utils::OPT_SETTINGS . '[openrouter_model]" value="' . esc_attr($s['openrouter_model']) . '" class="regular-text"></td></tr>';
        echo '<tr><th scope="row">Post Language</th><td><input type="text" name="' . Utils::OPT_SETTINGS . '[post_language]" value="' . esc_attr($s['post_language']) . '" class="regular-text" placeholder="en / el / ar"></td></tr>';
        echo '</table>';
        submit_button();
        echo '</div></form>';
    }

    private function render_media(array $s) {
        echo '<form method="post" action="options.php">';
        settings_fields('asvm_settings_group');

        echo '<div style="margin-top:18px; padding:16px; background:#fff; border:1px solid #e5e7eb; border-radius:10px;">';
        echo '<h2 style="margin-top:0;">Media Generation (Bring Your Own Endpoints)</h2>';
        echo '<p class="description">Set endpoints (Cloud Run/Functions) that accept {prompt, options} and return {url}.</p>';

        echo '<table class="form-table">';
        echo '<tr><th scope="row">Mode</th><td>';
        echo '<select name="' . Utils::OPT_SETTINGS . '[media_mode]">';
        echo '<option value="endpoints"' . selected($s['media_mode'], 'endpoints', false) . '>Use Endpoints</option>';
        echo '<option value="none"' . selected($s['media_mode'], 'none', false) . '>Disable AI Media</option>';
        echo '</select></td></tr>';

        echo '<tr><th scope="row">Veo endpoint (video)</th><td><input type="text" name="' . Utils::OPT_SETTINGS . '[veo_endpoint]" value="' . esc_attr($s['veo_endpoint']) . '" class="regular-text" placeholder="https://your-cloud-run/veo"></td></tr>';
        echo '<tr><th scope="row">Nano Banana endpoint (image)</th><td><input type="text" name="' . Utils::OPT_SETTINGS . '[nano_endpoint]" value="' . esc_attr($s['nano_endpoint']) . '" class="regular-text" placeholder="https://your-cloud-run/nano"></td></tr>';
        echo '<tr><th scope="row">Optional auth header</th><td><input type="text" name="' . Utils::OPT_SETTINGS . '[endpoint_auth_header]" value="' . esc_attr($s['endpoint_auth_header']) . '" class="regular-text" placeholder="Authorization: Bearer XXX"></td></tr>';

        echo '<tr><th scope="row">Generate videos</th><td><label><input type="checkbox" name="' . Utils::OPT_SETTINGS . '[generate_videos]" value="1"' . checked($s['generate_videos'], true, false) . '> enabled</label></td></tr>';
        echo '<tr><th scope="row">Generate images</th><td><label><input type="checkbox" name="' . Utils::OPT_SETTINGS . '[generate_images]" value="1"' . checked($s['generate_images'], true, false) . '> enabled</label></td></tr>';

        echo '</table>';
        submit_button();
        echo '</div></form>';

        echo '<div style="margin-top:18px; padding:16px; background:#fff; border:1px solid #e5e7eb; border-radius:10px;">';
        echo '<h3 style="margin-top:0;">Endpoint Contract (Example)</h3>';
        echo '<pre style="background:#111827;color:#e5e7eb;padding:12px;border-radius:8px;overflow:auto;">POST /veo\n{\n  "prompt": "9:16 documentary b-roll of ...",\n  "options": { "aspect": "9:16", "seconds": 7 }\n}\n\n200 OK\n{ "ok": true, "url": "https://storage.googleapis.com/.../clip.mp4" }\n</pre>';
        echo '</div>';
    }

    private function render_creatomate(array $s) {
        echo '<form method="post" action="options.php">';
        settings_fields('asvm_settings_group');

        echo '<div style="margin-top:18px; padding:16px; background:#fff; border:1px solid #e5e7eb; border-radius:10px;">';
        echo '<h2 style="margin-top:0;">Creatomate</h2>';
        echo '<table class="form-table">';
        echo '<tr><th scope="row">API Key</th><td><input type="password" name="' . Utils::OPT_SETTINGS . '[creatomate_api_key]" value="' . esc_attr($s['creatomate_api_key']) . '" class="regular-text" autocomplete="off"></td></tr>';
        echo '<tr><th scope="row">Template ID</th><td><input type="text" name="' . Utils::OPT_SETTINGS . '[creatomate_template_id]" value="' . esc_attr($s['creatomate_template_id']) . '" class="regular-text"></td></tr>';
        echo '<tr><th scope="row">Mapping JSON</th><td>';
        echo '<textarea name="' . Utils::OPT_SETTINGS . '[creatomate_mapping_json]" rows="14" class="large-text code">' . esc_textarea($s['creatomate_mapping_json']) . '</textarea>';
        echo '<p class="description">Keys must match your Creatomate element names (e.g. Headline.text, Video1.source).</p>';
        echo '</td></tr>';
        echo '</table>';
        submit_button();
        echo '</div></form>';
    }

    private function render_scheduler(array $s) {
        echo '<form method="post" action="options.php">';
        settings_fields('asvm_settings_group');

        echo '<div style="margin-top:18px; padding:16px; background:#fff; border:1px solid #e5e7eb; border-radius:10px;">';
        echo '<h2 style="margin-top:0;">Scheduler (Cronless)</h2>';
        echo '<table class="form-table">';
        echo '<tr><th scope="row">Run every (minutes)</th><td><input type="number" min="5" max="1440" name="' . Utils::OPT_SETTINGS . '[schedule_minutes]" value="' . esc_attr($s['schedule_minutes']) . '"></td></tr>';
        echo '<tr><th scope="row">Max posts per run</th><td><input type="number" min="1" max="20" name="' . Utils::OPT_SETTINGS . '[max_posts_per_run]" value="' . esc_attr($s['max_posts_per_run']) . '"></td></tr>';
        echo '<tr><th scope="row">Filter mode</th><td>';
        echo '<select name="' . Utils::OPT_SETTINGS . '[filter_mode]">';
        echo '<option value="all"' . selected($s['filter_mode'], 'all', false) . '>All posts</option>';
        echo '<option value="category"' . selected($s['filter_mode'], 'category', false) . '>Category</option>';
        echo '<option value="tag"' . selected($s['filter_mode'], 'tag', false) . '>Tag</option>';
        echo '</select></td></tr>';
        echo '<tr><th scope="row">Filter terms (slugs)</th><td><input type="text" name="' . Utils::OPT_SETTINGS . '[filter_terms]" value="' . esc_attr($s['filter_terms']) . '" class="regular-text" placeholder="politics,breaking"></td></tr>';
        echo '<tr><th scope="row">Post age</th><td>';
        echo '<select name="' . Utils::OPT_SETTINGS . '[filter_post_age]">';
        foreach (['24h'=>'Last 24 hours','48h'=>'Last 48 hours','7d'=>'Last 7 days','30d'=>'Last 30 days','all'=>'Any time'] as $k=>$lbl) {
            echo '<option value="' . esc_attr($k) . '"' . selected($s['filter_post_age'], $k, false) . '>' . esc_html($lbl) . '</option>';
        }
        echo '</select></td></tr>';
        echo '<tr><th scope="row">Share on publish</th><td><label><input type="checkbox" name="' . Utils::OPT_SETTINGS . '[share_on_publish]" value="1"' . checked($s['share_on_publish'], true, false) . '> enabled</label></td></tr>';
        echo '</table>';
        submit_button();
        echo '</div></form>';
    }

    private function render_jobs() {
        $jobs = DB::get_recent_jobs(25);

        echo '<div style="margin-top:18px; padding:16px; background:#fff; border:1px solid #e5e7eb; border-radius:10px;">';
        echo '<h2 style="margin-top:0;">Recent Jobs</h2>';
        echo '<table class="widefat striped"><thead><tr>';
        echo '<th>ID</th><th>Post</th><th>Status</th><th>Updated</th><th>Output</th><th>Error</th>';
        echo '</tr></thead><tbody>';

        if (empty($jobs)) {
            echo '<tr><td colspan="6">No jobs yet.</td></tr>';
        } else {
            foreach ($jobs as $j) {
                $pid = (int)$j['post_id'];
                $title = $pid ? get_the_title($pid) : '';
                $edit = $pid ? get_edit_post_link($pid) : '';
                $out = !empty($j['output_url']) ? esc_url($j['output_url']) : '';
                echo '<tr>';
                echo '<td>' . (int)$j['id'] . '</td>';
                echo '<td>' . ($edit ? '<a href="' . esc_url($edit) . '">' . esc_html($title ?: ('Post #' . $pid)) . '</a>' : esc_html('Post #' . $pid)) . '</td>';
                echo '<td><code>' . esc_html($j['status']) . '</code></td>';
                echo '<td>' . esc_html($j['updated_at']) . '</td>';
                echo '<td>' . ($out ? '<a href="' . $out . '" target="_blank" rel="noopener">video</a>' : '—') . '</td>';
                echo '<td style="color:#b91c1c">' . esc_html((string)($j['error'] ?? '')) . '</td>';
                echo '</tr>';
            }
        }

        echo '</tbody></table>';
        echo '</div>';
    }

    private function render_debug(array $s) {
        $log = get_option(Utils::OPT_DEBUG_LOG, '');
        echo '<div style="margin-top:18px; padding:16px; background:#fff; border:1px solid #e5e7eb; border-radius:10px;">';
        echo '<h2 style="margin-top:0;">Debug</h2>';

        echo '<form method="post" action="options.php">';
        settings_fields('asvm_settings_group');
        echo '<label><input type="checkbox" name="' . Utils::OPT_SETTINGS . '[enable_debug_logs]" value="1"' . checked($s['enable_debug_logs'], true, false) . '> Enable debug logs</label>';
        submit_button('Save', 'secondary');
        echo '</form>';

        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
        echo '<input type="hidden" name="action" value="asvm_clear_log">';
        wp_nonce_field('asvm_clear_log');
        submit_button('Clear log', 'secondary', 'submit', false);
        echo '</form>';

        echo '<textarea readonly rows="18" class="large-text code" style="margin-top:10px;">' . esc_textarea($log) . '</textarea>';
        echo '</div>';
    }
}
