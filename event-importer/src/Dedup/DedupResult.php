<?php

declare(strict_types=1);

namespace EventImporter\Dedup;

final class DedupResult
{
    public const UNIQUE    = 'unique';
    public const DUPLICATE = 'duplicate';
    public const REVIEW    = 'review';

    public function __construct(
        public readonly string $verdict,
        public readonly ?int $candidateId = null,
        public readonly int $score = 0,
        public readonly string $reason = '',
    ) {
    }

    public static function unique(?int $closestId = null, int $closestScore = 0, string $reason = ''): self
    {
        return new self(self::UNIQUE, $closestId, $closestScore, $reason);
    }
}
