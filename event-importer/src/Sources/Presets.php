<?php

declare(strict_types=1);

namespace EventImporter\Sources;

/**
 * Ready-made source configurations (see research/SOURCES.md). Used by "Add source" and `wp eia sources seed`.
 */
final class Presets
{
    /** @return array<string, array{label: string, config: array<string, mixed>}> */
    public static function all(): array
    {
        $presets = [
            'mec_site' => [
                'label'  => __('Any MEC site (WordPress)', 'event-importer'),
                'config' => ['id' => '', 'name' => '', 'adapter' => 'mec_feed', 'url' => 'https://', 'enabled' => true,
                    'interval_minutes' => 360, 'params' => ['mode' => 'rest', 'language' => 'es']],
            ],
            'alicanteturismo' => [
                'label'  => 'alicanteturismo.com (MEC)',
                'config' => ['id' => 'alicanteturismo', 'name' => 'Alicante Turismo', 'adapter' => 'mec_feed',
                    'url' => 'https://alicanteturismo.com', 'enabled' => true, 'interval_minutes' => 360,
                    'params' => ['mode' => 'rest', 'language' => 'es', 'default_city' => 'Alicante']],
            ],
            'torrevieja' => [
                'label'  => 'torrevieja.com (MEC, currently answers HTTP 429)',
                'config' => ['id' => 'torrevieja', 'name' => 'Torrevieja', 'adapter' => 'mec_feed',
                    'url' => 'https://torrevieja.com', 'enabled' => false, 'interval_minutes' => 720,
                    // robots.txt asks for Crawl-delay: 60
                    'params' => ['mode' => 'rest', 'language' => 'en', 'default_city' => 'Torrevieja', 'request_delay' => 60]],
            ],
            'costablanca' => [
                'label'  => 'costablanca.org (JSON API)',
                'config' => [
                    'id'               => 'costablanca',
                    'name'             => 'Costa Blanca',
                    'adapter'          => 'json_api',
                    'url'              => 'https://cmsapi.smartcostablanca.com/event/?attributes=address,location,summary,description,category,startDate,endDate,refDestination,eventType'
                        . '&limit={{limit}}&offset={{offset}}&sort_by=%2BstartDate'
                        . '&filters=%7B%22contentGroup%22:%22Turismo%22,%22startDate%22:%22{{date_from}}%22,%22endDate%22:%22{{date_to}}%22%7D',
                    'enabled'          => true,
                    'interval_minutes' => 360,
                    'params'           => [
                        'pagination' => 'offset',
                        'page_size'  => 50,
                        'max_pages'  => 10,
                        'items_path' => 'result',
                        'total_path' => 'meta.count',
                        // Spanish, like most sources: makes cross-source title matching (dedup) work.
                        // The API takes the language from the "locale" header; a query parameter is ignored.
                        'language'   => 'es',
                        'headers'    => '{"locale": "es"}',
                        'field_map'  => (string) wp_json_encode([
                            'id'          => 'id',
                            'url'         => 'https://www.costablanca.org/es/event/{{slug}}',
                            'title'       => 'name',
                            'description' => 'description|summary',
                            'start'       => 'startDate',
                            'end'         => 'endDate',
                            'city'        => 'address.addressRegion|address.addressLocality|refDestination[0].name',
                            'address'     => 'address.streetAddress',
                            'lat'         => 'location.location.coordinates[0]',
                            'lon'         => 'location.location.coordinates[1]',
                            'categories'  => ['category[].text', 'eventType[].text'],
                        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
                    ],
                ],
            ],
        ];

        /** @var array<string, array{label: string, config: array<string, mixed>}> */
        return apply_filters('eia_source_presets', $presets);
    }

    public static function get(string $key): ?SourceConfig
    {
        $preset = self::all()[$key] ?? null;

        return $preset ? SourceConfig::fromArray($preset['config']) : null;
    }
}
