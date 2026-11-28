<?php

declare(strict_types=1);

namespace EventImporter\Admin;

use EventImporter\Admin\Tabs\LogTab;
use EventImporter\Admin\Tabs\AiTab;
use EventImporter\Admin\Tabs\BannerTab;
use EventImporter\Admin\Tabs\CategoriesTab;
use EventImporter\Admin\Tabs\PublishingTab;
use EventImporter\Admin\Tabs\ReviewTab;
use EventImporter\Admin\Tabs\SourcesTab;
use EventImporter\Plugin;

/**
 * Single admin page with tabs: admin.php?page=event-importer&tab=<id>
 */
final class AdminPage
{
    public const SLUG = 'event-importer';

    private const CAPABILITY = 'manage_options';
    private const RUN_ACTION = 'eia_run_now';

    /** @var array<string, TabInterface> */
    private array $tabs = [];

    private string $hookSuffix = '';

    public function __construct(private readonly Plugin $plugin)
    {
    }

    public static function capability(): string
    {
        return (string) apply_filters('eia_capability', self::CAPABILITY);
    }

    /** @param array<string, string|int> $args Query args added to the page URL. */
    public static function url(array $args = []): string
    {
        return add_query_arg(array_merge(['page' => self::SLUG], $args), admin_url('admin.php'));
    }

    public function register(): void
    {
        add_action('admin_menu', [$this, 'addMenu']);
        add_action('admin_enqueue_scripts', [$this, 'enqueueAssets']);
        add_action('admin_post_' . self::RUN_ACTION, [$this, 'handleRunNow']);

        // admin-post.php fires admin_init before admin_post_*; tabs are built after init (translations loaded).
        add_action('admin_init', function (): void {
            foreach ($this->tabs() as $tab) {
                if ($tab instanceof ActionsProvider) {
                    $tab->registerActions();
                }
            }
        });
    }

    public function addMenu(): void
    {
        $this->hookSuffix = (string) add_menu_page(
            __('Event Importer', 'event-importer'),
            __('Event Importer', 'event-importer'),
            self::capability(),
            self::SLUG,
            [$this, 'render'],
            'dashicons-calendar-alt',
            58
        );
    }

    public function enqueueAssets(string $hookSuffix): void
    {
        if ($hookSuffix !== $this->hookSuffix) {
            return;
        }
        wp_enqueue_style('eia-admin', EIA_URL . 'assets/admin.css', [], EIA_VERSION);
    }

    public function handleRunNow(): void
    {
        if (!current_user_can(self::capability())) {
            wp_die(esc_html__('You are not allowed to do this.', 'event-importer'), '', ['response' => 403]);
        }
        check_admin_referer(self::RUN_ACTION);

        $this->plugin->scheduler->enqueueRunAll('manual');
        $this->plugin->logger->info('Manual run requested by {user}.', ['user' => wp_get_current_user()->user_login]);

        wp_safe_redirect(self::url(['tab' => 'log', 'eia_notice' => 'run_queued']));
        exit;
    }

    public function render(): void
    {
        if (!current_user_can(self::capability())) {
            wp_die(esc_html__('You are not allowed to access this page.', 'event-importer'), '', ['response' => 403]);
        }

        $tabs = $this->tabs();
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- navigation only
        $current = isset($_GET['tab']) ? sanitize_key(wp_unslash($_GET['tab'])) : '';
        if (!isset($tabs[$current])) {
            $current = array_key_first($tabs);
        }

        echo '<div class="wrap eia-wrap">';
        echo '<h1 class="wp-heading-inline">' . esc_html__('Event Importer', 'event-importer') . '</h1>';
        $this->renderRunButton();
        echo '<hr class="wp-header-end">';

        $this->renderNotice();
        Flash::render();
        $this->renderStatus();

        echo '<nav class="nav-tab-wrapper">';
        foreach ($tabs as $id => $tab) {
            printf(
                '<a href="%s" class="nav-tab%s">%s</a>',
                esc_url(self::url(['tab' => $id])),
                $id === $current ? ' nav-tab-active' : '',
                esc_html($tab->title())
            );
        }
        echo '</nav><div class="eia-tab">';
        $tabs[$current]->render();
        echo '</div></div>';
    }

    /** @return array<string, TabInterface> */
    private function tabs(): array
    {
        if ($this->tabs !== []) {
            return $this->tabs;
        }

        $tabs = [
            new SourcesTab($this->plugin),
            new AiTab($this->plugin),
            new PublishingTab($this->plugin),
            new BannerTab($this->plugin),
            new CategoriesTab($this->plugin),
            new ReviewTab($this->plugin),
            new LogTab($this->plugin->runs, $this->plugin->logs, $this->plugin->sources),
        ];

        /** @var list<TabInterface> $tabs Allows extensions to add or replace tabs. */
        $tabs = apply_filters('eia_admin_tabs', $tabs);
        foreach ($tabs as $tab) {
            if ($tab instanceof TabInterface) {
                $this->tabs[$tab->id()] = $tab;
            }
        }

        return $this->tabs;
    }

    private function renderRunButton(): void
    {
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" class="eia-run-now">';
        echo '<input type="hidden" name="action" value="' . esc_attr(self::RUN_ACTION) . '">';
        wp_nonce_field(self::RUN_ACTION);
        submit_button(__('Run now', 'event-importer'), 'primary', 'submit', false);
        echo '</form>';
    }

    private function renderNotice(): void
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display only, whitelisted
        $notice = isset($_GET['eia_notice']) ? sanitize_key(wp_unslash($_GET['eia_notice'])) : '';
        $messages = [
            'run_queued' => __('Collection queued. It runs in the background; refresh this page in a few seconds.', 'event-importer'),
        ];

        if (isset($messages[$notice])) {
            printf('<div class="notice notice-success is-dismissible"><p>%s</p></div>', esc_html($messages[$notice]));
        }
    }

    private function renderStatus(): void
    {
        $scheduler = $this->plugin->scheduler;
        $next      = $scheduler->nextTick();
        $nextText  = $next
            ? sprintf(
                /* translators: 1: date/time, 2: relative time */
                __('%1$s (in %2$s)', 'event-importer'),
                wp_date(get_option('date_format') . ' ' . get_option('time_format'), $next),
                human_time_diff(time(), $next)
            )
            : __('not scheduled yet', 'event-importer');

        printf(
            '<p class="eia-status">%s: <strong>%s</strong> · %s: <strong>%d</strong> · <a href="%s">%s</a></p>',
            esc_html__('Next schedule check', 'event-importer'),
            esc_html($nextText),
            esc_html__('Pending jobs', 'event-importer'),
            $scheduler->pendingCount(),
            esc_url(admin_url('tools.php?page=action-scheduler&status=pending&s=eia_')),
            esc_html__('Scheduled Actions', 'event-importer')
        );
    }
}
