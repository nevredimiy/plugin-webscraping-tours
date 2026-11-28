<?php

declare(strict_types=1);

namespace EventImporter\AI;

use EventImporter\Queue\Lock;

/**
 * Monthly AI usage counters (option eia_ai_usage), kept for 13 months:
 *   'YYYY-MM' => [requests, errors, input, output, cache_read, cache_write, models => [model => requests]]
 */
final class UsageTracker
{
    public const OPTION = 'eia_ai_usage';

    public function record(string $model, int $input, int $output, int $cacheRead, int $cacheWrite, bool $ok): void
    {
        $locked = Lock::acquireWait('ai_usage', 3.0, 30);
        try {
            $usage = get_option(self::OPTION, []);
            $usage = is_array($usage) ? $usage : [];
            $month = gmdate('Y-m');
            $row   = $usage[$month] ?? [];

            $row['requests']    = (int) ($row['requests'] ?? 0) + 1;
            $row['errors']      = (int) ($row['errors'] ?? 0) + ($ok ? 0 : 1);
            $row['input']       = (int) ($row['input'] ?? 0) + $input;
            $row['output']      = (int) ($row['output'] ?? 0) + $output;
            $row['cache_read']  = (int) ($row['cache_read'] ?? 0) + $cacheRead;
            $row['cache_write'] = (int) ($row['cache_write'] ?? 0) + $cacheWrite;
            $row['models'][$model] = (int) ($row['models'][$model] ?? 0) + 1;

            $usage[$month] = $row;
            krsort($usage);
            update_option(self::OPTION, array_slice($usage, 0, 13, true), false);
        } finally {
            if ($locked) {
                Lock::release('ai_usage');
            }
        }
    }

    /** @return array<string, array<string, mixed>> month => counters, newest first */
    public function months(): array
    {
        $usage = get_option(self::OPTION, []);

        return is_array($usage) ? $usage : [];
    }

    /**
     * Rough cost in USD from per-million prices (cache reads are billed at ~10% of input; writes at ~125%).
     *
     * @param array<string, mixed> $row
     */
    public static function estimateCost(array $row, float $pricePerMInput, float $pricePerMOutput): float
    {
        $input = (int) ($row['input'] ?? 0) + 0.1 * (int) ($row['cache_read'] ?? 0) + 1.25 * (int) ($row['cache_write'] ?? 0);

        return ($input * $pricePerMInput + (int) ($row['output'] ?? 0) * $pricePerMOutput) / 1_000_000;
    }
}
