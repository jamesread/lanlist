<?php

declare(strict_types=1);

namespace Lanlist\Routing;

/** What the router decided to do with a request. */
final class Route
{
    public const LEGACY = 'legacy';
    public const HANDLER = 'handler';
    public const API = 'api';
    public const STATIC_FILE = 'static';
    public const NOT_FOUND = 'not_found';
    public const METHOD_NOT_ALLOWED = 'method_not_allowed';

    /**
     * @param array<string, string> $vars
     * @param list<string> $allowedMethods
     */
    private function __construct(
        public readonly string $kind,
        public readonly ?string $script = null,
        public readonly string $scriptName = '',
        public readonly string $pathInfo = '',
        public readonly mixed $handler = null,
        public readonly array $vars = [],
        public readonly array $allowedMethods = [],
    ) {
    }

    /**
     * A legacy page script, e.g. public/viewEvent.php, run as $scriptName (e.g. /viewEvent.php).
     * $get is added to $_GET and $_REQUEST: the params a friendly URL carries in its path.
     *
     * @param array<string, string> $get
     */
    public static function legacy(string $script, string $scriptName, string $pathInfo = '', array $get = []): self
    {
        return new self(self::LEGACY, $script, $scriptName, $pathInfo, vars: $get);
    }

    /** @param array<string, string> $vars */
    public static function handler(mixed $handler, array $vars): self
    {
        return new self(self::HANDLER, handler: $handler, vars: $vars);
    }

    /**
     * An API action (Lanlist\Api\V1\Routes), run with the app loaded by Lanlist\Api\Kernel::handleRoute().
     *
     * @param array<string, string> $vars
     */
    public static function api(mixed $handler, array $vars): self
    {
        return new self(self::API, handler: $handler, vars: $vars);
    }

    public static function staticFile(): self
    {
        return new self(self::STATIC_FILE);
    }

    public static function notFound(): self
    {
        return new self(self::NOT_FOUND);
    }

    /** @param list<string> $allowed */
    public static function methodNotAllowed(array $allowed): self
    {
        return new self(self::METHOD_NOT_ALLOWED, allowedMethods: $allowed);
    }

    /**
     * Make $_SERVER look the way php-fpm sets it when nginx runs the script directly, and chdir to the
     * script's dir, so legacy code (relative requires, SCRIPT_NAME for canonical URLs, PHP_SELF) works unchanged.
     */
    public function enterLegacyScript(): void
    {
        $_SERVER['SCRIPT_FILENAME'] = $this->script;
        $_SERVER['SCRIPT_NAME'] = $this->scriptName;
        $_SERVER['PHP_SELF'] = $this->scriptName . $this->pathInfo;

        if ($this->pathInfo !== '') {
            $_SERVER['PATH_INFO'] = $this->pathInfo;
        } else {
            unset($_SERVER['PATH_INFO']);
        }

        foreach ($this->vars as $name => $value) {
            $_GET[$name] = $value;
            $_REQUEST[$name] = $value;
        }

        chdir(dirname((string) $this->script));
    }
}
