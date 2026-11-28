<?php

declare(strict_types=1);

namespace EventImporter\Pipeline;

use EventImporter\AI\AiClient;
use EventImporter\AI\AiException;
use EventImporter\AI\ContentGenerator;
use EventImporter\AI\GeneratedContent;
use EventImporter\Database\EventRepository;
use EventImporter\Dedup\DedupResult;
use EventImporter\Dedup\Deduplicator;
use EventImporter\Database\RunRepository;
use EventImporter\Domain\EventStatus;
use EventImporter\Http\HttpException;
use EventImporter\Logging\Logger;
use EventImporter\Normalization\NormalizedEvent;
use EventImporter\Normalization\Normalizer;
use EventImporter\Publishing\MecPublisher;
use EventImporter\Queue\Lock;
use EventImporter\Queue\Scheduler;
use EventImporter\Sources\AdapterRegistry;
use EventImporter\Sources\EventRef;
use EventImporter\Sources\SourceRepository;
use Throwable;

/**
 * Per-event job: fetch details -> normalize -> dedup -> AI texts -> MEC posts (+ banner) per language.
 */
final class EventProcessor
{
    private const MAX_ATTEMPTS = 3;
    private const PROCESSING_TIMEOUT = 600;

    public function __construct(
        private readonly EventRepository $events,
        private readonly SourceRepository $sources,
        private readonly AdapterRegistry $adapters,
        private readonly Normalizer $normalizer,
        private readonly Deduplicator $deduplicator,
        private readonly AiClient $ai,
        private readonly ContentGenerator $generator,
        private readonly MecPublisher $publisher,
        private readonly RunRepository $runs,
        private readonly Scheduler $scheduler,
        private readonly Logger $logger,
    ) {
    }

    public function process(int $eventId, int $runId = 0): ?EventStatus
    {
        $row = $this->events->find($eventId);
        if ($row === null) {
            $this->logger->warning('Event #{event_id} not found, job skipped.', ['event_id' => $eventId, 'run_id' => $runId]);
            return null;
        }

        $ctx = ['event_id' => $eventId, 'run_id' => $runId, 'source_id' => (string) $row['source_id']];

        // Another worker is on it (status changes to "processing" at the start of a job).
        $busyFor = time() - (int) strtotime($row['updated_at'] . ' UTC');
        if ($row['status'] === EventStatus::Processing->value && $busyFor < self::PROCESSING_TIMEOUT) {
            $this->logger->debug('Event #{event_id} is already being processed, skipped.', $ctx);
            return EventStatus::Processing;
        }

        $source = $this->sources->get((string) $row['source_id']);
        if ($source === null) {
            $this->events->update($eventId, ['status' => EventStatus::Error->value, 'error' => 'Source no longer exists.']);
            $this->logger->error('Event #{event_id}: source {source_id} no longer exists.', $ctx);
            return EventStatus::Error;
        }

        $attempt = (int) $row['attempts'] + 1;
        $this->events->update($eventId, ['status' => EventStatus::Processing->value, 'attempts' => $attempt]);

        try {
            $stored = json_decode((string) $row['raw_data'], true);
            $ref    = EventRef::fromArray(is_array($stored['ref'] ?? null) ? $stored['ref'] : []);
            $raw    = $this->adapters->for($source)->fetchEvent($source, $ref);
            $result = $this->normalizer->normalize($raw, $source);

            $fields = ['raw_data' => ['ref' => $ref->toArray(), 'event' => $raw->toArray()], 'error' => null];
            if ($result->event !== null) {
                $fields += $this->eventFields($result->event);
            }

            if ($result->isRejected()) {
                $this->events->update($eventId, $fields + [
                    'status'        => EventStatus::Rejected->value,
                    'reason_code'   => (string) $result->rejectCode,
                    'status_reason' => $result->rejectMessage,
                ]);
                $this->runs->increment($runId, 'rejected');
                $this->logger->info('Rejected "{title}": {reason}', $ctx + [
                    'title' => $raw->title, 'reason' => $result->rejectMessage, 'code' => $result->rejectCode,
                ]);
                return EventStatus::Rejected;
            }

            $this->events->update($eventId, $fields + ['reason_code' => '', 'status_reason' => '']);
            $this->logger->debug('Normalized "{title}".', $ctx + ['title' => $raw->title]);

            /** @var NormalizedEvent $event checked by isRejected() above */
            $event = $result->event;

            return $this->afterNormalization($eventId, $event, $runId, EventRepository::decodeIds($row['dedup_ignore'] ?? null));
        } catch (HttpException $e) {
            if ($e->transient && $attempt < self::MAX_ATTEMPTS) {
                $delay = 120 * $attempt * $attempt;
                $this->events->update($eventId, ['status' => EventStatus::New->value, 'error' => $e->getMessage()]);
                $this->scheduler->scheduleProcess($eventId, $runId, $delay);
                $this->logger->warning('Event #{event_id}: {message}. Retry {attempt}/{max} in {delay}s.', $ctx + [
                    'message' => $e->getMessage(), 'attempt' => $attempt, 'max' => self::MAX_ATTEMPTS, 'delay' => $delay,
                ]);
                return EventStatus::New;
            }

            return $this->fail($eventId, $runId, $ctx, $e);
        } catch (Throwable $e) {
            return $this->fail($eventId, $runId, $ctx, $e);
        }
    }

