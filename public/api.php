<?php

/*
 * Legacy shim: api.php?function=events|logs&format=... serves the same output as /api/v1/events.{format}
 * and /api/v1/logs.{format} (Lanlist\Api\V1\FeedsController). Not redirected: feed readers keep this URL.
 */

require_once 'includes/common.php';

use Lanlist\Api\Kernel;
use Lanlist\Api\V1\FeedsController;

/** A bad request (missing or unknown arguments, often a scanner): 400 in plain text, not an error alert. */
function lanlistApiBadRequest(string $message): never
{
    http_response_code(400);
    header('Content-Type: text/plain; charset=utf-8');
    echo $message . "\n";
    exit;
}

$function = $_REQUEST['function'] ?? null;
if (!is_string($function) || $function === '') {
    lanlistApiBadRequest('The request argument "function" is required.');
}

$format = $_REQUEST['format'] ?? null;
if (!is_string($format) || trim($format) === '') {
    lanlistApiBadRequest('Format is required.');
}

$format = strtolower(trim($format));

switch ($function) {
    case 'logs':
        Kernel::run(static fn () => (new FeedsController())->logs($format), Kernel::HTML, false);
        break;
    case 'events':
        if (!in_array($format, FeedsController::EVENT_FORMATS, true)) {
            lanlistApiBadRequest('Format not supported.');
        }

        Kernel::run(static fn () => (new FeedsController())->events($format, !empty($_REQUEST['includePast'])), Kernel::HTML, false);
        break;
    default:
        lanlistApiBadRequest('Function not supported.');
}
