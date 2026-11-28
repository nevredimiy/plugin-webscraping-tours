<?php

declare(strict_types=1);

namespace EventImporter\AI;

use RuntimeException;

/**
 * Provider failure. $retryable tells the caller whether trying again later can help
 * (rate limit, overload, 5xx, network, truncated/invalid output) or not (bad key, bad model, refusal, spend cap).
 */
final class AiException extends RuntimeException
{
    public function __construct(
        string $message,
        public readonly bool $retryable,
        public readonly int $httpStatus = 0,
        public readonly string $errorType = '',
        public readonly ?int $retryAfter = null,
        public readonly string $requestId = '',
        /** Tokens spent even though the result is unusable (e.g. truncated output). */
        public readonly int $inputTokens = 0,
        public readonly int $outputTokens = 0,
    ) {
        parent::__construct($message, $httpStatus);
    }
}
