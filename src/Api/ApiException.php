<?php

declare(strict_types=1);

namespace Lanlist\Api;

/**
 * A request the API refuses. Kernel renders it for the caller: as JSON ({"ok": false, "error": ...})
 * with the HTTP status, or, for HTML callers (forms, misc.php links), the way the pages always have:
 * the login redirect, the "Something went wrong" page for a refused permission, or the error handler.
 */
final class ApiException extends \RuntimeException
{
    public const NOT_LOGGED_IN = 'not_logged_in';
    public const FORBIDDEN = 'forbidden';
    public const BAD_REQUEST = 'bad_request';
    public const NOT_FOUND = 'not_found';
    public const CONFLICT = 'conflict';
    public const CSRF = 'csrf';
    public const SERVER_ERROR = 'server_error';

    /** @param array<string, string> $fields per-field problems, for invalid() */
    private function __construct(public readonly string $kind, public readonly int $status, string $message, ?\Throwable $previous = null, public readonly array $fields = [])
    {
        parent::__construct($message, 0, $previous);
    }

    public static function notLoggedIn(): self
    {
        return new self(self::NOT_LOGGED_IN, 401, 'You are not logged in.');
    }

    public static function forbidden(string $message): self
    {
        return new self(self::FORBIDDEN, 403, $message);
    }

    public static function badRequest(string $message): self
    {
        return new self(self::BAD_REQUEST, 400, $message);
    }

    /**
     * Input that doesn't pass validation: 422 with a message per field, so a caller (often an LLM)
     * can correct each one.
     *
     * @param array<string, string> $fields
     */
    public static function invalid(array $fields): self
    {
        return new self(self::BAD_REQUEST, 422, 'Some fields are not valid: ' . implode(', ', array_keys($fields)) . '.', null, $fields);
    }

    public static function notFound(string $message): self
    {
        return new self(self::NOT_FOUND, 404, $message);
    }

    public static function conflict(string $message): self
    {
        return new self(self::CONFLICT, 409, $message);
    }

    public static function csrf(): self
    {
        return new self(self::CSRF, 403, 'Your form or page is out of date (missing or invalid security token). Reload the page and try again.');
    }

    /** A failure whose cause is not shown to JSON callers; HTML callers get $previous, as before. */
    public static function serverError(string $message, \Throwable $previous): self
    {
        return new self(self::SERVER_ERROR, 500, $message, $previous);
    }
}
