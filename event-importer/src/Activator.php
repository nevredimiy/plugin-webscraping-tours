<?php

declare(strict_types=1);

namespace EventImporter;

use EventImporter\Database\Schema;
use EventImporter\Queue\Scheduler;
use EventImporter\Settings\Settings;
use EventImporter\Sources\SourceRepository;

final class Activator
{
    public static function activate(): void
    {
        Schema::install();

        // Options are not autoloaded: they are only needed by admin screens and background jobs.
        // Settings store only what the admin changed; defaults come from Settings::defaults() at read time,
        // so new or changed defaults in plugin updates take effect.
        add_option(Settings::OPTION, [], '', false);
        add_option(SourceRepository::OPTION, [], '', false);
        add_option(SourceRepository::STATE_OPTION, [], '', false);

        // Action Scheduler is not initialised yet during activation,
        // so recurring jobs are (re)created on the next action_scheduler_init.
        Scheduler::resetScheduleMarker();
    }

    public static function deactivate(): void
    {
        Scheduler::unscheduleAll();
        Scheduler::resetScheduleMarker();
    }
}