    /**
     * Resumes a stored event from the step after normalization, without fetching the source again
     * (used after a "not a duplicate" review decision, and later for AI/publishing retries).
     */
    public function continueEvent(int $eventId, int $runId = 0): ?EventStatus
    {
        $row  = $this->events->find($eventId);
        $data = $row !== null ? json_decode((string) $row['normalized_data'], true) : null;
        if ($row === null || !is_array($data)) {
            $this->logger->warning('Event #{event_id} cannot be resumed: no normalized data.', ['event_id' => $eventId, 'run_id' => $runId]);
            return null;
        }

        try {
            return $this->afterNormalization($eventId, NormalizedEvent::fromArray($data), $runId, EventRepository::decodeIds($row['dedup_ignore'] ?? null));
        } catch (Throwable $e) {
            return $this->fail($eventId, $runId, ['event_id' => $eventId, 'run_id' => $runId, 'source_id' => (string) $row['source_id']], $e);
        }
    }

    /**
     * Dedup -> (stage 5) AI -> (stage 6) banner + MEC.
     *
     * @param list<int> $ignoreIds
     */
    private function afterNormalization(int $eventId, NormalizedEvent $event, int $runId, array $ignoreIds): EventStatus
    {
        $ctx = ['event_id' => $eventId, 'run_id' => $runId, 'source_id' => $event->sourceId, 'title' => $event->title];

        // Serialize check + status update: two sources processed in parallel must not both become "unique".
        if (!Lock::acquireWait('dedup')) {
            throw new \RuntimeException('Could not acquire the dedup lock.');
        }
        try {
            $dedup = $this->deduplicator->check($eventId, $event, $ignoreIds);

            $status = match ($dedup->verdict) {
                DedupResult::DUPLICATE => EventStatus::Duplicate,
                DedupResult::REVIEW    => EventStatus::Review,
                default                => EventStatus::Ready,
            };
            $this->events->update($eventId, [
                'status'        => $status->value,
                'duplicate_of'  => $status === EventStatus::Ready ? null : $dedup->candidateId,
                'match_score'   => $dedup->candidateId !== null ? $dedup->score : null,
                'reason_code'   => $status === EventStatus::Ready ? '' : $dedup->verdict,
                'status_reason' => $dedup->reason,
            ]);
        } finally {
            Lock::release('dedup');
        }

        if ($status === EventStatus::Duplicate) {
            $this->runs->increment($runId, 'duplicates');
            $this->logger->info('Duplicate "{title}": {reason}', $ctx + ['reason' => $dedup->reason]);
            return $status;
        }
        if ($status === EventStatus::Review) {
            $this->runs->increment($runId, 'review');
            $this->logger->info('Needs review "{title}": {reason}', $ctx + ['reason' => $dedup->reason]);
            return $status;
        }

        $content = $this->generateTexts($eventId, $event, $runId, $ctx);
        if ($content instanceof EventStatus) {
            return $content;
        }

        return $this->publish($eventId, $event, $content, $runId, $ctx);
    }

    /**
     * MEC posts per language. Without MEC the event waits as "generated".
     *
     * @param array<string, mixed> $ctx
     */
    private function publish(int $eventId, NormalizedEvent $event, GeneratedContent $content, int $runId, array $ctx): EventStatus
    {
        if (!MecPublisher::isAvailable()) {
            $this->events->update($eventId, ['reason_code' => 'mec_missing', 'status_reason' => 'Modern Events Calendar is not active.']);
            return EventStatus::Generated;
        }

        $row      = $this->events->find($eventId) ?? [];
        $existing = json_decode((string) ($row['post_ids'] ?? ''), true);
        $existing = is_array($existing) ? array_map('intval', $existing) : [];

        try {
            $posts = $this->publisher->publish($eventId, $event, $content, $existing);
        } catch (Throwable $e) {
            $this->events->update($eventId, ['status' => EventStatus::Error->value, 'reason_code' => 'publish_failed', 'status_reason' => 'MEC: ' . $e->getMessage(), 'error' => $e->getMessage()]);
            $this->runs->increment($runId, 'errors');
            $this->logger->error('Publishing "{title}" failed: {message}', $ctx + ['message' => $e->getMessage(), 'exception' => $e]);
            return EventStatus::Error;
        }

        $published = false;
        foreach ($posts as $postId) {
            $published = $published || get_post_status($postId) === 'publish';
        }
        $status = $published ? EventStatus::Published : EventStatus::Draft;

        $this->events->update($eventId, ['status' => $status->value, 'post_ids' => $posts, 'reason_code' => '', 'error' => null]);
        $this->runs->increment($runId, $existing === [] ? 'created' : 'updated');
        $this->logger->info('{action} "{title}" in MEC as {status}: {posts}', $ctx + [
            'action' => $existing === [] ? 'Created' : 'Updated',
            'status' => $status->value,
            'posts'  => implode(', ', array_map(static fn ($l, $id): string => "{$l} #{$id}", array_keys($posts), $posts)),
        ]);

        return $status;
    }

