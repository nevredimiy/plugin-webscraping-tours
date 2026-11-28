<?php

declare(strict_types=1);

namespace EventImporter\Database;

use EventImporter\Domain\EventStatus;

/**
 * Rows of {prefix}eia_events as associative arrays (JSON columns are decoded by the callers that need them).
 */
final class EventRepository
{
    private const COLUMNS = [
        'source_id' => '%s', 'external_id' => '%s', 'external_url' => '%s', 'hash' => '%s', 'source_version' => '%s',
        'content_hash' => '%s', 'status' => '%s', 'reason_code' => '%s', 'status_reason' => '%s', 'title' => '%s',
        'title_norm' => '%s', 'start_at' => '%s', 'end_at' => '%s', 'all_day' => '%d', 'is_recurring' => '%d',
        'city' => '%s', 'city_norm' => '%s', 'venue' => '%s', 'raw_data' => '%s', 'normalized_data' => '%s',
        'ai_data' => '%s', 'post_ids' => '%s', 'duplicate_of' => '%d', 'match_score' => '%d', 'dedup_ignore' => '%s', 'error' => '%s',
        'attempts' => '%d', 'last_run_id' => '%d',
    ];

    public static function hash(string $sourceId, string $externalId): string
    {
        return sha1($sourceId . '|' . $externalId);
    }

    /** @return array<string, mixed>|null */
    public function find(int $id): ?array
    {
        global $wpdb;
        $table = Schema::eventsTable();
        $row   = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$table} WHERE id = %d", $id), ARRAY_A);

        return is_array($row) ? $row : null;
    }

    /** @return array<string, mixed>|null */
    public function findByHash(string $hash): ?array
    {
        global $wpdb;
        $table = Schema::eventsTable();
        $row   = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$table} WHERE hash = %s", $hash), ARRAY_A);

        return is_array($row) ? $row : null;
    }

    /** @param array<string, mixed> $data */
    public function insert(array $data): int
    {
        global $wpdb;
        $now  = current_time('mysql', true);
        $data = $this->prepare($data + ['created_at' => $now, 'updated_at' => $now]);
        $wpdb->insert(Schema::eventsTable(), $data['values'], $data['formats']);

        return (int) $wpdb->insert_id;
    }

    /** @param array<string, mixed> $data */
    public function update(int $id, array $data): void
    {
        global $wpdb;
        $data = $this->prepare($data + ['updated_at' => current_time('mysql', true)]);
        $wpdb->update(Schema::eventsTable(), $data['values'], ['id' => $id], $data['formats'], ['%d']);
    }

    public function setStatus(int $id, EventStatus $status, string $reasonCode = '', string $reason = ''): void
    {
        $this->update($id, ['status' => $status->value, 'reason_code' => $reasonCode, 'status_reason' => $reason]);
    }

    /** @return array<string, int> status => count */
    public function countByStatus(?string $sourceId = null): array
    {
        global $wpdb;
        $table = Schema::eventsTable();
        $sql   = "SELECT status, COUNT(*) AS n FROM {$table}"
            . ($sourceId !== null ? $wpdb->prepare(' WHERE source_id = %s', $sourceId) : '')
            . ' GROUP BY status';
        $out = [];
        foreach ((array) $wpdb->get_results($sql, ARRAY_A) as $row) {
            $out[(string) $row['status']] = (int) $row['n'];
        }

        return $out;
    }

    /**
     * @param array{status?: string, source_id?: string} $filters
     * @return list<array<string, mixed>>
     */
    public function search(array $filters, int $limit = 50, int $offset = 0): array
    {
        global $wpdb;
        $table   = Schema::eventsTable();
        $where   = [];
        $params  = [];
        if (!empty($filters['status'])) {
            $where[]  = 'status = %s';
            $params[] = $filters['status'];
        }
        if (!empty($filters['source_id'])) {
            $where[]  = 'source_id = %s';
            $params[] = $filters['source_id'];
        }
        $params[] = $limit;
        $params[] = $offset;
        $sql = "SELECT * FROM {$table}" . ($where ? ' WHERE ' . implode(' AND ', $where) : '')
            . ' ORDER BY start_at IS NULL, start_at ASC, id DESC LIMIT %d OFFSET %d';
        $rows = $wpdb->get_results($wpdb->prepare($sql, $params), ARRAY_A);

        return is_array($rows) ? array_values($rows) : [];
    }

    /**
     * Possible duplicates of an event: other sources, "primary" statuses, dates overlapping [$start, $end].
     *
     * @param list<string> $statuses
     * @param list<int>    $excludeIds
     * @return list<array<string, mixed>>
     */
    public function findOverlapping(int $id, string $sourceId, string $start, string $end, array $statuses, array $excludeIds = [], int $limit = 300): array
    {
        global $wpdb;
        $table   = Schema::eventsTable();
        $exclude = array_map('intval', array_merge([$id], $excludeIds));
        $in      = implode(',', array_fill(0, count($statuses), '%s'));
        $notIn   = implode(',', array_fill(0, count($exclude), '%d'));

        $sql = "SELECT * FROM {$table}
                WHERE source_id <> %s AND status IN ({$in}) AND id NOT IN ({$notIn})
                  AND start_at IS NOT NULL AND start_at <= %s AND end_at >= %s
                ORDER BY start_at LIMIT %d";
        $rows = $wpdb->get_results($wpdb->prepare($sql, array_merge([$sourceId], $statuses, $exclude, [$end, $start, $limit])), ARRAY_A);

        return is_array($rows) ? array_values($rows) : [];
    }

    /** @return list<int> */
    public function idsWhere(string $sourceId = '', string $status = '', string $reasonCode = ''): array
    {
        global $wpdb;
        $table  = Schema::eventsTable();
        $where  = ['1=1'];
        $params = [];
        foreach (['source_id' => $sourceId, 'status' => $status, 'reason_code' => $reasonCode] as $column => $value) {
            if ($value !== '') {
                $where[]  = "{$column} = %s";
                $params[] = $value;
            }
        }
        $sql = "SELECT id FROM {$table} WHERE " . implode(' AND ', $where) . ' ORDER BY id';

        return array_map('intval', (array) $wpdb->get_col($params ? $wpdb->prepare($sql, $params) : $sql));
    }

    /** @return list<int> */
    public static function decodeIds(mixed $json): array
    {
        $ids = is_string($json) ? json_decode($json, true) : $json;

        return is_array($ids) ? array_values(array_unique(array_map('intval', $ids))) : [];
    }

    public function deleteBySource(string $sourceId): int
    {
        global $wpdb;

        return (int) $wpdb->delete(Schema::eventsTable(), ['source_id' => $sourceId], ['%s']);
    }

    /**
     * @param array<string, mixed> $data
     * @return array{values: array<string, mixed>, formats: list<string>}
     */
    private function prepare(array $data): array
    {
        $values  = [];
        $formats = [];
        foreach ($data as $column => $value) {
            if ($column === 'created_at' || $column === 'updated_at') {
                $format = '%s';
            } elseif (isset(self::COLUMNS[$column])) {
                $format = self::COLUMNS[$column];
            } else {
                continue; // unknown column: ignore instead of breaking the query
            }
            if (is_array($value)) {
                $value = wp_json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR);
            } elseif (is_bool($value)) {
                $value = (int) $value;
            }
            $values[$column] = $value;
            $formats[]       = $format;
        }

        return ['values' => $values, 'formats' => $formats];
    }
}
