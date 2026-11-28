<?php

declare(strict_types=1);

namespace EventImporter\Http;

use RuntimeException;

final class HttpException extends RuntimeException
{
    public function __construct(
        string $message,
        public readonly string $url,
        public readonly int $status = 0,
        public readonly bool $transient = false,
    ) {
        parent::__construct($message, $status);
    }

    public static function network(string $url, string $error): self
    {
        return new self(sprintf('Request to %s failed: %s', $url, $error), $url, 0, true);
    }

    public static function status(string $url, int $status): self
    {
        // 429 and 5xx are worth retrying later; other 4xx are configuration problems.
        $transient = $status === 429 || $status >= 500;

        return new self(sprintf('Request to %s returned HTTP %d', $url, $status), $url, $status, $transient);
    }

    public static function invalid(string $url, string $reason): self
    {
        return new self(sprintf('Invalid response from %s: %s', $url, $reason), $url);
    }
}
