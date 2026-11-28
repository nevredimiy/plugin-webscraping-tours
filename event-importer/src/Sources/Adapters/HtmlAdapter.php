<?php

declare(strict_types=1);

namespace EventImporter\Sources\Adapters;

use DOMXPath;
use EventImporter\Http\HttpException;
use EventImporter\Sources\EventRef;
use EventImporter\Sources\RawEvent;
use EventImporter\Sources\SourceConfig;
use EventImporter\Sources\Support\DateText;
use EventImporter\Sources\Support\Dom;
use EventImporter\Sources\Support\JsonLd;
use WP_Http;

/**
 * Server-rendered HTML sites: a list page with links to event pages.
 * Event pages are read from schema.org JSON-LD when present; CSS/XPath selectors fill the gaps.
 * JavaScript-only sites are not supported (look for the JSON API they call and use JsonApiAdapter).
 */
final class HtmlAdapter extends AbstractAdapter
{
    public static function type(): string
    {
        return 'html';
    }

    public static function label(): string
    {
        return __('HTML pages (CSS/XPath selectors, JSON-LD)', 'event-importer');
    }

    public static function paramsSchema(): array
    {
        $help = __('CSS subset (tag, .class, #id, [attr=v], "a > b", "a b") or XPath (starts with /). Add @attr to read an attribute: time@datetime.', 'event-importer');

        return array_merge([
            ['key' => 'link_selector', 'label' => __('Event link selector (list page)', 'event-importer'), 'type' => 'text', 'default' => '', 'help' => $help],
            ['key' => 'max_events', 'label' => __('Max events per run', 'event-importer'), 'type' => 'number', 'default' => 30],
            ['key' => 'use_json_ld', 'label' => __('Use JSON-LD (schema.org Event)', 'event-importer'), 'type' => 'checkbox', 'default' => '1'],
            ['key' => 'title_selector', 'label' => __('Title selector', 'event-importer'), 'type' => 'text', 'default' => 'h1'],
            ['key' => 'date_selector', 'label' => __('Start date selector', 'event-importer'), 'type' => 'text', 'default' => ''],
            ['key' => 'end_date_selector', 'label' => __('End date selector', 'event-importer'), 'type' => 'text', 'default' => ''],
            ['key' => 'time_selector', 'label' => __('Start time selector', 'event-importer'), 'type' => 'text', 'default' => ''],
            ['key' => 'date_format', 'label' => __('Date format', 'event-importer'), 'type' => 'text', 'default' => '',
                'help' => __('Optional PHP format (e.g. "d/m/Y"). Empty = auto (es/ca/en month names supported).', 'event-importer')],
            ['key' => 'venue_selector', 'label' => __('Venue selector', 'event-importer'), 'type' => 'text', 'default' => ''],
            ['key' => 'address_selector', 'label' => __('Address selector', 'event-importer'), 'type' => 'text', 'default' => ''],
            ['key' => 'city_selector', 'label' => __('City selector', 'event-importer'), 'type' => 'text', 'default' => ''],
            ['key' => 'description_selector', 'label' => __('Description selector', 'event-importer'), 'type' => 'text', 'default' => ''],
            ['key' => 'category_selector', 'label' => __('Category selector (all matches)', 'event-importer'), 'type' => 'text', 'default' => ''],
        ], self::commonParams());
    }

    public function fetchList(SourceConfig $source): array
    {
        $selector = (string) $this->param($source, 'link_selector');
        if ($selector === '') {
            throw HttpException::invalid($source->url, 'link selector is not configured');
        }

        $response = $this->get($source, $source->url, ['accept' => 'text/html']);
        $xpath    = Dom::load($response->body);
        $max      = max(1, (int) $this->param($source, 'max_events'));
        $refs     = [];

        foreach (Dom::query($xpath, $selector) as $node) {
            $href = $node instanceof \DOMElement ? $node->getAttribute('href') : '';
            if ($href === '' || str_starts_with($href, '#') || str_starts_with($href, 'javascript:')) {
                continue;
            }
            $url = WP_Http::make_absolute_url($href, $source->url);
            $id  = (string) preg_replace('/[?#].*$/', '', (string) wp_parse_url($url, PHP_URL_PATH));
            if (isset($refs[$id])) {
                continue;
            }
            // The list card text (title, date) is the best cheap change indicator we have.
            $card = trim(preg_replace('/\s+/u', ' ', (string) ($node->parentNode->textContent ?? $node->textContent)) ?? '');
            $refs[$id] = new EventRef($id, $url, sha1($url . '|' . $card), ['card_text' => mb_substr($card, 0, 500)]);

            if (count($refs) >= $max) {
                break;
            }
        }

        return array_values($refs);
    }

