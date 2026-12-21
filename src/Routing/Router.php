<?php

declare(strict_types=1);

namespace Lanlist\Routing;

use FastRoute\Dispatcher;
use FastRoute\RouteCollector;

/**
 * Decides what serves each request. Order:
 *
 *  1. routes from src/Routing/routes.php: friendly URLs of legacy pages, and new handlers;
 *  2. legacy scripts: public/*.php and public/json/*.php, served at the same URLs as before;
 *  3. anything under /includes/ is 404 (it was reachable before; it is not meant to be);
 *  4. other existing files are static (only php -S asks: nginx serves them before reaching PHP);
 *  5. 404.
 */
final class Router
{
    private Dispatcher $dispatcher;

    /** @param callable(RouteCollector): void|null $routes */
    public function __construct(private readonly string $publicDir, ?callable $routes = null)
    {
        $routes ??= require __DIR__ . '/routes.php';
        $this->dispatcher = \FastRoute\simpleDispatcher($routes);
    }

    /**
     * The method to route a request by: an HTML form cannot send DELETE, so a POST to /api/
     * with the form field _method=DELETE counts as DELETE.
     *
     * @param array<string, mixed> $post
     */
    public static function effectiveMethod(string $method, string $requestUri, array $post): string
    {
        $path = (string) parse_url($requestUri, PHP_URL_PATH);

        if (strtoupper($method) === 'POST' && str_starts_with($path, '/api/') && ($post['_method'] ?? null) === 'DELETE') {
            return 'DELETE';
        }

        return $method;
    }

    public function resolve(string $method, string $requestUri): Route
    {
        $path = rawurldecode((string) (parse_url($requestUri, PHP_URL_PATH) ?? '/'));

        if ($path === '' || $path[0] !== '/' || str_contains($path, "\0") || preg_match('#(^|/)\.\.(/|$)#', $path)) {
            return Route::notFound();
        }

        $match = $this->dispatcher->dispatch($method === 'HEAD' ? 'GET' : $method, $path);

        if ($match[0] === Dispatcher::FOUND) {
            if (is_array($match[1]) && isset($match[1]['legacy'])) {
                $vars = $match[2];
                unset($vars['slug']);

                return Route::legacy($this->publicDir . '/' . $match[1]['legacy'], '/' . $match[1]['legacy'], '', $vars);
            }

            if (is_array($match[1]) && isset($match[1]['api'])) {
                return Route::api($match[1]['api'], $match[2]);
            }

            return Route::handler($match[1], $match[2]);
        }

        $legacy = $this->legacyScript($path);
        if ($legacy !== null) {
            return $legacy;
        }

        if ($match[0] === Dispatcher::METHOD_NOT_ALLOWED) {
            return Route::methodNotAllowed($match[1]);
        }

        if (preg_match('#^/includes(/|$)#', $path)) {
            return Route::notFound();
        }

        // Never hand a .php file to the static server: it would run it, bypassing the rules above.
        if (!str_ends_with(strtolower($path), '.php') && is_file($this->publicDir . $path)) {
            return Route::staticFile();
        }

        return Route::notFound();
    }

    private function legacyScript(string $path): ?Route
    {
        // A directory: serve its index.php, as nginx's `index` does.
        if (str_ends_with($path, '/')) {
            $path .= 'index.php';
        }

        if (!preg_match('#^(/(?:json/)?[A-Za-z0-9_.-]+\.php)(/.*)?$#', $path, $m)) {
            return null;
        }

        $scriptName = $m[1];
        $file = $this->publicDir . $scriptName;

        if ($scriptName === '/router.php' || !is_file($file)) {
            return null;
        }

        return Route::legacy($file, $scriptName, $m[2] ?? '');
    }
}
