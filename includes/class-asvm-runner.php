<?php
namespace ASVM;

if (!defined('ABSPATH')) { exit; }

final class Runner {

    private $openrouter;
    private $media;
    private $creatomate;

    public function __construct(OpenRouter $openrouter, Media $media, Creatomate $creatomate) {
        $this->openrouter = $openrouter;
        $this->media = $media;
        $this->creatomate = $creatomate;
    }

    public function run_once() : array {
        $lock = get_transient('asvm_processing_lock');
        if ($lock) {
            Utils::log('Runner: lock present, skipping');
            return ['ok' => true, 'skipped' => true];
        }
        set_transient('asvm_processing_lock', time(), 300);

        $start = microtime(true);
        $stats = ['processed' => 0, 'created_jobs' => 0, 'completed' => 0, 'errors' => 0];

        try {
            update_option(Utils::OPT_LAST_RUN, time(), false);

            $settings = Utils::get_settings();
            $cfg = Utils::is_configured();
            if (!$cfg['configured']) {
                Utils::log('Runner: config incomplete - ' . implode(', ', $cfg['issues']), 'error');
                return ['ok' => false, 'error' => 'Config incomplete'];
            }

            // 1) Create jobs for latest posts
            $post_ids = $this->query_posts($settings);
            foreach ($post_ids as $pid) {
                // Skip if already done
                if (get_post_meta($pid, '_asvm_video_done', true)) continue;
                $job_id = DB::create_job((int)$pid);
                if ($job_id) $stats['created_jobs']++;
            }

            // 2) Process queue states (small batches)
            $limit = max(1, (int)($settings['max_posts_per_run'] ?? 1));

            foreach (['pending','planning','media','rendering','polling'] as $status) {
                $jobs = DB::get_jobs($status, $limit);
                foreach ($jobs as $job) {
                    $stats['processed']++;
                    $res = $this->process_job($job);
                    if (!empty($res['completed'])) $stats['completed']++;
                    if (!empty($res['error'])) $stats['errors']++;
                }
            }

            $stats['duration'] = microtime(true) - $start;
            update_option('asvm_last_run_stats', $stats, false);
            Utils::log('Runner: done. ' . wp_json_encode($stats));
            return ['ok' => true, 'stats' => $stats];

        } finally {
            delete_transient('asvm_processing_lock');
        }
    }

    private function query_posts(array $settings) : array {
        $args = [
            'post_type'      => 'post',
            'post_status'    => 'publish',
            'posts_per_page' => (int)($settings['max_posts_per_run'] ?? 1),
            'fields'         => 'ids',
            'orderby'        => 'date',
            'order'          => 'DESC',
        ];

        $dq = Utils::get_date_query_for_age($settings['filter_post_age'] ?? '24h');
        if ($dq) $args['date_query'] = [$dq];

        if (($settings['filter_mode'] ?? 'all') !== 'all' && !empty($settings['filter_terms'])) {
            $tax = ($settings['filter_mode'] === 'category') ? 'category' : 'post_tag';
            $slugs = array_filter(array_map('trim', explode(',', (string)$settings['filter_terms'])));
            if (!empty($slugs)) {
                $args['tax_query'] = [[
                    'taxonomy' => $tax,
                    'field' => 'slug',
                    'terms' => $slugs,
                ]];
            }
        }

        $q = new \WP_Query($args);
        return $q->posts ?: [];
    }

