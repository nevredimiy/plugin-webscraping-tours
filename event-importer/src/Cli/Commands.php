<?php

declare(strict_types=1);

namespace EventImporter\Cli;

use EventImporter\Domain\EventStatus;
use EventImporter\Plugin;
use EventImporter\Sources\Presets;
use WP_CLI;
use WP_CLI\Utils;

/**
 * Event Importer tools.
 *
 * ## EXAMPLES
 *
 *     wp eia sources seed
 *     wp eia test costablanca --limit=5
 *     wp eia collect alicanteturismo --sync
 *     wp eia events --status=ready
 */
final class Commands
{
    public function __construct(private readonly Plugin $plugin)
    {
    }

    /**
     * Manage sources.
     *
     * ## OPTIONS
     *
     * <action>
     * : list | seed | presets
     *
     * [--force]
     * : With "seed": overwrite existing sources with preset values.
     *
     * @param list<string>          $args
     * @param array<string, string> $assoc
     */
    public function sources(array $args, array $assoc): void
    {
        switch ($args[0] ?? 'list') {
            case 'presets':
                $rows = [];
                foreach (Presets::all() as $key => $preset) {
                    $rows[] = ['preset' => $key, 'label' => $preset['label'], 'adapter' => $preset['config']['adapter']];
                }
                Utils\format_items('table', $rows, ['preset', 'label', 'adapter']);
                return;

            case 'seed':
                foreach (['alicanteturismo', 'costablanca', 'torrevieja'] as $key) {
                    $source = Presets::get($key);
                    if ($source === null) {
                        continue;
                    }
                    if ($this->plugin->sources->get($source->id) !== null && !isset($assoc['force'])) {
                        WP_CLI::log("{$source->id}: exists, skipped (use --force to overwrite)");
                        continue;
                    }
                    $this->plugin->sources->save($source);
                    WP_CLI::success("{$source->id}: saved" . ($source->enabled ? '' : ' (disabled)'));
                }
                return;

            default:
                $rows = [];
                foreach ($this->plugin->sources->all() as $source) {
                    $last   = $this->plugin->sources->lastRunAt($source->id);
                    $rows[] = [
                        'id'       => $source->id,
                        'name'     => $source->name,
                        'adapter'  => $source->adapter,
                        'enabled'  => $source->enabled ? 'yes' : 'no',
                        'interval' => $source->intervalMinutes . ' min',
                        'last_run' => $last ? wp_date('Y-m-d H:i', $last) : '—',
                        'events'   => $this->statusSummary($source->id),
                    ];
                }
                Utils\format_items('table', $rows, ['id', 'name', 'adapter', 'enabled', 'interval', 'last_run', 'events']);
        }
    }

    /**
     * Dry run: fetch the list and the first N events of a source, normalize, print. Writes nothing.
     *
     * ## OPTIONS
     *
     * <source>
     * : Source id.
     *
     * [--limit=<n>]
     * : How many events to fetch in detail.
     * ---
     * default: 5
     * ---
     *
     * [--format=<format>]
     * : table | json | yaml
     * ---
     * default: table
     * ---
     *
     * @param list<string>          $args
     * @param array<string, string> $assoc
     */
    public function test(array $args, array $assoc): void
    {
        $source = $this->plugin->sources->get($args[0]) ?? WP_CLI::error("Unknown source {$args[0]}.");
        $result = $this->plugin->tester->test($source, (int) $assoc['limit']);

        if (!$result['ok']) {
            WP_CLI::error($result['error']);
        }
        WP_CLI::log(sprintf('Found %d events in %.1fs. Details of the first %d:', $result['found'], $result['seconds'], count($result['events'])));

        $fields = ['status', 'start', 'end', 'city', 'title', 'reason', 'categories'];
        Utils\format_items($assoc['format'], $result['events'], $assoc['format'] === 'table' ? $fields : array_keys($result['events'][0] ?? ['status' => 1]));
    }

