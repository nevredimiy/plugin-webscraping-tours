<?php

declare(strict_types=1);

namespace EventImporter\Admin\Tabs;

use EventImporter\Admin\AdminPage;
use EventImporter\Admin\TabInterface;
use EventImporter\Database\LogRepository;
use EventImporter\Database\RunRepository;
use EventImporter\Logging\LogLevel;
use EventImporter\Sources\SourceRepository;

/** Runs journal (counters per run) and the detailed log with filters. */
final class LogTab implements TabInterface
{
    private const PER_PAGE = 50;

    public function __construct(
        private readonly RunRepository $runs,
        private readonly LogRepository $logs,
        private readonly SourceRepository $sources,
    ) {
    }

    public function id(): string
    {
        return 'log';
    }

    public function title(): string
    {
        return __('Run log', 'event-importer');
    }

    public function render(): void
    {
        // Read-only filters from the query string: no nonce needed, values are sanitized/whitelisted.
        // phpcs:disable WordPress.Security.NonceVerification.Recommended
        $runId = isset($_GET['run']) ? absint($_GET['run']) : 0;
        $level = isset($_GET['level']) ? sanitize_key(wp_unslash($_GET['level'])) : '';
        $page  = isset($_GET['paged']) ? max(1, absint($_GET['paged'])) : 1;
        // phpcs:enable

        if (LogLevel::tryFrom($level) === null) {
            $level = '';
        }

        $this->renderRuns($runId);
        $this->renderLog($runId, $level, $page);
    }

    private function renderRuns(int $activeRunId): void
    {
        $runs    = $this->runs->latest(20);
        $sources = $this->sources->all();
        $columns = [
            'found'       => __('Found', 'event-importer'),
            'created'     => __('Created', 'event-importer'),
            'updated'     => __('Updated', 'event-importer'),
            'duplicates'  => __('Duplicates', 'event-importer'),
            'review'      => __('Review', 'event-importer'),
            'rejected'    => __('Rejected', 'event-importer'),
            'errors'      => __('Errors', 'event-importer'),
            'ai_requests' => __('AI requests', 'event-importer'),
        ];

        echo '<h2>' . esc_html__('Recent runs', 'event-importer') . '</h2>';

        if ($runs === []) {
            echo '<p>' . esc_html__('No runs yet.', 'event-importer') . '</p>';
            return;
        }

        echo '<table class="widefat striped eia-runs"><thead><tr>';
        echo '<th>#</th><th>' . esc_html__('Source', 'event-importer') . '</th><th>' . esc_html__('Trigger', 'event-importer')
            . '</th><th>' . esc_html__('Status', 'event-importer') . '</th><th>' . esc_html__('Started', 'event-importer')
            . '</th><th>' . esc_html__('Duration', 'event-importer') . '</th>';
        foreach ($columns as $label) {
            echo '<th class="num">' . esc_html($label) . '</th>';
        }
        echo '</tr></thead><tbody>';

        foreach ($runs as $run) {
            $id       = (int) $run['id'];
            $sourceId = (string) ($run['source_id'] ?? '');
            $source   = $sourceId === '' ? '—' : ($sources[$sourceId]->name ?? $sourceId);
            $duration = $run['finished_at']
                ? human_time_diff((int) strtotime($run['started_at'] . ' UTC'), (int) strtotime($run['finished_at'] . ' UTC'))
                : '…';

            printf(
                '<tr%s><td><a href="%s">%d</a></td><td>%s</td><td>%s</td><td><span class="eia-badge eia-status-%s" title="%s">%s</span></td><td>%s</td><td>%s</td>',
                $id === $activeRunId ? ' class="eia-active"' : '',
                esc_url(AdminPage::url(['tab' => 'log', 'run' => $id])),
                $id,
                esc_html($source),
                esc_html((string) $run['trigger_type']),
                esc_attr((string) $run['status']),
                esc_attr((string) ($run['message'] ?? '')),
                esc_html((string) $run['status']),
                esc_html(self::formatUtc((string) $run['started_at'])),
                esc_html($duration)
            );
            foreach (array_keys($columns) as $key) {
                echo '<td class="num">' . esc_html((string) (int) $run[$key]) . '</td>';
            }
            echo '</tr>';
        }
        echo '</tbody></table>';
    }

