<?php

declare(strict_types=1);

namespace EventImporter\Normalization;

use DateTimeImmutable;
use DateTimeZone;
use EventImporter\Publishing\CategoryMapper;
use EventImporter\Settings\Settings;
use EventImporter\Sources\RawEvent;
use EventImporter\Sources\SourceConfig;
use InvalidArgumentException;

/**
 * RawEvent -> NormalizedEvent (or a rejection with a reason code).
 *
 * - converts dates to Europe/Madrid; midnight times mean "no time" (sources store date-only values as 00:00);
 * - recurring events: dense bounded rules (daily festival, Tue-Sun exhibition) become one multi-day event,
 *   other rules give the nearest occurrence that has not ended yet;
 * - filters: past, beyond the import horizon, longer than max_duration_days (exhibitions: exhibition_max_days);
 * - city: source value -> address -> venue -> source default, canonicalized via CityDirectory;
 * - categories: mapped to MEC term IDs with the category_map setting (again at publishing time).
 */
final class Normalizer
{
    public const TIMEZONE = 'Europe/Madrid';

    private const MAX_DESCRIPTION = 6000;

    public function __construct(
        private readonly Settings $settings,
        private readonly CityDirectory $cities,
        private readonly RecurrenceExpander $recurrence,
    ) {
    }

    public function normalize(RawEvent $raw, SourceConfig $source, ?DateTimeImmutable $now = null): NormalizationResult
    {
        $tz  = new DateTimeZone(self::TIMEZONE);
        $now = ($now ?? new DateTimeImmutable('now'))->setTimezone($tz);

        $title = trim(preg_replace('/\s+/u', ' ', $raw->title) ?? '');
        if ($title === '') {
            return NormalizationResult::reject(NormalizationResult::NO_TITLE, 'Event has no title.');
        }
        if ($raw->start === null) {
            return NormalizationResult::reject(NormalizationResult::NO_DATE, 'Event has no start date.');
        }

        // ---- dates
        $start        = $raw->start->setTimezone($tz);
        $end          = ($raw->end ?? $raw->start)->setTimezone($tz);
        $hasStartTime = $raw->hasStartTime && $start->format('H:i:s') !== '00:00:00';
        $hasEndTime   = $raw->hasEndTime;

        if ($hasEndTime && in_array($end->format('H:i'), ['00:00', '23:59'], true)) {
            if ($end->format('H:i') === '00:00' && $end->format('Y-m-d') > $start->format('Y-m-d')) {
                $end = $end->modify('-1 day'); // exclusive midnight end
            }
            $hasEndTime = false;
        }
        if (!$hasStartTime) {
            $start = $start->setTime(0, 0);
        }
        if ($end < $start) {
            $end = $start;
        }
        if (!$hasEndTime) {
            $end = $end->setTime(23, 59, 59);
        }

        // ---- recurrence
        $isRecurring = false;
        if ($raw->rrule !== null && $raw->rrule !== '') {
            try {
                $range = $this->recurrence->denseRange($start, $end, $raw->rrule);
                $next  = $range ?? $this->recurrence->nextOccurrence($start, $end, $raw->rrule, $raw->exdates, $now);
            } catch (InvalidArgumentException $e) {
                return NormalizationResult::reject(NormalizationResult::UNSUPPORTED_RECURRENCE, $e->getMessage());
            }
            if ($next === null) {
                return NormalizationResult::reject(NormalizationResult::PAST, 'Recurring event has no upcoming occurrences.');
            }
            [$start, $end] = $next;
            // A collapsed range is a normal multi-day event; only a "moving" occurrence is recurring.
            $isRecurring = $range === null;
        }

        $event = $this->build($raw, $source, $title, $start, $end, $hasStartTime, $hasEndTime, $isRecurring);

        // ---- filters
        if ($end < $now) {
            return NormalizationResult::reject(NormalizationResult::PAST, sprintf('Event ended on %s.', $end->format('Y-m-d')), $event);
        }

        $horizonDays = max(1, (int) $this->settings->get('general.horizon_days'));
        $horizon     = $now->setTime(23, 59, 59)->modify("+{$horizonDays} days");
        if ($start > $horizon) {
            return NormalizationResult::reject(
                NormalizationResult::BEYOND_HORIZON,
                sprintf('Starts on %s, after the %d-day import horizon.', $start->format('Y-m-d'), $horizonDays),
                $event
            );
        }

        $isExhibition = $this->isExhibition($event);
        $maxDays      = max(1, (int) $this->settings->get($isExhibition ? 'general.exhibition_max_days' : 'general.max_duration_days'));
        $days         = (int) $start->setTime(0, 0)->diff($end->setTime(0, 0))->days + 1;
        if ($days > $maxDays) {
            return NormalizationResult::reject(
                NormalizationResult::TOO_LONG,
                $isExhibition
                    ? sprintf('Exhibition lasts %d days (max %d).', $days, $maxDays)
                    : sprintf('Lasts %d days (max %d): probably an attraction or a season, not an event.', $days, $maxDays),
                $event
            );
        }

        return NormalizationResult::ok($event);
    }

    private function build(
        RawEvent $raw,
        SourceConfig $source,
        string $title,
        DateTimeImmutable $start,
        DateTimeImmutable $end,
        bool $hasStartTime,
        bool $hasEndTime,
        bool $isRecurring,
    ): NormalizedEvent {
        $city       = $this->resolveCity($raw, $source);
        $categories = array_values(array_unique(array_filter(array_map(
            static fn (string $c): string => trim(html_entity_decode($c, ENT_QUOTES | ENT_HTML5, 'UTF-8')),
            $raw->categories
        ))));

        return new NormalizedEvent(
            sourceId: $source->id,
            externalId: $raw->externalId,
            url: $raw->url,
            title: $title,
            titleKey: TextKey::make($title),
            description: mb_substr(trim($raw->description), 0, self::MAX_DESCRIPTION),
            start: $start,
            end: $end,
            hasStartTime: $hasStartTime,
            hasEndTime: $hasEndTime,
            isRecurring: $isRecurring,
            rrule: $raw->rrule,
            city: $city,
            cityKey: TextKey::make($city),
            venue: trim($raw->venue),
            address: trim($raw->address),
            lat: $raw->lat,
            lon: $raw->lon,
            categories: $categories,
            mecCategoryIds: (new CategoryMapper($this->settings))->defaultTermIds($categories),
            organizer: trim($raw->organizer),
            organizerEmail: sanitize_email($raw->organizerEmail),
            language: $raw->language,
        );
    }

    /** Exhibitions may legitimately last for months: detected by keyword prefixes in the title or categories. */
    private function isExhibition(NormalizedEvent $event): bool
    {
        $prefixes = (array) $this->settings->get('general.exhibition_keywords', []);
        $text     = ' ' . TextKey::make($event->title . ' ' . implode(' ', $event->categories));
        foreach ($prefixes as $prefix) {
            $prefix = TextKey::make((string) $prefix);
            if ($prefix !== '' && str_contains($text, ' ' . $prefix)) {
                return true;
            }
        }

        return false;
    }

    private function resolveCity(RawEvent $raw, SourceConfig $source): string
    {
        if (trim($raw->city) !== '') {
            return $this->cities->canonical($raw->city);
        }

        foreach ([$raw->address, $raw->venue] as $text) {
            $found = $this->cities->findIn($text);
            if ($found !== null) {
                return $found;
            }
        }

        return $this->cities->canonical((string) ($source->params['default_city'] ?? ''));
    }
}
