<?php

declare(strict_types=1);

namespace EventImporter\Normalization;

final class NormalizationResult
{
    public const NO_TITLE               = 'no_title';
    public const NO_DATE                = 'no_date';
    public const PAST                   = 'past';
    public const BEYOND_HORIZON         = 'beyond_horizon';
    public const TOO_LONG               = 'too_long';
    public const UNSUPPORTED_RECURRENCE = 'unsupported_recurrence';

    /** Rejections that may resolve by themselves later: re-checked on next collections. */
    public const RETRYABLE = [self::BEYOND_HORIZON];

    private function __construct(
        public readonly ?NormalizedEvent $event,
        public readonly ?string $rejectCode = null,
        public readonly string $rejectMessage = '',
    ) {
    }

    public static function ok(NormalizedEvent $event): self
    {
        return new self($event);
    }

    /** $event is kept when known (e.g. beyond horizon), so its dates can be stored. */
    public static function reject(string $code, string $message, ?NormalizedEvent $event = null): self
    {
        return new self($event, $code, $message);
    }

    public function isRejected(): bool
    {
        return $this->rejectCode !== null;
    }
}