    /**
     * Collect a source now (even if disabled).
     *
     * ## OPTIONS
     *
     * <source>
     * : Source id.
     *
     * [--sync]
     * : Process the queued events in this process instead of Action Scheduler.
     *
     * @param list<string>          $args
     * @param array<string, string> $assoc
     */
    public function collect(array $args, array $assoc): void
    {
        $sync   = isset($assoc['sync']);
        $result = $this->plugin->collector->collectSource($args[0], 'manual', !$sync);
        if ($result === null) {
            WP_CLI::error('Collection failed, see `wp eia log`.');
        }

        WP_CLI::log(sprintf('Run #%d: found %d, queued %d, unchanged %d.', $result['run_id'], $result['found'], $result['queued'], $result['unchanged']));
        if (!$sync) {
            WP_CLI::success('Events queued in Action Scheduler.');
            return;
        }

        $counts   = [];
        $progress = Utils\make_progress_bar('Processing', count($result['event_ids']));
        foreach ($result['event_ids'] as $id) {
            $status = $this->plugin->processor->process($id, $result['run_id']);
            $key    = $status->value ?? 'missing';
            $counts[$key] = ($counts[$key] ?? 0) + 1;
            $progress->tick();
        }
        $progress->finish();

        $this->plugin->runs->finish($result['run_id'], 'done', $this->summary($counts));
        WP_CLI::success($this->summary($counts));
    }

    /**
     * List collected events.
     *
     * ## OPTIONS
     *
     * [--status=<status>]
     * : new | ready | rejected | error | ...
     *
     * [--source=<id>]
     * : Source id.
     *
     * [--limit=<n>]
     * : Max rows.
     * ---
     * default: 30
     * ---
     *
     * [--format=<format>]
     * : table | json | csv | yaml
     * ---
     * default: table
     * ---
     *
     * @param list<string>          $args
     * @param array<string, string> $assoc
     */
    public function events(array $args, array $assoc): void
    {
        $rows = $this->plugin->events->search(
            array_filter(['status' => $assoc['status'] ?? '', 'source_id' => $assoc['source'] ?? '']),
            (int) $assoc['limit']
        );
        $items = array_map(static fn (array $r): array => [
            'id'      => $r['id'],
            'source'  => $r['source_id'],
            'status'  => $r['status'] . ($r['reason_code'] ? ':' . $r['reason_code'] : ''),
            'start'   => $r['start_at'] ? substr((string) $r['start_at'], 0, 16) : '',
            'end'     => $r['end_at'] ? substr((string) $r['end_at'], 0, 16) : '',
            'all_day' => $r['all_day'] ? 'yes' : '',
            'rec'     => $r['is_recurring'] ? 'yes' : '',
            'city'    => $r['city'],
            'title'   => mb_strimwidth((string) $r['title'], 0, 60, '…'),
        ], $rows);

        Utils\format_items($assoc['format'], $items, ['id', 'source', 'status', 'start', 'end', 'all_day', 'rec', 'city', 'title']);
    }

    /**
     * Show recent log entries.
     *
     * ## OPTIONS
     *
     * [--limit=<n>]
     * : Max rows.
     * ---
     * default: 30
     * ---
     *
     * [--level=<level>]
     * : debug | info | warning | error
     *
     * @param list<string>          $args
     * @param array<string, string> $assoc
     */
    public function log(array $args, array $assoc): void
    {
        $rows = $this->plugin->logs->search(array_filter(['level' => $assoc['level'] ?? '']), (int) $assoc['limit']);
        Utils\format_items('table', array_reverse($rows), ['id', 'created_at', 'level', 'run_id', 'source_id', 'event_id', 'message']);
    }

    /**
     * Delete collected rows of a source (to re-import from scratch). MEC posts are not touched.
     *
     * ## OPTIONS
     *
     * <source>
     * : Source id.
     *
     * [--yes]
     * : Skip confirmation.
     *
     * @param list<string>          $args
     * @param array<string, string> $assoc
     */
    public function reset(array $args, array $assoc): void
    {
        WP_CLI::confirm("Delete all collected rows of source {$args[0]}?", $assoc);
        $deleted = $this->plugin->events->deleteBySource($args[0]);
        WP_CLI::success("Deleted {$deleted} rows.");
    }

