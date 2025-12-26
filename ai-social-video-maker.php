<?php
/**
 * Plugin Name: AI Social Video Maker (OpenRouter + Creatomate)
 * Description: Automatically turns WordPress posts into social videos using OpenRouter for scripting/prompts and Creatomate for rendering. Includes a cronless scheduler (admin heartbeat + frontend async).
 * Version: 1.0.0
 * Author: Sawah Solutions
 * Requires at least: 5.8
 * Requires PHP: 7.4
 */

if (!defined('ABSPATH')) { exit; }

define('ASVM_VERSION', '1.0.0');
define('ASVM_PLUGIN_FILE', __FILE__);
define('ASVM_PLUGIN_DIR', plugin_dir_path(__FILE__));
define('ASVM_PLUGIN_URL', plugin_dir_url(__FILE__));

require_once ASVM_PLUGIN_DIR . 'includes/class-asvm-utils.php';
require_once ASVM_PLUGIN_DIR . 'includes/class-asvm-db.php';
require_once ASVM_PLUGIN_DIR . 'includes/class-asvm-openrouter.php';
require_once ASVM_PLUGIN_DIR . 'includes/class-asvm-media.php';
require_once ASVM_PLUGIN_DIR . 'includes/class-asvm-creatomate.php';
require_once ASVM_PLUGIN_DIR . 'includes/class-asvm-runner.php';
require_once ASVM_PLUGIN_DIR . 'includes/class-asvm-scheduler.php';
require_once ASVM_PLUGIN_DIR . 'includes/class-asvm-admin.php';
require_once ASVM_PLUGIN_DIR . 'includes/class-asvm-webhook.php';

register_activation_hook(__FILE__, function() {
    \ASVM\DB::install();
});

register_deactivation_hook(__FILE__, function() {
    // No WP-Cron events are used by default.
});

add_action('plugins_loaded', function() {
    new \ASVM\Admin();
    new \ASVM\Webhook();
    new \ASVM\Scheduler(
        new \ASVM\OpenRouter(),
        new \ASVM\Media(),
        new \ASVM\Creatomate()
    );
});
