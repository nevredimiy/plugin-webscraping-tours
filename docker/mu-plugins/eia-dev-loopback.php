<?php
/**
 * Plugin Name: EIA dev loopback fix
 * Description: Local Docker only. Routes HTTP requests addressed to the public host:port
 *              (e.g. localhost:8080) to the web container (wordpress:80), so that
 *              WP-Cron, Action Scheduler async runner and Site Health loopback work.
 */

if (!defined('ABSPATH') || wp_get_environment_type() !== 'local') {
    return;
}

add_action('http_api_curl', static function ($handle, array $args, string $url): void {
    $home = wp_parse_url(home_url());
    $host = $home['host'] ?? '';
    $port = (int) ($home['port'] ?? 80);

    $reqPort = (int) (wp_parse_url($url, PHP_URL_PORT) ?: 80);
    if ($host === '' || $port === 80 || wp_parse_url($url, PHP_URL_HOST) !== $host || $reqPort !== $port) {
        return;
    }

    // "HOST:PORT:CONNECT-TO-HOST:CONNECT-TO-PORT"
    // "wordpress" is the compose service name: reachable from both web and wpcli containers.
    curl_setopt($handle, CURLOPT_CONNECT_TO, [sprintf('%s:%d:wordpress:80', $host, $port)]);
}, 10, 3);
