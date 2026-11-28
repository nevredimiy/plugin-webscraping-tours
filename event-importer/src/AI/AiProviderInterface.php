<?php

declare(strict_types=1);

namespace EventImporter\AI;

/**
 * An LLM API. Implementations make exactly one HTTP request per complete() call (no retries:
 * AiClient owns retries, backoff and usage accounting) and map provider errors to AiException.
 */
interface AiProviderInterface
{
    public static function id(): string;

    public static function label(): string;

    /** @return list<string> Model ids suggested in the settings form. */
    public static function suggestedModels(): array;

    /**
     * @param array{api_key: string, model: string, timeout: int, effort?: string, refusal_fallback?: bool} $config
     * @throws AiException
     */
    public function complete(AiRequest $request, array $config): AiResponse;
}
