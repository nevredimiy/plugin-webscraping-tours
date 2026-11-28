<?php

declare(strict_types=1);

namespace EventImporter\Queue;

use EventImporter\Settings\Settings;

/**
 * Thin wrapper around Action Scheduler: hook names and scheduling helpers.
 *
 * Job flow:
 *   eia_tick (recurring) -> eia_collect_source (per due source) -> eia_process_event (per event)
 *   review decision "not a duplicate" -> eia_continue_event (dedup again, then the rest of the pipeline)
 *   "Run now" button     -> eia_run_all -> eia_collect_source for every enabled source
 *   eia_cleanup (daily)  -> purge old logs and runs
 */
final class Scheduler
{
    public const GROUP = 'event-importer';

    public const HOOK_TICK           = 'eia_tick';
    public const HOOK_RUN_ALL        = 'eia_run_all';
    public const HOOK_COLLECT_SOURCE = 'eia_collect_source';
    public const HOOK_PROCESS_EVENT  = 'eia_process_event';
    public const HOOK_CONTINUE_EVENT = 'eia_continue_event'; // resume after normalization (review decisions, retries)
    public const HOOK_CLEANUP        = 'eia_cleanup';

    public const HOOKS = [
        self::HOOK_TICK,
        self::HOOK_RUN_ALL,
        self::HOOK_COLLECT_SOURCE,
        self::HOOK_PROCESS_EVENT,
        self::HOOK_CONTINUE_EVENT,
        self::HOOK_CLEANUP,
    ];

    /** Stores "plugin version|tick interval" for which recurring jobs were created. */
    private const MARKER_OPTION = 'eia_schedule_marker';

    public function __construct(private readonly Settings $settings)
    {
    }

    /**
     * Hooked to action_scheduler_init. Cheap on every request: one autoloaded option read.
     * Recreates recurring jobs only after activation, update or interval change.
     */
    public function ensureRecurring(): void
    {
        $interval = max(5 * MINUTE_IN_SECONDS, (int) $this->settings->get('general.tick_interval'));
        $marker   = EIA_VERSION . '|' . $interval;

        if (get_option(self::MARKER_OPTION) === $marker) {
            return;
        }

        as_unschedule_all_actions(self::HOOK_TICK, [], self::GROUP);
        as_unschedule_all_actions(self::HOOK_CLEANUP, [], self::GROUP);

        as_schedule_recurring_action(time() + MINUTE_IN_SECONDS, $interval, self::HOOK_TICK, [], self::GROUP, true);
        as_schedule_recurring_action(
            (int) strtotime('tomorrow 03:00 UTC'),
            DAY_IN_SECONDS,
            self::HOOK_CLEANUP,
            [],
            self::GROUP,
            true
        );

        update_option(self::MARKER_OPTION, $marker, true);
    }

    public function enqueueRunAll(string $trigger): int
    {
        return (int) as_enqueue_async_action(self::HOOK_RUN_ALL, ['trigger' => $trigger], self::GROUP, true);
    }

    public function enqueueCollect(string $sourceId, string $trigger): int
    {
        return (int) as_enqueue_async_action(
            self::HOOK_COLLECT_SOURCE,
            ['source_id' => $sourceId, 'trigger' => $trigger],
            self::GROUP,
            true // do not queue the same source twice while one job is pending
        );
    }

    public function enqueueProcess(int $eventId, int $runId): int
    {
        return (int) as_enqueue_async_action(
            self::HOOK_PROCESS_EVENT,
            ['event_id' => $eventId, 'run_id' => $runId],
            self::GROUP,
            true
        );
    }

    public function enqueueContinue(int $eventId, int $runId = 0): int
    {
        return (int) as_enqueue_async_action(
            self::HOOK_CONTINUE_EVENT,
            ['event_id' => $eventId, 'run_id' => $runId],
            self::GROUP,
            true
        );
    }

    public function scheduleContinue(int $eventId, int $runId, int $delaySeconds): int
    {
        return (int) as_schedule_single_action(
            time() + max(1, $delaySeconds),
            self::HOOK_CONTINUE_EVENT,
            ['event_id' => $eventId, 'run_id' => $runId],
            self::GROUP,
            true
        );
    }

    public function scheduleProcess(int $eventId, int $runId, int $delaySeconds): int
    {
        return (int) as_schedule_single_action(
            time() + max(1, $delaySeconds),
            self::HOOK_PROCESS_EVENT,
            ['event_id' => $eventId, 'run_id' => $runId],
            self::GROUP,
            true
        );
    }

    public function nextTick(): ?int
    {
        $next = as_next_scheduled_action(self::HOOK_TICK, null, self::GROUP);

        return is_int($next) ? $next : null;
    }

    public function pendingCount(): int
    {
        $ids = as_get_scheduled_actions([
            'group'    => self::GROUP,
            'status'   => \ActionScheduler_Store::STATUS_PENDING,
            'per_page' => 500,
        ], 'ids');

        return is_array($ids) ? count($ids) : 0;
    }

    public static function unscheduleAll(): void
    {
        if (!function_exists('as_unschedule_all_actions')) {
            return;
        }
        foreach (self::HOOKS as $hook) {
            as_unschedule_all_actions($hook, [], self::GROUP);
        }
    }

    public static function resetScheduleMarker(): void
    {
        delete_option(self::MARKER_OPTION);
    }
}
