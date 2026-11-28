<?php

declare(strict_types=1);

namespace EventImporter\Sources\Adapters;

use DateTimeImmutable;
use DateTimeZone;
use EventImporter\Http\HttpClient;
use EventImporter\Http\HttpResponse;
use EventImporter\Settings\Settings;
use EventImporter\Sources\SourceAdapterInterface;
use EventImporter\Sources\SourceConfig;
use Exception;

/**
 * Shared helpers. Every adapter is constructed as new Adapter(HttpClient, Settings).
 */
abstract class AbstractAdapter implements SourceAdapterInterface
{
    public function __construct(
        protected readonly HttpClient $http,
        protected readonly Settings $settings,
    ) {
    }

    /**
     * Params common to all adapters; adapters append their own.
     *
     * @return list<array{key: string, label: string, type: string, default?: mixed, help?: string, options?: array<string, string>}>
     */
    protected static function commonParams(): array
    {
        return [
            ['key' => 'language', 'label' => __('Content language', 'event-importer'), 'type' => 'text', 'default' => 'es',
                'help' => __('Language of the source texts (en, es, ...). Only passed to the AI as a hint.', 'event-importer')],
            ['key' => 'default_city', 'label' => __('Default city', 'event-importer'), 'type' => 'text', 'default' => '',
                'help' => __('Used when the city cannot be found in the event data.', 'event-importer')],
            ['key' => 'timezone', 'label' => __('Source timezone', 'event-importer'), 'type' => 'text', 'default' => 'Europe/Madrid',
                'help' => __('For dates without an explicit offset.', 'event-importer')],
            ['key' => 'headers', 'label' => __('Extra HTTP headers (JSON)', 'event-importer'), 'type' => 'json', 'default' => '',
                'help' => __('Optional, e.g. {"locale": "en"}.', 'event-importer')],
            ['key' => 'request_delay', 'label' => __('Delay between requests, s', 'event-importer'), 'type' => 'number', 'default' => '',
                'help' => __('Empty = global setting. Respect the site\'s robots.txt Crawl-delay.', 'event-importer')],
        ];
    }

    protected function param(SourceConfig $source, string $key, mixed $default = null): mixed
    {
        $value = $source->params[$key] ?? null;
        if ($value === null || $value === '') {
            foreach (static::paramsSchema() as $field) {
                if ($field['key'] === $key) {
                    return $field['default'] ?? $default;
                }
            }
            return $default;
        }

        return $value;
    }

    protected function timezone(SourceConfig $source): DateTimeZone
    {
        try {
            return new DateTimeZone((string) $this->param($source, 'timezone', 'Europe/Madrid'));
        } catch (Exception) {
            return new DateTimeZone('Europe/Madrid');
        }
    }

    /** @param array{timeout?: int, accept?: string} $options */
    protected function get(SourceConfig $source, string $url, array $options = []): HttpResponse
    {
        $delay   = $this->param($source, 'request_delay');
        $headers = $this->param($source, 'headers');
        $headers = is_string($headers) ? json_decode($headers, true) : $headers;
        $clean   = [];
        foreach (is_array($headers) ? $headers : [] as $name => $value) {
            if (is_string($name) && is_scalar($value) && preg_match('/^[A-Za-z0-9-]+$/', $name)) {
                $clean[$name] = (string) $value;
            }
        }

        return $this->http->get($url, $options + [
            'delay'   => is_numeric($delay) ? (float) $delay : null,
            'headers' => $clean,
        ]);
    }

    /**
     * Parses a date string; strings with an offset keep it. Date-only strings give hasTime = false.
     *
     * @return array{0: DateTimeImmutable|null, 1: bool} [date, hasTime]
     */
    protected function parseDate(mixed $value, DateTimeZone $tz): array
    {
        if ($value === null || $value === '' || $value === false) {
            return [null, false];
        }
        try {
            if (is_int($value) || (is_string($value) && ctype_digit($value) && strlen($value) >= 9)) {
                return [(new DateTimeImmutable('@' . $value))->setTimezone($tz), true];
            }
            $string  = trim((string) $value);
            $hasTime = (bool) preg_match('/\d{1,2}:\d{2}/', $string);

            return [new DateTimeImmutable($string, $tz), $hasTime];
        } catch (Exception) {
            return [null, false];
        }
    }

    /** HTML -> plain text with paragraph breaks kept. */
    protected static function htmlToText(string $html): string
    {
        $html = preg_replace('#<(br|/p|/div|/li|/h[1-6])\b[^>]*>#i', "\n", $html) ?? $html;
        $text = html_entity_decode(wp_strip_all_tags($html, false), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = preg_replace("/[ \t\x{00A0}]+/u", ' ', $text) ?? $text;
        $text = preg_replace("/\s*\n\s*/", "\n", $text) ?? $text;

        return trim($text);
    }

    protected static function decodeEntities(string $text): string
    {
        return trim(html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    }
}