    /**
     * AI step. Skipped (no cost) when the stored texts were made from the same facts and cover all languages.
     * Returns the texts, or the status to stop at.
     *
     * @param array<string, mixed> $ctx
     */
    private function generateTexts(int $eventId, NormalizedEvent $event, int $runId, array $ctx): GeneratedContent|EventStatus
    {
        if (!$this->ai->isConfigured()) {
            $this->events->update($eventId, ['reason_code' => 'ai_not_configured', 'status_reason' => 'AI is not configured yet.']);
            return EventStatus::Ready;
        }

        $row      = $this->events->find($eventId) ?? [];
        $stored   = json_decode((string) ($row['ai_data'] ?? ''), true);
        $existing = is_array($stored) ? GeneratedContent::fromArray($stored) : null;
        if ($existing !== null && $existing->contentHash === $event->contentHash() && $existing->covers($this->generator->languages())) {
            $this->events->update($eventId, ['status' => EventStatus::Generated->value, 'reason_code' => '', 'error' => null]);
            return $existing;
        }

        try {
            $content = $this->generator->generate($event, $ctx);
        } catch (AiException $e) {
            $attempt = (int) ($row['attempts'] ?? 0) + 1;
            if ($e->retryable && $attempt < self::MAX_ATTEMPTS) {
                $delay = 600 * $attempt; // 10, 20 min: rate limits and overloads usually clear by then
                $this->events->update($eventId, ['reason_code' => 'ai_retry', 'error' => $e->getMessage(), 'attempts' => $attempt]);
                $this->scheduler->scheduleContinue($eventId, $runId, $delay);
                $this->logger->warning('AI failed for "{title}": {message}. Retry in {delay}s.', $ctx + ['message' => $e->getMessage(), 'delay' => $delay]);
                return EventStatus::Ready;
            }

            $this->events->update($eventId, [
                'status'        => EventStatus::Error->value,
                'reason_code'   => $e->errorType === 'refusal' ? 'ai_refusal' : 'ai_failed',
                'status_reason' => 'AI: ' . $e->getMessage(),
                'error'         => $e->getMessage(),
                'attempts'      => $attempt,
            ]);
            $this->runs->increment($runId, 'errors');
            $this->logger->error('AI failed for "{title}": {message}', $ctx + ['message' => $e->getMessage(), 'request_id' => $e->requestId]);
            return EventStatus::Error;
        }

        $this->events->update($eventId, [
            'status'        => EventStatus::Generated->value,
            'ai_data'       => $content->toArray(),
            'reason_code'   => '',
            'status_reason' => implode(' ', $content->warnings),
            'error'         => null,
            'attempts'      => 0,
        ]);
        $this->logger->info('AI texts for "{title}" ({model}, {in}+{out} tokens).', $ctx + [
            'model' => $content->model, 'in' => $content->inputTokens, 'out' => $content->outputTokens, 'warnings' => $content->warnings,
        ]);

        return $content;
    }

    /** @param array<string, mixed> $ctx */
    private function fail(int $eventId, int $runId, array $ctx, Throwable $e): EventStatus
    {
        $this->events->update($eventId, ['status' => EventStatus::Error->value, 'error' => $e->getMessage()]);
        $this->runs->increment($runId, 'errors');
        $this->logger->error('Event #{event_id} failed: {message}', $ctx + ['message' => $e->getMessage(), 'exception' => $e]);

        return EventStatus::Error;
    }

    /** @return array<string, mixed> */
    private function eventFields(NormalizedEvent $event): array
    {
        return [
            'title'           => mb_substr($event->title, 0, 255),
            'title_norm'      => mb_substr($event->titleKey, 0, 255),
            'start_at'        => $event->start->format('Y-m-d H:i:s'),
            'end_at'          => $event->end->format('Y-m-d H:i:s'),
            'all_day'         => $event->isAllDay(),
            'is_recurring'    => $event->isRecurring,
            'city'            => mb_substr($event->city, 0, 100),
            'city_norm'       => mb_substr($event->cityKey, 0, 100),
            'venue'           => mb_substr($event->venue, 0, 255),
            'content_hash'    => $event->contentHash(),
            'normalized_data' => $event->toArray(),
        ];
    }
}
