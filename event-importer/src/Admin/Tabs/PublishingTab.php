<?php

declare(strict_types=1);

namespace EventImporter\Admin\Tabs;

use EventImporter\Admin\ActionsProvider;
use EventImporter\Admin\AdminPage;
use EventImporter\Admin\Flash;
use EventImporter\Admin\TabInterface;
use EventImporter\AI\ContentGenerator;
use EventImporter\Domain\EventStatus;
use EventImporter\Plugin;
use EventImporter\Publishing\MecPublisher;
use EventImporter\Publishing\NullLinker;
use EventImporter\Settings\Settings;

/** Publishing mode, languages, author, source link; environment check; bulk "update MEC posts". */
final class PublishingTab implements TabInterface, ActionsProvider
{
    private const ACTION_SAVE    = 'eia_publishing_save';
    private const ACTION_REFRESH = 'eia_publishing_refresh';

    public function __construct(private readonly Plugin $plugin)
    {
    }

    public function id(): string
    {
        return 'publishing';
    }

    public function title(): string
    {
        return __('Publishing', 'event-importer');
    }

    public function registerActions(): void
    {
        add_action('admin_post_' . self::ACTION_SAVE, [$this, 'handleSave']);
        add_action('admin_post_' . self::ACTION_REFRESH, [$this, 'handleRefresh']);
    }

    public function render(): void
    {
        $settings = $this->plugin->settings;
        $linker   = NullLinker::detect();

        // Environment check.
        $problems = $this->plugin->publisher->problems();
        echo '<div class="eia-placeholder"><p><strong>' . esc_html__('Environment', 'event-importer') . '</strong></p><ul>';
        printf('<li>%s: %s</li>', esc_html__('Modern Events Calendar', 'event-importer'),
            MecPublisher::isAvailable() ? esc_html(defined('MEC_VERSION') ? 'active, ' . MEC_VERSION : 'active') : '<strong>' . esc_html__('not active', 'event-importer') . '</strong>');
        printf('<li>%s: %s (%s)</li>', esc_html__('Multilingual plugin', 'event-importer'), esc_html($linker->name()), esc_html(implode(', ', $linker->languages())));
        foreach ($problems as $problem) {
            printf('<li class="eia-warn">%s</li>', esc_html($problem));
        }
        echo '</ul></div>';

        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
        echo '<input type="hidden" name="action" value="' . esc_attr(self::ACTION_SAVE) . '">';
        wp_nonce_field(self::ACTION_SAVE);
        echo '<table class="form-table" role="presentation"><tbody>';

        $mode = (string) $settings->get('publishing.mode');
        $this->row(__('New events', 'event-importer'), sprintf(
            '<label><input type="radio" name="mode" value="%1$s"%2$s> %3$s</label><br><label><input type="radio" name="mode" value="%4$s"%5$s> %6$s</label><p class="description">%7$s</p>',
            esc_attr(Settings::PUBLISH_DRAFT), checked($mode, Settings::PUBLISH_DRAFT, false), esc_html__('Create as drafts for review', 'event-importer'),
            esc_attr(Settings::PUBLISH_PUBLISH), checked($mode, Settings::PUBLISH_PUBLISH, false), esc_html__('Publish immediately', 'event-importer'),
            esc_html__('Applies to new posts. Existing posts keep their status; updates never publish or unpublish them.', 'event-importer')
        ));

        $selected = array_map('strval', (array) $settings->get('publishing.languages'));
        $boxes    = '';
        foreach (ContentGenerator::LANGUAGE_NAMES as $code => $name) {
            $boxes .= sprintf('<label class="eia-check"><input type="checkbox" name="languages[]" value="%s"%s> %s</label> ', esc_attr($code), checked(in_array($code, $selected, true), true, false), esc_html($name));
        }
        $this->row(__('Languages', 'event-importer'), $boxes . '<p class="description">' . esc_html__('Texts are generated for these languages; posts are created for those that also exist on the site.', 'event-importer') . '</p>');

        $authors = wp_dropdown_users([
            'name'             => 'author_id',
            'selected'         => (int) $settings->get('publishing.author_id'),
            'show_option_none' => __('— first administrator —', 'event-importer'),
            'option_none_value' => 0,
            'capability'       => ['edit_posts'],
            'echo'             => false,
        ]);
        $this->row(__('Author', 'event-importer'), (string) $authors);

        $this->row(__('Link to source', 'event-importer'), sprintf(
            '<label><input type="checkbox" name="link_source" value="1"%s> %s</label><br><input type="text" name="link_title" value="%s" class="regular-text" placeholder="%s">',
            checked((bool) $settings->get('publishing.link_source'), true, false),
            esc_html__('Fill the MEC "More info" link with the source page', 'event-importer'),
            esc_attr((string) $settings->get('publishing.link_title')),
            esc_attr__('Link text (optional)', 'event-importer')
        ));

        echo '</tbody></table>';
        submit_button(__('Save publishing settings', 'event-importer'));
        echo '</form>';

        $counts = $this->plugin->events->countByStatus();
        echo '<h2>' . esc_html__('Update MEC posts', 'event-importer') . '</h2><p>' . esc_html(sprintf(
            /* translators: 1: drafts, 2: published, 3: waiting */
            __('Drafts: %1$d, published: %2$d, waiting for publishing (texts ready): %3$d.', 'event-importer'),
            $counts[EventStatus::Draft->value] ?? 0,
            $counts[EventStatus::Published->value] ?? 0,
            $counts[EventStatus::Generated->value] ?? 0
        )) . '</p>';
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
        echo '<input type="hidden" name="action" value="' . esc_attr(self::ACTION_REFRESH) . '">';
        wp_nonce_field(self::ACTION_REFRESH);
        submit_button(__('Publish waiting events and update existing posts', 'event-importer'), 'secondary', 'submit', false);
        echo '<p class="description">' . esc_html__('Applies changed categories, banner design or settings. Texts edited by hand are kept. Runs in the background.', 'event-importer') . '</p></form>';
    }