    public function fetchEvent(SourceConfig $source, EventRef $ref): RawEvent
    {
        $response = $this->get($source, $ref->url, ['accept' => 'text/html']);
        $xpath    = Dom::load($response->body);
        $tz       = $this->timezone($source);
        $ld       = $this->param($source, 'use_json_ld') ? (JsonLd::findEvent($xpath) ?? []) : [];
        $sel      = fn (string $key): string => (string) $this->param($source, $key);

        // JSON-LD first.
        [$start, $hasStartTime] = $this->parseDate($ld['startDate'] ?? null, $tz);
        [$end, $hasEndTime]     = $this->parseDate($ld['endDate'] ?? null, $tz);
        $location = is_array($ld['location'] ?? null) ? $ld['location'] : [];
        $address  = $location['address'] ?? '';
        $title    = self::decodeEntities((string) ($ld['name'] ?? ''));
        $venue    = (string) ($location['name'] ?? '');
        $city     = is_array($address) ? (string) ($address['addressLocality'] ?? '') : '';
        $street   = is_array($address) ? trim(($address['streetAddress'] ?? '') . ', ' . ($address['postalCode'] ?? ''), ' ,') : (string) $address;
        $desc     = self::htmlToText((string) ($ld['description'] ?? ''));

        // Selectors override / fill the gaps.
        $title = $this->pick($xpath, $sel('title_selector'), $title);
        $venue = $this->pick($xpath, $sel('venue_selector'), $venue);
        $city  = $this->pick($xpath, $sel('city_selector'), $city);
        $street = $this->pick($xpath, $sel('address_selector'), $street);

        if ($sel('description_selector') !== '') {
            $nodes = Dom::query($xpath, $sel('description_selector'));
            if ($nodes !== []) {
                $desc = self::htmlToText(Dom::innerHtml($nodes[0]));
            }
        }

        if ($sel('date_selector') !== '') {
            $dateText = Dom::value($xpath, $sel('date_selector'));
            $timeText = $sel('time_selector') !== '' ? Dom::value($xpath, $sel('time_selector')) : '';
            [$parsed, $parsedHasTime] = DateText::parse(trim($dateText . ' ' . $timeText), $tz, $sel('date_format'));
            if ($parsed !== null) {
                [$start, $hasStartTime] = [$parsed, $parsedHasTime];
            }
        }
        if ($sel('end_date_selector') !== '') {
            [$parsed, $parsedHasTime] = DateText::parse(Dom::value($xpath, $sel('end_date_selector')), $tz, $sel('date_format'));
            if ($parsed !== null) {
                [$end, $hasEndTime] = [$parsed, $parsedHasTime];
            }
        }

        $categories = $sel('category_selector') !== '' ? Dom::values($xpath, $sel('category_selector')) : [];

        return new RawEvent(
            externalId: $ref->externalId,
            url: $ref->url,
            title: $title,
            description: $desc,
            start: $start,
            end: $end ?? $start,
            hasStartTime: $hasStartTime,
            hasEndTime: $end !== null && $hasEndTime,
            venue: $venue,
            address: $street,
            city: $city,
            categories: array_values(array_unique($categories)),
            language: (string) $this->param($source, 'language'),
            extra: ['json_ld' => $ld !== []],
        );
    }

    private function pick(DOMXPath $xpath, string $selector, string $fallback): string
    {
        if ($selector === '') {
            return $fallback;
        }
        $value = Dom::value($xpath, $selector);

        return $value !== '' ? $value : $fallback;
    }
}
