<?php

declare(strict_types=1);

namespace Lanlist\Api\V1;

use FastRoute\RouteCollector;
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
    public static function eventsFeed(array $vars, Request $request): Result
    {
        return (new FeedsController())->events($vars['format'], !empty($_GET['includePast']));
    }

    /** @param array<string, string> $vars */
    public static function logs(array $vars, Request $request): Result
    {
        return (new FeedsController())->logs($vars['format']);
    }
}