    private function process_job(array $job) : array {
        $job_id = (int)$job['id'];
        $post_id = (int)$job['post_id'];

        // Attempt limit
        $attempts = (int)($job['attempts'] ?? 0);
        if ($attempts >= 5) {
            DB::fail_job($job_id, 'Too many attempts');
            return ['error' => 'Too many attempts'];
        }

        // If post deleted
        if (!get_post($post_id)) {
            DB::fail_job($job_id, 'Post not found');
            return ['error' => 'Post not found'];
        }

        $status = $job['status'] ?? 'pending';

        try {
            if ($status === 'pending') {
                DB::update_job($job_id, ['status' => 'planning', 'attempts' => $attempts + 1]);
                $job['status'] = 'planning';
                $status = 'planning';
            }

            if ($status === 'planning') {
                Utils::log("Job #{$job_id}: planning from OpenRouter");
                $plan = $this->build_plan($post_id);
                if (!$plan['ok']) throw new \Exception($plan['error'] ?? 'OpenRouter failed');

                DB::update_job($job_id, [
                    'status' => 'media',
                    'plan_json' => wp_json_encode($plan),
                ]);
                $job['plan_json'] = wp_json_encode($plan);
                $status = 'media';
            }

            if ($status === 'media') {
                $plan = json_decode((string)$job['plan_json'], true);
                if (!is_array($plan)) throw new \Exception('Missing plan JSON');

                Utils::log("Job #{$job_id}: generating media");
                $media = $this->build_media($post_id, $plan);
                if (!$media['ok']) throw new \Exception($media['error'] ?? 'Media generation failed');

                DB::update_job($job_id, [
                    'status' => 'rendering',
                    'media_json' => wp_json_encode($media),
                ]);
                $job['media_json'] = wp_json_encode($media);
                $status = 'rendering';
            }

            if ($status === 'rendering') {
                $plan = json_decode((string)$job['plan_json'], true);
                $media = json_decode((string)$job['media_json'], true);
                if (!is_array($plan) || !is_array($media)) throw new \Exception('Missing plan/media JSON');

                Utils::log("Job #{$job_id}: creating Creatomate render");
                $s = Utils::get_settings();
                $template_id = $s['creatomate_template_id'];

                $mods = $this->build_creatomate_modifications($post_id, $plan, $media);
                $res = $this->creatomate->create_render($template_id, $mods);
                if (empty($res['ok'])) throw new \Exception($res['error'] ?? 'Creatomate create failed');

                $render_id = $res['id'] ?? ($res['render_id'] ?? '');
                if (!$render_id) throw new \Exception('Creatomate: missing render id');

                DB::update_job($job_id, [
                    'status' => 'polling',
                    'render_id' => $render_id,
                    'render_url' => $res['url'] ?? '',
                ]);
                $job['render_id'] = $render_id;
                $status = 'polling';
            }

            if ($status === 'polling') {
                $render_id = (string)($job['render_id'] ?? '');
                if (!$render_id) throw new \Exception('Missing render id');

                $r = $this->creatomate->get_render($render_id);
                if (empty($r['ok'])) throw new \Exception($r['error'] ?? 'Creatomate poll failed');

                $render_status = $r['status'] ?? '';
                // Creatomate typically returns "succeeded" or "failed" (varies)
                if (in_array($render_status, ['succeeded','completed','done','success'], true)) {
                    $output_url = $r['url'] ?? ($r['result_url'] ?? ($r['output'] ?? ''));
                    if (!$output_url && isset($r['outputs'][0]['url'])) $output_url = $r['outputs'][0]['url'];
                    if (!$output_url) throw new \Exception('Render succeeded but output URL missing');

                    DB::mark_complete($job_id, $output_url);

                    update_post_meta($post_id, '_asvm_video_url', esc_url_raw($output_url));
                    update_post_meta($post_id, '_asvm_video_done', 1);

                    Utils::log("Job #{$job_id}: complete => {$output_url}");
                    return ['completed' => true, 'output_url' => $output_url];
                }

                if (in_array($render_status, ['failed','error'], true)) {
                    $err = $r['error'] ?? 'Render failed';
                    DB::fail_job($job_id, $err);
                    update_post_meta($post_id, '_asvm_video_error', $err);
                    return ['error' => $err];
                }

                // Still running
                Utils::log("Job #{$job_id}: render status={$render_status}");
                return ['ok' => true, 'running' => true];
            }

            return ['ok' => true];

        } catch (\Throwable $e) {
            DB::fail_job($job_id, $e->getMessage());
            update_post_meta($post_id, '_asvm_video_error', $e->getMessage());
            Utils::log("Job #{$job_id} failed: " . $e->getMessage(), 'error');
            return ['error' => $e->getMessage()];
        }
    }

    private function build_plan(int $post_id) : array {
        $post = get_post($post_id);
        $title = get_the_title($post_id);
        $url = get_permalink($post_id);
        $content = Utils::clean_text($post->post_content ?? '', 6000);

        return $this->openrouter->make_plan([
            'title' => $title,
            'url' => $url,
            'content' => $content,
        ]);
    }

    private function build_media(int $post_id, array $plan) : array {
        $video_prompts = $plan['veo_prompts'] ?? [];
        $image_prompts = $plan['image_prompts'] ?? [];

        $videos = $this->media->generate_videos($video_prompts);
        if (!$videos['ok']) return $videos;

        $images = $this->media->generate_images($image_prompts);
        if (!$images['ok']) return $images;

        $fallback_img = $this->media->get_featured_image_url($post_id);
        $image1 = $images['urls'][0] ?? $fallback_img;

        return [
            'ok' => true,
            'video_urls' => $videos['urls'] ?? [],
            'image_urls' => $images['urls'] ?? [],
            'image1_url' => $image1 ?: '',
            // Voiceover: Creatomate can do TTS in-template; for now we keep it empty.
            // If your template expects a pre-made audio, you can add an endpoint and generate it similarly.
            'voiceover_url' => '',
        ];
    }

    private function build_creatomate_modifications(int $post_id, array $plan, array $media) : array {
        $s = Utils::get_settings();
        $mapping = Utils::parse_mapping_json($s['creatomate_mapping_json'] ?? '{}');

        $vars = [
            'headline' => (string)($plan['headline'] ?? ''),
            'subhead' => (string)($plan['subhead'] ?? ''),
            'location' => (string)($plan['location'] ?? ''),
            'date' => (string)($plan['date'] ?? ''),
            'ticker' => (string)($plan['ticker'] ?? ''),
            'post_url' => get_permalink($post_id),

            'voiceover_url' => (string)($media['voiceover_url'] ?? ''),
            'image1_url' => (string)($media['image1_url'] ?? ''),
            'video1_url' => (string)($media['video_urls'][0] ?? ''),
            'video2_url' => (string)($media['video_urls'][1] ?? ''),
            'video3_url' => (string)($media['video_urls'][2] ?? ''),
        ];

        $mods = [];
        foreach ($mapping as $key => $tpl) {
            $value = Utils::render_template_string($tpl, $vars);
            // Don't send empty sources unless user wants it
            if ($value === '' && (stripos($key, '.source') !== false)) continue;
            $mods[$key] = $value;
        }

        // If OpenRouter ever returns extra mods you want to support:
        if (!empty($plan['creatomate_mods']) && is_array($plan['creatomate_mods'])) {
            foreach ($plan['creatomate_mods'] as $k => $v) {
                if (is_string($k) && (is_string($v) || is_numeric($v))) $mods[$k] = (string)$v;
            }
        }

        return $mods;
    }
}
