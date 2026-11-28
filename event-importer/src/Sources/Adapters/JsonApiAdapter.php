<?php

declare(strict_types=1);

namespace EventImporter\Sources\Adapters;

use DateTimeImmutable;
use DateTimeZone;
use EventImporter\Http\HttpException;
use EventImporter\Sources\EventRef;
use EventImporter\Sources\RawEvent;
use EventImporter\Sources\SourceConfig;
use EventImporter\Sources\Support\JsonPath;

/**
 * Generic JSON API source configured with a URL template and a field map (see Sources\Support\JsonPath).
 *
 * URL placeholders (values are URL-encoded):
 *   {{offset}} {{limit}} {{page}}       pagination
 *   {{date_from}} {{date_to}}           import window, ISO 8601 UTC ("2026-11-28T00:00:00.000+00:00")
 *   {{date_from_ymd}} {{date_to_ymd}}   same as Y-m-d
 */
final class JsonApiAdapter extends AbstractAdapter
{
    /** Field map keys understood by fetchEvent(). */
    public const FIELDS = ['id', 'url', 'title', 'description', 'start', 'end', 'venue', 'address', 'city',
        'lat', 'lon', 'categories', 'organizer', 'image'];

    public static function type(): string
    {
        return 'json_api';
    }

    public static function label(): string
    {
        return __('JSON API (URL template + field map)', 'event-importer');
    }

    public static function paramsSchema(): array
    {
        return array_merge([
            ['key' => 'pagination', 'label' => __('Pagination', 'event-importer'), 'type' => 'select', 'default' => 'offset',
                'options' => ['offset' => 'offset / limit', 'page' => 'page number (1-based)', 'none' => 'none']],
            ['key' => 'page_size', 'label' => __('Page size', 'event-importer'), 'type' => 'number', 'default' => 50],
            ['key' => 'max_pages', 'label' => __('Max pages', 'event-importer'), 'type' => 'number', 'default' => 10],
            ['key' => 'items_path', 'label' => __('Items path', 'event-importer'), 'type' => 'text', 'default' => '',
                'help' => __('Path to the list of events in the response, e.g. "result" or "data.items". Empty = the response is the list.', 'event-importer')],
            ['key' => 'total_path', 'label' => __('Total count path', 'event-importer'), 'type' => 'text', 'default' => '',
                'help' => __('Optional, e.g. "meta.count". Stops pagination early.', 'event-importer')],
            ['key' => 'field_map', 'label' => __('Field map (JSON)', 'event-importer'), 'type' => 'json', 'default' => '{}',
                'help' => __('Keys: id, url, title, description, start, end, venue, address, city, lat, lon, categories, organizer, image. Values: paths like "a.b", "list[0].x", "list[].x", fallbacks "a|b", templates "https://site/{{slug}}", or a JSON array of paths to merge.', 'event-importer')],
        ], self::commonParams());
    }

    public function fetchList(SourceConfig $source): array
    {
        $map        = $this->fieldMap($source);
        $pagination = (string) $this->param($source, 'pagination');
        $pageSize   = max(1, (int) $this->param($source, 'page_size'));
        $maxPages   = $pagination === 'none' ? 1 : max(1, (int) $this->param($source, 'max_pages'));
        $itemsPath  = (string) $this->param($source, 'items_path');
        $totalPath  = (string) $this->param($source, 'total_path');
        $refs       = [];

        for ($page = 1; $page <= $maxPages; $page++) {
            $url  = $this->buildUrl($source, ['offset' => ($page - 1) * $pageSize, 'limit' => $pageSize, 'page' => $page]);
            $data = $this->get($source, $url, ['accept' => 'application/json'])->json();

            $items = $itemsPath === '' ? $data : JsonPath::get($data, $itemsPath);
            if (!is_array($items)) {
                throw HttpException::invalid($url, sprintf('items path "%s" is not a list', $itemsPath));
            }

            foreach ($items as $item) {
                if (!is_array($item)) {
                    continue;
                }
                $id = JsonPath::string(JsonPath::get($item, $map['id'] ?? 'id'));
                if ($id === '') {
                    continue;
                }
                $refs[] = new EventRef(
                    externalId: $id,
                    url: JsonPath::string(JsonPath::get($item, $map['url'] ?? '')),
                    version: sha1((string) wp_json_encode($item)),
                    payload: $item,
                );
            }

            $total = $totalPath !== '' ? (int) JsonPath::string(JsonPath::get($data, $totalPath)) : null;
            if (count($items) < $pageSize || ($total !== null && $page * $pageSize >= $total)) {
                break;
            }
        }

        return $refs;
    }

    public function fetchEvent(SourceConfig $source, EventRef $ref): RawEvent
    {
        $map  = $this->fieldMap($source);
        $item = $ref->payload;
        $tz   = $this->timezone($source);
        $get  = static fn (string $field): string => isset($map[$field]) ? JsonPath::string(JsonPath::get($item, $map[$field])) : '';

        [$start, $hasStartTime] = $this->parseDate($get('start'), $tz);
        [$end, $hasEndTime]     = $this->parseDate($get('end'), $tz);

        $categories = isset($map['categories']) ? JsonPath::get($item, $map['categories']) : [];
        $categories = is_array($categories) ? $categories : [$categories];
        $description = $get('description');

        return new RawEvent(
            externalId: $ref->externalId,
            url: $ref->url,
            title: self::decodeEntities($get('title')),
            description: str_contains($description, '<') ? self::htmlToText($description) : $description,
            start: $start,
            end: $end ?? $start,
            hasStartTime: $hasStartTime,
            hasEndTime: $end !== null && $hasEndTime,
            venue: $get('venue'),
            address: $get('address'),
            city: $get('city'),
            lat: is_numeric($get('lat')) ? (float) $get('lat') : null,
            lon: is_numeric($get('lon')) ? (float) $get('lon') : null,
            categories: array_values(array_filter(array_map(static fn ($c): string => is_scalar($c) ? trim((string) $c) : '', $categories))),
            organizer: $get('organizer'),
            imageUrl: $get('image'),
            language: (string) $this->param($source, 'language'),
        );
    }

    /** @param array<string, int> $paging */
    private function buildUrl(SourceConfig $source, array $paging): string
    {
        $utc     = new DateTimeZone('UTC');
        $from    = (new DateTimeImmutable('today', $this->timezone($source)))->setTimezone($utc);
        $to      = $from->modify('+' . max(1, (int) $this->settings->get('general.horizon_days')) . ' days');
        $values  = $paging + [
            'date_from'     => $from->format('Y-m-d\TH:i:s.000+00:00'),
            'date_to'       => $to->format('Y-m-d\TH:i:s.000+00:00'),
            'date_from_ymd' => $from->format('Y-m-d'),
            'date_to_ymd'   => $to->format('Y-m-d'),
        ];

        return (string) preg_replace_callback('/\{\{\s*(\w+)\s*\}\}/', static function (array $m) use ($values): string {
            return array_key_exists($m[1], $values) ? rawurlencode((string) $values[$m[1]]) : $m[0];
        }, $source->url);
    }

    /** @return array<string, mixed> */
    private function fieldMap(SourceConfig $source): array
    {
        $map = $this->param($source, 'field_map');
        if (is_string($map)) {
            $map = json_decode($map, true);
        }

        return is_array($map) ? $map : [];
    }
}
