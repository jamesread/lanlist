<?php

/*
 * Legacy shim: misc.php with action=X runs the same action as its /api/v1/ route (Lanlist\Api\V1\Routes).
 * Old links, bookmarks and email links still work by GET, and each use is logged
 * (LEGACY_MISC_ACTION), so this file can go once the logs show no more traffic.
 * A POST (the site's own forms, until nginx sends requests to the router) needs the CSRF token.
 */

require_once 'includes/common.php';

use Lanlist\Api\Kernel;
use Lanlist\Api\V1\EventsController;
use Lanlist\Api\V1\OrganizersController;
use Lanlist\Api\V1\SchedulerController;
use libAllure\Logger;
use libAllure\Session;

if (!isset($_REQUEST['action'])) {
    throw new InvalidArgumentException('action is required.');
}

$action = (string) $_REQUEST['action'];

$actions = [
    'toggleEvent' => static fn () => (new EventsController())->publish(
        fromRequestRequireInt('id'),
        isset($_REQUEST['published']) && $_REQUEST['published'] !== '' ? !empty($_REQUEST['published']) : null
    ),
    'cloneEvent' => static fn () => (new EventsController())->clone(fromRequestRequireInt('id')),
    'deleteEvent' => static fn () => (new EventsController())->delete(fromRequestRequireInt('id')),
    'markTicketsNotReleased' => static fn () => (new EventsController())->markTicketsNotReleased(
        fromRequestRequireInt('id'),
        isset($_REQUEST['return']) && $_REQUEST['return'] === 'event'
    ),
    'deleteOrganizer' => static fn () => (new OrganizersController())->delete(fromRequestRequireInt('id')),
    'updateOrganizerLastChecked' => static fn () => (new OrganizersController())->markLastChecked(
        fromRequestRequireInt('id'),
        (string) ($_REQUEST['return'] ?? '')
    ),
    'markOrganizerStale' => static fn () => (new OrganizersController())->markStale(
        fromRequestRequireInt('id'),
        (string) ($_REQUEST['return'] ?? 'random')
    ),
    'markOrganizerInactive' => static fn () => (new OrganizersController())->markInactive(fromRequestRequireInt('id')),
    'markOrganizerActive' => static fn () => (new OrganizersController())->markActive(fromRequestRequireInt('id')),
    'uploadOrganizerBanner' => static fn () => (new OrganizersController())->uploadBanner(fromRequestRequireInt('id')),
    'enqueueOrganizerFaviconFetch' => static fn () => (new OrganizersController())->enqueueFaviconFetch(
        fromRequestRequireInt(isset($_REQUEST['organizerId']) ? 'organizerId' : 'id')
    ),
    'retryEmailOutbox' => static fn () => (new SchedulerController())->retryEmail(fromRequestRequireInt('id')),
    'abandonAsyncJob' => static fn () => (new SchedulerController())->abandonAsyncJob(fromRequestRequireInt('id')),
];

if (!isset($actions[$action])) {
    throw new InvalidArgumentException('action not handled.');
}

$method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));

Logger::messageNormal(
    'Legacy misc.php?action=' . $action . ' (' . $method . ') used by '
    . (Session::isLoggedIn() ? Session::getUser()->getUsername() : 'a guest'),
    'LEGACY_MISC_ACTION'
);

Kernel::run($actions[$action], Kernel::HTML, $method === 'POST');
