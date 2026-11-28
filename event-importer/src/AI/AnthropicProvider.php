<?php

declare(strict_types=1);

namespace EventImporter\AI;

/**
 * Anthropic Messages API over the WordPress HTTP API (no SDK: the plugin must stay dependency-light).
 *
 * - Structured output: output_config.format = {type: json_schema, schema} -> the text block is valid JSON.
 * - API version 2026-10-21: no temperature/top_p/top_k (400); depth is controlled by output_config.effort.
 * - The stable system prompt carries cache_control, so repeated requests can read it from the prompt cache
 *   (prefixes below the model's minimum are simply not cached, at no extra cost).
 * - Refusal fallback: on models that support it, "fallbacks: default" lets the API re-run a declined request
 *   on a suitable model inside the same call (beta header server-side-fallback-2026-07-01).
 */
final class AnthropicProvider implements AiProviderInterface
{
    private const ENDPOINT        = 'https://api.anthropic.com/v1/messages';
    private const API_VERSION     = '2026-10-21';
    private const FALLBACK_BETA   = 'server-side-fallback-2026-07-01';
    private const FALLBACK_MODELS = ['claude-opus-5-5', 'claude-opus-5', 'claude-sonnet-5-5', 'claude-fable-5-2', 'claude-fable-5-1', 'claude-mythos-5-2', 'claude-mythos-5-1'];
    private const EFFORTS         = ['low', 'medium', 'high', 'xhigh', 'max'];

    public static function id(): string
    {
        return 'anthropic';
    }

    public static function label(): string
    {
        return 'Anthropic (Claude)';
    }

    public static function suggestedModels(): array
    {
        return ['claude-opus-5-5', 'claude-sonnet-5-5', 'claude-haiku-5-5'];
    }

    public function complete(AiRequest $request, array $config): AiResponse
    {
        $model  = $config['model'];
        $body   = [
            'model'         => $model,
            'max_tokens'    => $request->maxTokens,
            'system'        => [['type' => 'text', 'text' => $request->system, 'cache_control' => ['type' => 'ephemeral']]],
            'messages'      => [['role' => 'user', 'content' => $request->user]],
            'output_config' => ['format' => ['type' => 'json_schema', 'schema' => $request->schema]],
        ];
        $headers = [
            'content-type'      => 'application/json',
            'x-api-key'         => $config['api_key'],
            'anthropic-version' => self::API_VERSION,
        ];

        $effort = (string) ($config['effort'] ?? '');
        if (in_array($effort, self::EFFORTS, true)) {
            $body['output_config']['effort'] = $effort;
        }
        if (!empty($config['refusal_fallback']) && in_array($model, self::FALLBACK_MODELS, true)) {
            $body['fallbacks']          = 'default';
            $headers['anthropic-beta']  = self::FALLBACK_BETA;
        }

        $started  = microtime(true);
        $response = wp_remote_post(self::ENDPOINT, [
            'timeout' => max(10, $config['timeout']),
            'headers' => $headers,
            'body'    => (string) wp_json_encode($body),
        ]);
        $seconds = microtime(true) - $started;

        if (is_wp_error($response)) {
            throw new AiException('Anthropic request failed: ' . $response->get_error_message(), true);
        }

        $status = (int) wp_remote_retrieve_response_code($response);
        $json   = json_decode((string) wp_remote_retrieve_body($response), true);
        $json   = is_array($json) ? $json : [];

        if ($status !== 200) {
            throw $this->error($status, $json, $response);
        }

        $usage = is_array($json['usage'] ?? null) ? $json['usage'] : [];
        $in    = (int) ($usage['input_tokens'] ?? 0);
        $out   = (int) ($usage['output_tokens'] ?? 0);
        $stop  = (string) ($json['stop_reason'] ?? '');
        $reqId = (string) ($json['id'] ?? '');

        // Always check stop_reason before reading the content.
        if ($stop === 'refusal') {
            $category = (string) ($json['stop_details']['category'] ?? '');
            throw new AiException('The model declined the request' . ($category !== '' ? " ({$category})" : '') . '.', false, 200, 'refusal', null, $reqId, $in, $out);
        }
        if ($stop === 'max_tokens') {
            throw new AiException('Output was cut off by max_tokens.', true, 200, 'max_tokens', null, $reqId, $in, $out);
        }

        // Content may also hold thinking blocks; the answer is in the text block(s).
        $text = '';
        foreach ((array) ($json['content'] ?? []) as $block) {
            if (is_array($block) && ($block['type'] ?? '') === 'text') {
                $text .= (string) ($block['text'] ?? '');
            }
        }
        $data = json_decode($text, true);
        if (!is_array($data)) {
            throw new AiException('Response is not valid JSON: ' . json_last_error_msg(), true, 200, 'invalid_json', null, $reqId, $in, $out);
        }

        return new AiResponse(
            data: $data,
            model: (string) ($json['model'] ?? $model),
            stopReason: $stop,
            inputTokens: $in,
            outputTokens: $out,
            cacheReadTokens: (int) ($usage['cache_read_input_tokens'] ?? 0),
            cacheWriteTokens: (int) ($usage['cache_creation_input_tokens'] ?? 0),
            requestId: $reqId,
            seconds: $seconds,
        );
    }

    /**
     * Retryable: 408, 409, 429 (except a monthly spend cap), 5xx incl. 529 overloaded.
     * x-should-retry, when present, overrides the status-based decision.
     *
     * @param array<string, mixed>  $json
     * @param array<string, mixed>  $response
     */
    private function error(int $status, array $json, array $response): AiException
    {
        $type      = (string) ($json['error']['type'] ?? '');
        $message   = (string) ($json['error']['message'] ?? 'HTTP ' . $status);
        $requestId = (string) ($json['request_id'] ?? wp_remote_retrieve_header($response, 'request-id'));
        $spendCap  = ($json['error']['details']['error_code'] ?? '') === 'enforced_spend_limit_reached';

        $retryable = !$spendCap && (in_array($status, [408, 409, 429], true) || $status >= 500);
        $should    = strtolower((string) wp_remote_retrieve_header($response, 'x-should-retry'));
        if ($should === 'true' || $should === 'false') {
            $retryable = $should === 'true';
        }

        $retryAfter = wp_remote_retrieve_header($response, 'retry-after');

        return new AiException(
            sprintf('Anthropic API error %d %s: %s', $status, $type, $message),
            $retryable,
            $status,
            $spendCap ? 'spend_limit' : $type,
            is_numeric($retryAfter) ? (int) ceil((float) $retryAfter) : null,
            $requestId,
        );
    }
}
