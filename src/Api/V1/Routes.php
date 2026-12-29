<?php

declare(strict_types=1);

namespace Lanlist\Api\V1;

use FastRoute\RouteCollector;
use Lanlist\Api\Idempotency;
use Lanlist\Api\Request;
use Lanlist\Api\Result;

/**
 * /api/v1/: the actions that were misc.php?action=..., json/*.php and api.php. A later /api/v2/ gets
 * its own routes and controllers; these keep working. Every route that changes data takes POST
 * (DELETE for deletes; an HTML form sends POST with _method=DELETE) and the CSRF token.
 * Each handler is fn(array $vars, Request $request): Result, run by Lanlist\Api\Kernel::handleRoute().
 */
final class Routes
{
    public static function register(RouteCollector $r): void
    {
        $id = '{id:[1-9][0-9]*}';
        $api = static fn (string $method): array => ['api' => [self::class, $method]];

        $r->addGroup('/api/v1', static function (RouteCollector $r) use ($id, $api): void {
            $r->addRoute('POST', '/events/' . $id . '/publish', $api('publishEvent'));
            $r->addRoute('POST', '/events/' . $id . '/clone', $api('cloneEvent'));
            $r->addRoute('POST', '/events/' . $id . '/tickets-not-released', $api('markTicketsNotReleased'));
            $r->addRoute('DELETE', '/events/' . $id, $api('deleteEvent'));

            $r->addRoute('POST', '/organizers/' . $id . '/last-checked', $api('markOrganizerLastChecked'));
            $r->addRoute('POST', '/organizers/' . $id . '/stale', $api('markOrganizerStale'));
            $r->addRoute('POST', '/organizers/' . $id . '/inactive', $api('markOrganizerInactive'));
            $r->addRoute('POST', '/organizers/' . $id . '/active', $api('markOrganizerActive'));
            $r->addRoute('POST', '/organizers/' . $id . '/banner', $api('uploadOrganizerBanner'));
            $r->addRoute('POST', '/organizers/' . $id . '/favicon-fetch', $api('enqueueOrganizerFaviconFetch'));
            $r->addRoute('DELETE', '/organizers/' . $id, $api('deleteOrganizer'));

            $r->addRoute('POST', '/async-jobs/' . $id . '/abandon', $api('abandonAsyncJob'));
            $r->addRoute('POST', '/email-outbox/' . $id . '/retry', $api('retryEmail'));

            $r->addRoute('POST', '/inline-edit', $api('inlineEdit'));
            $r->addRoute('GET', '/join-requests', $api('joinRequests'));

            // Content API (ContentController, docs/service-accounts.md): JSON, login or service account token.
            $r->addRoute('GET', '/me', $api('me'));
            $r->addRoute('GET', '/countries', $api('countries'));
            $r->addRoute('GET', '/events', $api('listEvents'));
            $r->addRoute('POST', '/events', $api('createEvent'));
            $r->addRoute('GET', '/events/' . $id, $api('showEvent'));
            $r->addRoute('PATCH', '/events/' . $id, $api('updateEvent'));
            $r->addRoute('GET', '/organizers', $api('listOrganizers'));
            $r->addRoute('POST', '/organizers', $api('createOrganizer'));
            $r->addRoute('GET', '/organizers/' . $id, $api('showOrganizer'));
            $r->addRoute('PATCH', '/organizers/' . $id, $api('updateOrganizer'));
            $r->addRoute('GET', '/venues', $api('listVenues'));
            $r->addRoute('POST', '/venues', $api('createVenue'));
            $r->addRoute('GET', '/venues/' . $id, $api('showVenue'));
            $r->addRoute('PATCH', '/venues/' . $id, $api('updateVenue'));

            // Imports: is it already listed (DuplicatesController), and verification evidence (VerificationsController).
            $r->addRoute('GET', '/events/duplicates', $api('eventDuplicates'));
            $r->addRoute('GET', '/organizers/duplicates', $api('organizerDuplicates'));
            $r->addRoute('GET', '/venues/duplicates', $api('venueDuplicates'));
            $r->addRoute('GET', '/events/' . $id . '/verifications', $api('listEventVerifications'));
            $r->addRoute('POST', '/events/' . $id . '/verifications', $api('createEventVerification'));
            $r->addRoute('GET', '/organizers/' . $id . '/verifications', $api('listOrganizerVerifications'));
            $r->addRoute('POST', '/organizers/' . $id . '/verifications', $api('createOrganizerVerification'));

            // The moderator control panel (ModeratorController): MODERATOR, and JOIN_REQUESTS for join requests.
            $r->addRoute('GET', '/moderation', $api('moderationSummary'));
            $r->addRoute('GET', '/moderation/events-with-issues', $api('moderationEventsWithIssues'));
            $r->addRoute('GET', '/moderation/silenced-ticket-warnings', $api('moderationSilencedTicketWarnings'));
            $r->addRoute('GET', '/moderation/unpublished-organizers', $api('moderationUnpublishedOrganizers'));
            $r->addRoute('GET', '/moderation/organizers-without-events', $api('moderationOrganizersWithoutEvents'));
            $r->addRoute('GET', '/moderation/queue/next', $api('moderationQueueNext'));
            $r->addRoute('GET', '/moderation/impact', $api('moderationImpact'));
            $r->addRoute('GET', '/moderation/join-requests', $api('moderationJoinRequests'));
            $r->addRoute('POST', '/moderation/join-requests/' . $id . '/approve', $api('approveJoinRequest'));
            $r->addRoute('POST', '/moderation/join-requests/' . $id . '/deny', $api('denyJoinRequest'));

            // Moderator comments on events and organizers, and the inbox (ModeratorCommentsController): MODERATOR.
            $r->addRoute('GET', '/events/' . $id . '/comments', $api('listEventComments'));
            $r->addRoute('POST', '/events/' . $id . '/comments', $api('createEventComment'));
            $r->addRoute('GET', '/organizers/' . $id . '/comments', $api('listOrganizerComments'));
            $r->addRoute('POST', '/organizers/' . $id . '/comments', $api('createOrganizerComment'));
            $r->addRoute('GET', '/moderation/inbox', $api('moderationInbox'));
            $r->addRoute('POST', '/moderation/inbox/read', $api('moderationInboxRead'));

            // Organizer contacts (OrganizerContactsController): ADD_ORGANIZER_CONTACTS adds; MODERATOR approves.
            $r->addRoute('GET', '/organizers/' . $id . '/contacts', $api('listOrganizerContacts'));
            $r->addRoute('POST', '/organizers/' . $id . '/contacts', $api('createOrganizerContact'));
            $r->addRoute('GET', '/moderation/contacts', $api('moderationContacts'));
            $r->addRoute('POST', '/moderation/contacts/' . $id . '/approve', $api('approveOrganizerContact'));
            $r->addRoute('POST', '/moderation/contacts/' . $id . '/reject', $api('rejectOrganizerContact'));

            // LPPS v2.2 export for peer aggregators (LppsController, docs/lpps-syndication.md): LPPS_EXPORT.
            $r->addRoute('GET', '/lpps.json', $api('lppsExport'));
            $r->addRoute('GET', '/organizers/' . $id . '/lpps.json', $api('lppsOrganizerExport'));

            // This API described as OpenAPI 3.1 (OpenApi.php; a copy is docs/openapi.json). Public.
            $r->addRoute('GET', '/openapi.json', $api('openApi'));

            $r->addRoute('GET', '/events.{format:' . implode('|', FeedsController::EVENT_FORMATS) . '}', $api('eventsFeed'));
            $r->addRoute('GET', '/logs.{format:' . implode('|', FeedsController::LOG_FORMATS) . '}', $api('logs'));
        });
    }

