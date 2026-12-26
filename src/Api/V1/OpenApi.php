<?php

declare(strict_types=1);

namespace Lanlist\Api\V1;

/**
 * The /api/v1/ API as an OpenAPI 3.1 document: served at GET /api/v1/openapi.json, with a copy in
 * docs/openapi.json (regenerate it with `make openapi`). OpenApiSpecTest fails when a route in
 * Routes.php is missing here, or the copy is out of date.
 *
 * Each operation that needs a permission names it in `x-lanlist-permission` (a key from
 * GET /me's permissions), so a client such as an MCP server can tell which tools an account may use.
 */
final class OpenApi
{
    private const NULLABLE_STRING = ['type' => ['string', 'null']];
    private const NULLABLE_INT = ['type' => ['integer', 'null']];
    private const NULLABLE_NUMBER = ['type' => ['number', 'null']];

    public static function json(): string
    {
        return json_encode(self::spec(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n";
    }

    /** @return array<string, mixed> */
    public static function spec(): array
    {
        $paths = [];
        foreach (self::operations() as [$method, $path, $operation]) {
            $paths[$path][strtolower($method)] = $operation;
        }

        return [
            'openapi' => '3.1.0',
            'info' => [
                'title' => 'lanlist.info API',
                'version' => '1.0.0',
                'description' => implode("\n\n", [
                    'The JSON API of lanlist.info, a list of LAN parties. Made for service accounts (programs such as LLM agents, using a token) and used by the site\'s own pages (using the session cookie).',
                    'Success responses have `"ok": true`. Failures have `"ok": false` and an `error` message, with the HTTP status: 401 not logged in or a bad token, 403 lacking the permission named in `error`, 404 no such item (or one this account may not see), 409 a conflict, 422 invalid fields (listed in `fields`).',
                    'Dates and times are UTC. Send `YYYY-MM-DD HH:MM` (or `YYYY-MM-DD` for midnight); responses use `YYYY-MM-DD HH:MM:SS`.',
                    'Request bodies are JSON (`Content-Type: application/json`); the older action routes also take form fields. Unknown fields in a create or edit body are refused with 422.',
                    'An operation\'s `x-lanlist-permission` names the permission it needs, as listed by `GET /me`. Operations without one need only a login, unless their security is empty (public). Some operations check more than one permission, or membership of an organizer; their descriptions say so.',
                    'See docs/service-accounts.md in the repository for service accounts and tokens.',
                ]),
            ],
            'servers' => [['url' => 'https://lanlist.info/api/v1']],
            'security' => self::LOGIN,
            'tags' => [
                ['name' => 'account', 'description' => 'Who is calling'],
                ['name' => 'events', 'description' => 'LAN party events'],
                ['name' => 'organizers', 'description' => 'Groups that run events'],
                ['name' => 'venues', 'description' => 'Places events are held'],
                ['name' => 'moderation', 'description' => 'The moderator control panel, the organizer queue and join requests'],
                ['name' => 'scheduler', 'description' => 'Background jobs and the email outbox'],
                ['name' => 'feeds', 'description' => 'Event feeds and exports'],
                ['name' => 'meta', 'description' => 'This document'],
            ],
            'paths' => $paths,
            'components' => [
                'securitySchemes' => [
                    'bearerAuth' => [
                        'type' => 'http',
                        'scheme' => 'bearer',
                        'description' => 'A service account token, `lanlist_svc_...`. Issued by an admin at /service-accounts. Token requests need no CSRF token and always get JSON.',
                    ],
                    'sessionCookie' => [
                        'type' => 'apiKey',
                        'in' => 'cookie',
                        'name' => 'lanlistUser',
                        'description' => 'The website\'s login session.',
                    ],
                    'csrfToken' => [
                        'type' => 'apiKey',
                        'in' => 'header',
                        'name' => 'X-CSRF-Token',
                        'description' => 'With the session cookie, every request that is not GET needs the page\'s CSRF token (`<meta name="csrf-token">`). Not used with a bearer token.',
                    ],
                ],
                'responses' => self::responses(),
                'schemas' => self::schemas(),
            ],
        ];
    }

    private const LOGIN = [['bearerAuth' => []], ['sessionCookie' => []]];
    private const WRITE = [['bearerAuth' => []], ['sessionCookie' => [], 'csrfToken' => []]];

    /** @return list<array{0: string, 1: string, 2: array<string, mixed>}> */
    private static function operations(): array
    {
        $id = static fn (string $what): array => ['name' => 'id', 'in' => 'path', 'required' => true, 'description' => 'The ' . $what . '\'s id', 'schema' => ['type' => 'integer', 'minimum' => 1]];
        $paging = [
            self::query('limit', ['type' => 'integer', 'minimum' => 1, 'maximum' => 100, 'default' => 50], 'Items per page'),
            self::query('offset', ['type' => 'integer', 'minimum' => 0, 'default' => 0], 'Items to skip; use the previous page\'s nextOffset'),
        ];
        $includeUnpublished = self::query('includeUnpublished', ['type' => 'boolean', 'default' => false], 'Include unpublished items. Only for moderators; ignored otherwise.');

        return [
            // Account
            ['GET', '/me', self::op('getMe', 'account', 'Who am I', 'The calling account: id, username, account type, how it authenticated, its permissions and its own organizer.', responses: ['200' => self::ok('Me')])],
            ['GET', '/countries', self::op('listCountries', 'account', 'Country names', 'The country names venues use. A venue\'s country must be one of these.', responses: ['200' => self::ok(self::object(['ok' => ['const' => true], 'countries' => ['type' => 'array', 'items' => ['type' => 'string']]]))])],

            // Events
            ['GET', '/events', self::op('listEvents', 'events', 'List events', 'Events ending on or after `from`, ordered by start date. Shows published events, plus unpublished ones for moderators (with includeUnpublished) and the account\'s own organizer\'s.', parameters: [
                self::query('from', ['type' => 'string', 'default' => 'today'], 'Events ending on or after this date'),
                self::query('to', ['type' => 'string'], 'Events starting on or before this date'),
                self::query('q', ['type' => 'string', 'maxLength' => 128], 'Title contains'),
                self::query('organizer', ['type' => 'integer'], 'Organizer id'),
                self::query('venue', ['type' => 'integer'], 'Venue id'),
                self::query('country', ['type' => 'string'], 'Venue country, as /countries lists them'),
                $includeUnpublished,
                ...$paging,
            ], responses: ['200' => self::ok(self::pageOf('Event')), '422' => self::ref('Invalid')])],
            ['POST', '/events', self::op('createEvent', 'events', 'Create an event', 'Follows the website\'s rules. With CREATE_EVENTS the event goes to the organizer given (published only if one is given); otherwise to the account\'s own organizer (published if that organizer is), or to none, unpublished, with the venue dropped.', body: 'EventCreate', responses: ['201' => self::ok(self::wrap('event', 'Event'), 'Created'), '422' => self::ref('Invalid')], write: true)],
            ['GET', '/events/{id}', self::op('getEvent', 'events', 'Get an event', parameters: [$id('event')], responses: ['200' => self::ok(self::wrap('event', 'Event')), '404' => self::ref('NotFound')])],
            ['PATCH', '/events/{id}', self::op('updateEvent', 'events', 'Edit an event', 'Changes only the fields sent; send null to clear one. Needs MODERATE_EVENTS, or membership of the event\'s organizer. Changing the organizer needs MODERATE_EVENTS. The edit is audit-logged with every changed field, and the organizer\'s members are emailed.', parameters: [$id('event')], body: 'EventPatch', responses: ['200' => self::ok(self::wrap('event', 'Event')), '403' => self::ref('Forbidden'), '404' => self::ref('NotFound'), '422' => self::ref('Invalid')], write: true)],
            ['DELETE', '/events/{id}', self::op('deleteEvent', 'events', 'Delete an event', 'Needs EVENT_DELETE, or membership of the event\'s organizer.', parameters: [$id('event')], responses: ['200' => self::ok('ActionResult'), '403' => self::ref('Forbidden')], write: true)],
            ['POST', '/events/{id}/publish', self::op('publishEvent', 'events', 'Publish or unpublish an event', 'Refused (409) when the event can\'t be published yet, with the reason in `error`.', parameters: [$id('event')], body: self::object(['published' => ['type' => 'boolean', 'description' => 'true to publish, false to unpublish; leave out to toggle']]), responses: ['200' => self::ok(self::object(['ok' => ['const' => true], 'published' => ['type' => 'boolean'], 'message' => ['type' => 'string'], 'doneText' => ['type' => 'string']])), '409' => self::ref('Conflict')], permission: 'TOGGLE_EVENT_PUBLISHED', write: true)],
            ['POST', '/events/{id}/clone', self::op('cloneEvent', 'events', 'Clone an event', 'Copies the event (dates set to now, title suffixed " (cloned)") and its tickets. Needs EVENT_CLONE, or membership of the event\'s organizer.', parameters: [$id('event')], responses: ['200' => self::ok(self::object(['ok' => ['const' => true], 'id' => ['type' => 'integer', 'description' => 'The new event'], 'message' => ['type' => 'string']])), '403' => self::ref('Forbidden')], write: true)],
            ['POST', '/events/{id}/tickets-not-released', self::op('markTicketsNotReleased', 'moderation', 'Silence the "no tickets" warning', 'Hides the event\'s "No tickets defined" issue until its next milestone (60, 45, 30, 15 and 0 days before it starts). 409 when no milestone is left.', parameters: [$id('event')], responses: ['200' => self::ok(self::object(['ok' => ['const' => true], 'until' => ['$ref' => '#/components/schemas/DateTime'], 'message' => ['type' => 'string'], 'doneText' => ['type' => 'string']])), '409' => self::ref('Conflict')], permission: 'MODERATOR', write: true)],

            // Organizers
            ['GET', '/organizers', self::op('listOrganizers', 'organizers', 'List organizers', 'Ordered by title. Shows published organizers, plus unpublished ones for moderators (with includeUnpublished) and the account\'s own.', parameters: [self::query('q', ['type' => 'string', 'maxLength' => 64], 'Title contains'), $includeUnpublished, ...$paging], responses: ['200' => self::ok(self::pageOf('Organizer')), '422' => self::ref('Invalid')])],
            ['POST', '/organizers', self::op('createOrganizer', 'organizers', 'Create an organizer', 'With CREATE_ORGANIZERS it is published. Without it, it is unpublished and becomes the account\'s own organizer; 409 if the account already has one.', body: 'OrganizerCreate', responses: ['201' => self::ok(self::wrap('organizer', 'Organizer'), 'Created'), '409' => self::ref('Conflict'), '422' => self::ref('Invalid')], write: true)],
            ['GET', '/organizers/{id}', self::op('getOrganizer', 'organizers', 'Get an organizer', parameters: [$id('organizer')], responses: ['200' => self::ok(self::wrap('organizer', 'Organizer')), '404' => self::ref('NotFound')])],
            ['PATCH', '/organizers/{id}', self::op('updateOrganizer', 'organizers', 'Edit an organizer', 'Changes only the fields sent. Needs EDIT_ORGANIZER or MODERATOR, or membership of the organizer. `published` needs PUBLISH_ORGANIZERS, `assumedStale` MODERATOR, `lppsAdminDisabled` LPPS admin rights. An edit without PUBLISH_ORGANIZERS unpublishes the organizer until a moderator approves it again (the response then has a `note`).', parameters: [$id('organizer')], body: 'OrganizerPatch', responses: ['200' => self::ok(self::object(['ok' => ['const' => true], 'organizer' => ['$ref' => '#/components/schemas/Organizer'], 'note' => ['type' => 'string']])), '403' => self::ref('Forbidden'), '404' => self::ref('NotFound'), '422' => self::ref('Invalid')], write: true)],
            ['DELETE', '/organizers/{id}', self::op('deleteOrganizer', 'organizers', 'Delete an organizer', parameters: [$id('organizer')], responses: ['200' => self::ok('ActionResult')], permission: 'DELETE_ORGANIZER', write: true)],
            ['POST', '/organizers/{id}/last-checked', self::op('markOrganizerChecked', 'moderation', 'Mark an organizer checked', 'Records that a moderator checked the organizer and found no events to add; it leaves the queue for 45 days.', parameters: [$id('organizer')], responses: ['200' => self::ok(self::object(['ok' => ['const' => true], 'message' => ['type' => 'string'], 'lastChecked' => ['$ref' => '#/components/schemas/NullableDateTime']]))], permission: 'MODERATOR', write: true)],
            ['POST', '/organizers/{id}/stale', self::op('markOrganizerStale', 'moderation', 'Mark an organizer stale', 'Sets assumedStale, which takes the organizer out of the queue and stops its reminder emails.', parameters: [$id('organizer')], responses: ['200' => self::ok('ActionResult')], permission: 'MODERATOR', write: true)],
            ['POST', '/organizers/{id}/inactive', self::op('markOrganizerInactive', 'organizers', 'Mark an organizer inactive', 'The organizer is not planning more events. Needs EDIT_ORGANIZER or MODERATOR, or membership of the organizer. 409 while it has upcoming events.', parameters: [$id('organizer')], responses: ['200' => self::ok('ActionResult'), '403' => self::ref('Forbidden'), '409' => self::ref('Conflict')], write: true)],
            ['POST', '/organizers/{id}/active', self::op('markOrganizerActive', 'organizers', 'Mark an organizer active again', 'Undoes inactive or stale. Same permissions as inactive.', parameters: [$id('organizer')], responses: ['200' => self::ok('ActionResult'), '403' => self::ref('Forbidden')], write: true)],
            ['POST', '/organizers/{id}/banner', self::op('uploadOrganizerBanner', 'organizers', 'Upload an organizer banner', 'Replaces the banner. Needs EDIT_ORGANIZER or MODERATOR, or membership of the organizer.', parameters: [$id('organizer')], body: ['multipart/form-data' => self::object(['banner' => ['type' => 'string', 'contentMediaType' => 'image/*', 'description' => 'The image file']], ['banner'])], responses: ['200' => self::ok(self::object(['ok' => ['const' => true], 'message' => ['type' => 'string'], 'logoUrl' => ['type' => 'string']])), '400' => self::ref('BadRequest'), '403' => self::ref('Forbidden')], write: true)],
            ['POST', '/organizers/{id}/favicon-fetch', self::op('fetchOrganizerFavicon', 'moderation', 'Queue a favicon fetch', 'Starts a background job that fetches the organizer\'s favicon from its website. 409 if one is already queued; 502 or 503 if the job runner is unavailable.', parameters: [$id('organizer')], responses: ['200' => self::ok('ActionResult'), '409' => self::ref('Conflict'), '502' => self::ref('ServerError'), '503' => self::ref('ServerError')], permission: 'MODERATOR', write: true)],

            // Venues
            ['GET', '/venues', self::op('listVenues', 'venues', 'List venues', parameters: [self::query('q', ['type' => 'string', 'maxLength' => 48], 'Title contains'), self::query('country', ['type' => 'string'], 'Country, as /countries lists them'), ...$paging], responses: ['200' => self::ok(self::pageOf('Venue')), '422' => self::ref('Invalid')])],
            ['POST', '/venues', self::op('createVenue', 'venues', 'Create a venue', body: 'VenueCreate', responses: ['201' => self::ok(self::wrap('venue', 'Venue'), 'Created'), '422' => self::ref('Invalid')], write: true)],
            ['GET', '/venues/{id}', self::op('getVenue', 'venues', 'Get a venue', parameters: [$id('venue')], responses: ['200' => self::ok(self::wrap('venue', 'Venue')), '404' => self::ref('NotFound')])],
            ['PATCH', '/venues/{id}', self::op('updateVenue', 'venues', 'Edit a venue', 'Changes only the fields sent.', parameters: [$id('venue')], body: 'VenuePatch', responses: ['200' => self::ok(self::wrap('venue', 'Venue')), '404' => self::ref('NotFound'), '422' => self::ref('Invalid')], permission: 'EDIT_VENUE', write: true)],

            // Moderation
            ['GET', '/moderation', self::op('getModerationSummary', 'moderation', 'Moderator control panel summary', 'How many items each moderation list has, the site health trend, whether the moderator newsletter will send, and where each list is. `counts.joinRequests` is null without JOIN_REQUESTS.', responses: ['200' => self::ok('ModerationSummary')], permission: 'MODERATOR')],
            ['GET', '/moderation/events-with-issues', self::op('listEventsWithIssues', 'moderation', 'Upcoming events with issues', 'Upcoming events that fail a check: not published, no website, no organizer, organizer not published, no number of seats, no tickets, too short. Ordered by start date. `canPublish` is true when the only issue is that the event is unpublished: publish it with POST /events/{id}/publish. For "No tickets defined for event", add tickets or POST /events/{id}/tickets-not-released.', responses: ['200' => self::ok(self::itemsOf('ModerationEvent'))], permission: 'MODERATOR')],
            ['GET', '/moderation/silenced-ticket-warnings', self::op('listSilencedTicketWarnings', 'moderation', 'Events with the ticket warning silenced', 'Published upcoming events without tickets whose warning is silenced, soonest to expire first.', responses: ['200' => self::ok(self::itemsOf('SilencedTicketWarning'))], permission: 'MODERATOR')],
            ['GET', '/moderation/unpublished-organizers', self::op('listUnpublishedOrganizers', 'moderation', 'Organizers waiting for approval', 'Unpublished organizers, by title. Approve one with PATCH /organizers/{id} {"published": true} (needs PUBLISH_ORGANIZERS).', responses: ['200' => self::ok(self::itemsOf('ModerationOrganizer'))], permission: 'MODERATOR')],
            ['GET', '/moderation/organizers-without-events', self::op('listOrganizersWithoutEvents', 'moderation', 'Published organizers without upcoming events', 'Published, not stale, no event finishing in the future, and not checked for 60 days; least recently checked first. For each: add its next event, mark it checked, or mark it stale.', responses: ['200' => self::ok(self::itemsOf('ModerationOrganizer'))], permission: 'MODERATOR')],
            ['GET', '/moderation/queue/next', self::op('getNextQueueOrganizer', 'moderation', 'Next organizer in the moderation queue', 'A random organizer not checked for 45 days, not stale, with no upcoming events, with its members and events and the actions that clear it. `organizer` is null when none is due. Each call may return a different organizer.', responses: ['200' => self::ok('ModerationQueueItem')], permission: 'MODERATOR')],
            ['GET', '/moderation/impact', self::op('getModeratorImpact', 'moderation', 'Moderator impact', 'The site health trend, the moderation team\'s activity over 30 days, and the calling account\'s own (with its recent actions).', responses: ['200' => self::ok('ModeratorImpact')], permission: 'MODERATOR')],
            ['GET', '/moderation/join-requests', self::op('listJoinRequests', 'moderation', 'Join requests', 'Users asking to become members of an organizer. Check the user plausibly belongs to it before approving: membership lets them edit its events.', responses: ['200' => self::ok(self::itemsOf('JoinRequest'))], permission: 'JOIN_REQUESTS')],
            ['POST', '/moderation/join-requests/{id}/approve', self::op('approveJoinRequest', 'moderation', 'Approve a join request', 'Makes the user a member of the organizer (replacing any organizer they had) and removes the request.', parameters: [$id('join request')], responses: ['200' => self::ok('JoinRequestDecision'), '404' => self::ref('NotFound')], permission: 'JOIN_REQUESTS', write: true)],
            ['POST', '/moderation/join-requests/{id}/deny', self::op('denyJoinRequest', 'moderation', 'Deny a join request', 'Removes the request without making the user a member.', parameters: [$id('join request')], responses: ['200' => self::ok('JoinRequestDecision'), '404' => self::ref('NotFound')], permission: 'JOIN_REQUESTS', write: true)],
            ['GET', '/join-requests', self::op('listJoinRequestsLegacy', 'moderation', 'Join requests (older shape)', 'A bare array of `{organization, uid}`, kept for older callers. Use /moderation/join-requests.', responses: ['200' => self::ok(['type' => 'array', 'items' => self::object(['organization' => ['type' => 'integer'], 'uid' => ['type' => 'integer']])])], permission: 'JOIN_REQUESTS', deprecated: true)],
            ['POST', '/inline-edit', self::op('inlineEdit', 'organizers', 'Change one organizer field', 'The quick edits on the moderation panel. Fields: `discordInviteUrl` (needs edit rights on the organizer) and `published` (needs PUBLISH_ORGANIZERS or MODERATOR). PATCH /organizers/{id} does the same and more.', body: self::object([
                'entity' => ['type' => 'string', 'enum' => ['organizer']],
                'id' => ['type' => 'integer'],
                'field' => ['type' => 'string', 'enum' => ['discordInviteUrl', 'published']],
                'value' => ['type' => 'string'],
            ], ['entity', 'id', 'field', 'value']), responses: ['200' => self::ok(self::object(['ok' => ['const' => true], 'entity' => ['type' => 'string'], 'id' => ['type' => 'integer'], 'field' => ['type' => 'string'], 'value' => ['type' => 'string'], 'display' => ['type' => 'object']])), '400' => self::ref('BadRequest'), '403' => self::ref('Forbidden'), '404' => self::ref('NotFound'), '422' => self::ref('Invalid')], write: true)],

            // Scheduler
            ['POST', '/async-jobs/{id}/abandon', self::op('abandonAsyncJob', 'scheduler', 'Abandon a background job', '409 for a completed job.', parameters: [$id('job')], responses: ['200' => self::ok('ActionResult'), '404' => self::ref('NotFound'), '409' => self::ref('Conflict')], permission: 'SCHEDULER_LIST', write: true)],
            ['POST', '/email-outbox/{id}/retry', self::op('retryEmail', 'scheduler', 'Retry an email', 'Queues a failed email for another attempt.', parameters: [$id('email')], responses: ['200' => self::ok('ActionResult'), '409' => self::ref('Conflict')], permission: 'SCHEDULER_LIST', write: true)],

            // Feeds
            ['GET', '/events.{format}', self::op('eventsFeed', 'feeds', 'Upcoming published events feed', 'Public. json: an array of {id, title, dateStart, dateFinish, organizer}; rss; ical; csv.', parameters: [
                ['name' => 'format', 'in' => 'path', 'required' => true, 'schema' => ['type' => 'string', 'enum' => FeedsController::EVENT_FORMATS]],
                self::query('includePast', ['type' => 'boolean', 'default' => false], 'Include finished events'),
            ], responses: ['200' => ['description' => 'The feed', 'content' => ['text/plain' => ['schema' => ['type' => 'string']], 'application/rss+xml' => ['schema' => ['type' => 'string']], 'text/calendar' => ['schema' => ['type' => 'string']]]]], public: true)],
            ['GET', '/logs.{format}', self::op('logsExport', 'feeds', 'Recent logs export', 'The latest 3000 log entries.', parameters: [
                ['name' => 'format', 'in' => 'path', 'required' => true, 'schema' => ['type' => 'string', 'enum' => FeedsController::LOG_FORMATS]],
            ], responses: ['200' => ['description' => 'CSV', 'content' => ['text/plain' => ['schema' => ['type' => 'string']]]]], permission: 'VIEW_LOGS')],

            // Meta
            ['GET', '/openapi.json', self::op('getOpenApi', 'meta', 'This document', 'Public.', responses: ['200' => ['description' => 'OpenAPI 3.1', 'content' => ['application/json' => ['schema' => ['type' => 'object']]]]], public: true)],
        ];
    }

    /**
     * @param list<array<string, mixed>> $parameters
     * @param string|array<string, mixed>|null $body a schema name, a schema, or [media type => schema]
     * @param array<string, mixed> $responses
     * @return array<string, mixed>
     */
    private static function op(
        string $operationId,
        string $tag,
        string $summary,
        string $description = '',
        array $parameters = [],
        string|array|null $body = null,
        array $responses = [],
        ?string $permission = null,
        bool $write = false,
        bool $public = false,
        bool $deprecated = false,
    ): array {
        $op = ['operationId' => $operationId, 'tags' => [$tag], 'summary' => $summary];
        if ($description !== '') {
            $op['description'] = $description;
        }
        if ($deprecated) {
            $op['deprecated'] = true;
        }
        if ($permission !== null) {
            $op['x-lanlist-permission'] = $permission;
        }
        if ($public) {
            $op['security'] = [];
        } elseif ($write) {
            $op['security'] = self::WRITE;
        }
        if ($parameters !== []) {
            $op['parameters'] = $parameters;
        }
        if ($body !== null) {
            $content = is_array($body) && isset($body['multipart/form-data'])
                ? $body
                : ['application/json' => ['schema' => is_string($body) ? ['$ref' => '#/components/schemas/' . $body] : $body]];
            foreach ($content as $type => $schema) {
                $content[$type] = isset($schema['schema']) ? $schema : ['schema' => $schema];
            }
            $op['requestBody'] = ['required' => true, 'content' => $content];
        }

        if (!$public) {
            $responses['401'] = self::ref('Unauthorized');
            if ($permission !== null) {
                $responses += ['403' => self::ref('Forbidden')];
            }
        }
        ksort($responses);
        $op['responses'] = $responses;

        return $op;
    }

    /** @param array<string, mixed> $schema */
    private static function query(string $name, array $schema, string $description): array
    {
        return ['name' => $name, 'in' => 'query', 'required' => false, 'description' => $description, 'schema' => $schema];
    }

    /** @param string|array<string, mixed> $schema a schema name or a schema */
    private static function ok(string|array $schema, string $description = 'OK'): array
    {
        return ['description' => $description, 'content' => ['application/json' => ['schema' => is_string($schema) ? ['$ref' => '#/components/schemas/' . $schema] : $schema]]];
    }

    private static function ref(string $response): array
    {
        return ['$ref' => '#/components/responses/' . $response];
    }

    /**
     * @param array<string, mixed> $properties
     * @param list<string>|null $required null: every property
     */
    private static function object(array $properties, ?array $required = null): array
    {
        return ['type' => 'object', 'properties' => $properties, 'required' => $required ?? array_keys($properties)];
    }

    private static function schemaRef(string $name): array
    {
        return ['$ref' => '#/components/schemas/' . $name];
    }

    private static function wrap(string $key, string $schema): array
    {
        return self::object(['ok' => ['const' => true], $key => self::schemaRef($schema)]);
    }

    private static function itemsOf(string $schema): array
    {
        return self::object(['ok' => ['const' => true], 'items' => ['type' => 'array', 'items' => self::schemaRef($schema)]]);
    }

    private static function pageOf(string $schema): array
    {
        return self::object([
            'ok' => ['const' => true],
            'items' => ['type' => 'array', 'items' => self::schemaRef($schema)],
            'limit' => ['type' => 'integer'],
            'offset' => ['type' => 'integer'],
            'nextOffset' => self::NULLABLE_INT + ['description' => 'Offset of the next page; null on the last page'],
        ]);
    }

    private static function nullable(string $schema): array
    {
        return ['oneOf' => [self::schemaRef($schema), ['type' => 'null']]];
    }

    /** @return array<string, mixed> */
    private static function responses(): array
    {
        $error = static fn (string $description): array => ['description' => $description, 'content' => ['application/json' => ['schema' => self::schemaRef('Error')]]];

        return [
            'BadRequest' => $error('The request could not be read'),
            'Unauthorized' => $error('Not logged in, or the token is bad, expired or revoked'),
            'Forbidden' => $error('Lacking the permission named in error'),
            'NotFound' => $error('No such item, or one this account may not see'),
            'Conflict' => $error('Not done; error says why'),
            'Invalid' => ['description' => 'Invalid fields', 'content' => ['application/json' => ['schema' => self::schemaRef('ValidationError')]]],
            'ServerError' => $error('Could not be done'),
        ];
    }

    /** @return array<string, mixed> */
    private static function schemas(): array
    {
        $string = ['type' => 'string'];
        $int = ['type' => 'integer'];
        $bool = ['type' => 'boolean'];
        $dateTime = self::schemaRef('DateTime');
        $nullableDateTime = self::schemaRef('NullableDateTime');
        $writeDate = ['type' => 'string', 'description' => '`YYYY-MM-DD HH:MM` or `YYYY-MM-DD`, UTC', 'examples' => ['2027-03-12 18:00']];
        $nullableChoice = static fn (array $values, string $description): array => ['type' => ['integer', 'null'], 'enum' => [...$values, null], 'description' => $description];
        $organizerRef = self::object(['id' => $int, 'title' => $string]);
        $userRef = self::object(['id' => $int, 'username' => $string]);
        $eventRef = [
            'id' => $int,
            'title' => $string,
            'published' => $bool,
            'url' => $string,
            'dateStart' => $dateTime,
            'dateFinish' => $dateTime,
            'organizer' => ['oneOf' => [$organizerRef, ['type' => 'null']]],
        ];
        $siteHealth = self::object([
            'currentIssueCount' => $int + ['description' => 'Events with issues, unpublished organizers and organizers without events'],
            'issueCount7DaysAgo' => self::NULLABLE_INT,
            'issueCount30DaysAgo' => self::NULLABLE_INT,
            'delta7Days' => self::NULLABLE_INT,
            'delta30Days' => self::NULLABLE_INT,
            'trend7Days' => self::NULLABLE_STRING,
            'trend30Days' => self::NULLABLE_STRING,
        ]);
        $moderatorCounts = [
            'totalActions' => $int,
            'organizersChecked' => $int,
            'joinRequestsHandled' => $int,
            'issuesAddressed' => $int,
        ];

        return [
            'DateTime' => ['type' => 'string', 'description' => '`YYYY-MM-DD HH:MM:SS`, UTC', 'examples' => ['2027-03-12 18:00:00']],
            'NullableDateTime' => ['type' => ['string', 'null'], 'description' => '`YYYY-MM-DD HH:MM:SS`, UTC, or null'],
            'Error' => self::object(['ok' => ['const' => false], 'error' => $string], ['ok', 'error']),
            'ValidationError' => self::object([
                'ok' => ['const' => false],
                'error' => $string,
                'fields' => ['type' => 'object', 'additionalProperties' => $string, 'description' => 'Each invalid field, and what is wrong with it'],
            ]),
            'ActionResult' => self::object(['ok' => ['const' => true], 'message' => $string]),
            'Me' => self::object([
                'ok' => ['const' => true],
                'id' => $int,
                'username' => $string,
                'accountType' => ['type' => 'string', 'enum' => ['human', 'service']],
                'authenticatedWith' => ['type' => 'string', 'enum' => ['token', 'session']],
                'permissions' => ['type' => 'array', 'items' => $string],
                'organizer' => self::nullable('OrganizerRef'),
            ]),
            'OrganizerRef' => self::object(['id' => $int, 'title' => $string, 'published' => $bool]),
            'VenueRef' => self::object(['id' => $int, 'title' => $string, 'country' => self::NULLABLE_STRING, 'lat' => self::NULLABLE_NUMBER, 'lng' => self::NULLABLE_NUMBER]),
            'Event' => self::object([
                'id' => $int,
                'title' => $string,
                'published' => $bool,
                'url' => $string + ['description' => 'Its page on lanlist.info'],
                'dateStart' => $dateTime,
                'dateFinish' => $dateTime,
                'website' => self::NULLABLE_STRING,
                'organizer' => self::nullable('OrganizerRef'),
                'venue' => self::nullable('VenueRef'),
                'showers' => self::NULLABLE_INT,
                'showersText' => self::NULLABLE_STRING,
                'sleeping' => self::NULLABLE_INT,
                'sleepingText' => self::NULLABLE_STRING,
                'alcohol' => self::NULLABLE_INT,
                'alcoholText' => self::NULLABLE_STRING,
                'smoking' => self::NULLABLE_INT,
                'smokingText' => self::NULLABLE_STRING,
                'ageRestrictions' => self::NULLABLE_STRING,
                'numberOfSeats' => self::NULLABLE_INT,
                'networkMbps' => self::NULLABLE_INT,
                'internetMbps' => self::NULLABLE_INT,
                'ticketsNotReleasedUntil' => $nullableDateTime,
                'blurb' => self::NULLABLE_STRING,
                'createdDate' => $nullableDateTime,
            ]),
            'EventCreate' => [
                'type' => 'object',
                'additionalProperties' => false,
                'properties' => [
                    'title' => ['type' => 'string', 'minLength' => 5, 'maxLength' => 128],
                    'dateStart' => $writeDate,
                    'dateFinish' => $writeDate + ['description' => 'Not before dateStart'],
                    'website' => ['type' => 'string', 'maxLength' => 256, 'description' => 'An http(s) URL'],
                    'venue' => self::NULLABLE_INT,
                    'organizer' => self::NULLABLE_INT + ['description' => 'Only with CREATE_EVENTS'],
                ],
                'required' => ['title', 'dateStart', 'dateFinish'],
            ],
            'EventPatch' => [
                'type' => 'object',
                'additionalProperties' => false,
                'properties' => [
                    'title' => ['type' => 'string', 'minLength' => 5, 'maxLength' => 128],
                    'dateStart' => $writeDate,
                    'dateFinish' => $writeDate,
                    'website' => ['type' => ['string', 'null'], 'maxLength' => 256],
                    'venue' => self::NULLABLE_INT,
                    'organizer' => self::NULLABLE_INT + ['description' => 'Only with MODERATE_EVENTS. A published event must keep an organizer.'],
                    'showers' => $nullableChoice([0, 1, 2], '0 not at venue, 1 at venue, 2 in private rooms'),
                    'sleeping' => $nullableChoice([0, 1, 2, 3, 4, 5, 6], 'See sleepingText in responses'),
                    'alcohol' => $nullableChoice([0, 1, 2, 3], 'See alcoholText in responses'),
                    'smoking' => $nullableChoice([0, 1], '0 outside the venue, 1 smoking area'),
                    'ageRestrictions' => ['type' => ['string', 'null'], 'enum' => ['Over 18s Only', 'Under 18s must be accompanied', 'Under 18s require parents consent', null]],
                    'numberOfSeats' => ['type' => ['integer', 'null'], 'minimum' => 0, 'maximum' => 100000],
                    'networkMbps' => ['type' => ['integer', 'null'], 'minimum' => 0, 'maximum' => 1000000],
                    'internetMbps' => ['type' => ['integer', 'null'], 'minimum' => 0, 'maximum' => 1000000],
                    'blurb' => ['type' => ['string', 'null'], 'maxLength' => 20000],
                ],
            ],
            'Organizer' => self::object([
                'id' => $int,
                'title' => $string,
                'published' => $bool,
                'url' => $string,
                'websiteUrl' => self::NULLABLE_STRING,
                'steamGroupUrl' => self::NULLABLE_STRING,
                'discordInviteUrl' => self::NULLABLE_STRING,
                'genericEmail' => self::NULLABLE_STRING,
                'lppsUrl' => self::NULLABLE_STRING,
                'blurb' => self::NULLABLE_STRING,
                'assumedStale' => $nullableDateTime,
                'lastChecked' => $nullableDateTime,
                'useFavicon' => $bool,
                'faviconRefetch' => $bool,
                'lppsAdminDisabled' => $bool,
                'created' => $nullableDateTime,
            ]),
            'OrganizerCreate' => [
                'type' => 'object',
                'additionalProperties' => false,
                'properties' => [
                    'title' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 32, 'description' => 'Unique'],
                    'websiteUrl' => ['type' => 'string', 'maxLength' => 255],
                    'blurb' => ['type' => 'string', 'maxLength' => 1024],
                ],
                'required' => ['title'],
            ],
            'OrganizerPatch' => [
                'type' => 'object',
                'additionalProperties' => false,
                'properties' => [
                    'title' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 32],
                    'websiteUrl' => ['type' => ['string', 'null'], 'maxLength' => 255],
                    'blurb' => ['type' => ['string', 'null'], 'maxLength' => 1024],
                    'genericEmail' => ['type' => ['string', 'null'], 'maxLength' => 128, 'format' => 'email'],
                    'steamGroupUrl' => ['type' => ['string', 'null'], 'maxLength' => 255],
                    'discordInviteUrl' => ['type' => ['string', 'null'], 'maxLength' => 255],
                    'lppsUrl' => ['type' => ['string', 'null'], 'maxLength' => 512],
                    'useFavicon' => $bool,
                    'faviconRefetch' => $bool,
                    'published' => $bool + ['description' => 'Needs PUBLISH_ORGANIZERS'],
                    'assumedStale' => ['type' => ['string', 'null'], 'description' => 'Needs MODERATOR. A date, or null'],
                    'lppsAdminDisabled' => $bool + ['description' => 'Needs LPPS admin rights'],
                ],
            ],
            'Venue' => self::object(['id' => $int, 'title' => $string, 'url' => $string, 'country' => self::NULLABLE_STRING, 'lat' => self::NULLABLE_NUMBER, 'lng' => self::NULLABLE_NUMBER]),
            'VenueCreate' => [
                'type' => 'object',
                'additionalProperties' => false,
                'properties' => [
                    'title' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 48],
                    'lat' => ['type' => 'number', 'minimum' => -90, 'maximum' => 90],
                    'lng' => ['type' => 'number', 'minimum' => -180, 'maximum' => 180],
                    'country' => ['type' => 'string', 'description' => 'A name from GET /countries'],
                ],
                'required' => ['title', 'lat', 'lng', 'country'],
            ],
            'VenuePatch' => [
                'type' => 'object',
                'additionalProperties' => false,
                'properties' => [
                    'title' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 48],
                    'lat' => ['type' => 'number', 'minimum' => -90, 'maximum' => 90],
                    'lng' => ['type' => 'number', 'minimum' => -180, 'maximum' => 180],
                    'country' => ['type' => 'string', 'description' => 'A name from GET /countries'],
                ],
            ],
            'SiteHealth' => $siteHealth,
            'ModerationSummary' => self::object([
                'ok' => ['const' => true],
                'generatedAt' => $dateTime,
                'counts' => self::object([
                    'eventsWithIssues' => $int,
                    'silencedTicketWarnings' => $int,
                    'unpublishedOrganizers' => $int,
                    'organizersWithoutEvents' => $int,
                    'joinRequests' => self::NULLABLE_INT + ['description' => 'Null without JOIN_REQUESTS'],
                ]),
                'siteHealth' => self::schemaRef('SiteHealth'),
                'newsletterWillSend' => $bool + ['description' => 'Whether the next moderator newsletter run sends (it does when there are issues)'],
                'lists' => ['type' => 'object', 'additionalProperties' => $string, 'description' => 'Where each list is'],
            ]),
            'ModerationEvent' => self::object($eventRef + [
                'issues' => ['type' => 'array', 'items' => $string],
                'ticketsMissing' => $bool,
                'canPublish' => $bool,
                'ticketsNotReleasedUntil' => $nullableDateTime,
            ]),
            'SilencedTicketWarning' => self::object($eventRef + [
                'ticketsNotReleasedUntil' => $dateTime,
                'daysRemaining' => $int,
            ]),
            'ModerationOrganizer' => self::object([
                'id' => $int,
                'title' => $string,
                'published' => $bool,
                'url' => $string,
                'websiteUrl' => self::NULLABLE_STRING,
                'lastChecked' => $nullableDateTime,
                'assumedStale' => $nullableDateTime,
                'membersWithEmail' => $int + ['description' => 'Members who can be emailed'],
            ]),
            'ModerationQueueItem' => self::object([
                'ok' => ['const' => true],
                'organizer' => ['oneOf' => [self::object([
                    'id' => $int,
                    'title' => $string,
                    'published' => $bool,
                    'url' => $string,
                    'websiteUrl' => self::NULLABLE_STRING,
                    'steamGroupUrl' => self::NULLABLE_STRING,
                    'discordInviteUrl' => self::NULLABLE_STRING,
                    'lastChecked' => $nullableDateTime,
                    'assumedStale' => $nullableDateTime,
                    'members' => ['type' => 'array', 'items' => self::object(['id' => $int, 'username' => $string, 'lastLogin' => $nullableDateTime, 'dormant' => $bool])],
                    'pastEvents' => ['type' => 'array', 'items' => self::schemaRef('QueueEvent')],
                    'futureEvents' => ['type' => 'array', 'items' => self::schemaRef('QueueEvent')],
                ]), ['type' => 'null']]],
                'actions' => ['type' => 'object', 'additionalProperties' => $string, 'description' => 'The requests that act on this organizer'],
                'message' => $string,
            ], ['ok', 'organizer']),
            'QueueEvent' => self::object([
                'id' => $int,
                'title' => $string,
                'published' => $bool,
                'dateStart' => $nullableDateTime,
                'dateFinish' => $nullableDateTime,
                'venue' => ['oneOf' => [self::object(['id' => $int, 'title' => self::NULLABLE_STRING]), ['type' => 'null']]],
                'createdBy' => ['oneOf' => [$userRef, ['type' => 'null']]],
            ]),
            'ModeratorImpact' => self::object([
                'ok' => ['const' => true],
                'generatedAt' => $dateTime,
                'siteHealth' => self::schemaRef('SiteHealth'),
                'team' => self::object([
                    'days' => $int,
                    'activeModerators' => $int,
                    'totalModerators' => $int,
                    ...$moderatorCounts,
                    'byModerator' => ['type' => 'array', 'items' => self::object(['username' => $string, 'total' => $int, 'organizersChecked' => $int, 'joinRequests' => $int, 'issuesAddressed' => $int])],
                ]),
                'personal' => ['oneOf' => [self::object([
                    'username' => $string,
                    'userId' => self::NULLABLE_INT,
                    'days' => $int,
                    ...$moderatorCounts,
                    'recentActions' => ['type' => 'array', 'items' => self::object(['id' => $int, 'eventType' => $string, 'timestamp' => $dateTime, 'content' => $string, 'label' => $string])],
                ]), ['type' => 'null']]],
            ]),
            'JoinRequest' => self::object([
                'id' => $int,
                'user' => $userRef,
                'organizer' => self::object(['id' => $int, 'title' => $string, 'websiteUrl' => self::NULLABLE_STRING, 'url' => $string]),
            ]),
            'JoinRequestDecision' => self::object([
                'ok' => ['const' => true],
                'message' => $string,
                'user' => $userRef,
                'organizer' => $organizerRef,
            ]),
        ];
    }
}
