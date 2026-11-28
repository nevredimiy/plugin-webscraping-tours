<?php

declare(strict_types=1);

namespace EventImporter\Admin\Tabs;

use EventImporter\Admin\ActionsProvider;
use EventImporter\Admin\AdminPage;
use EventImporter\Admin\Flash;
use EventImporter\Admin\TabInterface;
use EventImporter\AI\AiClient;
use EventImporter\AI\AiException;
use EventImporter\AI\ProviderRegistry;
use EventImporter\AI\UsageTracker;
use EventImporter\Domain\EventStatus;
use EventImporter\Normalization\NormalizedEvent;
use EventImporter\Plugin;

/** AI provider settings, a paid test request on a real event, and monthly usage. */
final class AiTab implements TabInterface, ActionsProvider
{
    private const ACTION_SAVE = 'eia_ai_save';
    private const ACTION_TEST = 'eia_ai_test';
    private const EFFORTS     = ['' => 'model default', 'low' => 'low', 'medium' => 'medium', 'high' => 'high'];

    public function __construct(private readonly Plugin $plugin)
    {
    }

    public function id(): string
    {
        return 'ai';
    }

    public function title(): string
    {
        return __('AI', 'event-importer');
    }

    public function registerActions(): void
    {
        add_action('admin_post_' . self::ACTION_SAVE, [$this, 'handleSave']);
        add_action('admin_post_' . self::ACTION_TEST, [$this, 'handleTest']);
    }

    public function render(): void
    {
        $settings  = $this->plugin->settings;
        $providers = (new ProviderRegistry())->all();
        $current   = (string) $settings->get('ai.provider');
        $hasKey    = $this->plugin->ai->apiKey() !== '';

        if (!$this->plugin->ai->isConfigured()) {
            echo '<div class="notice notice-warning inline"><p>' . esc_html__('AI is not configured: events stop at "ready" until a provider, model and API key are set.', 'event-importer') . '</p></div>';
        }

        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
        echo '<input type="hidden" name="action" value="' . esc_attr(self::ACTION_SAVE) . '">';
        wp_nonce_field(self::ACTION_SAVE);
        echo '<table class="form-table" role="presentation"><tbody>';

        $options = '';
        foreach ($providers as $id => $class) {
            $options .= sprintf('<option value="%s"%s>%s</option>', esc_attr($id), selected($current, $id, false), esc_html($class::label()));
        }
        $this->row(__('Provider', 'event-importer'), '<select name="provider">' . $options . '</select>');

        $suggestions = '';
        foreach ($providers as $class) {
            foreach ($class::suggestedModels() as $model) {
                $suggestions .= '<option value="' . esc_attr($model) . '">';
            }
        }
        $this->row(__('Model', 'event-importer'), sprintf(
            '<input type="text" name="model" value="%s" class="regular-text code" list="eia-models"><datalist id="eia-models">%s</datalist><p class="description">%s</p>',
            esc_attr((string) $settings->get('ai.model')),
            $suggestions,
            esc_html__('Anthropic: claude-opus-5-5 (default), claude-sonnet-5-5, claude-haiku-5-5. OpenAI: the model id available on the account.', 'event-importer')
        ));

        if (AiClient::keyFromConstant()) {
            $keyField = '<em>' . esc_html__('Set by the EIA_AI_API_KEY constant in wp-config.php.', 'event-importer') . '</em>';
        } else {
            $keyField = sprintf(
                '<input type="password" name="api_key" value="" class="regular-text" autocomplete="off" placeholder="%s"> <label><input type="checkbox" name="remove_key" value="1"> %s</label><p class="description">%s</p>',
                esc_attr($hasKey ? __('saved — leave empty to keep', 'event-importer') : ''),
                esc_html__('remove', 'event-importer'),
                esc_html__('Stored in the WordPress options table. Safer: define EIA_AI_API_KEY in wp-config.php.', 'event-importer')
            );
        }
        $this->row(__('API key', 'event-importer'), $keyField);

        $effortOptions = '';
        foreach (self::EFFORTS as $value => $label) {
            $effortOptions .= sprintf('<option value="%s"%s>%s</option>', esc_attr($value), selected((string) $settings->get('ai.effort'), $value, false), esc_html($label));
        }
        $this->row(__('Effort (Anthropic)', 'event-importer'), '<select name="effort">' . $effortOptions . '</select><p class="description">'
            . esc_html__('How much the model thinks before answering. Higher = better texts, more tokens. "medium" is a good start for this task.', 'event-importer') . '</p>');
        $this->row(__('Refusal fallback (Anthropic)', 'event-importer'), sprintf(
            '<label><input type="checkbox" name="refusal_fallback" value="1"%s> %s</label>',
            checked((bool) $settings->get('ai.refusal_fallback'), true, false),
            esc_html__('If the model declines a request, the API retries it on another suitable model in the same call (Opus/Sonnet/Fable models only).', 'event-importer')
        ));
        $this->row(__('Timeout, s', 'event-importer'), sprintf('<input type="number" name="timeout" value="%d" min="10" max="600" class="small-text">', (int) $settings->get('ai.timeout')));
        $this->row(__('Retries per request', 'event-importer'), sprintf('<input type="number" name="max_retries" value="%d" min="0" max="5" class="small-text"><p class="description">%s</p>',
            (int) $settings->get('ai.max_retries'),
            esc_html__('Immediate retries on rate limits, overload and network errors. After that the event is retried in 10 and 20 minutes.', 'event-importer')));
        $this->row(__('Price per 1M tokens, USD', 'event-importer'), sprintf(
            'in <input type="number" name="price_input" value="%s" step="0.01" min="0" class="small-text"> out <input type="number" name="price_output" value="%s" step="0.01" min="0" class="small-text"><p class="description">%s</p>',
            esc_attr((string) $settings->get('ai.price_input')),
            esc_attr((string) $settings->get('ai.price_output')),
            esc_html__('Only for the cost estimate below. claude-opus-5-5: 4 / 20; claude-sonnet-5-5: 2 / 10; claude-haiku-5-5: 0.10 / 0.50.', 'event-importer')
        ));

        echo '</tbody></table>';
        submit_button(__('Save AI settings', 'event-importer'));
        echo '</form>';

        $this->renderTest();
        $this->renderUsage();
    }

