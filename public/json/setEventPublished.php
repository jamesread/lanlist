<?php

/* Legacy shim for POST /api/v1/events/{id}/publish (Lanlist\Api\V1\EventsController::publish). */

declare(strict_types=1);

set_include_path(get_include_path() . PATH_SEPARATOR . '../');

require_once 'includes/common.php';

use Lanlist\Api\ApiException;
use Lanlist\Api\Auth;
use Lanlist\Api\Kernel;
use Lanlist\Api\V1\EventsController;

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    outputJson(['ok' => false, 'error' => 'POST required.']);
    exit;
}

Kernel::run(static function () {
    Auth::requirePriv('TOGGLE_EVENT_PUBLISHED');

    try {
        $payload = json_decode((string) file_get_contents('php://input'), true, flags: JSON_THROW_ON_ERROR);
    } catch (JsonException $e) {
        throw ApiException::badRequest('Invalid JSON.');
    }

    $eventId = is_array($payload) && isset($payload['id']) ? (int) $payload['id'] : (int) ($_GET['id'] ?? 0);
    if ($eventId <= 0 || !is_array($payload) || !array_key_exists('published', $payload)) {
        throw ApiException::badRequest('Event id and published are required.');
    }

    return (new EventsController())->publish($eventId, !empty($payload['published']));
}, Kernel::JSON, true);
