<?php

declare(strict_types=1);

namespace EventImporter\Admin\Tabs;

use EventImporter\Admin\ActionsProvider;
use EventImporter\Admin\AdminPage;
use EventImporter\Admin\Flash;
use EventImporter\Admin\TabInterface;
use EventImporter\Plugin;
use EventImporter\Sources\Presets;
use EventImporter\Sources\SourceConfig;

/**
 * Sources: list, add (from preset), edit (adapter params rendered from the adapter schema), test, run, delete.
 */
final class SourcesTab implements TabInterface, ActionsProvider
{
    private const ACTION_SAVE   = 'eia_source_save';
    private const ACTION_DELETE = 'eia_source_delete';
    private const ACTION_RUN    = 'eia_source_run';
    private const ACTION_TEST   = 'eia_source_test';

    public function __construct(private readonly Plugin $plugin)
    {
    }

    public function id(): string
    {
        return 'sources';
    }

    public function title(): string
    {
        return __('Sources', 'event-importer');
    }

    public function registerActions(): void
    {
        add_action('admin_post_' . self::ACTION_SAVE, [$this, 'handleSave']);
        add_action('admin_post_' . self::ACTION_DELETE, [$this, 'handleDelete']);
        add_action('admin_post_' . self::ACTION_RUN, [$this, 'handleRun']);
        add_action('admin_post_' . self::ACTION_TEST, [$this, 'handleTest']);
    }

    public function render(): void
    {
        // phpcs:disable WordPress.Security.NonceVerification.Recommended -- navigation only
        $view = isset($_GET['view']) ? sanitize_key(wp_unslash($_GET['view'])) : '';
        $id   = isset($_GET['source']) ? sanitize_key(wp_unslash($_GET['source'])) : '';
        $preset = isset($_GET['preset']) ? sanitize_key(wp_unslash($_GET['preset'])) : '';
        // phpcs:enable

        if ($view === 'edit') {
            $source = $this->plugin->sources->get($id);
            if ($source === null) {
                echo '<p>' . esc_html__('Source not found.', 'event-importer') . '</p>';
                return;
            }
            $this->renderForm($source, false);
            $this->renderTestResult();
            return;
        }

        if ($view === 'new') {
            $this->renderForm(Presets::get($preset) ?? Presets::get('mec_site') ?? SourceConfig::fromArray([]), true);
            return;
        }

        $this->renderList();
    }

    // ------------------------------------------------------------------ views

