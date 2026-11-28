<?php

declare(strict_types=1);

namespace EventImporter\Pipeline;

use EventImporter\Database\LogRepository;
use EventImporter\Database\RunRepository;
use EventImporter\Logging\Logger;
use EventImporter\Settings\Settings;

/** Daily job: purge old logs and runs. */
final class Maintenance
{
    public function __construct(
        private readonly Settings $settings,
        private readonly LogRepository $logs,
        private readonly RunRepository $runs,
        private readonly Logger $logger,
    ) {
    }

    public function cleanup(): void
    {
        $days = max(1, (int) $this->settings->get('general.log_retention_days'));
        $logs = $this->logs->purgeOlderThan($days);
        $runs = $this->runs->purgeOlderThan($days);

        if ($logs > 0 || $runs > 0) {
            $this->logger->info('Cleanup: removed {logs} log entries and {runs} runs older than {days} days.', [
                'logs' => $logs, 'runs' => $runs, 'days' => $days,
            ]);
        }
    }
}
