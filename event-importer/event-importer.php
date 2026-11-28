<?php
/**
 * Plugin Name:       Event Importer
 * Description:       Collects regional events from external sources, rewrites and translates them with AI, removes duplicates and publishes them to Modern Events Calendar.
 * Version:           0.1.0
 * Requires at least: 6.5
 * Requires PHP:      8.1
 * License:           GPL-2.0-or-later
 * Text Domain:       event-importer
 * Domain Path:       /languages
 */

// Keep this file parseable by old PHP versions so the version check below can show a notice.

if (!defined('ABSPATH')) {
    exit;
}

define('EIA_VERSION', '0.1.0');
define('EIA_FILE', __FILE__);
define('EIA_DIR', plugin_dir_path(__FILE__));
define('EIA_URL', plugin_dir_url(__FILE__));

if (version_compare(PHP_VERSION, '8.1', '<') || !is_readable(EIA_DIR . 'vendor/autoload.php')) {
    add_action('admin_notices', function () {
        $message = version_compare(PHP_VERSION, '8.1', '<')
            ? sprintf('Event Importer requires PHP 8.1 or newer. Current version: %s.', PHP_VERSION)
            : 'Event Importer: dependencies are missing. Run "composer install" in the plugin folder or install a release build.';
        printf('<div class="notice notice-error"><p>%s</p></div>', esc_html($message));
    });
    return;
}

require_once EIA_DIR . 'vendor/autoload.php';

// Action Scheduler must be loaded directly from the plugin file (before plugins_loaded):
// it picks the newest copy among all plugins that bundle it.
require_once EIA_DIR . 'vendor/woocommerce/action-scheduler/action-scheduler.php';

register_activation_hook(__FILE__, ['EventImporter\\Activator', 'activate']);
register_deactivation_hook(__FILE__, ['EventImporter\\Activator', 'deactivate']);

add_action('plugins_loaded', function () {
    EventImporter\Plugin::instance()->boot();
});
