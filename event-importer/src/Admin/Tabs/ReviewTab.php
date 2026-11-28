<?php

declare(strict_types=1);

namespace EventImporter\Admin\Tabs;

use EventImporter\Admin\ActionsProvider;
use EventImporter\Admin\AdminPage;
use EventImporter\Admin\Flash;
use EventImporter\Admin\TabInterface;
use EventImporter\Domain\EventStatus;
use EventImporter\Plugin;

/**
 * Possible duplicates waiting for a decision, plus recently auto-detected duplicates (with undo).
 */
final class ReviewTab implements TabInterface, ActionsProvider
{
    private const ACTION_DUPLICATE = 'eia_review_duplicate';
    private const ACTION_DISTINCT  = 'eia_review_distinct';

    public function __construct(private readonly Plugin $plugin)
    {
    }

    public function id(): string
    {
        return 'review';
    }

    public function title(): string
    {
        $count = $this->plugin->events->countByStatus()[EventStatus::Review->value] ?? 0;

        return $count > 0
            ? sprintf(__('Review (%d)', 'event-importer'), $count)
            : __('Review', 'event-importer');
    }

    public function registerActions(): void
    {
        add_action('admin_post_' . self::ACTION_DUPLICATE, [$this, 'handleDuplicate']);
        add_action('admin_post_' . self::ACTION_DISTINCT, [$this, 'handleDistinct']);
    }

    public function render(): void
    {
        $pending = $this->plugin->review->pairs(EventStatus::Review, 100);

        echo '<h2>' . esc_html__('Possible duplicates', 'event-importer') . '</h2>';
        echo '<p class="description">' . esc_html(sprintf(
            /* translators: 1: duplicate threshold, 2: review threshold */
            __('Similarity at or above %1$d%% is treated as a duplicate automatically; from %2$d%% the pair is shown here. Thresholds are in the settings.', 'event-importer'),
            (int) $this->plugin->settings->get('dedup.title_similarity'),
            (int) $this->plugin->settings->get('dedup.review_similarity')
        )) . '</p>';

        if ($pending === []) {
            echo '<p>' . esc_html__('Nothing to review.', 'event-importer') . '</p>';
        }
        foreach ($pending as $pair) {
            $this->renderPair($pair['event'], $pair['candidate'], true);
        }

        $duplicates = $this->plugin->review->pairs(EventStatus::Duplicate, 50);
        echo '<h2>' . esc_html__('Detected duplicates', 'event-importer') . '</h2>';
        if ($duplicates === []) {
            echo '<p>' . esc_html__('No duplicates detected yet.', 'event-importer') . '</p>';
            return;
        }

        echo '<table class="widefat striped eia-dups"><thead><tr><th>' . esc_html__('Event', 'event-importer') . '</th><th>'
            . esc_html__('Duplicate of', 'event-importer') . '</th><th>' . esc_html__('Score', 'event-importer') . '</th><th></th></tr></thead><tbody>';
        foreach ($duplicates as $pair) {
            $event = $pair['event'];
            $other = $pair['candidate'];
            printf(
                '<tr><td>%s</td><td>%s</td><td>%d%%</td><td>',
                $this->shortCell($event), // escaped inside
                $other !== null ? $this->shortCell($other) : '—',
                (int) $event['match_score']
            );
            $this->button(self::ACTION_DISTINCT, (int) $event['id'], __('Not a duplicate', 'event-importer'), 'button-small');
            echo '</td></tr>';
        }
        echo '</tbody></table>';
    }

