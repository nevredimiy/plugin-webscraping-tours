<?php

declare(strict_types=1);

namespace EventImporter\AI;

use EventImporter\Database\RunRepository;
use EventImporter\Logging\Logger;
use EventImporter\Settings\Settings;

/**
 * Provider-independent entry point: configuration, retries with backoff, usage accounting.
 *
 * Retries in the same process are short (honouring retry-after up to 30 s, otherwise 2, 4, 8 s...).
 * A longer wait is left to the caller, which reschedules the event job instead of blocking a worker.
 */
final class AiClient
{
    private const MAX_INLINE_WAIT = 30;

    public function __construct(
        private readonly Settings $settings,
        private readonly ProviderRegistry $providers,
        private readonly UsageTracker $usage,
        private readonly RunRepository $runs,
        private readonly Logger $logger,
    ) {
    }

    /** Key from the EIA_AI_API_KEY constant (wp-config.php) wins over the one saved in the settings. */
    public function apiKey(): string
    {
        if (defined('EIA_AI_API_KEY') && is_string(EIA_AI_API_KEY) && EIA_AI_API_KEY !== '') {
            return EIA_AI_API_KEY;
        }

        return trim((string) $this->settings->get('ai.api_key'));
    }

    public static function keyFromConstant(): bool
    {
        return defined('EIA_AI_API_KEY') && is_string(EIA_AI_API_KEY) && EIA_AI_API_KEY !== '';
    }

    public function isConfigured(): bool
    {
        return $this->apiKey() !== '' && $this->model() !== '' && isset($this->providers->all()[$this->providerId()]);
    }

    public function providerId(): string
    {
        return (string) $this->settings->get('ai.provider');
    }

    public function model(): string
    {
        return trim((string) $this->settings->get('ai.model'));
    }

    /**
     * @param array<string, mixed> $ctx Log context (event_id, run_id, source_id).
     * @throws AiException
     */
    public function complete(AiRequest $request, array $ctx = []): AiResponse
    {
        if (!$this->isConfigured()) {
            throw new AiException('AI is not configured: set the provider, model and API key.', false, 0, 'not_configured');
        }

        $provider = $this->providers->get($this->providerId());
        $config   = [
            'api_key'          => $this->apiKey(),
            'model'            => $this->model(),
            'timeout'          => max(10, (int) $this->settings->get('ai.timeout')),
            'effort'           => (string) $this->settings->get('ai.effort'),
            'refusal_fallback' => (bool) $this->settings->get('ai.refusal_fallback'),
        ];
        $maxRetries = max(0, min(5, (int) $this->settings->get('ai.max_retries')));
        $runId      = (int) ($ctx['run_id'] ?? 0);

        for ($attempt = 0; ; $attempt++) {
            $this->runs->increment($runId, 'ai_requests');
            try {
                $response = $provider->complete($request, $config);
                $this->usage->record($config['model'], $response->inputTokens, $response->outputTokens, $response->cacheReadTokens, $response->cacheWriteTokens, true);

                return $response;
            } catch (AiException $e) {
                $this->usage->record($config['model'], $e->inputTokens, $e->outputTokens, 0, 0, false);

                $wait = $e->retryAfter ?? 2 ** ($attempt + 1);
                if (!$e->retryable || $attempt >= $maxRetries || $wait > self::MAX_INLINE_WAIT) {
                    throw $e;
                }
                $this->logger->warning('AI request failed ({message}), retry {attempt}/{max} in {wait}s.', $ctx + [
                    'message' => $e->getMessage(), 'attempt' => $attempt + 1, 'max' => $maxRetries, 'wait' => $wait,
                ]);
                sleep($wait);
            }
        }
    }
}
