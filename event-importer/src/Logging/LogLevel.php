<?php

declare(strict_types=1);

namespace EventImporter\Logging;

enum LogLevel: string
{
    case Debug   = 'debug';
    case Info    = 'info';
    case Warning = 'warning';
    case Error   = 'error';

    public function weight(): int
    {
        return match ($this) {
            self::Debug   => 100,
            self::Info    => 200,
            self::Warning => 300,
            self::Error   => 400,
        };
    }

    public function isAtLeast(self $other): bool
    {
        return $this->weight() >= $other->weight();
    }
}