    /**
     * Process stored events again, e.g. after changing settings (durations, thresholds).
     *
     * ## OPTIONS
     *
     * [--source=<id>]
     * : Only this source.
     *
     * [--status=<status>]
     * : Only rows with this status (ready, rejected, review, duplicate, error...).
     *
     * [--reason=<code>]
     * : Only rows with this reason code (too_long, past, beyond_horizon...).
     *
     * [--[no-]fetch]
     * : Request the source again (default). --no-fetch re-runs dedup (and later steps) on the stored normalized data.
     *
     * [--sync]
     * : Run in this process instead of queueing jobs.
     *
     * @param list<string>          $args
     * @param array<string, string> $assoc
     */
    public function reprocess(array $args, array $assoc): void
    {
        $ids     = $this->plugin->events->idsWhere($assoc['source'] ?? '', $assoc['status'] ?? '', $assoc['reason'] ?? '');
        $noFetch = array_key_exists('fetch', $assoc) && !$assoc['fetch'];
        if ($ids === []) {
            WP_CLI::success('Nothing to reprocess.');
            return;
        }

        if (!isset($assoc['sync'])) {
            foreach ($ids as $id) {
                $noFetch ? $this->plugin->scheduler->enqueueContinue($id) : $this->plugin->scheduler->enqueueProcess($id, 0);
            }
            WP_CLI::success(sprintf('Queued %d event(s).', count($ids)));
            return;
        }

        $counts   = [];
        $progress = Utils\make_progress_bar('Reprocessing', count($ids));
        foreach ($ids as $id) {
            $status = $noFetch ? $this->plugin->processor->continueEvent($id) : $this->plugin->processor->process($id);
            $key    = $status->value ?? 'skipped';
            $counts[$key] = ($counts[$key] ?? 0) + 1;
            $progress->tick();
        }
        $progress->finish();
        WP_CLI::success($this->summary($counts));
    }

    /**
     * Possible duplicates: list or decide.
     *
     * ## OPTIONS
     *
     * [<action>]
     * : list | duplicates | duplicate | distinct
     * ---
     * default: list
     * ---
     *
     * [<id>]
     * : Event id for "duplicate" / "distinct".
     *
     * @param list<string>          $args
     * @param array<string, string> $assoc
     */
    public function review(array $args, array $assoc): void
    {
        $action = $args[0] ?? 'list';
        $id     = (int) ($args[1] ?? 0);

        if ($action === 'duplicate' || $action === 'distinct') {
            $ok = $action === 'duplicate' ? $this->plugin->review->confirmDuplicate($id) : $this->plugin->review->markDistinct($id);
            $ok ? WP_CLI::success("Event #{$id}: {$action}.") : WP_CLI::error("Event #{$id} is not waiting for a decision.");
            return;
        }

        $status = $action === 'duplicates' ? EventStatus::Duplicate : EventStatus::Review;
        $rows   = [];
        foreach ($this->plugin->review->pairs($status, 100) as $pair) {
            $e = $pair['event'];
            $c = $pair['candidate'];
            $rows[] = [
                'id'      => $e['id'],
                'score'   => $e['match_score'] . '%',
                'event'   => mb_strimwidth($e['source_id'] . ': ' . $e['title'], 0, 55, '…'),
                'start'   => substr((string) $e['start_at'], 0, 10),
                'other'   => $c ? mb_strimwidth('#' . $c['id'] . ' ' . $c['source_id'] . ': ' . $c['title'], 0, 55, '…') : '—',
                'o_start' => $c ? substr((string) $c['start_at'], 0, 10) : '',
                'city'    => $e['city'],
            ];
        }
        Utils\format_items('table', $rows, ['id', 'score', 'event', 'start', 'other', 'o_start', 'city']);
    }