    private function renderLog(int $runId, string $level, int $page): void
    {
        $filters = array_filter(['run_id' => $runId, 'level' => $level]);
        $total   = $this->logs->count($filters);
        $entries = $this->logs->search($filters, self::PER_PAGE, ($page - 1) * self::PER_PAGE);

        echo '<h2>' . esc_html__('Log', 'event-importer') . '</h2>';

        // Filter form (GET).
        echo '<form method="get" class="eia-filters">';
        echo '<input type="hidden" name="page" value="' . esc_attr(AdminPage::SLUG) . '">';
        echo '<input type="hidden" name="tab" value="log">';
        echo '<label>' . esc_html__('Level', 'event-importer') . ' <select name="level"><option value="">' . esc_html__('All', 'event-importer') . '</option>';
        foreach (LogLevel::cases() as $case) {
            printf('<option value="%1$s"%2$s>%1$s</option>', esc_attr($case->value), selected($level, $case->value, false));
        }
        echo '</select></label> ';
        echo '<label>' . esc_html__('Run #', 'event-importer') . ' <input type="number" min="0" name="run" value="' . esc_attr($runId ?: '') . '" class="small-text"></label> ';
        submit_button(__('Filter', 'event-importer'), 'secondary', '', false);
        if ($filters) {
            echo ' <a class="button-link" href="' . esc_url(AdminPage::url(['tab' => 'log'])) . '">' . esc_html__('Reset', 'event-importer') . '</a>';
        }
        echo '</form>';

        if ($entries === []) {
            echo '<p>' . esc_html__('No log entries.', 'event-importer') . '</p>';
            return;
        }

        echo '<table class="widefat striped eia-log"><thead><tr><th>' . esc_html__('Time', 'event-importer') . '</th><th>'
            . esc_html__('Level', 'event-importer') . '</th><th>' . esc_html__('Run', 'event-importer') . '</th><th>'
            . esc_html__('Source', 'event-importer') . '</th><th>' . esc_html__('Event', 'event-importer') . '</th><th>'
            . esc_html__('Message', 'event-importer') . '</th></tr></thead><tbody>';

        foreach ($entries as $entry) {
            $context = '';
            if (!empty($entry['context'])) {
                $decoded = json_decode((string) $entry['context'], true);
                $pretty  = $decoded === null
                    ? (string) $entry['context']
                    : (string) wp_json_encode($decoded, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                $context = '<details><summary>' . esc_html__('context', 'event-importer') . '</summary><pre>' . esc_html($pretty) . '</pre></details>';
            }

            printf(
                '<tr><td class="eia-nowrap">%s</td><td><span class="eia-badge eia-level-%s">%s</span></td><td>%s</td><td>%s</td><td>%s</td><td>%s%s</td></tr>',
                esc_html(self::formatUtc((string) $entry['created_at'])),
                esc_attr((string) $entry['level']),
                esc_html((string) $entry['level']),
                $entry['run_id'] ? '<a href="' . esc_url(AdminPage::url(['tab' => 'log', 'run' => (int) $entry['run_id']])) . '">' . (int) $entry['run_id'] . '</a>' : '—',
                esc_html((string) ($entry['source_id'] ?? '—')),
                $entry['event_id'] ? (int) $entry['event_id'] : '—',
                esc_html((string) $entry['message']),
                $context // escaped above
            );
        }
        echo '</tbody></table>';

        $pages = (int) ceil($total / self::PER_PAGE);
        if ($pages > 1) {
            $links = paginate_links([
                'base'    => add_query_arg('paged', '%#%'),
                'format'  => '',
                'current' => $page,
                'total'   => $pages,
            ]);
            echo '<div class="tablenav"><div class="tablenav-pages">' . wp_kses_post((string) $links) . '</div></div>';
        }
    }

    private static function formatUtc(string $mysqlUtc): string
    {
        $timestamp = strtotime($mysqlUtc . ' UTC');

        return $timestamp ? (string) wp_date(get_option('date_format') . ' ' . get_option('time_format') . ':s', $timestamp) : '';
    }
}
