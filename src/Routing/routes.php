<?php

declare(strict_types=1);

use FastRoute\RouteCollector;

/*
 * New routes. A handler is a callable taking (array $vars). Legacy *.php URLs need no entry:
 * the router serves them from their files (see Lanlist\Routing\Router).
 */
return static function (RouteCollector $r): void {
};
