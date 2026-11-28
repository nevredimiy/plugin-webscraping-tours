<?php

declare(strict_types=1);

namespace EventImporter\Sources\Adapters;

use DateTimeImmutable;
use DateTimeZone;
use EventImporter\Http\HttpException;
use EventImporter\Sources\EventRef;
use EventImporter\Sources\RawEvent;
use EventImporter\Sources\SourceConfig;
use EventImporter\Sources\Support\ICalParser;
use SimpleXMLElement;

/**
 * Any WordPress site running Modern Events Calendar. Only the site URL is needed.
 *
 * Mode "rest" (default, see research/SOURCES.md):
 *   list:   /wp-json/wp/v2/mec-events  (all events, paginated; title, content, modified)
 *   detail: /?method=ical&id=ID        (dates in the site timezone, RRULE, location, organizer, categories)
 * Mode "rss" (fallback for sites with the REST API closed):
 *   /feed/?post_type=mec-events — only the next ~10 occurrences, MEC adds mec:startDate etc.
 */
final class MecFeedAdapter extends AbstractAdapter
{
    private const MEC_NS = 'http://webnus.net/rss/mec/';

    public static function type(): string
    {
        return 'mec_feed';
    }

    public static function label(): string
    {
        return __('Modern Events Calendar site (WordPress)', 'event-importer');
    }

    public static function paramsSchema(): array
    {
        return array_merge([
            ['key' => 'mode', 'label' => __('Mode', 'event-importer'), 'type' => 'select', 'default' => 'rest',
                'options' => ['rest' => 'REST API + iCal (all events)', 'rss' => 'RSS feed (next ~10 occurrences only)']],
            ['key' => 'per_page', 'label' => __('REST page size', 'event-importer'), 'type' => 'number', 'default' => 100],
            ['key' => 'max_pages', 'label' => __('Max REST pages', 'event-importer'), 'type' => 'number', 'default' => 10],
            ['key' => 'feed_path', 'label' => __('RSS feed path', 'event-importer'), 'type' => 'text',
                'default' => '/feed/?post_type=mec-events', 'help' => __('E.g. /en/feed/?post_type=mec-events for a language version.', 'event-importer')],
        ], self::commonParams());
    }

    public function fetchList(SourceConfig $source): array
    {
        return $this->param($source, 'mode') === 'rss' ? $this->listFromRss($source) : $this->listFromRest($source);
    }

    public function fetchEvent(SourceConfig $source, EventRef $ref): RawEvent
    {
        if (($ref->payload['mode'] ?? '') === 'rss') {
            return $this->eventFromRss($source, $ref);
        }

        $url      = $this->base($source) . '/?method=ical&id=' . rawurlencode($ref->externalId);
        $response = $this->get($source, $url, ['accept' => 'text/calendar,*/*']);
        $events   = ICalParser::events($response->body);
        if ($events === []) {
            throw HttpException::invalid($url, 'no VEVENT in iCal export');
        }
        $ical = $events[0];
        $tz   = $this->timezone($source);

        [$start, $startIsDate] = ICalParser::dateTime(ICalParser::prop($ical, 'DTSTART'), $tz);
        [$end, $endIsDate]     = ICalParser::dateTime(ICalParser::prop($ical, 'DTEND'), $tz);

        $hasStartTime = !$startIsDate;
        $hasEndTime   = !$endIsDate;
        if ($endIsDate && $end !== null && $start !== null && $end > $start) {
            $end = $end->modify('-1 day'); // DTEND;VALUE=DATE is exclusive
        }
        if ($start !== null && $end !== null && $hasStartTime && $end == $start) {
            $hasEndTime = false; // MEC writes DTEND = DTSTART when there is no end time
        }

        $exdates = [];
        foreach ($ical['EXDATE'] ?? [] as $prop) {
            foreach (explode(',', $prop['value']) as $value) {
                [$date] = ICalParser::dateTime(['value' => $value, 'params' => $prop['params']], $tz);
                if ($date !== null) {
                    $exdates[] = $date->setTimezone($tz)->format('Y-m-d');
                }
            }
        }

        $organizerProp = ICalParser::prop($ical, 'ORGANIZER');
        $categories    = array_values(array_filter(array_map('trim', explode(',', ICalParser::text($ical, 'CATEGORIES')))));
        $title         = self::decodeEntities((string) ($ref->payload['title'] ?? '')) ?: ICalParser::text($ical, 'SUMMARY');
        $content       = (string) ($ref->payload['content'] ?? '');
        $attach        = ICalParser::prop($ical, 'ATTACH');

        return new RawEvent(
            externalId: $ref->externalId,
            url: $ref->url ?: ICalParser::text($ical, 'URL'),
            title: $title,
            description: $content !== '' ? self::htmlToText($content) : ICalParser::text($ical, 'DESCRIPTION'),
            start: $start,
            end: $end ?? $start,
            hasStartTime: $hasStartTime,
            hasEndTime: $hasEndTime && $end !== null,
            rrule: ICalParser::text($ical, 'RRULE') ?: null,
            exdates: $exdates,
            address: ICalParser::text($ical, 'LOCATION'),
            categories: $categories,
            organizer: trim((string) ($organizerProp['params']['CN'] ?? '')),
            organizerEmail: $organizerProp ? (string) preg_replace('/^mailto:/i', '', $organizerProp['value']) : '',
            imageUrl: $attach['value'] ?? '',
            language: (string) $this->param($source, 'language'),
            extra: ['ical_uid' => ICalParser::text($ical, 'UID')],
        );
    }

