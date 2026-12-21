<?php

declare(strict_types=1);

namespace Lanlist\Tests\Unit;

use Lanlist\Routing\Route;
use Lanlist\Routing\Router;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class RouterTest extends TestCase
{
    private static function router(?callable $routes = null): Router
    {
        return new Router(dirname(__DIR__, 2) . '/public', $routes);
    }

    /** @return iterable<string, array{string, string, string, string}> uri, kind, script name, path info */
    public static function uris(): iterable
    {
        yield 'root is index.php' => ['/', Route::LEGACY, '/index.php', ''];
        yield 'page' => ['/viewEvent.php?id=1', Route::LEGACY, '/viewEvent.php', ''];
        yield 'json endpoint' => ['/json/inlineEdit.php', Route::LEGACY, '/json/inlineEdit.php', ''];
        yield 'path info' => ['/viewEvent.php/extra/bits?id=1', Route::LEGACY, '/viewEvent.php', '/extra/bits'];
        yield 'encoded name' => ['/view%45vent.php', Route::LEGACY, '/viewEvent.php', ''];
        yield 'static file' => ['/robots.txt', Route::STATIC_FILE, '', ''];
        yield 'stylesheet' => ['/resources/stylesheets/main.css', Route::STATIC_FILE, '', ''];
        yield 'missing script' => ['/nope.php', Route::NOT_FOUND, '', ''];
        yield 'missing path' => ['/nope', Route::NOT_FOUND, '', ''];
        yield 'router itself' => ['/router.php', Route::NOT_FOUND, '', ''];
        yield 'includes php' => ['/includes/common.php', Route::NOT_FOUND, '', ''];
        yield 'includes template' => ['/includes/templates/header.tpl', Route::NOT_FOUND, '', ''];
        yield 'includes dir' => ['/includes/', Route::NOT_FOUND, '', ''];
        yield 'nested php not served' => ['/includes/classes/FormLogin.php', Route::NOT_FOUND, '', ''];
        yield 'dot dot' => ['/json/../includes/config.php', Route::NOT_FOUND, '', ''];
        yield 'encoded dot dot' => ['/json/%2e%2e/includes/config.php', Route::NOT_FOUND, '', ''];
        yield 'json dir has no index' => ['/json/', Route::NOT_FOUND, '', ''];
    }

    #[DataProvider('uris')]
    public function testResolve(string $uri, string $kind, string $scriptName, string $pathInfo): void
    {
        $route = self::router()->resolve('GET', $uri);

        $this->assertSame($kind, $route->kind);
        $this->assertSame($scriptName, $route->scriptName);
        $this->assertSame($pathInfo, $route->pathInfo);
    }

    public function testLegacyScriptsAnswerAnyMethod(): void
    {
        foreach (['GET', 'POST', 'HEAD', 'PUT', 'DELETE'] as $method) {
            $this->assertSame(Route::LEGACY, self::router()->resolve($method, '/formHandler.php')->kind, $method);
        }
    }

    public function testNewRoutesComeFirst(): void
    {
        $router = self::router(static function (\FastRoute\RouteCollector $r): void {
            $r->addRoute('GET', '/events/{id:\d+}', 'show-event');
            $r->addRoute('POST', '/things', 'make-thing');
        });

        $route = $router->resolve('GET', '/events/42?x=1');
        $this->assertSame(Route::HANDLER, $route->kind);
        $this->assertSame('show-event', $route->handler);
        $this->assertSame(['id' => '42'], $route->vars);

        $this->assertSame(Route::HANDLER, $router->resolve('HEAD', '/events/42')->kind, 'HEAD uses GET routes');

        $route = $router->resolve('GET', '/things');
        $this->assertSame(Route::METHOD_NOT_ALLOWED, $route->kind);
        $this->assertSame(['POST'], $route->allowedMethods);
    }
}
