<?php

declare(strict_types=1);

namespace EventImporter\Pipeline;

use EventImporter\Normalization\Normalizer;
use EventImporter\Sources\AdapterRegistry;
use EventImporter\Sources\SourceConfig;
use Throwable;

/**
 * Dry run for a source configuration: fetches the list and the first N events, normalizes them.
 * Writes nothing to the database; used by the "Test" button and `wp eia test`.
 */
final class SourceTester
{
    public function __construct(
        private readonly AdapterRegistry $adapters,
        private readonly Normalizer $normalizer,
    ) {
    }

    /**
     * @return array{ok: bool, error: string, found: int, seconds: float, events: list<array<string, mixed>>}
     */
    public function test(SourceConfig $source, int $limit = 5): array
    {
        $started = microtime(true);
        $result  = ['ok' => false, 'error' => '', 'found' => 0, 'seconds' => 0.0, 'events' => []];

        try {
            $adapter = $this->adapters->for($source);
            $refs    = $adapter->fetchList($source);
            $result['found'] = count($refs);

            foreach (array_slice($refs, 0, max(1, $limit)) as $ref) {
                $item = ['external_id' => $ref->externalId, 'url' => $ref->url];
                try {
                    $raw        = $adapter->fetchEvent($source, $ref);
                    $normalized = $this->normalizer->normalize($raw, $source);
                    $event      = $normalized->event;

                    $item += [
                        'title'      => $raw->title,
                        'status'     => $normalized->isRejected() ? 'rejected: ' . $normalized->rejectCode : 'ok',
                        'reason'     => $normalized->rejectMessage,
                        'start'      => $event?->start->format('Y-m-d H:i') ?? ($raw->start?->format('c') ?? ''),
                        'end'        => $event?->end->format('Y-m-d H:i') ?? '',
                        'all_day'    => $event?->isAllDay() ?? false,
                        'recurring'  => $raw->rrule ?? '',
                        'city'       => $event->city ?? '',
                        'venue'      => $event !== null ? trim($event->venue . ' ' . $event->address) : '',
                        'categories' => implode(', ', $raw->categories),
                        'description' => mb_substr($raw->description, 0, 160),
                    ];
                } catch (Throwable $e) {
                    $item += ['status' => 'error', 'reason' => $e->getMessage()];
                }
                $result['events'][] = $item;
            }

            $result['ok'] = true;
        } catch (Throwable $e) {
            $result['error'] = $e->getMessage();
        }

        $result['seconds'] = round(microtime(true) - $started, 1);

        return $result;
    }
}
