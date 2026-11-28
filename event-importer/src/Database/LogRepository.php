<?php

declare(strict_types=1);

namespace EventImporter\Database;

/**
 * Read side of the log table (the write side is Logging\Logger).
 */
final class LogRepository
{
    /**
     * @param array{level?: string, run_id?: int, source_id?: string, event_id?: int} $filters
     * @return list<array<string, mixed>>
     */
    public function search(array $filters, int $limit = 50, int $offset = 0): array
    {
        global $wpdb;
        [$where, $params] = $this->where($filters);
        $table    = Schema::logsTable();
        $params[] = $limit;
        $params[] = $offset;

        $rows = $wpdb->get_results(
            $wpdb->prepare("SELECT * FROM {$table} {$where} ORDER BY id DESC LIMIT %d OFFSET %d", $params),
            ARRAY_A
        );

        return is_array($rows) ? array_values($rows) : [];
    }

    /** @param array{level?: string, run_id?: int, source_id?: string, event_id?: int} $filters */
    public function count(array $filters): int
    {
        global $wpdb;
        [$where, $params] = $this->where($filters);
        $table = Schema::logsTable();
        $sql   = "SELECT COUNT(*) FROM {$table} {$where}";

        return (int) $wpdb->get_var($params ? $wpdb->prepare($sql, $params) : $sql);
    }

    public function purgeOlderThan(int $days): int
    {
        global $wpdb;
        $table = Schema::logsTable();

        return (int) $wpdb->query($wpdb->prepare(
            "DELETE FROM {$table} WHERE created_at < %s",
            gmdate('Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS)
        ));
    }

    /**
     * @param array{level?: string, run_id?: int, source_id?: string, event_id?: int} $filters
     * @return array{0: string, 1: list<string|int>}
     */
    private function where(array $filters): array
    {
        $clauses = [];
        $params  = [];

        if (!empty($filters['level'])) {
            $clauses[] = 'level = %s';
            $params[]  = $filters['level'];
        }
        if (!empty($filters['run_id'])) {
            $clauses[] = 'run_id = %d';
            $params[]  = $filters['run_id'];
        }
        if (!empty($filters['source_id'])) {
            $clauses[] = 'source_id = %s';
            $params[]  = $filters['source_id'];
        }
        if (!empty($filters['event_id'])) {
            $clauses[] = 'event_id = %d';
            $params[]  = $filters['event_id'];
        }

        return [$clauses ? 'WHERE ' . implode(' AND ', $clauses) : '', $params];
    }
}