    /** @param array<string, string> $vars */
    public static function publishEvent(array $vars, Request $request): Result
    {
        $published = $request->param('published');

        return (new EventsController())->publish((int) $vars['id'], $published === null || $published === '' ? null : !empty($published));
    }

    /** @param array<string, string> $vars */
    public static function cloneEvent(array $vars, Request $request): Result
    {
        return (new EventsController())->clone((int) $vars['id']);
    }

    /** @param array<string, string> $vars */
    public static function deleteEvent(array $vars, Request $request): Result
    {
        return (new EventsController())->delete((int) $vars['id']);
    }

    /** @param array<string, string> $vars */
    public static function markTicketsNotReleased(array $vars, Request $request): Result
    {
        return (new EventsController())->markTicketsNotReleased((int) $vars['id'], $request->param('return') === 'event');
    }

    /** @param array<string, string> $vars */
    public static function markOrganizerLastChecked(array $vars, Request $request): Result
    {
        return (new OrganizersController())->markLastChecked((int) $vars['id'], (string) $request->param('return'));
    }

    /** @param array<string, string> $vars */
    public static function markOrganizerStale(array $vars, Request $request): Result
    {
        return (new OrganizersController())->markStale((int) $vars['id'], (string) ($request->param('return') ?? 'random'));
    }

