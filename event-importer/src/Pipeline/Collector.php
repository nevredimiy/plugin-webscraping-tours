<?php

declare(strict_types=1);

namespace EventImporter\Pipeline;

use DateTimeImmutable;
use DateTimeZone;
use EventImporter\Database\EventRepository;
use EventImporter\Database\RunRepository;
use EventImporter\Domain\EventStatus;
use EventImporter\Logging\Logger;
use EventImporter\Normalization\NormalizationResult;
use EventImporter\Normalization\Normalizer;
use EventImporter\Queue\Lock;
use EventImporter\Queue\Scheduler;
use EventImporter\Settings\Settings;
use EventImporter\Sources\AdapterRegistry;
use EventImporter\Sources\EventRef;
use EventImporter\Sources\SourceRepository;
use Throwable;

/**
 * Collection stage: fetches the list of a source, stores new/changed items and queues a job per item.
 * Heavy work (detail request, normalization, AI, publishing) happens in EventProcessor.
 */
final class Collector
{
    public function __construct(
        private readonly SourceRepository $sources,
        private readonly AdapterRegistry $adapters,
        private readonly EventRepository $events,
        private readonly RunRepository $runs,
        private readonly Scheduler $scheduler,
        private readonly Settings $settings,
        private readonly Logger $logger,
    ) {
    }

    /** Recurring job: queue every enabled source whose interval has passed. */
    public function tick(): void
    {
        foreach ($this->sources->enabled() as $source) {
            if ($this->sources->isDue($source)) {
                $this->scheduler->enqueueCollect($source->id, 'cron');
            }
        }
    }

    /** "Run now": queue every enabled source regardless of its interval. */
    public function runAll(string $trigger = 'manual'): void
    {
        $sources = $this->sources->enabled();

        if ($sources === []) {
            $runId = $this->runs->start(null, $trigger);
            $this->logger->warning('Run requested, but there are no enabled sources.', ['run_id' => $runId]);
            $this->runs->finish($runId, RunRepository::STATUS_DONE, 'No enabled sources');
            return;
        }

        foreach ($sources as $source) {
            $this->scheduler->enqueueCollect($source->id, $trigger);
        }
        $this->logger->info('Queued {count} source(s) for collection.', ['count' => count($sources), 'trigger' => $trigger]);
    }

    /**
     * @return array{run_id: int, found: int, queued: int, unchanged: int, event_ids: list<int>}|null
     */
    public function collectSource(string $sourceId, string $trigger = 'cron', bool $enqueue = true): ?array
    {
        $source = $this->sources->get($sourceId);
        if ($source === null || ($trigger !== 'manual' && !$source->enabled)) {
            $this->logger->warning('Source {source_id} is missing or disabled, skipped.', ['source_id' => $sourceId]);
            return null;
        }

        // Cron and "Run now" may overlap: only one collection per source at a time.
        $lock = 'collect_' . $source->id;
        if (!Lock::acquire($lock)) {
            $this->logger->info('Source {source_id} is already being collected, skipped.', ['source_id' => $source->id]);
            return null;
        }

        $runId = $this->runs->start($source->id, $trigger);
        $this->sources->markRun($source->id);
        $ctx = ['run_id' => $runId, 'source_id' => $source->id];

        try {
            $refs = $this->adapters->for($source)->fetchList($source);
            $this->runs->increment($runId, 'found', count($refs));

            $tz         = new DateTimeZone(Normalizer::TIMEZONE);
            $now        = new DateTimeImmutable('now', $tz);
            $horizonEnd = $now->modify('+' . max(1, (int) $this->settings->get('general.horizon_days')) . ' days');
            $queued     = [];
            $unchanged  = 0;

            foreach ($refs as $ref) {
                $id = $this->store($source->id, $ref, $runId, $now, $horizonEnd);
                if ($id === null) {
                    $unchanged++;
                    continue;
                }
                $queued[] = $id;
                if ($enqueue) {
                    $this->scheduler->enqueueProcess($id, $runId);
                }
            }

            $message = sprintf('Found %d, queued %d, unchanged %d.', count($refs), count($queued), $unchanged);
            $this->logger->info('Collected "{name}": {summary}', $ctx + ['name' => $source->name, 'summary' => $message]);
            $this->runs->finish($runId, $queued === [] ? RunRepository::STATUS_DONE : RunRepository::STATUS_COLLECTED, $message);

            return ['run_id' => $runId, 'found' => count($refs), 'queued' => count($queued), 'unchanged' => $unchanged, 'event_ids' => $queued];
        } catch (Throwable $e) {
            $this->logger->error('Collection failed: {message}', $ctx + ['message' => $e->getMessage(), 'exception' => $e]);
            $this->runs->increment($runId, 'errors');
            $this->runs->finish($runId, RunRepository::STATUS_FAILED, $e->getMessage());

            return null;
        } finally {
            Lock::release($lock);
        }
    }

    /** Inserts or refreshes the row; returns its id when it must be (re)processed, null when unchanged. */
    private function store(string $sourceId, EventRef $ref, int $runId, DateTimeImmutable $now, DateTimeImmutable $horizonEnd): ?int
    {
        $hash = EventRepository::hash($sourceId, $ref->externalId);
        $row  = $this->events->findByHash($hash);
        $data = [
            'external_url'   => $ref->url,
            'source_version' => mb_substr($ref->version, 0, 64),
            'raw_data'       => ['ref' => $ref->toArray()],
            'last_run_id'    => $runId,
        ];

        if ($row === null) {
            return $this->events->insert($data + [
                'source_id'   => $sourceId,
                'external_id' => mb_substr($ref->externalId, 0, 191),
                'hash'        => $hash,
                'status'      => EventStatus::New->value,
            ]);
        }

        if (!$this->needsProcessing($row, $ref, $now, $horizonEnd)) {
            return null;
        }

        $id = (int) $row['id'];
        $this->events->update($id, $data + ['status' => EventStatus::New->value, 'attempts' => 0]);

        return $id;
    }

    /** @param array<string, mixed> $row */
    private function needsProcessing(array $row, EventRef $ref, DateTimeImmutable $now, DateTimeImmutable $horizonEnd): bool
    {
        $status = (string) $row['status'];

        if ($status === EventStatus::Processing->value) {
            return false; // a job is already running for it
        }
        if ((string) $row['reason_code'] === EventStatus::REMOVED_BY_EDITOR) {
            return false; // an editor deleted its post: do not recreate it
        }
        if ($status === EventStatus::New->value || $status === EventStatus::Error->value) {
            return true;
        }
        if ((string) $row['source_version'] !== mb_substr($ref->version, 0, 64)) {
            return true;
        }
        // Was too far in the future: re-check once it enters the import window.
        if ($status === EventStatus::Rejected->value
            && in_array((string) $row['reason_code'], NormalizationResult::RETRYABLE, true)
            && !empty($row['start_at'])
            && (string) $row['start_at'] <= $horizonEnd->format('Y-m-d H:i:s')) {
            return true;
        }
        // Recurring event whose stored occurrence is over: move to the next one.
        if ((int) $row['is_recurring'] === 1
            && $status !== EventStatus::Rejected->value
            && !empty($row['end_at'])
            && (string) $row['end_at'] < $now->format('Y-m-d H:i:s')) {
            return true;
        }

        return false;
    }
}
