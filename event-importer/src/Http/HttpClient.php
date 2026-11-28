<?php

declare(strict_types=1);

namespace EventImporter\Http;

use EventImporter\Settings\Settings;

/**
 * GET-only HTTP client for source sites.
 *
 * - Uses wp_safe_remote_get(): URLs come from admin settings, so local/private hosts are refused.
 * - Polite throttling: at least N seconds between requests to the same host, also across
 *   background jobs (last request time is shared through a transient).
 * - Identifies itself honestly in the User-Agent.
 */
final class HttpClient
{
    private const MAX_BODY_BYTES = 8 * 1024 * 1024;
    private const MAX_WAIT       = 30.0;

    public function __construct(private readonly Settings $settings)
    {
    }

    /**
     * @param array{delay?: float|int|null, timeout?: int, accept?: string, headers?: array<string, string>} $options
     */
    public function get(string $url, array $options = []): HttpResponse
    {
        $host = (string) wp_parse_url($url, PHP_URL_HOST);
        if ($host === '') {
            throw HttpException::invalid($url, 'URL has no host');
        }

        $delay = $options['delay'] ?? null;
        $this->throttle($host, $delay === null ? (float) $this->settings->get('general.request_delay') : (float) $delay);

        $response = wp_safe_remote_get($url, [
            'timeout'             => $options['timeout'] ?? (int) $this->settings->get('general.http_timeout'),
            'redirection'         => 3,
            'limit_response_size' => self::MAX_BODY_BYTES,
            'user-agent'          => self::userAgent(),
            'headers'             => array_merge([
                'Accept'          => $options['accept'] ?? '*/*',
                'Accept-Language' => 'en,es;q=0.8',
            ], $options['headers'] ?? []),
        ]);

        if (is_wp_error($response)) {
            throw HttpException::network($url, $response->get_error_message());
        }

        $status = (int) wp_remote_retrieve_response_code($response);
        if ($status >= 400) {
            throw HttpException::status($url, $status);
        }

        $headers = [];
        foreach (wp_remote_retrieve_headers($response) as $name => $value) {
            $headers[strtolower((string) $name)] = is_array($value) ? implode(', ', $value) : (string) $value;
        }

        return new HttpResponse($url, $status, (string) wp_remote_retrieve_body($response), $headers);
    }

    public static function userAgent(): string
    {
        return sprintf('EventImporter/%s (WordPress; +%s)', EIA_VERSION, home_url('/'));
    }

    private function throttle(string $host, float $delay): void
    {
        if ($delay <= 0) {
            return;
        }

        $key  = 'eia_http_' . md5($host);
        $last = (float) get_transient($key);
        $wait = $last + $delay - microtime(true);

        if ($wait > 0) {
            usleep((int) (min($wait, self::MAX_WAIT) * 1_000_000));
        }

        set_transient($key, (string) microtime(true), max(60, (int) ceil($delay) * 2));
    }
}