    private function renderTest(): void
    {
        echo '<h2 id="eia-ai-test">' . esc_html__('Test on an event', 'event-importer') . '</h2>';

        $rows = array_merge(
            $this->plugin->events->search(['status' => EventStatus::Ready->value], 20),
            $this->plugin->events->search(['status' => EventStatus::Generated->value], 20)
        );
        if ($rows === []) {
            echo '<p>' . esc_html__('No collected events yet: run a source first.', 'event-importer') . '</p>';
        } else {
            echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
            echo '<input type="hidden" name="action" value="' . esc_attr(self::ACTION_TEST) . '">';
            wp_nonce_field(self::ACTION_TEST);
            echo '<select name="event">';
            foreach ($rows as $row) {
                printf('<option value="%d">#%d %s — %s (%s)</option>', (int) $row['id'], (int) $row['id'], esc_html(mb_strimwidth((string) $row['title'], 0, 70, '…')), esc_html(substr((string) $row['start_at'], 0, 10)), esc_html((string) $row['source_id']));
            }
            echo '</select> ';
            submit_button(__('Generate (paid request, not saved)', 'event-importer'), 'secondary', 'submit', false, $this->plugin->ai->isConfigured() ? [] : ['disabled' => 'disabled']);
            echo '</form>';
        }

        $result = Flash::take('ai_test');
        if (!is_array($result)) {
            return;
        }
        if (!empty($result['error'])) {
            printf('<div class="notice notice-error inline"><p>%s</p></div>', esc_html((string) $result['error']));
            return;
        }

        printf(
            '<p>%s</p>',
            esc_html(sprintf(
                __('Event #%1$d, model %2$s, %3$d input + %4$d output tokens, %5$.1f s.', 'event-importer'),
                (int) $result['event_id'],
                (string) $result['model'],
                (int) $result['input'],
                (int) $result['output'],
                (float) $result['seconds']
            ))
        );
        foreach ((array) ($result['warnings'] ?? []) as $warning) {
            printf('<div class="notice notice-warning inline"><p>%s</p></div>', esc_html((string) $warning));
        }

        echo '<div class="eia-ai-result">';
        foreach ((array) $result['texts'] as $lang => $texts) {
            printf(
                '<div class="eia-ai-lang"><h3>%s</h3><p><strong>%s</strong></p><p><em>%s</em></p>%s</div>',
                esc_html(strtoupper((string) $lang)),
                esc_html((string) $texts['title']),
                esc_html((string) $texts['excerpt']),
                wpautop(esc_html((string) $texts['description']))
            );
        }
        echo '</div>';
    }

