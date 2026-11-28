<?php

declare(strict_types=1);

namespace EventImporter;

use EventImporter\Admin\AdminPage;
use EventImporter\Banner\BannerGenerator;
use EventImporter\Domain\EventStatus;
use EventImporter\Publishing\CategoryMapper;
use EventImporter\Publishing\MecPublisher;
use EventImporter\Publishing\NullLinker;
use EventImporter\AI\AiClient;
use EventImporter\AI\ContentGenerator;
use EventImporter\AI\ProviderRegistry;
use EventImporter\AI\UsageTracker;
use EventImporter\Cli\Commands;
use EventImporter\Database\EventRepository;
use EventImporter\Dedup\Deduplicator;
use EventImporter\Dedup\ReviewService;
use EventImporter\Dedup\TitleSimilarity;
use EventImporter\Database\LogRepository;
use EventImporter\Database\RunRepository;
use EventImporter\Database\Schema;
use EventImporter\Http\HttpClient;
use EventImporter\Logging\Logger;
use EventImporter\Logging\LogLevel;
use EventImporter\Normalization\CityDirectory;
use EventImporter\Normalization\Normalizer;
use EventImporter\Normalization\RecurrenceExpander;
use EventImporter\Pipeline\Collector;
use EventImporter\Pipeline\EventProcessor;
use EventImporter\Pipeline\Maintenance;
use EventImporter\Pipeline\SourceTester;
use EventImporter\Queue\Scheduler;
use EventImporter\Settings\Settings;
use EventImporter\Sources\AdapterRegistry;
use EventImporter\Sources\SourceRepository;

/**
 * Composition root: builds services once and wires WordPress / Action Scheduler hooks.
 */
final class Plugin
{
    private static ?self $instance = null;

    public readonly Settings $settings;
    public readonly Logger $logger;
    public readonly LogRepository $logs;
    public readonly RunRepository $runs;
    public readonly EventRepository $events;
    public readonly SourceRepository $sources;
    public readonly AdapterRegistry $adapters;
    public readonly Normalizer $normalizer;
    public readonly Scheduler $scheduler;
    public readonly Collector $collector;
    public readonly EventProcessor $processor;
    public readonly SourceTester $tester;
    public readonly ReviewService $review;
    public readonly UsageTracker $usage;
    public readonly AiClient $ai;
    public readonly ContentGenerator $generator;
    public readonly CategoryMapper $categories;
    public readonly BannerGenerator $banners;
    public readonly MecPublisher $publisher;
    public readonly Maintenance $maintenance;

    private bool $booted = false;

    public static function instance(): self
    {
        return self::$instance ??= new self();
    }

    private function __construct()
    {
        $this->settings    = new Settings();
        $this->logger      = new Logger(LogLevel::tryFrom((string) $this->settings->get('general.log_level')) ?? LogLevel::Info);
        $this->logs        = new LogRepository();
        $this->runs        = new RunRepository();
        $this->events      = new EventRepository();
        $this->sources     = new SourceRepository();
        $this->adapters    = new AdapterRegistry(new HttpClient($this->settings), $this->settings);
        $cities            = new CityDirectory();
        $this->normalizer  = new Normalizer($this->settings, $cities, new RecurrenceExpander());
        $this->scheduler   = new Scheduler($this->settings);
        $this->collector   = new Collector($this->sources, $this->adapters, $this->events, $this->runs, $this->scheduler, $this->settings, $this->logger);
        $this->usage       = new UsageTracker();
        $this->ai          = new AiClient($this->settings, new ProviderRegistry(), $this->usage, $this->runs, $this->logger);
        $this->generator   = new ContentGenerator($this->ai, $this->settings);
        $this->categories  = new CategoryMapper($this->settings);
        $this->banners     = new BannerGenerator($this->settings);
        $this->publisher   = new MecPublisher($this->settings, NullLinker::detect(), $this->categories, $this->banners, $this->logger);
        $this->processor   = new EventProcessor(
            $this->events,
            $this->sources,
            $this->adapters,
            $this->normalizer,
            new Deduplicator($this->events, $this->settings, new TitleSimilarity($cities->keys())),
            $this->ai,
            $this->generator,
            $this->publisher,
            $this->runs,
            $this->scheduler,
            $this->logger
        );
        $this->review      = new ReviewService($this->events, $this->scheduler, $this->logger);
        $this->tester      = new SourceTester($this->adapters, $this->normalizer);
        $this->maintenance = new Maintenance($this->settings, $this->logs, $this->runs, $this->logger);
    }