    private function row(string $label, string $control): void
    {
        printf('<tr><th scope="row">%s</th><td>%s</td></tr>', esc_html($label), $control); // escaped by callers
    }

    public function handleSave(): void
    {
        $this->authorize(self::ACTION_SAVE);

        $languages = array_values(array_intersect(
            array_map('sanitize_key', (array) wp_unslash($_POST['languages'] ?? [])),
            array_keys(ContentGenerator::LANGUAGE_NAMES)
        ));
        $mode = sanitize_key(wp_unslash((string) ($_POST['mode'] ?? '')));

        $this->plugin->settings->update(['publishing' => [
            'mode'        => $mode === Settings::PUBLISH_PUBLISH ? Settings::PUBLISH_PUBLISH : Settings::PUBLISH_DRAFT,
            'languages'   => $languages !== [] ? $languages : ['en'],
            'author_id'   => absint($_POST['author_id'] ?? 0),
            'link_source' => !empty($_POST['link_source']),
            'link_title'  => sanitize_text_field(wp_unslash((string) ($_POST['link_title'] ?? ''))),
        ]]);
        Flash::add('success', __('Publishing settings saved.', 'event-importer'));
        wp_safe_redirect(AdminPage::url(['tab' => 'publishing']));
        exit;
    }

    public function handleRefresh(): void
    {
        $this->authorize(self::ACTION_REFRESH);

        $ids = [];
        foreach ([EventStatus::Generated, EventStatus::Draft, EventStatus::Published] as $status) {
            $ids = array_merge($ids, $this->plugin->events->idsWhere('', $status->value));
        }
        foreach ($ids as $id) {
            $this->plugin->scheduler->enqueueContinue($id);
        }
        Flash::add('success', sprintf(_n('%d event queued.', '%d events queued.', count($ids), 'event-importer'), count($ids)));
        wp_safe_redirect(AdminPage::url(['tab' => 'publishing']));
        exit;
    }

    private function authorize(string $action): void
    {
        if (!current_user_can(AdminPage::capability())) {
            wp_die(esc_html__('You are not allowed to do this.', 'event-importer'), '', ['response' => 403]);
        }
        check_admin_referer($action);
    }
}
