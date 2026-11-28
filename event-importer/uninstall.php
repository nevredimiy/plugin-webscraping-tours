<?php
/**
 * Removes plugin tables, options and queued jobs. Posts created in MEC are kept.
 */

if (!defined('WP_UNINSTALL_PLUGIN')) {
    exit;
}

global $wpdb;

foreach (['eia_events', 'eia_logs', 'eia_runs'] as $table) {
    $wpdb->query("DROP TABLE IF EXISTS `{$wpdb->prefix}{$table}`"); // phpcs:ignore WordPress.DB.PreparedSQL
}

foreach (['eia_settings', 'eia_sources', 'eia_source_state', 'eia_db_version', 'eia_schedule_marker', 'eia_ai_usage'] as $option) {
    delete_option($option);
}
$wpdb->query($wpdb->prepare("DELETE FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like('eia_lock_') . '%'));

// The plugin (and so Action Scheduler) is not loaded during uninstall: clean its tables directly.
$actions = $wpdb->prefix . 'actionscheduler_actions';
$groups  = $wpdb->prefix . 'actionscheduler_groups';
$logs    = $wpdb->prefix . 'actionscheduler_logs';

if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $actions)) === $actions) {
    $groupId = (int) $wpdb->get_var($wpdb->prepare("SELECT group_id FROM {$groups} WHERE slug = %s", 'event-importer'));
    if ($groupId > 0) {
        $wpdb->query($wpdb->prepare(
            "DELETE l FROM {$logs} l INNER JOIN {$actions} a ON a.action_id = l.action_id WHERE a.group_id = %d",
            $groupId
        ));
        $wpdb->query($wpdb->prepare("DELETE FROM {$actions} WHERE group_id = %d", $groupId));
        $wpdb->query($wpdb->prepare("DELETE FROM {$groups} WHERE group_id = %d", $groupId));
    }
}
