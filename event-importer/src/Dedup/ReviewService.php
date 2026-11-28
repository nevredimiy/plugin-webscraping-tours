<?php

declare(strict_types=1);

namespace EventImporter\Dedup;

use EventImporter\Database\EventRepository;
use EventImporter\Domain\EventStatus;
use EventImporter\Logging\Logger;
use EventImporter\Queue\Scheduler;

/**
 * Human decisions on possible duplicates (Review tab, `wp eia review`).
 */
final class ReviewService
{
    public function __construct(
        private readonly EventRepository $events,
        private readonly Scheduler $scheduler,
        private readonly Logger $logger,
    ) {
    }

    /** Same event: keep it out of publishing. Works for "review" and for auto-detected duplicates. */
    public function confirmDuplicate(int $id): bool
    {
        $row = $this->events->find($id);
        if ($row === null || !in_array($row['status'], [EventStatus::Review->value, EventStatus::Duplicate->value], true) || empty($row['duplicate_of'])) {
            return false;
        }

        $this->events->update($id, [
            'status'        => EventStatus::Duplicate->value,
            'reason_code'   => 'confirmed',
            'status_reason' => sprintf('Confirmed as duplicate of #%d by %s. %s', (int) $row['duplicate_of'], self::actor(), (string) $row['status_reason']),
        ]);
        $this->logger->info('Event #{event_id} confirmed as duplicate of #{other} by {user}.', [
            'event_id' => $id, 'source_id' => $row['source_id'], 'other' => (int) $row['duplicate_of'], 'user' => self::actor(),
        ]);

        return true;
    }

    /**
     * Different events: remember the pair (both directions) and resume the pipeline,
     * which re-runs dedup against the remaining candidates.
     */
    public function markDistinct(int $id): bool
    {
        $row = $this->events->find($id);
        if ($row === null || !in_array($row['status'], [EventStatus::Review->value, EventStatus::Duplicate->value], true)) {
            return false;
        }

        $otherId = (int) $row['duplicate_of'];
        if ($otherId > 0) {
            $this->addIgnore($id, $otherId);
            $this->addIgnore($otherId, $id);
        }

        $this->events->update($id, [
            'status'        => EventStatus::New->value,
            'duplicate_of'  => null,
            'match_score'   => null,
            'reason_code'   => '',
            'status_reason' => sprintf('Marked as different from #%d by %s.', $otherId, self::actor()),
        ]);
        $this->scheduler->enqueueContinue($id);
        $this->logger->info('Event #{event_id} marked as different from #{other} by {user}.', [
            'event_id' => $id, 'source_id' => $row['source_id'], 'other' => $otherId, 'user' => self::actor(),
        ]);

        return true;
    }

    /**
     * @return list<array{event: array<string, mixed>, candidate: array<string, mixed>|null}>
     */
    public function pairs(EventStatus $status, int $limit = 50): array
    {
        $out = [];
        foreach ($this->events->search(['status' => $status->value], $limit) as $row) {
            $out[] = [
                'event'     => $row,
                'candidate' => !empty($row['duplicate_of']) ? $this->events->find((int) $row['duplicate_of']) : null,
            ];
        }

        return $out;
    }

    private function addIgnore(int $id, int $otherId): void
    {
        $row = $this->events->find($id);
        if ($row === null) {
            return;
        }
        $ids   = EventRepository::decodeIds($row['dedup_ignore'] ?? null);
        $ids[] = $otherId;
        $this->events->update($id, ['dedup_ignore' => array_values(array_unique($ids))]);
    }

    private static function actor(): string
    {
        $user = wp_get_current_user();

        return $user->exists() ? $user->user_login : (defined('WP_CLI') && WP_CLI ? 'wp-cli' : 'system');
    }
}
