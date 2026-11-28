<?php

declare(strict_types=1);

namespace EventImporter\AI;

/**
 * OpenAI Chat Completions with Structured Outputs (response_format json_schema, strict).
 * The model id is not prefilled: enter the one available on the account in the settings.
 */
final class OpenAiProvider implements AiProviderInterface
{
    private const ENDPOINT = 'https://api.openai.com/v1/chat/completions';

    public static function id(): string
    {
        return 'openai';
    }

    public static function label(): string
    {
        return 'OpenAI';
    }

    public static function suggestedModels(): array
    {
        return [];
    }

    public function complete(AiRequest $request, array $config): AiResponse
    {
        $body = [
            'model'                 => $config['model'],
            'messages'              => [
                ['role' => 'system', 'content' => $request->system],
                ['role' => 'user', 'content' => $request->user],
            ],
            'response_format'       => [
                'type'        => 'json_schema',
                'json_schema' => ['name' => $request->schemaName, 'strict' => true, 'schema' => $request->schema],
            ],
            'max_completion_tokens' => $request->maxTokens,
        ];

        $started  = microtime(true);
        $response = wp_remote_post(self::ENDPOINT, [
            'timeout' => max(10, $config['timeout']),
            'headers' => [
                'content-type'  => 'application/json',
                'authorization' => 'Bearer ' . $config['api_key'],
            ],
            'body'    => (string) wp_json_encode($body),
        ]);
        $seconds = microtime(true) - $started;

        if (is_wp_error($response)) {
            throw new AiException('OpenAI request failed: ' . $response->get_error_message(), true);
        }

        $status = (int) wp_remote_retrieve_response_code($response);
        $json   = json_decode((string) wp_remote_retrieve_body($response), true);
        $json   = is_array($json) ? $json : [];
        $reqId  = (string) wp_remote_retrieve_header($response, 'x-request-id');

        if ($status !== 200) {
            $code       = (string) ($json['error']['code'] ?? '');
            $retryable  = $code !== 'insufficient_quota' && (in_array($status, [408, 409, 429], true) || $status >= 500);
            $retryAfter = wp_remote_retrieve_header($response, 'retry-after');
            throw new AiException(
                sprintf('OpenAI API error %d %s: %s', $status, $code, (string) ($json['error']['message'] ?? '')),
                $retryable,
                $status,
                $code !== '' ? $code : (string) ($json['error']['type'] ?? ''),
                is_numeric($retryAfter) ? (int) ceil((float) $retryAfter) : null,
                $reqId,
            );
        }

        $usage   = is_array($json['usage'] ?? null) ? $json['usage'] : [];
        $in      = (int) ($usage['prompt_tokens'] ?? 0);
        $out     = (int) ($usage['completion_tokens'] ?? 0);
        $choice  = is_array($json['choices'][0] ?? null) ? $json['choices'][0] : [];
        $message = is_array($choice['message'] ?? null) ? $choice['message'] : [];
        $finish  = (string) ($choice['finish_reason'] ?? '');

        if (!empty($message['refusal'])) {
            throw new AiException('The model declined the request: ' . (string) $message['refusal'], false, 200, 'refusal', null, $reqId, $in, $out);
        }
        if ($finish === 'length') {
            throw new AiException('Output was cut off by max_completion_tokens.', true, 200, 'max_tokens', null, $reqId, $in, $out);
        }

        $data = json_decode((string) ($message['content'] ?? ''), true);
        if (!is_array($data)) {
            throw new AiException('Response is not valid JSON: ' . json_last_error_msg(), true, 200, 'invalid_json', null, $reqId, $in, $out);
        }

        return new AiResponse(
            data: $data,
            model: (string) ($json['model'] ?? $config['model']),
            stopReason: $finish,
            inputTokens: $in,
            outputTokens: $out,
            cacheReadTokens: (int) ($usage['prompt_tokens_details']['cached_tokens'] ?? 0),
            requestId: $reqId,
            seconds: $seconds,
        );
    }
}