    private function renderList(): void
    {
        $sources = $this->plugin->sources->all();
        $types   = $this->plugin->adapters->types();

        echo '<table class="widefat striped eia-sources"><thead><tr>'
            . '<th>' . esc_html__('Source', 'event-importer') . '</th>'
            . '<th>' . esc_html__('Type', 'event-importer') . '</th>'
            . '<th>' . esc_html__('Enabled', 'event-importer') . '</th>'
            . '<th>' . esc_html__('Every', 'event-importer') . '</th>'
            . '<th>' . esc_html__('Last run', 'event-importer') . '</th>'
            . '<th>' . esc_html__('Events', 'event-importer') . '</th>'
            . '<th>' . esc_html__('Actions', 'event-importer') . '</th>'
            . '</tr></thead><tbody>';

        if ($sources === []) {
            echo '<tr><td colspan="7">' . esc_html__('No sources yet. Add one below.', 'event-importer') . '</td></tr>';
        }

        foreach ($sources as $source) {
            $class   = $types[$source->adapter] ?? null;
            $lastRun = $this->plugin->sources->lastRunAt($source->id);
            $counts  = $this->plugin->events->countByStatus($source->id);
            ksort($counts);

            echo '<tr>';
            printf(
                '<td><strong><a href="%s">%s</a></strong><br><code>%s</code> <span class="eia-muted eia-url">%s</span></td>',
                esc_url(AdminPage::url(['tab' => 'sources', 'view' => 'edit', 'source' => $source->id])),
                esc_html($source->name),
                esc_html($source->id),
                esc_html(mb_strimwidth($source->url, 0, 70, '…'))
            );
            printf('<td>%s</td>', esc_html($class ? $class::label() : $source->adapter . ' (?)'));
            printf('<td>%s</td>', $source->enabled ? '<span class="eia-badge eia-status-done">' . esc_html__('yes', 'event-importer') . '</span>' : '<span class="eia-badge">' . esc_html__('no', 'event-importer') . '</span>');
            printf('<td>%s</td>', esc_html(sprintf(_n('%d min', '%d min', $source->intervalMinutes, 'event-importer'), $source->intervalMinutes)));
            printf('<td>%s</td>', esc_html($lastRun ? wp_date(get_option('date_format') . ' ' . get_option('time_format'), $lastRun) . ' (' . human_time_diff($lastRun) . ')' : '—'));

            echo '<td>';
            foreach ($counts as $status => $n) {
                printf('<span class="eia-badge eia-ev-%1$s">%1$s: %2$d</span> ', esc_html($status), (int) $n);
            }
            echo $counts === [] ? '—' : '';
            echo '</td><td class="eia-actions">';
            $this->postButton(self::ACTION_TEST, $source->id, __('Test', 'event-importer'));
            $this->postButton(self::ACTION_RUN, $source->id, __('Run now', 'event-importer'));
            $this->postButton(self::ACTION_DELETE, $source->id, __('Delete', 'event-importer'), true);
            echo '</td></tr>';
        }
        echo '</tbody></table>';

        // Add form (GET -> view=new&preset=...)
        echo '<form method="get" class="eia-add-source"><h3>' . esc_html__('Add source', 'event-importer') . '</h3>';
        printf('<input type="hidden" name="page" value="%s"><input type="hidden" name="tab" value="sources"><input type="hidden" name="view" value="new">', esc_attr(AdminPage::SLUG));
        echo '<select name="preset">';
        foreach (Presets::all() as $key => $preset) {
            printf('<option value="%s">%s</option>', esc_attr($key), esc_html($preset['label']));
        }
        echo '</select> ';
        submit_button(__('Continue', 'event-importer'), 'secondary', '', false);
        echo '<p class="description">' . esc_html__('Presets prefill the form; everything can be edited before saving.', 'event-importer') . '</p></form>';
    }

    private function renderForm(SourceConfig $source, bool $isNew): void
    {
        // Re-show submitted values after a validation error.
        $old = Flash::take('source_form');
        if (is_array($old) && ($old['_is_new'] ?? null) === $isNew) {
            $source = SourceConfig::fromArray($old);
        }

        $types   = $this->plugin->adapters->types();
        $adapter = $types[$source->adapter] ?? reset($types);

        echo '<h2>' . esc_html($isNew ? __('Add source', 'event-importer') : sprintf(__('Edit source: %s', 'event-importer'), $source->name)) . '</h2>';
        echo '<p><a href="' . esc_url(AdminPage::url(['tab' => 'sources'])) . '">&larr; ' . esc_html__('All sources', 'event-importer') . '</a></p>';

        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" class="eia-source-form">';
        echo '<input type="hidden" name="action" value="' . esc_attr(self::ACTION_SAVE) . '">';
        echo '<input type="hidden" name="is_new" value="' . ($isNew ? '1' : '0') . '">';
        wp_nonce_field(self::ACTION_SAVE);

        echo '<table class="form-table" role="presentation"><tbody>';

        $this->row(__('Name', 'event-importer'), sprintf('<input type="text" name="name" value="%s" class="regular-text" required>', esc_attr($source->name)));
        $this->row(
            __('ID', 'event-importer'),
            $isNew
                ? sprintf('<input type="text" name="id" value="%s" class="regular-text code" pattern="[a-z0-9_\-]+" maxlength="64" required><p class="description">%s</p>', esc_attr($source->id), esc_html__('Lowercase letters, digits, "-" and "_". Cannot be changed later.', 'event-importer'))
                : sprintf('<code>%1$s</code><input type="hidden" name="id" value="%1$s">', esc_attr($source->id))
        );

        $options = '';
        foreach ($types as $type => $class) {
            $options .= sprintf('<option value="%s"%s>%s</option>', esc_attr($type), selected($source->adapter, $type, false), esc_html($class::label()));
        }
        $this->row(__('Type', 'event-importer'), '<select name="adapter">' . $options . '</select><p class="description">'
            . esc_html__('After changing the type, save the form to see the parameters of the new type.', 'event-importer') . '</p>');

        $this->row(__('URL', 'event-importer'), sprintf(
            '<input type="text" name="url" value="%s" class="large-text code" required><p class="description">%s</p>',
            esc_attr($source->url),
            esc_html__('MEC: site address. JSON API: request URL template with {{offset}}, {{limit}}, {{page}}, {{date_from}}, {{date_to}}. HTML: list page.', 'event-importer')
        ));
        $this->row(__('Enabled', 'event-importer'), sprintf('<label><input type="checkbox" name="enabled" value="1"%s> %s</label>', checked($source->enabled, true, false), esc_html__('Collect on schedule', 'event-importer')));
        $this->row(__('Interval, minutes', 'event-importer'), sprintf('<input type="number" name="interval_minutes" value="%d" min="15" step="15" class="small-text">', $source->intervalMinutes));

        echo '</tbody></table>';

        if ($adapter) {
            echo '<h3>' . esc_html(sprintf(__('Parameters: %s', 'event-importer'), $adapter::label())) . '</h3>';
            echo '<table class="form-table" role="presentation"><tbody>';
            foreach ($adapter::paramsSchema() as $field) {
                $this->row($field['label'], $this->paramInput($field, $source->params[$field['key']] ?? ($field['default'] ?? '')));
            }
            echo '</tbody></table>';
        }

        echo '<p class="submit">';
        submit_button(__('Save', 'event-importer'), 'primary', 'save', false);
        echo ' ';
        submit_button(__('Save and test', 'event-importer'), 'secondary', 'save_test', false);
        echo '</p></form>';
    }

