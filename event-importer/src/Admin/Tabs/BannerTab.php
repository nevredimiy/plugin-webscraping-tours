<?php

declare(strict_types=1);

namespace EventImporter\Admin\Tabs;

use EventImporter\Admin\ActionsProvider;
use EventImporter\Admin\AdminPage;
use EventImporter\Admin\Flash;
use EventImporter\Admin\TabInterface;
use EventImporter\AI\GeneratedContent;
use EventImporter\Banner\BannerGenerator;
use EventImporter\Domain\EventStatus;
use EventImporter\Normalization\NormalizedEvent;
use EventImporter\Plugin;

/** Banner size/colours/brand line with a live preview on a real event. */
final class BannerTab implements TabInterface, ActionsProvider
{
    private const ACTION_SAVE    = 'eia_banner_save';
    private const ACTION_PREVIEW = 'eia_banner_preview';

    public function __construct(private readonly Plugin $plugin)
    {
    }

    public function id(): string
    {
        return 'banner';
    }

    public function title(): string
    {
        return __('Banner', 'event-importer');
    }

    public function registerActions(): void
    {
        add_action('admin_post_' . self::ACTION_SAVE, [$this, 'handleSave']);
        add_action('admin_post_' . self::ACTION_PREVIEW, [$this, 'handlePreview']);
    }

    public function render(): void
    {
        $s = $this->plugin->settings;

        if (!BannerGenerator::isSupported()) {
            echo '<div class="notice notice-error inline"><p>' . esc_html__('PHP GD with FreeType is not available: banners cannot be generated on this server.', 'event-importer') . '</p></div>';
        }

        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
        echo '<input type="hidden" name="action" value="' . esc_attr(self::ACTION_SAVE) . '">';
        wp_nonce_field(self::ACTION_SAVE);
        echo '<table class="form-table" role="presentation"><tbody>';
        $this->row(__('Generate banners', 'event-importer'), sprintf('<label><input type="checkbox" name="enabled" value="1"%s> %s</label>',
            checked((bool) $s->get('banner.enabled'), true, false), esc_html__('Set as featured image of every imported event', 'event-importer')));
        $this->row(__('Size, px', 'event-importer'), sprintf('<input type="number" name="width" value="%d" min="400" max="3000" class="small-text"> × <input type="number" name="height" value="%d" min="200" max="2000" class="small-text">',
            (int) $s->get('banner.width'), (int) $s->get('banner.height')));
        foreach (['color_from' => __('Gradient from', 'event-importer'), 'color_to' => __('Gradient to', 'event-importer'), 'text_color' => __('Text colour', 'event-importer')] as $key => $label) {
            $this->row($label, sprintf('<input type="color" name="%s" value="%s">', esc_attr($key), esc_attr((string) $s->get('banner.' . $key))));
        }
        $this->row(__('Top line', 'event-importer'), sprintf('<input type="text" name="brand_text" value="%s" class="regular-text" placeholder="%s">',
            esc_attr((string) $s->get('banner.brand_text')), esc_attr(get_bloginfo('name'))));
        echo '</tbody></table>';
        submit_button(__('Save banner settings', 'event-importer'));
        echo '</form>';

        $rows = array_merge(
            $this->plugin->events->search(['status' => EventStatus::Generated->value], 10),
            $this->plugin->events->search(['status' => EventStatus::Draft->value], 10),
            $this->plugin->events->search(['status' => EventStatus::Ready->value], 10)
        );
        if ($rows === [] || !BannerGenerator::isSupported()) {
            return;
        }

        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- preview selection only
        $eventId = isset($_GET['event']) ? absint($_GET['event']) : (int) $rows[0]['id'];
        $lang    = isset($_GET['lang']) ? sanitize_key(wp_unslash($_GET['lang'])) : 'es'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended

        echo '<h2>' . esc_html__('Preview', 'event-importer') . '</h2><form method="get" class="eia-filters">';
        printf('<input type="hidden" name="page" value="%s"><input type="hidden" name="tab" value="banner">', esc_attr(AdminPage::SLUG));
        echo '<select name="event">';
        foreach ($rows as $row) {
            printf('<option value="%d"%s>#%d %s</option>', (int) $row['id'], selected($eventId, (int) $row['id'], false), (int) $row['id'], esc_html(mb_strimwidth((string) $row['title'], 0, 70, '…')));
        }
        echo '</select> <select name="lang">';
        foreach ($this->plugin->generator->languages() as $code) {
            printf('<option value="%1$s"%2$s>%1$s</option>', esc_attr($code), selected($lang, $code, false));
        }
        echo '</select> ';
        submit_button(__('Show', 'event-importer'), 'secondary', '', false);
        echo '</form>';

        $src = wp_nonce_url(add_query_arg(['action' => self::ACTION_PREVIEW, 'event' => $eventId, 'lang' => $lang, 'v' => md5((string) wp_json_encode($s->get('banner')))], admin_url('admin-post.php')), self::ACTION_PREVIEW);
        printf('<p><img src="%s" alt="" class="eia-banner-preview"></p>', esc_url($src));
    }

    private function row(string $label, string $control): void
    {
        printf('<tr><th scope="row">%s</th><td>%s</td></tr>', esc_html($label), $control); // escaped by callers
    }

    public function handleSave(): void
    {
        $this->authorize();
        check_admin_referer(self::ACTION_SAVE);

        $color = static fn (string $key, string $default): string => sanitize_hex_color(wp_unslash((string) ($_POST[$key] ?? ''))) ?: $default;
        $this->plugin->settings->update(['banner' => [
            'enabled'    => !empty($_POST['enabled']),
            'width'      => max(400, min(3000, absint($_POST['width'] ?? 1200))),
            'height'     => max(200, min(2000, absint($_POST['height'] ?? 630))),
            'color_from' => $color('color_from', '#0b4f6c'),
            'color_to'   => $color('color_to', '#01baef'),
            'text_color' => $color('text_color', '#ffffff'),
            'brand_text' => sanitize_text_field(wp_unslash((string) ($_POST['brand_text'] ?? ''))),
        ]]);
        Flash::add('success', __('Banner settings saved. Existing posts get the new design on their next update (Publishing tab).', 'event-importer'));
        wp_safe_redirect(AdminPage::url(['tab' => 'banner']));
        exit;
    }

    /** Streams a JPEG (not saved): AI title if available, otherwise the source title. */
    public function handlePreview(): void
    {
        $this->authorize();
        check_admin_referer(self::ACTION_PREVIEW);

        $id   = absint($_GET['event'] ?? 0);
        $lang = sanitize_key(wp_unslash((string) ($_GET['lang'] ?? 'en')));
        $row  = $this->plugin->events->find($id);
        $data = $row !== null ? json_decode((string) $row['normalized_data'], true) : null;
        if (!is_array($data)) {
            wp_die(esc_html__('Event not found.', 'event-importer'), '', ['response' => 404]);
        }

        $event = NormalizedEvent::fromArray($data);
        $ai    = GeneratedContent::fromArray((array) json_decode((string) $row['ai_data'], true));
        $title = $ai->texts[$lang]['title'] ?? $event->title;

        nocache_headers();
        header('Content-Type: image/jpeg');
        echo $this->plugin->banners->render($title, $event, $lang); // phpcs:ignore WordPress.Security.EscapeOutput -- binary image
        exit;
    }

    private function authorize(): void
    {
        if (!current_user_can(AdminPage::capability())) {
            wp_die(esc_html__('You are not allowed to do this.', 'event-importer'), '', ['response' => 403]);
        }
    }
}
