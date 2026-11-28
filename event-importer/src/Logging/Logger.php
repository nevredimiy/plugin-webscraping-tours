<?php

declare(strict_types=1);

namespace EventImporter\Logging;

use EventImporter\Database\Schema;
use Throwable;

/**
 * Writes to the {prefix}eia_logs table.
 *
 * Context keys run_id, source_id and event_id are stored in their own columns,
 * the rest goes to the JSON "context" column. "{key}" placeholders in the message
 * are replaced with scalar context values (PSR-3 style).
 */
final class Logger
{
    private const MAX_CONTEXT_BYTES = 65535;

    public function __construct(private readonly LogLevel $minLevel = LogLevel::Info)
    {
    }

    /** @param array<string, mixed> $context */
    public function debug(string $message, array $context = []): void
    {
        $this->log(LogLevel::Debug, $message, $context);
    }

    /** @param array<string, mixed> $context */
    public function info(string $message, array $context = []): void
    {
        $this->log(LogLevel::Info, $message, $context);
    }

    /** @param array<string, mixed> $context */
    public function warning(string $message, array $context = []): void
    {
        $this->log(LogLevel::Warning, $message, $context);
    }

    /** @param array<string, mixed> $context */
    public function error(string $message, array $context = []): void
    {
        $this->log(LogLevel::Error, $message, $context);
    }

    /** @param array<string, mixed> $context */
    public function log(LogLevel $level, string $message, array $context = []): void
    {
        if (!$level->isAtLeast($this->minLevel)) {
            return;
        }

        $message = $this->interpolate($message, $context);

        $runId    = isset($context['run_id']) ? (int) $context['run_id'] : null;
        $sourceId = isset($context['source_id']) ? (string) $context['source_id'] : null;
        $eventId  = isset($context['event_id']) ? (int) $context['event_id'] : null;
        unset($context['run_id'], $context['source_id'], $context['event_id']);

        if (isset($context['exception']) && $context['exception'] instanceof Throwable) {
            $e = $context['exception'];
            $context['exception'] = [
                'class'   => $e::class,
                'message' => $e->getMessage(),
                'at'      => $e->getFile() . ':' . $e->getLine(),
            ];
        }

        global $wpdb;
        $ok = $wpdb->insert(
            Schema::logsTable(),
            [
                'run_id'     => $runId,
                'level'      => $level->value,
                'source_id'  => $sourceId,
                'event_id'   => $eventId,
                'message'    => $message,
                'context'    => $context ? $this->encode($context) : null,
                'created_at' => current_time('mysql', true),
            ],
            ['%d', '%s', '%s', '%d', '%s', '%s', '%s']
        );

        $debug = defined('WP_DEBUG') && WP_DEBUG;
        if ($ok === false || ($debug && $level->isAtLeast(LogLevel::Warning))) {
            error_log(sprintf('[event-importer] %s: %s', strtoupper($level->value), $message)); // phpcs:ignore
        }
    }

    /** @param array<string, mixed> $context */
    private function interpolate(string $message, array $context): string
    {
        if (!str_contains($message, '{')) {
            return $message;
        }

        $replace = [];
        foreach ($context as $key => $value) {
            if (is_scalar($value) || $value instanceof \Stringable) {
                $replace['{' . $key . '}'] = (string) $value;
            }
        }

        return strtr($message, $replace);
    }

    /** @param array<string, mixed> $context */
    private function encode(array $context): string
    {
        $json = (string) wp_json_encode(
            $context,
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR
        );

        if (strlen($json) > self::MAX_CONTEXT_BYTES) {
            $json = (string) wp_json_encode([
                'truncated' => true,
                'preview'   => mb_strcut($json, 0, self::MAX_CONTEXT_BYTES - 200),
            ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }

        return $json;
    }
}
