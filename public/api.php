<?php

/*
 * Legacy shim: api.php?function=events|logs&format=... serves the same output as /api/v1/events.{format}
 * and /api/v1/logs.{format} (Lanlist\Api\V1\FeedsController). Not redirected: feed readers keep this URL.
 */

require_once 'includes/common.php';

use Lanlist\Api\Kernel;
use Lanlist\Api\V1\FeedsController;
use libAllure\Sanitizer;

$sanitizer = new Sanitizer();

if (!isset($_REQUEST['function'])) {
    throw new Exception('The request argument "function" is required.');
}

$function = $sanitizer->filterIdentifier('function');

if (!isset($_REQUEST['format'])) {
    throw new Exception('Format is required.');
}

$format = strtolower(trim((string) $_REQUEST['format']));

switch ($function) {
    case 'logs':
        Kernel::run(static fn () => (new FeedsController())->logs($format), Kernel::HTML, false);
        break;
    case 'events':
        if (!in_array($format, FeedsController::EVENT_FORMATS, true)) {
            throw new Exception('Format not supported.');
        }

        Kernel::run(static fn () => (new FeedsController())->events($format, !empty($_REQUEST['includePast'])), Kernel::HTML, false);
        break;
    default:
        throw new Exception('Func not supported: ' . $function);
}
