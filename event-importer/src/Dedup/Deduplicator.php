<?php

declare(strict_types=1);

namespace EventImporter\Dedup;

use EventImporter\Database\EventRepository;
use EventImporter\Normalization\NormalizedEvent;
use EventImporter\Settings\Settings;

/**
 * Finds the same event published by another source.
 *
 * Step 1 (exact) is the unique hash of source + external id in eia_events (one row per source item).
 * Step 2 (fuzzy, here) compares the event with rows of OTHER sources that are "primary"
 * (ready / draft / published) and whose dates overlap:
 *
 *   - place: both cities known and different -> not a duplicate, unless the venues match;
 *   - score = title similarity (0..100) + context bonus:
 *       +10 same start date and time, +5 same start date only, +5 venues match, -10 city unknown;
 *   - score >= dedup.title_similarity (85)  -> duplicate of the best candidate;
 *   - score >= dedup.review_similarity (65) -> "review": a human decides;
 *   - otherwise unique.
 *
 * Pairs a human marked as "not a duplicate" are remembered in dedup_ignore and skipped.
 * The first event to arrive is the primary; later ones point to it via duplicate_of.
 */
final class Deduplicator
{
    /**
     * Statuses of rows that can be the "original" of a duplicate (EventStatus values).
     * Literals: enum ->value in a constant expression needs PHP 8.2, the plugin supports 8.1.
     */
    public const PRIMARY_STATUSES = ['ready', 'generated', 'draft', 'published'];

    private const VENUE_MATCH = 80;

    public function __construct(
        private readonly EventRepository $events,
        private readonly Settings $settings,
        private readonly TitleSimilarity $similarity,
    ) {
    }

    /** @param list<int> $ignoreIds Rows confirmed as different events. */
    public function check(int $eventId, NormalizedEvent $event, array $ignoreIds = []): DedupResult
    {
        $candidates = $this->events->findOverlapping(
            $eventId,
            $event->sourceId,
            $event->start->format('Y-m-d') . ' 00:00:00', // overlap by whole days
            $event->end->format('Y-m-d') . ' 23:59:59',
            self::PRIMARY_STATUSES,
            $ignoreIds
        );

        $best = null;
        foreach ($candidates as $row) {
            // The candidate may also have been told it is different from this event.
            if (in_array($eventId, EventRepository::decodeIds($row['dedup_ignore'] ?? null), true)) {
                continue;
            }
            $match = $this->compare($event, $row);
            if ($match !== null && ($best === null || $match['score'] > $best['score'])) {
                $best = $match + ['row' => $row];
            }
        }

        if ($best === null) {
            return DedupResult::unique();
        }

        $row    = $best['row'];
        $reason = sprintf(
            '%d%% (title %d%%%s) vs #%d "%s" [%s, %s, %s]',
            $best['score'],
            $best['title'],
            $best['notes'] !== [] ? ', ' . implode(', ', $best['notes']) : '',
            (int) $row['id'],
            (string) $row['title'],
            (string) $row['source_id'],
            substr((string) $row['start_at'], 0, 16),
            (string) ($row['city'] ?: '?')
        );

        $dupThreshold    = (int) $this->settings->get('dedup.title_similarity', 85);
        $reviewThreshold = (int) $this->settings->get('dedup.review_similarity', 65);

        if ($best['score'] >= $dupThreshold) {
            return new DedupResult(DedupResult::DUPLICATE, (int) $row['id'], $best['score'], $reason);
        }
        if ($best['score'] >= $reviewThreshold) {
            return new DedupResult(DedupResult::REVIEW, (int) $row['id'], $best['score'], $reason);
        }

        // Keep the closest candidate in the log only when it is somewhat close (useful for tuning thresholds).
        return $best['score'] >= 40 ? DedupResult::unique((int) $row['id'], $best['score'], $reason) : DedupResult::unique();
    }

    /**
     * Pure scoring of one candidate row (public for tests).
     *
     * @param array<string, mixed> $row eia_events row (title, city_norm, venue, start_at, all_day, ...)
     * @return array{score: int, title: int, notes: list<string>}|null null when the places conflict
     */
    public function compare(NormalizedEvent $event, array $row): ?array
    {
        $notes = [];

        $cityA = $event->cityKey;
        $cityB = (string) ($row['city_norm'] ?? '');
        $venueA = trim($event->venue);
        $venueB = trim((string) ($row['venue'] ?? ''));
        $venueScore = $venueA !== '' && $venueB !== '' ? $this->similarity->score($venueA, $venueB) : null;
        $venueMatch = $venueScore !== null && $venueScore >= self::VENUE_MATCH;

        if ($cityA !== '' && $cityB !== '' && $cityA !== $cityB && !$venueMatch) {
            return null; // different towns: "Christmas Market" in Rojales is not the one in Aspe
        }

        $title = $this->similarity->score($event->title, (string) ($row['title'] ?? ''));
        $bonus = 0;

        $startB = (string) ($row['start_at'] ?? '');
        if ($startB !== '' && $event->start->format('Y-m-d') === substr($startB, 0, 10)) {
            $sameTime = $event->hasStartTime && empty($row['all_day']) && $event->start->format('H:i') === substr($startB, 11, 5);
            $bonus   += $sameTime ? 10 : 5;
            $notes[]  = $sameTime ? 'same start' : 'same day';
        }
        if ($venueMatch) {
            $bonus  += 5;
            $notes[] = 'same venue';
        }
        if ($cityA === '' || $cityB === '') {
            $bonus  -= 10;
            $notes[] = 'city unknown';
        } elseif ($cityA === $cityB) {
            $notes[] = 'same city';
        }

        return ['score' => max(0, min(100, $title + $bonus)), 'title' => $title, 'notes' => $notes];
    }
}
