<?php

declare(strict_types=1);

namespace Lanlist\Api;

/** What an API action returns; Kernel turns it into the response. */
final class Result
{
    public const ACTION = 'action';
    public const JSON = 'json';
    public const RAW = 'raw';

    /**
     * @param array<mixed>|null $json
     * @param array<string, string> $headers
     */
    private function __construct(
        public readonly string $kind,
        public readonly string $message = '',
        public readonly ?string $redirect = null,
        public readonly ?array $json = null,
        public readonly int $status = 200,
        public readonly string $body = '',
        public readonly array $headers = [],
    ) {
    }

    /**
     * An action that changed (or declined to change) something. HTML callers get the redirect page
     * to $redirect with $message; JSON callers get $json (default: ok and message) with $status.
     *
     * @param array<mixed>|null $json
     */
    public static function action(string $message, string $redirect, ?array $json = null, int $status = 200): self
    {
        return new self(self::ACTION, $message, $redirect, $json ?? ['ok' => $status < 400, 'message' => $message], $status);
    }

    /**
     * @param array<mixed> $data always sent as JSON, whoever asked
     * @param array<string, string> $headers extra response headers
     */
    public static function json(array $data, int $status = 200, array $headers = []): self
    {
        return new self(self::JSON, json: $data, status: $status, headers: $headers);
    }

    /** @param array<string, string> $headers e.g. Content-Type: a feed or export */
    public static function raw(string $body, array $headers): self
    {
        return new self(self::RAW, body: $body, headers: $headers);
    }
}