    /** @param array<string, string> $vars */
    public static function markOrganizerInactive(array $vars, Request $request): Result
    {
        return (new OrganizersController())->markInactive((int) $vars['id']);
    }

    /** @param array<string, string> $vars */
    public static function markOrganizerActive(array $vars, Request $request): Result
    {
        return (new OrganizersController())->markActive((int) $vars['id']);
    }

    /** @param array<string, string> $vars */
    public static function uploadOrganizerBanner(array $vars, Request $request): Result
    {
        return (new OrganizersController())->uploadBanner((int) $vars['id']);
    }

    /** @param array<string, string> $vars */
    public static function enqueueOrganizerFaviconFetch(array $vars, Request $request): Result
    {
        return (new OrganizersController())->enqueueFaviconFetch((int) $vars['id']);
    }

    /** @param array<string, string> $vars */
    public static function deleteOrganizer(array $vars, Request $request): Result
    {
        return (new OrganizersController())->delete((int) $vars['id']);
    }

    /** @param array<string, string> $vars */
    public static function abandonAsyncJob(array $vars, Request $request): Result
    {
        return (new SchedulerController())->abandonAsyncJob((int) $vars['id']);
    }

    /** @param array<string, string> $vars */
    public static function retryEmail(array $vars, Request $request): Result
    {
        return (new SchedulerController())->retryEmail((int) $vars['id']);
    }

    /** @param array<string, string> $vars */
    public static function inlineEdit(array $vars, Request $request): Result
    {
        return (new ModerationController())->inlineEdit($request->rawBody());
    }

    /** @param array<string, string> $vars */
    public static function joinRequests(array $vars, Request $request): Result
    {
        return (new ModerationController())->joinRequests();
    }

    /** @param array<string, string> $vars */
    public static function lppsExport(array $vars, Request $request): Result
    {
        return (new LppsController())->export(null, !empty($_GET['includePast']), !empty($_GET['includeCancelled']));
    }

    /** @param array<string, string> $vars */
    public static function lppsOrganizerExport(array $vars, Request $request): Result
    {
        return (new LppsController())->export((int) $vars['id'], !empty($_GET['includePast']), !empty($_GET['includeCancelled']));
    }

    /** @param array<string, string> $vars */
    public static function eventsFeed(array $vars, Request $request): Result
    {
        return (new FeedsController())->events($vars['format'], !empty($_GET['includePast']));
    }

    /** @param array<string, string> $vars */
    public static function logs(array $vars, Request $request): Result
    {
        return (new FeedsController())->logs($vars['format']);
    }

    /** @param array<string, string> $vars */
    public static function me(array $vars, Request $request): Result
    {
        return (new ContentController())->me();
    }

    /** @param array<string, string> $vars */
    public static function countries(array $vars, Request $request): Result
    {
        return (new ContentController())->countries();
    }