    /**
     * AI tools.
     *
     * ## OPTIONS
     *
     * <action>
     * : prompt (show the request for an event, free) | test (paid request, prints texts) | usage
     *
     * [<event_id>]
     * : Event id for prompt / test.
     *
     * [--save]
     * : With "test": store the texts on the event (status "generated").
     *
     * @param list<string>          $args
     * @param array<string, string> $assoc
     */
    public function ai(array $args, array $assoc): void
    {
        $action = $args[0] ?? 'usage';

        if ($action === 'usage') {
            $priceIn  = (float) $this->plugin->settings->get('ai.price_input');
            $priceOut = (float) $this->plugin->settings->get('ai.price_output');
            $rows     = [];
            foreach ($this->plugin->usage->months() as $month => $row) {
                $rows[] = [
                    'month' => $month, 'requests' => $row['requests'] ?? 0, 'errors' => $row['errors'] ?? 0,
                    'input' => $row['input'] ?? 0, 'cache_read' => $row['cache_read'] ?? 0, 'output' => $row['output'] ?? 0,
                    'usd'   => number_format(\EventImporter\AI\UsageTracker::estimateCost($row, $priceIn, $priceOut), 2),
                ];
            }
            WP_CLI::log(sprintf('Provider: %s, model: %s, configured: %s', $this->plugin->ai->providerId(), $this->plugin->ai->model(), $this->plugin->ai->isConfigured() ? 'yes' : 'no'));
            Utils\format_items('table', $rows, ['month', 'requests', 'errors', 'input', 'cache_read', 'output', 'usd']);
            return;
        }

        $id   = (int) ($args[1] ?? 0);
        $row  = $this->plugin->events->find($id) ?? WP_CLI::error("Event #{$id} not found.");
        $data = json_decode((string) $row['normalized_data'], true);
        if (!is_array($data)) {
            WP_CLI::error("Event #{$id} has no normalized data.");
        }
        $event = \EventImporter\Normalization\NormalizedEvent::fromArray($data);

        if ($action === 'prompt') {
            $request = $this->plugin->generator->buildRequest($event, $this->plugin->generator->languages());
            WP_CLI::log("=== SYSTEM ===\n" . $request->system . "\n\n=== USER ===\n" . $request->user . "\n\n=== SCHEMA ===\n"
                . wp_json_encode($request->schema, JSON_PRETTY_PRINT));
            return;
        }

        try {
            $content = $this->plugin->generator->generate($event, ['event_id' => $id, 'source_id' => $row['source_id']]);
        } catch (\EventImporter\AI\AiException $e) {
            WP_CLI::error($e->getMessage());
            return;
        }
        foreach ($content->texts as $lang => $texts) {
            WP_CLI::log("\n[{$lang}] " . $texts['title'] . "\n" . $texts['excerpt'] . "\n\n" . $texts['description']);
        }
        foreach ($content->warnings as $warning) {
            WP_CLI::warning($warning);
        }
        if (isset($assoc['save'])) {
            $this->plugin->events->update($id, ['ai_data' => $content->toArray(), 'status' => EventStatus::Generated->value]);
        }
        WP_CLI::success(sprintf('%s, %d input + %d output tokens.', $content->model, $content->inputTokens, $content->outputTokens));
    }

    /**
     * Run the pipeline from the stored normalized data (dedup -> AI if needed -> MEC) for one event.
     *
     * ## OPTIONS
     *
     * <id>
     * : Event id.
     *
     * @param list<string>          $args
     * @param array<string, string> $assoc
     */
    public function publish(array $args, array $assoc): void
    {
        $id     = (int) $args[0];
        $status = $this->plugin->processor->continueEvent($id);
        $row    = $this->plugin->events->find($id);
        if ($status === null || $row === null) {
            WP_CLI::error("Event #{$id} cannot be processed.");
            return;
        }
        WP_CLI::log(sprintf('Status: %s %s %s', $status->value, (string) $row['reason_code'], (string) $row['status_reason']));
        foreach ((array) json_decode((string) $row['post_ids'], true) as $lang => $postId) {
            WP_CLI::log(sprintf('  %s: #%d %s %s', $lang, (int) $postId, (string) get_post_status((int) $postId), (string) get_permalink((int) $postId)));
        }
    }

    private function statusSummary(string $sourceId): string
    {
        $counts = $this->plugin->events->countByStatus($sourceId);

        return $counts ? $this->summary($counts) : '—';
    }

    /** @param array<string, int> $counts */
    private function summary(array $counts): string
    {
        ksort($counts);

        return implode(', ', array_map(static fn ($k, $v): string => "{$k}: {$v}", array_keys($counts), $counts));
    }
}
