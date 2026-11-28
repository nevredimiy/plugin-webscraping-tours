<?php

declare(strict_types=1);

namespace EventImporter\AI;

final class AiResponse
{
    /** @param array<string, mixed> $data Decoded JSON answer. */
    public function __construct(
        public readonly array $data,
        public readonly string $model,
        public readonly string $stopReason,
        public readonly int $inputTokens = 0,
        public readonly int $outputTokens = 0,
        public readonly int $cacheReadTokens = 0,
        public readonly int $cacheWriteTokens = 0,
        public readonly string $requestId = '',
        public readonly float $seconds = 0.0,
    ) {
    }
}