    /** @param array<string, string> $vars */
    public static function listEvents(array $vars, Request $request): Result
    {
        return (new ContentController())->listEvents($_GET);
    }

    /** @param array<string, string> $vars */
    public static function createEvent(array $vars, Request $request): Result
    {
        return Idempotency::run($request, static fn (): Result => (new ContentController())->createEvent($request));
    }

    /** @param array<string, string> $vars */
    public static function showEvent(array $vars, Request $request): Result
    {
        return (new ContentController())->showEvent((int) $vars['id']);
    }

    /** @param array<string, string> $vars */
    public static function updateEvent(array $vars, Request $request): Result
    {
        return (new ContentController())->updateEvent((int) $vars['id'], $request);
    }

    /** @param array<string, string> $vars */
    public static function listOrganizers(array $vars, Request $request): Result
    {
        return (new ContentController())->listOrganizers($_GET);
    }

    /** @param array<string, string> $vars */
    public static function createOrganizer(array $vars, Request $request): Result
    {
        return Idempotency::run($request, static fn (): Result => (new ContentController())->createOrganizer($request));
    }

    /** @param array<string, string> $vars */
    public static function showOrganizer(array $vars, Request $request): Result
    {
        return (new ContentController())->showOrganizer((int) $vars['id']);
    }

    /** @param array<string, string> $vars */
    public static function updateOrganizer(array $vars, Request $request): Result
    {
        return (new ContentController())->updateOrganizer((int) $vars['id'], $request);
    }

    /** @param array<string, string> $vars */
    public static function listVenues(array $vars, Request $request): Result
    {
        return (new ContentController())->listVenues($_GET);
    }

    /** @param array<string, string> $vars */
    public static function createVenue(array $vars, Request $request): Result
    {
        return Idempotency::run($request, static fn (): Result => (new ContentController())->createVenue($request));
    }

    /** @param array<string, string> $vars */
    public static function showVenue(array $vars, Request $request): Result
    {
        return (new ContentController())->showVenue((int) $vars['id']);
    }

    /** @param array<string, string> $vars */
    public static function updateVenue(array $vars, Request $request): Result
    {
        return (new ContentController())->updateVenue((int) $vars['id'], $request);
    }

    /** @param array<string, string> $vars */
    public static function moderationSummary(array $vars, Request $request): Result
    {
        return (new ModeratorController())->summary();
    }

    /** @param array<string, string> $vars */
    public static function moderationEventsWithIssues(array $vars, Request $request): Result
    {
        return (new ModeratorController())->eventsWithIssues();
    }

    /** @param array<string, string> $vars */
    public static function moderationSilencedTicketWarnings(array $vars, Request $request): Result
    {
        return (new ModeratorController())->silencedTicketWarnings();
    }

    /** @param array<string, string> $vars */
    public static function moderationUnpublishedOrganizers(array $vars, Request $request): Result
    {
        return (new ModeratorController())->unpublishedOrganizers();
    }

    /** @param array<string, string> $vars */
    public static function moderationOrganizersWithoutEvents(array $vars, Request $request): Result
    {
        return (new ModeratorController())->organizersWithoutEvents();
    }

    /** @param array<string, string> $vars */
    public static function moderationQueueNext(array $vars, Request $request): Result
    {
        return (new ModeratorController())->queueNext();
    }

    /** @param array<string, string> $vars */
    public static function moderationImpact(array $vars, Request $request): Result
    {
        return (new ModeratorController())->impact();
    }

    /** @param array<string, string> $vars */
    public static function moderationJoinRequests(array $vars, Request $request): Result
    {
        return (new ModeratorController())->joinRequests();
    }

    /** @param array<string, string> $vars */
    public static function approveJoinRequest(array $vars, Request $request): Result
    {
        return (new ModeratorController())->approveJoinRequest((int) $vars['id']);
    }

    /** @param array<string, string> $vars */
    public static function denyJoinRequest(array $vars, Request $request): Result
    {
        return (new ModeratorController())->denyJoinRequest((int) $vars['id']);
    }