    public function boot(): void
    {
        if ($this->booted) {
            return;
        }
        $this->booted = true;

        Schema::maybeUpgrade();

        add_action('init', static function (): void {
            load_plugin_textdomain('event-importer', false, dirname(plugin_basename(EIA_FILE)) . '/languages');
        });

        // Background jobs. Action Scheduler passes args positionally (array_values of the stored args).
        add_action('action_scheduler_init', [$this->scheduler, 'ensureRecurring']);
        add_action(Scheduler::HOOK_TICK, [$this->collector, 'tick']);
        add_action(Scheduler::HOOK_RUN_ALL, [$this->collector, 'runAll'], 10, 1);
        add_action(Scheduler::HOOK_COLLECT_SOURCE, function (string $sourceId, string $trigger = 'cron'): void {
            $this->collector->collectSource($sourceId, $trigger);
        }, 10, 2);
        add_action(Scheduler::HOOK_PROCESS_EVENT, function (int|string $eventId, int|string $runId = 0): void {
            $this->processor->process((int) $eventId, (int) $runId);
        }, 10, 2);
        add_action(Scheduler::HOOK_CONTINUE_EVENT, function (int|string $eventId, int|string $runId = 0): void {
            $this->processor->continueEvent((int) $eventId, (int) $runId);
        }, 10, 2);
        add_action(Scheduler::HOOK_CLEANUP, [$this->maintenance, 'cleanup']);

        // Editors work on the MEC posts: keep our status in sync.
        add_action('transition_post_status', [$this, 'onPostStatus'], 10, 3);

        if (is_admin()) {
            (new AdminPage($this))->register();
        }

        if (defined('WP_CLI') && WP_CLI) {
            \WP_CLI::add_command('eia', new Commands($this));
        }
    }

    /**
     * Draft published by an editor -> "published"; post trashed -> the event is withdrawn for good
     * (reason removed_by_editor: collections will not recreate it).
     */
    public function onPostStatus(string $new, string $old, \WP_Post $post): void
    {
        if ($post->post_type !== MecPublisher::POST_TYPE || $new === $old) {
            return;
        }
        $eventId = MecPublisher::eventIdOfPost($post->ID);
        if ($eventId <= 0 || $this->events->find($eventId) === null) {
            return;
        }

        if ($old === 'trash') {
            // Restored from the trash: the event is managed again; "published" if any language is.
            $posts     = json_decode((string) ($this->events->find($eventId)['post_ids'] ?? ''), true);
            $published = $new === 'publish';
            foreach (is_array($posts) ? $posts : [] as $postId) {
                $published = $published || get_post_status((int) $postId) === 'publish';
            }
            $this->events->update($eventId, [
                'status'        => $published ? EventStatus::Published->value : EventStatus::Draft->value,
                'reason_code'   => '',
                'status_reason' => sprintf('Post #%d restored from trash.', $post->ID),
            ]);
        } elseif ($new === 'publish') {
            $this->events->update($eventId, ['status' => EventStatus::Published->value]);
        } elseif ($new === 'trash') {
            $this->events->update($eventId, [
                'status'        => EventStatus::Rejected->value,
                'reason_code'   => EventStatus::REMOVED_BY_EDITOR,
                'status_reason' => sprintf('Post #%d moved to trash by an editor.', $post->ID),
            ]);
            $this->logger->info('Event #{event_id}: post #{post} trashed by an editor, the event will not be re-imported.', ['event_id' => $eventId, 'post' => $post->ID]);
        }
    }
}
