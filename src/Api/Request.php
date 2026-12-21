<?php

declare(strict_types=1);

namespace Lanlist\Api;

/** The current request's input, for API actions: form fields, or a JSON body (parsed when first asked for). */
final class Request
{
    /** @var array<string, mixed>|null */
    private ?array $params = null;

    /** @param array<string, string> $server */
    private function __construct(private readonly array $server, private readonly string $rawBody, private readonly array $post)
    {
    }

    public static function fromGlobals(): self
    {
        return new self($_SERVER, (string) file_get_contents('php://input'), $_POST);
    }

    public function method(): string
    {
        return strtoupper((string) ($this->server['REQUEST_METHOD'] ?? 'GET'));
    }

    public function isJsonBody(): bool
    {
        return str_starts_with(strtolower(trim((string) ($this->server['CONTENT_TYPE'] ?? ''))), 'application/json');
    }

    /** JSON callers (fetch with a JSON body, or Accept: application/json) get JSON; others get HTML pages. */
    public function wantsJson(): bool
    {
        return $this->isJsonBody() || str_contains(strtolower((string) ($this->server['HTTP_ACCEPT'] ?? '')), 'application/json');
    }

    public function rawBody(): string
    {
        return $this->rawBody;
    }

    /**
     * The JSON body's fields or the form fields.
     *
     * @return array<string, mixed>
     * @throws ApiException 400 when a JSON body does not parse to an object
     */
    public function params(): array
    {
        if ($this->params !== null) {
            return $this->params;
        }

        if (!$this->isJsonBody()) {
            return $this->params = $this->post;
        }

        if (trim($this->rawBody) === '') {
            return $this->params = [];
        }

        try {
            $decoded = json_decode($this->rawBody, true, flags: JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw ApiException::badRequest('Invalid JSON.');
        }

        if (!is_array($decoded)) {
            throw ApiException::badRequest('Invalid JSON object.');
        }

        return $this->params = $decoded;
    }

    public function param(string $name): mixed
    {
        return $this->params()[$name] ?? null;
    }
}