    /** @param array<string, string> $vars */
    public static function openApi(array $vars, Request $request): Result
    {
        return Result::raw(OpenApi::json(), ['Content-Type' => 'application/json', 'Access-Control-Allow-Origin' => '*']);
    }

    /** @param array<string, string> $vars */
    public static function eventDuplicates(array $vars, Request $request): Result
    {
        return (new DuplicatesController())->events($_GET);
    }

    /** @param array<string, string> $vars */
    public static function organizerDuplicates(array $vars, Request $request): Result
    {
        return (new DuplicatesController())->organizers($_GET);
    }

    /** @param array<string, string> $vars */
    public static function venueDuplicates(array $vars, Request $request): Result
    {
        return (new DuplicatesController())->venues($_GET);
    }

    /** @param array<string, string> $vars */
    public static function listEventVerifications(array $vars, Request $request): Result
    {
        return (new VerificationsController())->list('event', (int) $vars['id']);
    }

    /** @param array<string, string> $vars */
    public static function createEventVerification(array $vars, Request $request): Result
    {
        return Idempotency::run($request, static fn (): Result => (new VerificationsController())->create('event', (int) $vars['id'], $request));
    }

    /** @param array<string, string> $vars */
    public static function listOrganizerVerifications(array $vars, Request $request): Result
    {
        return (new VerificationsController())->list('organizer', (int) $vars['id']);
    }

    /** @param array<string, string> $vars */
    public static function createOrganizerVerification(array $vars, Request $request): Result
    {
        return Idempotency::run($request, static fn (): Result => (new VerificationsController())->create('organizer', (int) $vars['id'], $request));
    }

    /** @param array<string, string> $vars */
    public static function listEventComments(array $vars, Request $request): Result
    {
        return (new ModeratorCommentsController())->list('event', (int) $vars['id'], $_GET);
    }

    /** @param array<string, string> $vars */
    public static function createEventComment(array $vars, Request $request): Result
    {
        return Idempotency::run($request, static fn (): Result => (new ModeratorCommentsController())->create('event', (int) $vars['id'], $request));
    }

    /** @param array<string, string> $vars */
    public static function listOrganizerComments(array $vars, Request $request): Result
    {
        return (new ModeratorCommentsController())->list('organizer', (int) $vars['id'], $_GET);
    }

    /** @param array<string, string> $vars */
    public static function createOrganizerComment(array $vars, Request $request): Result
    {
        return Idempotency::run($request, static fn (): Result => (new ModeratorCommentsController())->create('organizer', (int) $vars['id'], $request));
    }

    /** @param array<string, string> $vars */
    public static function moderationInbox(array $vars, Request $request): Result
    {
        return (new ModeratorCommentsController())->inbox($_GET);
    }

    /** @param array<string, string> $vars */
    public static function moderationInboxRead(array $vars, Request $request): Result
    {
        return (new ModeratorCommentsController())->markRead($request);
    }

    /** @param array<string, string> $vars */
    public static function listOrganizerContacts(array $vars, Request $request): Result
    {
        return (new OrganizerContactsController())->list((int) $vars['id']);
    }

    /** @param array<string, string> $vars */
    public static function createOrganizerContact(array $vars, Request $request): Result
    {
        return Idempotency::run($request, static fn (): Result => (new OrganizerContactsController())->create((int) $vars['id'], $request));
    }

    /** @param array<string, string> $vars */
    public static function moderationContacts(array $vars, Request $request): Result
    {
        return (new OrganizerContactsController())->queue($_GET);
    }

    /** @param array<string, string> $vars */
    public static function approveOrganizerContact(array $vars, Request $request): Result
    {
        return (new OrganizerContactsController())->review((int) $vars['id'], true, $request);
    }

    /** @param array<string, string> $vars */
    public static function rejectOrganizerContact(array $vars, Request $request): Result
    {
        return (new OrganizerContactsController())->review((int) $vars['id'], false, $request);
    }
}