    /** @param array{key: string, label: string, type: string, default?: mixed, help?: string, options?: array<string, string>} $field */
    private function paramInput(array $field, mixed $value): string
    {
        $name = 'params[' . $field['key'] . ']';
        $help = !empty($field['help']) ? '<p class="description">' . esc_html($field['help']) . '</p>' : '';
        $value = is_array($value) ? (string) wp_json_encode($value, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) : (string) $value;

        switch ($field['type']) {
            case 'select':
                $html = '';
                foreach ($field['options'] ?? [] as $key => $label) {
                    $html .= sprintf('<option value="%s"%s>%s</option>', esc_attr($key), selected($value, $key, false), esc_html($label));
                }
                return '<select name="' . esc_attr($name) . '">' . $html . '</select>' . $help;
            case 'checkbox':
                return sprintf('<input type="hidden" name="%1$s" value="0"><label><input type="checkbox" name="%1$s" value="1"%2$s></label>', esc_attr($name), checked($value, '1', false)) . $help;
            case 'number':
                return sprintf('<input type="number" name="%s" value="%s" class="small-text" step="any" min="0">', esc_attr($name), esc_attr($value)) . $help;
            case 'json':
            case 'textarea':
                $rows = max(3, min(20, substr_count($value, "\n") + 2));
                return sprintf('<textarea name="%s" rows="%d" class="large-text code">%s</textarea>', esc_attr($name), $rows, esc_textarea($value)) . $help;
            default:
                return sprintf('<input type="text" name="%s" value="%s" class="regular-text">', esc_attr($name), esc_attr($value)) . $help;
        }
    }

