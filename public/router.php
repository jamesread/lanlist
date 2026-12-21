<?php

/*
 * Front controller: every request that is not a static file comes here (see docs/routing.md).
 * Legacy scripts are required at file scope on purpose: they use globals ($db, $tpl) from common.php.
 */

declare(strict_types=1);

require_once __DIR__ . '/../vendor/autoload.php';

// Pages print friendly links only when they can be served, i.e. when this router runs (see Lanlist\Routing\Urls).
define('LANLIST_ROUTED', true);

$lanlistRoute = (new \Lanlist\Routing\Router(__DIR__))->resolve(
    \Lanlist\Routing\Router::effectiveMethod(
        (string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'),
        (string) ($_SERVER['REQUEST_URI'] ?? '/'),
        $_POST
    ),
    (string) ($_SERVER['REQUEST_URI'] ?? '/')
);

switch ($lanlistRoute->kind) {
    case \Lanlist\Routing\Route::STATIC_FILE:
        // Only reached under `php -S`, which then serves the file itself.
        return false;
    case \Lanlist\Routing\Route::LEGACY:
        $lanlistRoute->enterLegacyScript();
        require $lanlistRoute->script;
        break;
    case \Lanlist\Routing\Route::API:
        // The app is loaded here, at file scope, so its globals ($db, $tpl) stay globals.
        chdir(__DIR__);
        require_once __DIR__ . '/includes/common.php';
        \Lanlist\Api\Kernel::handleRoute($lanlistRoute->handler, $lanlistRoute->vars);
        break;
    case \Lanlist\Routing\Route::HANDLER:
        ($lanlistRoute->handler)($lanlistRoute->vars);
        break;
    case \Lanlist\Routing\Route::METHOD_NOT_ALLOWED:
        http_response_code(405);
        header('Allow: ' . implode(', ', $lanlistRoute->allowedMethods));
        header('Content-Type: text/plain; charset=utf-8');
        echo "Method not allowed.\n";
        break;
    default:
        http_response_code(404);
        header('Content-Type: text/plain; charset=utf-8');
        echo "Not found.\n";
}
