<?php

declare(strict_types=1);

namespace Lanlist\Tests\Support;

/** Stands in for the app's $tpl (Smarty) in unit tests: fetch() returns the template name and its vars. */
final class FakeTemplate
{
    /** @var array<string, mixed> */
    public array $vars = [];

    public function assign(string $name, mixed $value): void
    {
        $this->vars[$name] = $value;
    }

    public function fetch(string $template): string
    {
        return $template . ' ' . json_encode(array_map(static fn ($v) => is_scalar($v) ? $v : gettype($v), $this->vars));
    }
}