    private function renderTestResult(): void
    {
        $result = Flash::take('source_test');
        if (!is_array($result)) {
            return;
        }

        echo '<h2 id="eia-test">' . esc_html__('Test result', 'event-importer') . '</h2>';
        if (!$result['ok']) {
            printf('<div class="notice notice-error inline"><p>%s</p></div>', esc_html((string) $result['error']));
            return;
        }

        printf(
            '<p>%s</p>',
            esc_html(sprintf(__('Found %1$d events in %2$.1f s. Details of the first %3$d (nothing was saved):', 'event-importer'), $result['found'], $result['seconds'], count($result['events'])))
        );

        echo '<table class="widefat striped"><thead><tr><th>' . esc_html__('Result', 'event-importer') . '</th><th>' . esc_html__('Title', 'event-importer')
            . '</th><th>' . esc_html__('Start', 'event-importer') . '</th><th>' . esc_html__('End', 'event-importer') . '</th><th>' . esc_html__('City', 'event-importer')
            . '</th><th>' . esc_html__('Place', 'event-importer') . '</th><th>' . esc_html__('Categories', 'event-importer') . '</th></tr></thead><tbody>';
        foreach ($result['events'] as $event) {
            $ok = ($event['status'] ?? '') === 'ok';
            printf(
                '<tr><td><span class="eia-badge %s">%s</span>%s</td><td>%s%s</td><td>%s</td><td>%s</td><td>%s</td><td>%s</td><td>%s</td></tr>',
                $ok ? 'eia-status-done' : 'eia-level-warning',
                esc_html((string) ($event['status'] ?? '')),
                !empty($event['reason']) ? '<br><small>' . esc_html((string) $event['reason']) . '</small>' : '',
                !empty($event['url']) ? '<a href="' . esc_url((string) $event['url']) . '" target="_blank" rel="noopener noreferrer">' . esc_html((string) ($event['title'] ?? '')) . '</a>' : esc_html((string) ($event['title'] ?? '')),
                !empty($event['recurring']) ? '<br><small>' . esc_html((string) $event['recurring']) . '</small>' : '',
                esc_html((string) ($event['start'] ?? '')),
                esc_html((string) ($event['end'] ?? '')),
                esc_html((string) ($event['city'] ?? '')),
                esc_html((string) ($event['venue'] ?? '')),
                esc_html((string) ($event['categories'] ?? ''))
            );
        }
        echo '</tbody></table>';
    }

    private function row(string $label, string $control): void
    {
        printf('<tr><th scope="row">%s</th><td>%s</td></tr>', esc_html($label), $control); // $control is escaped by callers
    }

    private function postButton(string $action, string $sourceId, string $label, bool $confirm = false): void
    {
        printf(
            '<form method="post" action="%s" class="eia-inline"%s><input type="hidden" name="action" value="%s"><input type="hidden" name="source" value="%s">%s<button type="submit" class="button button-small%s">%s</button></form> ',
            esc_url(admin_url('admin-post.php')),
            $confirm ? ' onsubmit="return confirm(' . esc_attr((string) wp_json_encode(__('Delete this source? Collected events stay in the database.', 'event-importer'))) . ');"' : '',
            esc_attr($action),
            esc_attr($sourceId),
            wp_nonce_field($action . '_' . $sourceId, '_wpnonce', true, false),
            $confirm ? ' button-link-delete' : '',
            esc_html($label)
        );
    }

    // ------------------------------------------------------------------ handlers

