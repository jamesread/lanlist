<?php

declare(strict_types=1);

namespace Lanlist\Api;

/**
 * Per-session token that every state-changing request must send back, as the csrfToken form
 * field ({csrf} in templates) or the X-CSRF-Token header (scripts read it from
 * <meta name="csrf-token">). It stops other sites from making a logged-in browser change data.
 */
final class Csrf
{
    public const FIELD = 'csrfToken';
    public const HEADER = 'HTTP_X_CSRF_TOKEN';
    private const SESSION_KEY = 'lanlistCsrfToken';

    public static function token(): string
    {
        // A page served without a session (page_cache.php) needs one to keep the token.
        if (session_status() !== PHP_SESSION_ACTIVE && \function_exists('lanlistEnsureSession')) {
            \lanlistEnsureSession();
        }

        if (empty($_SESSION[self::SESSION_KEY]) || !is_string($_SESSION[self::SESSION_KEY])) {
            $_SESSION[self::SESSION_KEY] = bin2hex(random_bytes(32));
        }

        return $_SESSION[self::SESSION_KEY];
    }

    /** The token sent with this request: the header, else the form field. */
    public static function sent(): string
    {
        $sent = $_SERVER[self::HEADER] ?? $_POST[self::FIELD] ?? '';

        return is_string($sent) ? $sent : '';
    }

    public static function valid(string $sent): bool
    {
        $expected = $_SESSION[self::SESSION_KEY] ?? '';

        return is_string($expected) && $expected !== '' && $sent !== '' && hash_equals($expected, $sent);
    }
}
