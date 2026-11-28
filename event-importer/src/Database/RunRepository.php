<?php

declare(strict_types=1);

namespace EventImporter\Database;

/**
 * One row per collection run of a source (or of "all sources" when nothing was enabled).
 * Counters are incremented atomically by the per-event jobs that finish later.
 */
final class RunRepository
{
    public const STATUS_RUNNING   = 'running';
    public const STATUS_COLLECTED = 'collected'; // list fetched, per-event jobs queued
    public const STATUS_DONE      = 'done';
    public const STATUS_FAILED    = 'failed';

    public const COUNTERS = ['found', 'created', 'updated', 'duplicates', 'review', 'rejected', 'errors', 'ai_requests'];

    public function start(?string $sourceId, string $trigger): int
    {
        global $wpdb;
        $wpdb->insert(
            Schema::runsTable(),
            [
                'source_id'    => $sourceId,
                'trigger_type' => $trigger,
                'status'       => self::STATUS_RUNNING,
                'started_at'   => current_time('mysql', true),
            ],
            ['%s', '%s', '%s', '%s']
        );

        return (int) $wpdb->insert_id;
    }

    public function finish(int $runId, string $status, string $message = ''): void
    {
        global $wpdb;
        $wpdb->update(
            Schema::runsTable(),
            ['status' => $status, 'message' => $message, 'finished_at' => current_time('mysql', true)],
            ['id' => $runId],
            ['%s', '%s', '%s'],
            ['%d']
        );
    }

    public function increment(int $runId, string $counter, int $by = 1): void
    {
        if ($runId <= 0 || !in_array($counter, self::COUNTERS, true)) {
            return;
        }

        global $wpdb;
        $table = Schema::runsTable();
        // $counter is whitelisted above, so it is safe to interpolate.
        $wpdb->query($wpdb->prepare("UPDATE {$table} SET `{$counter}` = `{$counter}` + %d WHERE id = %d", $by, $runId));
    }

    /** @return array<string, mixed>|null */
    public function find(int $runId): ?array
    {
        global $wpdb;
        $table = Schema::runsTable();
        $row   = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$table} WHERE id = %d", $runId), ARRAY_A);

        return is_array($row) ? $row : null;
    }

    /** @return list<array<string, mixed>> */
    public function latest(int $limit = 20): array
    {
        global $wpdb;
        $table = Schema::runsTable();
        $rows  = $wpdb->get_results($wpdb->prepare("SELECT * FROM {$table} ORDER BY id DESC LIMIT %d", $limit), ARRAY_A);

        return is_array($rows) ? array_values($rows) : [];
    }

    public function purgeOlderThan(int $days): int
    {
        global $wpdb;
        $table = Schema::runsTable();

        return (int) $wpdb->query($wpdb->prepare(
            "DELETE FROM {$table} WHERE started_at < %s",
            gmdate('Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS)
        ));
    }
}
