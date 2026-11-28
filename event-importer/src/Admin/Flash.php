<?php

declare(strict_types=1);

namespace EventImporter\Admin;

/**
 * One-time admin messages and form state that survive the POST -> redirect -> GET cycle (per user).
 */
final class Flash
{
    private const TTL = 300;

    public static function add(string $type, string $message): void
    {
        $key      = self::key('notices');
        $notices  = get_transient($key);
        $notices  = is_array($notices) ? $notices : [];
        $notices[] = ['type' => in_array($type, ['success', 'error', 'warning', 'info'], true) ? $type : 'info', 'message' => $message];
        set_transient($key, $notices, self::TTL);
    }

    public static function render(): void
    {
        $key     = self::key('notices');
        $notices = get_transient($key);
        if (!is_array($notices)) {
            return;
        }
        delete_transient($key);

        foreach ($notices as $notice) {
            printf(
                '<div class="notice notice-%s is-dismissible"><p>%s</p></div>',
                esc_attr((string) $notice['type']),
                esc_html((string) $notice['message'])
            );
        }
    }

    public static function put(string $name, mixed $value): void
    {
        set_transient(self::key($name), $value, self::TTL);
    }

    /** Reads and deletes. */
    public static function take(string $name): mixed
    {
        $key   = self::key($name);
        $value = get_transient($key);
        delete_transient($key);

        return $value === false ? null : $value;
    }

    private static function key(string $name): string
    {
        return 'eia_flash_' . get_current_user_id() . '_' . $name;
    }
}