    /**
     * @param array<string, mixed>      $event
     * @param array<string, mixed>|null $other
     */
    private function renderPair(array $event, ?array $other, bool $actions): void
    {
        $sources = $this->plugin->sources->all();
        $label   = static fn (array $r): string => (string) ($sources[(string) $r['source_id']]->name ?? $r['source_id']);
        $data    = static function (array $r): array {
            $d = json_decode((string) ($r['normalized_data'] ?? ''), true);
            return is_array($d) ? $d : [];
        };
        $a = $data($event);
        $b = $other !== null ? $data($other) : [];

        $rows = [
            __('Source', 'event-importer')     => [$label($event), $other !== null ? $label($other) : ''],
            __('Title', 'event-importer')      => [$this->link($event), $other !== null ? $this->link($other) : ''],
            __('Dates', 'event-importer')      => [$this->dates($event), $other !== null ? $this->dates($other) : ''],
            __('City', 'event-importer')       => [esc_html((string) $event['city']), $other !== null ? esc_html((string) $other['city']) : ''],
            __('Place', 'event-importer')      => [esc_html(trim(($a['venue'] ?? '') . ' ' . ($a['address'] ?? ''))), esc_html(trim(($b['venue'] ?? '') . ' ' . ($b['address'] ?? '')))],
            __('Categories', 'event-importer') => [esc_html(implode(', ', (array) ($a['categories'] ?? []))), esc_html(implode(', ', (array) ($b['categories'] ?? [])))],
            __('Description', 'event-importer') => [esc_html(mb_strimwidth((string) ($a['description'] ?? ''), 0, 300, '…')), esc_html(mb_strimwidth((string) ($b['description'] ?? ''), 0, 300, '…'))],
        ];

        echo '<div class="eia-pair">';
        printf(
            '<p class="eia-pair-head"><span class="eia-badge eia-ev-review">%d%%</span> %s</p>',
            (int) $event['match_score'],
            esc_html((string) $event['status_reason'])
        );
        echo '<table class="widefat fixed"><thead><tr><th class="eia-pair-label"></th><th>'
            . esc_html(sprintf(__('New event #%d', 'event-importer'), (int) $event['id'])) . '</th><th>'
            . esc_html($other !== null ? sprintf(__('Existing event #%d', 'event-importer'), (int) $other['id']) : __('Existing event (deleted)', 'event-importer'))
            . '</th></tr></thead><tbody>';
        foreach ($rows as $name => [$left, $right]) {
            printf('<tr><th class="eia-pair-label">%s</th><td>%s</td><td>%s</td></tr>', esc_html($name), $left, $right); // cells escaped above
        }
        echo '</tbody></table>';

        if ($actions) {
            echo '<p class="eia-pair-actions">';
            $this->button(self::ACTION_DUPLICATE, (int) $event['id'], __('Duplicate — do not publish', 'event-importer'), 'button-primary');
            $this->button(self::ACTION_DISTINCT, (int) $event['id'], __('Different events — publish both', 'event-importer'), '');
            echo '</p>';
        }
        echo '</div>';
    }

    /** @param array<string, mixed> $row */
    private function shortCell(array $row): string
    {
        return sprintf(
            '%s<br><small class="eia-muted">#%d · %s · %s · %s</small>',
            $this->link($row),
            (int) $row['id'],
            esc_html((string) $row['source_id']),
            $this->dates($row),
            esc_html((string) $row['city'])
        );
    }

    /** @param array<string, mixed> $row */
    private function link(array $row): string
    {
        $title = esc_html((string) ($row['title'] ?: '#' . $row['id']));

        return !empty($row['external_url'])
            ? sprintf('<a href="%s" target="_blank" rel="noopener noreferrer">%s</a>', esc_url((string) $row['external_url']), $title)
            : $title;
    }

    /** @param array<string, mixed> $row */
    private function dates(array $row): string
    {
        $start = (string) ($row['start_at'] ?? '');
        $end   = (string) ($row['end_at'] ?? '');
        if ($start === '') {
            return '—';
        }
        $allDay = !empty($row['all_day']);
        $fmt    = static fn (string $v, bool $time): string => $time ? substr($v, 0, 16) : substr($v, 0, 10);
        $text   = $fmt($start, !$allDay);
        if ($end !== '' && substr($end, 0, 10) !== substr($start, 0, 10)) {
            $text .= ' → ' . $fmt($end, !$allDay);
        } elseif (!$allDay && $end !== '' && substr($end, 11, 5) !== '23:59') {
            $text .= '–' . substr($end, 11, 5);
        }

        return esc_html($text);
    }

    private function button(string $action, int $eventId, string $label, string $class): void
    {
        printf(
            '<form method="post" action="%s" class="eia-inline"><input type="hidden" name="action" value="%s"><input type="hidden" name="event" value="%d">%s<button type="submit" class="button %s">%s</button></form> ',
            esc_url(admin_url('admin-post.php')),
            esc_attr($action),
            $eventId,
            wp_nonce_field($action . '_' . $eventId, '_wpnonce', true, false),
            esc_attr($class),
            esc_html($label)
        );
    }

    public function handleDuplicate(): void
    {
        $id = $this->authorize(self::ACTION_DUPLICATE);
        $ok = $this->plugin->review->confirmDuplicate($id);
        Flash::add($ok ? 'success' : 'error', $ok
            ? sprintf(__('Event #%d marked as duplicate.', 'event-importer'), $id)
            : __('This event is no longer waiting for a decision.', 'event-importer'));
        wp_safe_redirect(AdminPage::url(['tab' => 'review']));
        exit;
    }

    public function handleDistinct(): void
    {
        $id = $this->authorize(self::ACTION_DISTINCT);
        $ok = $this->plugin->review->markDistinct($id);
        Flash::add($ok ? 'success' : 'error', $ok
            ? sprintf(__('Event #%d marked as a separate event; processing continues in the background.', 'event-importer'), $id)
            : __('This event is no longer waiting for a decision.', 'event-importer'));
        wp_safe_redirect(AdminPage::url(['tab' => 'review']));
        exit;
    }

    private function authorize(string $action): int
    {
        if (!current_user_can(AdminPage::capability())) {
            wp_die(esc_html__('You are not allowed to do this.', 'event-importer'), '', ['response' => 403]);
        }
        $id = absint($_POST['event'] ?? 0); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified below
        check_admin_referer($action . '_' . $id);

        return $id;
    }
}
