<?php

declare(strict_types=1);

namespace EventImporter\Settings;

/**
 * Plugin settings stored in one option (array). Missing keys fall back to defaults().
 * Sources are stored separately (see Sources\SourceRepository).
 */
final class Settings
{
    public const OPTION = 'eia_settings';

    public const PUBLISH_DRAFT   = 'draft';   // create drafts, editor reviews and publishes
    public const PUBLISH_PUBLISH = 'publish'; // publish immediately

    /** @var array<string, mixed>|null */
    private ?array $cache = null;

    /** @return array<string, mixed> */
    public static function defaults(): array
    {
        return [
            'general' => [
                'tick_interval'       => 15 * MINUTE_IN_SECONDS, // how often due sources are checked
                'horizon_days'        => 60,   // import events starting within N days
                'max_duration_days'   => 31,   // longer "events" are rejected (attractions, seasons)
                'exhibition_max_days' => 366,  // ...except exhibitions, detected by these word prefixes:
                'exhibition_keywords' => ['exposici', 'exhibici', 'exhibit', 'muestra', 'mostra'],
                'request_delay'       => 2,    // seconds between requests to the same host
                'http_timeout'        => 20,
                'log_level'           => 'info',
                'log_retention_days'  => 30,
            ],
            'publishing' => [
                'mode'        => self::PUBLISH_DRAFT,
                'languages'   => ['en', 'es', 'ru'],
                'author_id'   => 0,       // 0 = first administrator
                'link_source' => false,   // fill MEC "More info" with the source page URL
                'link_title'  => '',
            ],
            'ai' => [
                'provider'         => 'anthropic',       // anthropic|openai (eia_ai_providers filter)
                'model'            => 'claude-opus-5-5',
                'api_key'          => '',                // overridden by the EIA_AI_API_KEY constant
                'effort'           => 'medium',          // Anthropic output_config.effort; '' = model default
                'refusal_fallback' => true,              // Anthropic server-side fallback on refusals
                'timeout'          => 120,               // seconds per HTTP request
                'max_retries'      => 2,                 // in-process retries per request
                'max_tokens'       => 16000,
                'price_input'      => 4.0,               // USD per 1M tokens, for the cost estimate only
                'price_output'     => 20.0,
            ],
            'dedup' => [
                'title_similarity'  => 85, // % at/above which events with same date + city are duplicates
                'review_similarity' => 65, // % between this and title_similarity goes to manual review
            ],
            'banner' => [
                'enabled'    => true,
                'width'      => 1200,
                'height'     => 630,
                'color_from' => '#0b4f6c',
                'color_to'   => '#01baef',
                'text_color' => '#ffffff',
                'brand_text' => '',   // top line; empty = site name
                'quality'    => 88,   // JPEG
            ],
            // source category (lowercase) => MEC mec_category term ID (default language)
            'category_map' => [],
        ];
    }

    /** @return array<string, mixed> */
    public function all(): array
    {
        if ($this->cache === null) {
            $stored      = get_option(self::OPTION, []);
            $this->cache = self::merge(self::defaults(), is_array($stored) ? $stored : []);
        }

        return $this->cache;
    }

    /** Dot-path access: get('ai.model'). */
    public function get(string $path, mixed $default = null): mixed
    {
        $value = $this->all();
        foreach (explode('.', $path) as $key) {
            if (!is_array($value) || !array_key_exists($key, $value)) {
                return $default;
            }
            $value = $value[$key];
        }

        return $value;
    }

    /** @param array<string, mixed> $values Partial settings, merged into the stored ones. */
    public function update(array $values): void
    {
        // Store only overrides: defaults stay in code, so plugin updates can change them.
        $stored = get_option(self::OPTION, []);
        update_option(self::OPTION, self::merge(is_array($stored) ? $stored : [], $values), false);
        $this->cache = null;
    }

    /** Replaces a whole top-level section (update() merges maps, so removed keys would survive). */
    public function replace(string $section, mixed $value): void
    {
        $stored = get_option(self::OPTION, []);
        $stored = is_array($stored) ? $stored : [];
        $stored[$section] = $value;
        update_option(self::OPTION, $stored, false);
        $this->cache = null;
    }

    /**
     * Recursive merge for maps; lists (e.g. keywords) are replaced as a whole, not merged by index.
     *
     * @param array<mixed> $base
     * @param array<mixed> $override
     * @return array<mixed>
     */
    private static function merge(array $base, array $override): array
    {
        foreach ($override as $key => $value) {
            $base[$key] = is_array($value) && isset($base[$key]) && is_array($base[$key])
                && !array_is_list($value) && !array_is_list($base[$key])
                ? self::merge($base[$key], $value)
                : $value;
        }

        return $base;
    }
}
