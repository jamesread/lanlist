<?php

declare(strict_types=1);

namespace Lanlist\Api;

/**
 * Whether this request was authenticated with a service account token (Authorization: Bearer)
 * rather than a session cookie. Set once, early in includes/common.php.
 *
 * A token request has no cookie, so a browser can't be tricked into sending it: it needs no CSRF
 * token. It always gets JSON.
 */
final class TokenAuth
{
    private static ?int $userId = null;

    public static function set(int $userId): void
    {
        self::$userId = $userId;
    }

    public static function active(): bool
    {
        return self::$userId !== null;
    }

    public static function userId(): ?int
    {
        return self::$userId;
    }

    /** The bearer token sent with this request, '' when none; null when the header isn't a bearer token. */
    public static function bearerFrom(array $server): ?string
    {
        $header = (string) ($server['HTTP_AUTHORIZATION'] ?? $server['REDIRECT_HTTP_AUTHORIZATION'] ?? '');

        if (trim($header) === '') {
            return '';
        }

        if (!preg_match('/^\s*Bearer\s+(\S+)\s*$/i', $header, $m)) {
            return null;
        }

        return $m[1];
    }

    /** Tokens are only accepted by the JSON API. */
    public static function isApiPath(array $server): bool
    {
        $path = (string) parse_url((string) ($server['REQUEST_URI'] ?? '/'), PHP_URL_PATH);

        return str_starts_with($path, '/api/v1/');
    }
}
