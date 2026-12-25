<?php

/*
 * Legacy shim: misc.php with action=X runs the same action as its /api/v1/ route (Lanlist\Api\V1\Routes).
 * Each use is logged (LEGACY_MISC_ACTION), so this file can go once the logs show no more traffic.
 * Only a POST with the CSRF token runs the action. A GET (old links, bookmarks, the newsletter
 * email) shows a page with a button that makes that POST, so a link on another site cannot act
 * for a logged-in user.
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

if ($method !== 'POST') {
    if (!Session::isLoggedIn()) {
        redirect(url('login'), 'You need to login to access this part of the site.');
    }

    lanlistMiscConfirmPage($action);
}

Kernel::run($actions[$action], Kernel::HTML, true);

/** The GET answer: the same URL, as a POST button. */
function lanlistMiscConfirmPage(string $action): never
{
    $labels = [
        'toggleEvent' => 'Change whether this event is published',
        'cloneEvent' => 'Clone this event',
        'deleteEvent' => 'Delete this event',
        'markTicketsNotReleased' => 'Mark tickets as not yet released',
        'deleteOrganizer' => 'Delete this organizer',
        'updateOrganizerLastChecked' => 'Mark this organizer as checked',
        'markOrganizerStale' => 'Mark this organizer as stale',
        'markOrganizerInactive' => 'Mark this organizer as inactive',
        'markOrganizerActive' => 'Mark this organizer as active',
        'uploadOrganizerBanner' => 'Upload a banner',
        'enqueueOrganizerFaviconFetch' => 'Fetch this organizer\'s favicon',
        'retryEmailOutbox' => 'Retry this email',
        'abandonAsyncJob' => 'Abandon this job',
    ];

    if (!defined('TITLE')) {
        define('TITLE', 'Confirm');
    }

    global $tpl, $db;
    require_once __DIR__ . '/includes/widgets/header.php';

    $self = 'misc.php?' . http_build_query(array_map('strval', array_filter($_GET, 'is_scalar')));
    echo '<div class = "box"><h2>Confirm</h2>';
    echo '<p>To go ahead, press the button.</p>';
    echo '<p>' . lanlistActionButton($self, $labels[$action] ?? $action) . '</p>';
    echo '</div>';

    require_once __DIR__ . '/includes/widgets/footer.php';
    exit;
}
