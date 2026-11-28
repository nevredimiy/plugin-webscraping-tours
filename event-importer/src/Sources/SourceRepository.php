<?php

declare(strict_types=1);

namespace EventImporter\Sources;

/**
 * Sources are few, so they live in an option (id => config array).
 * Runtime state (last run time) is kept in a separate option so that
 * background jobs never rewrite the configuration edited by a human.
 */
final class SourceRepository
{
    public const OPTION       = 'eia_sources';
    public const STATE_OPTION = 'eia_source_state';

    /** @return array<string, SourceConfig> */
    public function all(): array
    {
        $stored  = get_option(self::OPTION, []);
        $sources = [];

        foreach (is_array($stored) ? $stored : [] as $data) {
            if (!is_array($data)) {
                continue;
            }
            $source = SourceConfig::fromArray($data);
            if ($source->id !== '') {
                $sources[$source->id] = $source;
            }
        }

        return $sources;
    }

    /** @return array<string, SourceConfig> */
    public function enabled(): array
    {
        return array_filter($this->all(), static fn (SourceConfig $s): bool => $s->enabled);
    }

    public function get(string $id): ?SourceConfig
    {
        return $this->all()[$id] ?? null;
    }

    public function save(SourceConfig $source): void
    {
        $stored = get_option(self::OPTION, []);
        $stored = is_array($stored) ? $stored : [];
        $stored[$source->id] = $source->toArray();
        update_option(self::OPTION, $stored, false);
    }

    public function delete(string $id): void
    {
        $stored = get_option(self::OPTION, []);
        if (is_array($stored) && isset($stored[$id])) {
            unset($stored[$id]);
            update_option(self::OPTION, $stored, false);
        }
    }

    public function lastRunAt(string $id): int
    {
        $state = get_option(self::STATE_OPTION, []);

        return is_array($state) ? (int) ($state[$id]['last_run_at'] ?? 0) : 0;
    }

    public function markRun(string $id, ?int $timestamp = null): void
    {
        $state = get_option(self::STATE_OPTION, []);
        $state = is_array($state) ? $state : [];
        $state[$id]['last_run_at'] = $timestamp ?? time();
        update_option(self::STATE_OPTION, $state, false);
    }

    public function isDue(SourceConfig $source, ?int $now = null): bool
    {
        $now ??= time();

        return $source->enabled && ($now - $this->lastRunAt($source->id)) >= $source->intervalMinutes * MINUTE_IN_SECONDS;
    }
}
