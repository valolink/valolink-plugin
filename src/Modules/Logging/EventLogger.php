<?php

declare(strict_types=1);

namespace Valolink\Plugin\Modules\Logging;

/**
 * The one place anything ever inserts into the log. Keep this lean —
 * one INSERT, no extra queries, no expensive lookups.
 */
final class EventLogger
{
    public static function log(string $event, array $context = [], string $level = 'info'): void
    {
        global $wpdb;

        $user_id    = get_current_user_id() ?: null;
        $user_login = null;
        if ($user_id) {
            // wp_get_current_user() is cached; no extra DB hit.
            $user = wp_get_current_user();
            $user_login = $user && $user->exists() ? $user->user_login : null;
        }

        // Allow callers to override the user (e.g. on user_register/login_failed).
        if (isset($context['__user_id'])) {
            $user_id = (int) $context['__user_id'] ?: null;
            unset($context['__user_id']);
        }
        if (isset($context['__user_login'])) {
            $user_login = (string) $context['__user_login'] ?: null;
            unset($context['__user_login']);
        }

        $message = null;
        if (isset($context['__message'])) {
            $message = (string) $context['__message'];
            unset($context['__message']);
        }

        $wpdb->insert(
            LogTable::table_name(),
            [
                'created_at' => current_time('mysql', true),
                'event'      => $event,
                'level'      => $level,
                'user_id'    => $user_id,
                'user_login' => $user_login,
                'ip'         => self::client_ip(),
                'message'    => $message,
                'context'    => $context ? wp_json_encode($context) : null,
            ],
            ['%s', '%s', '%s', '%d', '%s', '%s', '%s', '%s'],
        );
    }

    /**
     * REMOTE_ADDR only: X-Forwarded-For is the client's to write, so a log or a
     * throttle keyed on it could be steered by the sender. Our nginx sets
     * REMOTE_ADDR from Cloudflare's header itself where a site is behind it.
     */
    public static function client_ip(): ?string
    {
        $ip = isset($_SERVER['REMOTE_ADDR']) ? trim((string) wp_unslash($_SERVER['REMOTE_ADDR'])) : '';
        return filter_var($ip, FILTER_VALIDATE_IP) ? $ip : null;
    }
}
