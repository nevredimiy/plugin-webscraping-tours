<?php

declare(strict_types=1);

namespace EventImporter\Admin\Tabs;

use EventImporter\Admin\ActionsProvider;
use EventImporter\Admin\AdminPage;
use EventImporter\Admin\Flash;
use EventImporter\Admin\TabInterface;
use EventImporter\Plugin;
use EventImporter\Publishing\CategoryMapper;
use EventImporter\Publishing\NullLinker;

/** Source categories (as seen in collected events) -> MEC categories of the default language. */
final class CategoriesTab implements TabInterface, ActionsProvider
{
    private const ACTION_SAVE = 'eia_categories_save';

    public function __construct(private readonly Plugin $plugin)
    {
    }

    public function id(): string
    {
        return 'categories';
    }

    public function title(): string
    {
        return __('Categories', 'event-importer');
    }

    public function registerActions(): void
    {
        add_action('admin_post_' . self::ACTION_SAVE, [$this, 'handleSave']);
    }

    public function render(): void
    {
        if (!taxonomy_exists(CategoryMapper::TAXONOMY)) {
            echo '<p>' . esc_html__('Modern Events Calendar is not active: its categories are not available.', 'event-importer') . '</p>';
            return;
        }

        $linker = NullLinker::detect();
        $args   = ['taxonomy' => CategoryMapper::TAXONOMY, 'hide_empty' => false, 'orderby' => 'name'];
        if ($linker->name() === 'Polylang') {
            $args['lang'] = $linker->defaultLanguage(); // Polylang query var: terms of the default language only
        }
        $terms = get_terms($args);
        $terms = is_array($terms) ? $terms : [];

        $sources = $this->plugin->categories->sourceCategories();
        $map     = (array) $this->plugin->settings->get('category_map', []);

        echo '<p>' . esc_html(sprintf(
            __('Choose a MEC category (%s) for each category used by the sources. Translations are assigned automatically in the other languages. Unmapped categories are ignored.', 'event-importer'),
            $linker->defaultLanguage()
        )) . '</p>';

        if ($sources === []) {
            echo '<p>' . esc_html__('No collected events yet.', 'event-importer') . '</p>';
            return;
        }

        $options = static function (int $selected) use ($terms): string {
            $html = '<option value="0">' . esc_html__('— ignore —', 'event-importer') . '</option>';
            foreach ($terms as $term) {
                $html .= sprintf('<option value="%d"%s>%s</option>', (int) $term->term_id, selected($selected, (int) $term->term_id, false), esc_html($term->name));
            }
            return $html;
        };

        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
        echo '<input type="hidden" name="action" value="' . esc_attr(self::ACTION_SAVE) . '">';
        wp_nonce_field(self::ACTION_SAVE);
        echo '<table class="widefat striped eia-catmap"><thead><tr><th>' . esc_html__('Source category', 'event-importer') . '</th><th class="num">'
            . esc_html__('Events', 'event-importer') . '</th><th>' . esc_html__('Sources', 'event-importer') . '</th><th>'
            . esc_html__('MEC category', 'event-importer') . '</th></tr></thead><tbody>';

        $i = 0;
        foreach ($sources as $name => $info) {
            $current = (int) (is_array($map[$name] ?? null) ? reset($map[$name]) : ($map[$name] ?? 0));
            printf(
                '<tr><td>%s<input type="hidden" name="names[%d]" value="%s"></td><td class="num">%d</td><td>%s</td><td><select name="terms[%d]">%s</select></td></tr>',
                esc_html($name), $i, esc_attr($name), (int) $info['count'], esc_html(implode(', ', $info['sources'])), $i, $options($current)
            );
            $i++;
        }
        echo '</tbody></table>';
        submit_button(__('Save mapping', 'event-importer'));
        echo '<p class="description">' . esc_html__('New posts use the mapping right away; to apply it to existing posts use "update existing posts" on the Publishing tab.', 'event-importer') . '</p></form>';
    }

    public function handleSave(): void
    {
        if (!current_user_can(AdminPage::capability())) {
            wp_die(esc_html__('You are not allowed to do this.', 'event-importer'), '', ['response' => 403]);
        }
        check_admin_referer(self::ACTION_SAVE);

        $names = array_map(static fn ($v): string => sanitize_text_field((string) $v), (array) wp_unslash($_POST['names'] ?? []));
        $terms = array_map('absint', (array) ($_POST['terms'] ?? []));

        // Keep mappings of categories that are not on screen now (e.g. sources temporarily empty).
        $map = (array) $this->plugin->settings->get('category_map', []);
        foreach ($names as $i => $name) {
            $termId = $terms[$i] ?? 0;
            if ($termId > 0 && term_exists($termId, CategoryMapper::TAXONOMY)) {
                $map[$name] = $termId;
            } else {
                unset($map[$name]);
            }
        }

        $this->plugin->settings->replace('category_map', $map);

        Flash::add('success', sprintf(__('Mapping saved: %d categories mapped.', 'event-importer'), count($map)));
        wp_safe_redirect(AdminPage::url(['tab' => 'categories']));
        exit;
    }
}