    public function handleSave(): void
    {
        $this->authorize(self::ACTION_SAVE);

        $isNew   = !empty($_POST['is_new']);
        $id      = sanitize_key(wp_unslash((string) ($_POST['id'] ?? '')));
        $adapter = sanitize_key(wp_unslash((string) ($_POST['adapter'] ?? '')));
        // Not sanitize_text_field()/esc_url_raw(): they strip %XX octets and {{placeholders}} of URL templates.
        $url     = (string) preg_replace('/[\s<>"\x00-\x1F]+/', '', wp_strip_all_tags(wp_unslash((string) ($_POST['url'] ?? ''))));
        $data    = [
            'id'               => $id,
            'name'             => sanitize_text_field(wp_unslash((string) ($_POST['name'] ?? ''))),
            'adapter'          => $adapter,
            'url'              => $url,
            'enabled'          => !empty($_POST['enabled']),
            'interval_minutes' => max(15, absint($_POST['interval_minutes'] ?? 360)),
            'params'           => [],
        ];

        $errors = [];
        if ($id === '' || strlen($id) > 64) {
            $errors[] = __('ID is required (max 64 characters).', 'event-importer');
        } elseif ($isNew && $this->plugin->sources->get($id) !== null) {
            $errors[] = __('A source with this ID already exists.', 'event-importer');
        }
        if ($data['name'] === '') {
            $errors[] = __('Name is required.', 'event-importer');
        }
        if (!$this->plugin->adapters->has($adapter)) {
            $errors[] = __('Unknown source type.', 'event-importer');
        }
        if (!preg_match('#^https?://[^\s/]+#i', $url)) {
            $errors[] = __('URL must start with http:// or https://.', 'event-importer');
        }

        // Params: sanitize by the schema of the selected adapter; keep unknown keys out.
        $raw = isset($_POST['params']) && is_array($_POST['params']) ? wp_unslash($_POST['params']) : []; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- sanitized per field below
        if ($this->plugin->adapters->has($adapter)) {
            $class = $this->plugin->adapters->types()[$adapter];
            foreach ($class::paramsSchema() as $field) {
                $value = $raw[$field['key']] ?? ($field['type'] === 'checkbox' ? '0' : '');
                $value = is_scalar($value) ? (string) $value : '';
                switch ($field['type']) {
                    case 'number':
                        $value = $value === '' ? '' : (string) (0 + (float) $value);
                        break;
                    case 'checkbox':
                        $value = $value === '1' ? '1' : '0';
                        break;
                    case 'select':
                        $value = array_key_exists($value, $field['options'] ?? []) ? $value : (string) ($field['default'] ?? '');
                        break;
                    case 'json':
                        $value = trim($value);
                        if ($value !== '' && !is_array(json_decode($value, true))) {
                            $errors[] = sprintf(__('"%1$s" is not valid JSON: %2$s', 'event-importer'), $field['label'], json_last_error_msg());
                        }
                        break;
                    case 'textarea':
                        $value = sanitize_textarea_field($value);
                        break;
                    default:
                        // Selectors may contain ">" and quotes: strip tags/newlines only.
                        $value = trim(wp_strip_all_tags($value, true));
                }
                $data['params'][$field['key']] = $value;
            }
        }

        if ($errors !== []) {
            foreach ($errors as $error) {
                Flash::add('error', $error);
            }
            Flash::put('source_form', $data + ['_is_new' => $isNew]);
            wp_safe_redirect(AdminPage::url($isNew ? ['tab' => 'sources', 'view' => 'new'] : ['tab' => 'sources', 'view' => 'edit', 'source' => $id]));
            exit;
        }

        $source = SourceConfig::fromArray($data);
        $this->plugin->sources->save($source);
        $this->plugin->logger->info('Source {source_id} saved by {user}.', ['source_id' => $source->id, 'user' => wp_get_current_user()->user_login]);
        Flash::add('success', __('Source saved.', 'event-importer'));

        if (isset($_POST['save_test'])) {
            Flash::put('source_test', $this->plugin->tester->test($source));
            wp_safe_redirect(AdminPage::url(['tab' => 'sources', 'view' => 'edit', 'source' => $source->id]) . '#eia-test');
            exit;
        }

        wp_safe_redirect(AdminPage::url(['tab' => 'sources']));
        exit;
    }

    public function handleDelete(): void
    {
        $source = $this->sourceFromRequest(self::ACTION_DELETE);
        $this->plugin->sources->delete($source->id);
        $this->plugin->logger->info('Source {source_id} deleted by {user}.', ['source_id' => $source->id, 'user' => wp_get_current_user()->user_login]);
        Flash::add('success', sprintf(__('Source "%s" deleted.', 'event-importer'), $source->name));
        wp_safe_redirect(AdminPage::url(['tab' => 'sources']));
        exit;
    }

    public function handleRun(): void
    {
        $source = $this->sourceFromRequest(self::ACTION_RUN);
        $this->plugin->scheduler->enqueueCollect($source->id, 'manual');
        Flash::add('success', sprintf(__('Collection of "%s" queued. See the Run log tab.', 'event-importer'), $source->name));
        wp_safe_redirect(AdminPage::url(['tab' => 'sources']));
        exit;
    }

    public function handleTest(): void
    {
        $source = $this->sourceFromRequest(self::ACTION_TEST);
        Flash::put('source_test', $this->plugin->tester->test($source));
        wp_safe_redirect(AdminPage::url(['tab' => 'sources', 'view' => 'edit', 'source' => $source->id]) . '#eia-test');
        exit;
    }

    private function sourceFromRequest(string $action): SourceConfig
    {
        $id = sanitize_key(wp_unslash((string) ($_POST['source'] ?? ''))); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified in authorize()
        $this->authorize($action . '_' . $id);

        $source = $this->plugin->sources->get($id);
        if ($source === null) {
            wp_die(esc_html__('Source not found.', 'event-importer'), '', ['response' => 404]);
        }

        return $source;
    }

    private function authorize(string $nonceAction): void
    {
        if (!current_user_can(AdminPage::capability())) {
            wp_die(esc_html__('You are not allowed to do this.', 'event-importer'), '', ['response' => 403]);
        }
        check_admin_referer($nonceAction);
    }
}
