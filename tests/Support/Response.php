<?php

declare(strict_types=1);

namespace Lanlist\Tests\Support;

final class Response
{
    /** @var array<string, list<string>> */
    private array $headers = [];

    public function __construct(public readonly int $status, string $rawHeaders, public readonly string $body)
    {
        foreach (preg_split('/\r?\n/', $rawHeaders) as $line) {
            if (strpos($line, ':') === false) {
                continue;
            }
            [$name, $value] = explode(':', $line, 2);
            $this->headers[strtolower(trim($name))][] = trim($value);
        }
    }

    public function header(string $name): ?string
    {
        return $this->headers[strtolower($name)][0] ?? null;
    }

    public function contentType(): string
    {
        return strtolower(trim(explode(';', (string) $this->header('content-type'))[0]));
    }

    /** Target of the <meta http-equiv="refresh"> that redirect() prints, or null. */
    public function metaRefreshUrl(): ?string
    {
        if (!preg_match('#http-equiv\s*=\s*"refresh"\s+content\s*=\s*"\d+;\s*url=([^"]*)"#i', $this->body, $m)) {
            return null;
        }

        return html_entity_decode($m[1], ENT_QUOTES);
    }
}