    /** @return list<EventRef> */
    private function listFromRest(SourceConfig $source): array
    {
        $perPage  = max(1, min(100, (int) $this->param($source, 'per_page')));
        $maxPages = max(1, (int) $this->param($source, 'max_pages'));
        $refs     = [];

        for ($page = 1; $page <= $maxPages; $page++) {
            $url = add_query_arg([
                'per_page' => $perPage,
                'page'     => $page,
                'orderby'  => 'modified',
                'order'    => 'desc',
                '_fields'  => 'id,link,modified_gmt,title,content,mec_category',
            ], $this->base($source) . '/wp-json/wp/v2/mec-events');

            $response = $this->get($source, $url, ['accept' => 'application/json']);
            foreach ($response->json() as $item) {
                if (!is_array($item) || empty($item['id'])) {
                    continue;
                }
                $refs[] = new EventRef(
                    externalId: (string) $item['id'],
                    url: (string) ($item['link'] ?? ''),
                    version: (string) ($item['modified_gmt'] ?? sha1((string) wp_json_encode($item))),
                    payload: [
                        'mode'    => 'rest',
                        'title'   => (string) ($item['title']['rendered'] ?? ''),
                        'content' => (string) ($item['content']['rendered'] ?? ''),
                    ],
                );
            }

            if ($page >= (int) $response->header('x-wp-totalpages')) {
                break;
            }
        }

        return $refs;
    }

    /** @return list<EventRef> */
    private function listFromRss(SourceConfig $source): array
    {
        $url      = $this->base($source) . '/' . ltrim((string) $this->param($source, 'feed_path'), '/');
        $response = $this->get($source, $url, ['accept' => 'application/rss+xml,application/xml,*/*']);

        $previous = libxml_use_internal_errors(true);
        $xml      = simplexml_load_string($response->body, SimpleXMLElement::class, LIBXML_NONET | LIBXML_NOCDATA);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
        if ($xml === false || !isset($xml->channel)) {
            throw HttpException::invalid($url, 'not an RSS feed');
        }

        $refs = [];
        foreach ($xml->channel->item as $item) {
            $mec  = $item->children(self::MEC_NS);
            $guid = (string) $item->guid;
            $link = (string) $item->link;
            // guid is "...?post_type=mec-events&p=123" or the permalink.
            $id = preg_match('/[?&]p=(\d+)/', $guid, $m) ? $m[1] : (string) preg_replace('/[?#].*$/', '', $guid ?: $link);

            $payload = [
                'mode'       => 'rss',
                'title'      => (string) $item->title,
                'content'    => (string) $item->children('http://purl.org/rss/1.0/modules/content/')->encoded,
                'start_date' => (string) $mec->startDate,
                'start_hour' => (string) $mec->startHour,
                'end_date'   => (string) $mec->endDate,
                'end_hour'   => (string) $mec->endHour,
                'location'   => (string) $mec->location,
                'category'   => (string) $mec->category,
            ];
            // One event can appear as several occurrences: make the id occurrence-specific.
            $refs[] = new EventRef($id . '@' . $payload['start_date'], $link, sha1((string) wp_json_encode($payload)), $payload);
        }

        return $refs;
    }

    private function eventFromRss(SourceConfig $source, EventRef $ref): RawEvent
    {
        $p  = $ref->payload;
        $tz = $this->timezone($source);

        [$start, $hasStartTime] = $this->dateWithHour((string) $p['start_date'], (string) $p['start_hour'], $tz);
        [$end, $hasEndTime]     = $this->dateWithHour((string) ($p['end_date'] ?: $p['start_date']), (string) $p['end_hour'], $tz);

        return new RawEvent(
            externalId: $ref->externalId,
            url: $ref->url,
            title: self::decodeEntities((string) $p['title']),
            description: self::htmlToText((string) $p['content']),
            start: $start,
            end: $end ?? $start,
            hasStartTime: $hasStartTime,
            hasEndTime: $hasEndTime,
            venue: (string) $p['location'],
            categories: array_values(array_filter(array_map('trim', explode(',', (string) $p['category'])))),
            language: (string) $this->param($source, 'language'),
        );
    }

    /**
     * MEC writes a localized "All day" text (e.g. "Evento de todo el día") instead of an hour.
     *
     * @return array{0: DateTimeImmutable|null, 1: bool}
     */
    private function dateWithHour(string $date, string $hour, DateTimeZone $tz): array
    {
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
            return [null, false];
        }
        if (preg_match('/^(\d{1,2}):(\d{2})\s*(am|pm)?$/i', trim($hour), $m)) {
            $h        = (int) $m[1];
            $meridiem = strtolower($m[3] ?? '');
            if ($meridiem === 'pm' && $h < 12) {
                $h += 12;
            } elseif ($meridiem === 'am' && $h === 12) {
                $h = 0;
            }
            $value = DateTimeImmutable::createFromFormat('!Y-m-d H:i', sprintf('%s %02d:%s', $date, $h, $m[2]), $tz);
            return [$value ?: null, true];
        }
        $value = DateTimeImmutable::createFromFormat('!Y-m-d', $date, $tz);

        return [$value ?: null, false];
    }

    private function base(SourceConfig $source): string
    {
        return untrailingslashit($source->url);
    }
}