    private function renderUsage(): void
    {
        $months = $this->plugin->usage->months();
        echo '<h2>' . esc_html__('Usage', 'event-importer') . '</h2>';
        if ($months === []) {
            echo '<p>' . esc_html__('No AI requests yet.', 'event-importer') . '</p>';
            return;
        }

        $priceIn  = (float) $this->plugin->settings->get('ai.price_input');
        $priceOut = (float) $this->plugin->settings->get('ai.price_output');

        echo '<table class="widefat striped eia-usage"><thead><tr><th>' . esc_html__('Month', 'event-importer') . '</th><th class="num">'
            . esc_html__('Requests', 'event-importer') . '</th><th class="num">' . esc_html__('Errors', 'event-importer') . '</th><th class="num">'
            . esc_html__('Input tokens', 'event-importer') . '</th><th class="num">' . esc_html__('Cache read', 'event-importer') . '</th><th class="num">'
            . esc_html__('Output tokens', 'event-importer') . '</th><th class="num">' . esc_html__('≈ Cost, USD', 'event-importer') . '</th><th>'
            . esc_html__('Models', 'event-importer') . '</th></tr></thead><tbody>';
        foreach ($months as $month => $row) {
            $models = [];
            foreach ((array) ($row['models'] ?? []) as $model => $n) {
                $models[] = $model . ': ' . (int) $n;
            }
            printf(
                '<tr><td>%s</td><td class="num">%s</td><td class="num">%s</td><td class="num">%s</td><td class="num">%s</td><td class="num">%s</td><td class="num">%s</td><td>%s</td></tr>',
                esc_html((string) $month),
                esc_html(number_format_i18n((int) ($row['requests'] ?? 0))),
                esc_html(number_format_i18n((int) ($row['errors'] ?? 0))),
                esc_html(number_format_i18n((int) ($row['input'] ?? 0))),
                esc_html(number_format_i18n((int) ($row['cache_read'] ?? 0))),
                esc_html(number_format_i18n((int) ($row['output'] ?? 0))),
                esc_html(number_format_i18n(UsageTracker::estimateCost($row, $priceIn, $priceOut), 2)),
                esc_html(implode(', ', $models))
            );
        }
        echo '</tbody></table><p class="description">' . esc_html__('The estimate uses the prices above for all months and models.', 'event-importer') . '</p>';
    }

    private function row(string $label, string $control): void
    {
        printf('<tr><th scope="row">%s</th><td>%s</td></tr>', esc_html($label), $control); // controls escaped by callers
    }

    public function handleSave(): void
    {
        $this->authorize(self::ACTION_SAVE);

        $providers = (new ProviderRegistry())->all();
        $provider  = sanitize_key(wp_unslash((string) ($_POST['provider'] ?? '')));
        $effort    = sanitize_key(wp_unslash((string) ($_POST['effort'] ?? '')));
        $values    = [
            'provider'         => isset($providers[$provider]) ? $provider : 'anthropic',
            'model'            => (string) preg_replace('/[^A-Za-z0-9._:\/-]/', '', wp_unslash((string) ($_POST['model'] ?? ''))),
            'effort'           => array_key_exists($effort, self::EFFORTS) ? $effort : '',
            'refusal_fallback' => !empty($_POST['refusal_fallback']),
            'timeout'          => max(10, min(600, absint($_POST['timeout'] ?? 120))),
            'max_retries'      => max(0, min(5, absint($_POST['max_retries'] ?? 2))),
            'price_input'      => max(0.0, (float) ($_POST['price_input'] ?? 0)),
            'price_output'     => max(0.0, (float) ($_POST['price_output'] ?? 0)),
        ];

        if (!empty($_POST['remove_key'])) {
            $values['api_key'] = '';
        } else {
            $key = trim((string) preg_replace('/\s+/', '', wp_unslash((string) ($_POST['api_key'] ?? '')))); // phpcs:ignore -- a secret, only whitespace removed
            if ($key !== '') {
                $values['api_key'] = $key;
            }
        }

        $this->plugin->settings->update(['ai' => $values]);
        $this->plugin->logger->info('AI settings saved by {user} ({provider}, {model}).', [
            'user' => wp_get_current_user()->user_login, 'provider' => $values['provider'], 'model' => $values['model'],
        ]);
        Flash::add('success', __('AI settings saved.', 'event-importer'));
        if ($values['model'] === '') {
            Flash::add('warning', __('The model is empty: AI stays disabled.', 'event-importer'));
        }
        wp_safe_redirect(AdminPage::url(['tab' => 'ai']));
        exit;
    }

    public function handleTest(): void
    {
        $this->authorize(self::ACTION_TEST);
        $id   = absint($_POST['event'] ?? 0); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified in authorize()
        $row  = $this->plugin->events->find($id);
        $data = $row !== null ? json_decode((string) $row['normalized_data'], true) : null;

        if (!is_array($data)) {
            Flash::put('ai_test', ['error' => __('Event not found or not normalized.', 'event-importer')]);
        } else {
            $started = microtime(true);
            try {
                $content = $this->plugin->generator->generate(NormalizedEvent::fromArray($data), ['event_id' => $id, 'source_id' => $row['source_id']]);
                Flash::put('ai_test', [
                    'event_id' => $id,
                    'model'    => $content->model,
                    'input'    => $content->inputTokens,
                    'output'   => $content->outputTokens,
                    'seconds'  => microtime(true) - $started,
                    'warnings' => $content->warnings,
                    'texts'    => $content->texts,
                ]);
            } catch (AiException $e) {
                Flash::put('ai_test', ['error' => $e->getMessage()]);
            }
        }

        wp_safe_redirect(AdminPage::url(['tab' => 'ai']) . '#eia-ai-test');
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
