<?php

declare(strict_types=1);

namespace EventImporter\Queue;

/**
 * Cross-process lock stored as a row in the options table.
 *
 * Uses INSERT IGNORE on the unique option_name directly (add_option() is not suitable: it checks a cache
 * first and then runs INSERT ... ON DUPLICATE KEY UPDATE, which "succeeds" for an existing row).
 * Stale locks (crashed process) are taken over after $ttl seconds.
 */
final class Lock
{
    public static function acquire(string $name, int $ttl = 900): bool
    {
        global $wpdb;
        $option = self::option($name);

        $inserted = $wpdb->query($wpdb->prepare(
            "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')",
            $option,
            (string) time()
        ));
        if ($inserted === 1) {
            return true;
        }

        // Take over a stale lock atomically: only one process can update the old timestamp.
        $since = (int) $wpdb->get_var($wpdb->prepare("SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $option));
        if ($since > 0 && time() - $since > $ttl) {
            $updated = $wpdb->query($wpdb->prepare(
                "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND option_value = %s",
                (string) time(),
                $option,
                (string) $since
            ));
            return $updated === 1;
        }

        return false;
    }

    /** Retries for up to $waitSeconds (short critical sections, e.g. dedup check + status update). */
    public static function acquireWait(string $name, float $waitSeconds = 15.0, int $ttl = 60): bool
    {
        $deadline = microtime(true) + $waitSeconds;
        do {
            if (self::acquire($name, $ttl)) {
                return true;
            }
            usleep(200_000);
        } while (microtime(true) < $deadline);

        return false;
    }

    public static function release(string $name): void
    {
        global $wpdb;
        $wpdb->delete($wpdb->options, ['option_name' => self::option($name)], ['%s']);
    }

    private static function option(string $name): string
    {
        return 'eia_lock_' . $name;
    }
}
