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
                    'Event dates are local times at the venue (its `timezone`, when known). Send `YYYY-MM-DD HH:MM`, or `YYYY-MM-DD` with `datePrecision: "date"` when the hours are not announced; responses use `YYYY-MM-DD HH:MM:SS` (or `YYYY-MM-DD`), and add the UTC instants when the time zone and times are known. Other timestamps (lastChecked, checkedAt, createdDate) are UTC.',
                    'Creates accept an `Idempotency-Key` header: a retry with the same key within a day returns the first response (with `Idempotent-Replayed: true`) instead of creating a second item. Before importing, the `/…/duplicates` endpoints find items that are probably already listed.',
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
                ['name' => 'imports', 'description' => 'Finding duplicates before creating, and recording verification evidence'],
                ['name' => 'moderation', 'description' => 'The moderator control panel, the organizer queue and join requests'],
                ['name' => 'contacts', 'description' => 'Organizer contact details found by crawlers, with where each was found. Never public. Moderators approve email addresses before the site emails them'],
                ['name' => 'comments', 'description' => 'Moderator comments on events and organizers, and each moderator\'s inbox of unread comments. Moderators and admins only'],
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
                    'apiKey' => [
                        'type' => 'apiKey',
                        'in' => 'header',
                        'name' => 'X-API-Key',
                        'description' => 'The same service account token, sent as the LPPS standard has aggregators send keys. Used when there is no Authorization header.',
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
                'parameters' => [
                    'IdempotencyKey' => [
                        'name' => 'Idempotency-Key',
                        'in' => 'header',
                        'required' => false,
                        'description' => 'Any unique string (a UUID is ideal), 1–255 visible ASCII characters, one per item to create. Retrying with the same key and the same body within a day returns the first response instead of creating another item. The same key with a different body is refused (422); while the first request runs, a retry gets 409. Failed requests are not remembered.',
                        'schema' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 255],
                    ],
                ],
                'headers' => [
                    'IdempotentReplayed' => ['description' => '`true` when this is the stored response to an earlier request with the same Idempotency-Key', 'schema' => ['type' => 'string', 'enum' => ['true']]],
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
        $markRead = self::query('markRead', ['type' => 'boolean', 'default' => true], 'Mark the comments returned read; false to look without marking');
        $id = static fn (string $what): array => ['name' => 'id', 'in' => 'path', 'required' => true, 'description' => 'The ' . $what . '\'s id', 'schema' => ['type' => 'integer', 'minimum' => 1]];
        $lppsParams = [
            self::query('includePast', ['type' => 'boolean', 'default' => false], 'Also list events that have finished'),
            self::query('includeCancelled', ['type' => 'boolean', 'default' => false], 'Also list cancelled events (eventStatus EventCancelled)'),
        ];
        $lppsResponses = ['200' => ['description' => 'An LPPS v2.2 document', 'content' => ['application/json' => ['schema' => ['type' => 'object']]]], '401' => self::ref('Unauthorized'), '403' => self::ref('Forbidden')];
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
            ['POST', '/events', self::op('createEvent', 'events', 'Create an event', 'Takes every field PATCH takes, so a complete event is one request (and sends no edit notifications). Placement follows the website\'s rules: with CREATE_EVENTS the event goes to the organizer given; otherwise to the account\'s own organizer, or to none (the venue is then dropped). `published: false` saves it unpublished; `published: true` publishes it, which needs an organizer and, unless the organizer is published (or the account has CREATE_EVENTS), TOGGLE_EVENT_PUBLISHED. Without `published`, it is published when its organizer is. Check /events/duplicates first, and send an Idempotency-Key.', body: 'EventCreate', responses: ['201' => self::ok(self::wrap('event', 'Event'), 'Created'), '422' => self::ref('Invalid')], write: true, idempotent: true)],
            ['GET', '/events/{id}', self::op('getEvent', 'events', 'Get an event', parameters: [$id('event')], responses: ['200' => self::ok(self::wrap('event', 'Event')), '404' => self::ref('NotFound')])],
            ['PATCH', '/events/{id}', self::op('updateEvent', 'events', 'Edit an event', 'Changes only the fields sent; send null to clear one. `tickets` replaces the whole list. Needs MODERATE_EVENTS, or membership of the event\'s organizer. Changing the organizer needs MODERATE_EVENTS; changing `published` needs TOGGLE_EVENT_PUBLISHED. The edit is audit-logged with every changed field, and the organizer\'s members are emailed.', parameters: [$id('event')], body: 'EventPatch', responses: ['200' => self::ok(self::wrap('event', 'Event')), '403' => self::ref('Forbidden'), '404' => self::ref('NotFound'), '409' => self::ref('Conflict'), '422' => self::ref('Invalid')], write: true)],
            ['DELETE', '/events/{id}', self::op('deleteEvent', 'events', 'Delete an event', 'Needs EVENT_DELETE, or membership of the event\'s organizer.', parameters: [$id('event')], responses: ['200' => self::ok('ActionResult'), '403' => self::ref('Forbidden')], write: true)],
            ['POST', '/events/{id}/publish', self::op('publishEvent', 'events', 'Publish or unpublish an event', 'Refused (409) when the event can\'t be published yet, with the reason in `error`.', parameters: [$id('event')], body: self::object(['published' => ['type' => 'boolean', 'description' => 'true to publish, false to unpublish; leave out to toggle']]), responses: ['200' => self::ok(self::object(['ok' => ['const' => true], 'published' => ['type' => 'boolean'], 'message' => ['type' => 'string'], 'doneText' => ['type' => 'string']])), '409' => self::ref('Conflict')], permission: 'TOGGLE_EVENT_PUBLISHED', write: true)],
            ['POST', '/events/{id}/clone', self::op('cloneEvent', 'events', 'Clone an event', 'Copies the event (dates set to now, title suffixed " (cloned)") and its tickets. Needs EVENT_CLONE, or membership of the event\'s organizer.', parameters: [$id('event')], responses: ['200' => self::ok(self::object(['ok' => ['const' => true], 'id' => ['type' => 'integer', 'description' => 'The new event'], 'message' => ['type' => 'string']])), '403' => self::ref('Forbidden')], write: true)],
            ['POST', '/events/{id}/tickets-not-released', self::op('markTicketsNotReleased', 'moderation', 'Silence the "no tickets" warning', 'Hides the event\'s "No tickets defined" issue until its next milestone (60, 45, 30, 15 and 0 days before it starts). 409 when no milestone is left.', parameters: [$id('event')], responses: ['200' => self::ok(self::object(['ok' => ['const' => true], 'until' => ['$ref' => '#/components/schemas/DateTime'], 'message' => ['type' => 'string'], 'doneText' => ['type' => 'string']])), '409' => self::ref('Conflict')], permission: 'MODERATOR', write: true)],

            // Organizers
            ['GET', '/organizers', self::op('listOrganizers', 'organizers', 'List organizers', 'Ordered by title. Shows published organizers, plus unpublished ones for moderators (with includeUnpublished) and the account\'s own.', parameters: [self::query('q', ['type' => 'string', 'maxLength' => 64], 'Title contains'), $includeUnpublished, ...$paging], responses: ['200' => self::ok(self::pageOf('Organizer')), '422' => self::ref('Invalid')])],
            ['POST', '/organizers', self::op('createOrganizer', 'organizers', 'Create an organizer', 'With CREATE_ORGANIZERS it is published. Without it, it is unpublished and becomes the account\'s own organizer; 409 if the account already has one.', body: 'OrganizerCreate', responses: ['201' => self::ok(self::wrap('organizer', 'Organizer'), 'Created'), '409' => self::ref('Conflict'), '422' => self::ref('Invalid')], write: true, idempotent: true)],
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
            ['POST', '/venues', self::op('createVenue', 'venues', 'Create a venue', 'Without a timezone, the venue gets its country\'s when the country keeps one time (France: Europe/Paris), and none otherwise (the United States).', body: 'VenueCreate', responses: ['201' => self::ok(self::wrap('venue', 'Venue'), 'Created'), '422' => self::ref('Invalid')], write: true, idempotent: true)],
            ['GET', '/venues/{id}', self::op('getVenue', 'venues', 'Get a venue', parameters: [$id('venue')], responses: ['200' => self::ok(self::wrap('venue', 'Venue')), '404' => self::ref('NotFound')])],
            ['PATCH', '/venues/{id}', self::op('updateVenue', 'venues', 'Edit a venue', 'Changes only the fields sent.', parameters: [$id('venue')], body: 'VenuePatch', responses: ['200' => self::ok(self::wrap('venue', 'Venue')), '404' => self::ref('NotFound'), '422' => self::ref('Invalid')], permission: 'EDIT_VENUE', write: true)],

            // Imports: duplicates and verification evidence
            ['GET', '/events/duplicates', self::op('findDuplicateEvents', 'imports', 'Find events like this one', 'Before creating an event: existing events around these dates that look like it, best first. Each has a score (70+ very likely the same event, 40–69 worth a look) and the reasons it matched: dates_overlap, dates_within_14_days, same_organizer, same_venue, same_website, same_title, similar_title.', parameters: [
                self::query('dateStart', ['type' => 'string'], 'Required. The new event\'s start'),
                self::query('dateFinish', ['type' => 'string'], 'Its finish (default: dateStart)'),
                self::query('title', ['type' => 'string', 'maxLength' => 128], 'Its title'),
                self::query('organizer', ['type' => 'integer'], 'Its organizer id'),
                self::query('venue', ['type' => 'integer'], 'Its venue id'),
                self::query('website', ['type' => 'string'], 'Its website'),
            ], responses: ['200' => self::ok(self::candidatesOf('event', 'Event')), '422' => self::ref('Invalid')])],
            ['GET', '/organizers/duplicates', self::op('findDuplicateOrganizers', 'imports', 'Find organizers like this one', 'Before creating an organizer: existing ones with the same website host or a similar name. Reasons: same_website, same_title, similar_title.', parameters: [
                self::query('title', ['type' => 'string', 'maxLength' => 64], 'Its name'),
                self::query('websiteUrl', ['type' => 'string'], 'Its website'),
            ], responses: ['200' => self::ok(self::candidatesOf('organizer', 'Organizer')), '422' => self::ref('Invalid')])],
            ['GET', '/venues/duplicates', self::op('findDuplicateVenues', 'imports', 'Find venues like this one', 'Before creating a venue: existing ones nearby, at the same address, or with a similar name. Reasons: within_300m, within_2km, same_street_address, same_postal_code, same_title, similar_title. Each candidate also has distanceKm.', parameters: [
                self::query('title', ['type' => 'string', 'maxLength' => 48], 'Its name'),
                self::query('streetAddress', ['type' => 'string', 'maxLength' => 255], 'Its street address'),
                self::query('postalCode', ['type' => 'string', 'maxLength' => 20], 'Its postcode'),
                self::query('lat', ['type' => 'number'], 'Its latitude (with lng)'),
                self::query('lng', ['type' => 'number'], 'Its longitude (with lat)'),
                self::query('country', ['type' => 'string'], 'Its country, to narrow a search by name'),
            ], responses: ['200' => self::ok(self::candidatesOf('venue', 'Venue', ['distanceKm' => self::NULLABLE_NUMBER])), '422' => self::ref('Invalid')])],
            ['GET', '/events/{id}/verifications', self::op('listEventVerifications', 'imports', 'An event\'s verifications', 'Checks recorded for the event, newest first, and the outcomes allowed. Needs MODERATOR, or the right to edit the event.', parameters: [$id('event')], responses: ['200' => self::ok('VerificationList'), '403' => self::ref('Forbidden'), '404' => self::ref('NotFound')])],
            ['POST', '/events/{id}/verifications', self::op('recordEventVerification', 'imports', 'Record an event check', 'What checking the event against its source found. Outcomes: details_confirmed, details_changed, postponed, cancelled, source_unreachable. Recording changes nothing else: edit the event to fix what was found. Same permissions as the list.', parameters: [$id('event')], body: 'VerificationCreate', responses: ['201' => self::ok('VerificationRecorded', 'Recorded'), '403' => self::ref('Forbidden'), '404' => self::ref('NotFound')], write: true, idempotent: true)],
            ['GET', '/organizers/{id}/verifications', self::op('listOrganizerVerifications', 'imports', 'An organizer\'s verifications', 'Checks recorded for the organizer, newest first, and the outcomes allowed. Needs MODERATOR, or the right to edit the organizer.', parameters: [$id('organizer')], responses: ['200' => self::ok('VerificationList'), '403' => self::ref('Forbidden'), '404' => self::ref('NotFound')])],
            ['POST', '/organizers/{id}/verifications', self::op('recordOrganizerVerification', 'imports', 'Record an organizer check', 'What checking the organizer found. Outcomes: upcoming_events_listed, no_upcoming_events, details_confirmed, website_unreachable, organizer_inactive. The first three count as a completed check: they move lastChecked to checkedAt, which takes the organizer out of the moderation queue for 45 days. organizer_inactive records only; mark it stale to act on it.', parameters: [$id('organizer')], body: 'VerificationCreate', responses: ['201' => self::ok('VerificationRecorded', 'Recorded'), '403' => self::ref('Forbidden'), '404' => self::ref('NotFound')], write: true, idempotent: true)],

            // Organizer contacts
            ['GET', '/organizers/{id}/contacts', self::op('listOrganizerContacts', 'contacts', 'An organizer\'s contacts', 'Its contact details, oldest first, with their status and source. Needs ADD_ORGANIZER_CONTACTS, MODERATOR, or the right to edit the organizer.', parameters: [$id('organizer')], responses: ['200' => self::ok('ContactList'), '403' => self::ref('Forbidden'), '404' => self::ref('NotFound')])],
            ['POST', '/organizers/{id}/contacts', self::op('addOrganizerContact', 'contacts', 'Add a contact to an organizer', 'Adds an email address, phone number or contact page, with the page it was found on (sourceUrl; required unless you are a moderator or a member of the organizer). Contacts from moderators and members are approved; others wait for a moderator. Only approved email addresses get email: one "claim your listing" invitation while the organizer is listed and has no members. A contact the organizer already has is returned with 200 and created: false. Same permissions as the list.', parameters: [$id('organizer')], body: 'ContactCreate', responses: ['201' => self::ok('ContactAdded', 'Added'), '200' => self::ok('ContactAdded', 'Already there'), '403' => self::ref('Forbidden'), '404' => self::ref('NotFound')], write: true, idempotent: true)],
            ['GET', '/moderation/contacts', self::op('listContactsForReview', 'contacts', 'Contacts to review', 'Contacts with a status: pending (the default, oldest first), approved or rejected (newest first).', parameters: [
                self::query('status', ['type' => 'string', 'enum' => ['pending', 'approved', 'rejected'], 'default' => 'pending'], 'Which'),
                self::query('limit', ['type' => 'integer', 'minimum' => 1, 'maximum' => 500, 'default' => 100], 'How many'),
            ], responses: ['200' => self::ok('ContactQueue')], permission: 'MODERATOR')],
            ['POST', '/moderation/contacts/{id}/approve', self::op('approveContact', 'contacts', 'Approve a contact', 'Approve an email address only if it is plainly the organizer\'s (a group or event address, or one it publishes for contact), not a person\'s private address.', parameters: [$id('contact')], responses: ['200' => self::ok('ContactReviewed'), '404' => self::ref('NotFound')], permission: 'MODERATOR', write: true)],
            ['POST', '/moderation/contacts/{id}/reject', self::op('rejectContact', 'contacts', 'Reject a contact', 'With {"block": true} (email only), the address is also never emailed by the site\'s contact emails.', parameters: [$id('contact')], body: self::object(['block' => ['type' => 'boolean', 'default' => false, 'description' => 'Also block the address']], []), responses: ['200' => self::ok('ContactReviewed'), '404' => self::ref('NotFound')], permission: 'MODERATOR', write: true)],

            // Moderator comments
            ['GET', '/events/{id}/comments', self::op('listEventComments', 'comments', 'An event\'s moderator comments', 'The comments, oldest first, with whether you had read each. Reading them marks them read, unless markRead=false.', parameters: [$id('event'), $markRead], responses: ['200' => self::ok('CommentList'), '404' => self::ref('NotFound')], permission: 'MODERATOR')],
            ['POST', '/events/{id}/comments', self::op('createEventComment', 'comments', 'Comment on an event', 'Adds a comment to the event\'s feed. Only moderators and admins see it; it is read by you, and unread for every other moderator until they read it.', parameters: [$id('event')], body: 'CommentCreate', responses: ['201' => self::ok('CommentPosted', 'Posted'), '404' => self::ref('NotFound')], permission: 'MODERATOR', write: true, idempotent: true)],
            ['GET', '/organizers/{id}/comments', self::op('listOrganizerComments', 'comments', 'An organizer\'s moderator comments', 'The comments, oldest first, with whether you had read each. Reading them marks them read, unless markRead=false.', parameters: [$id('organizer'), $markRead], responses: ['200' => self::ok('CommentList'), '404' => self::ref('NotFound')], permission: 'MODERATOR')],
            ['POST', '/organizers/{id}/comments', self::op('createOrganizerComment', 'comments', 'Comment on an organizer', 'Adds a comment to the organizer\'s feed. Only moderators and admins see it.', parameters: [$id('organizer')], body: 'CommentCreate', responses: ['201' => self::ok('CommentPosted', 'Posted'), '404' => self::ref('NotFound')], permission: 'MODERATOR', write: true, idempotent: true)],
            ['GET', '/moderation/inbox', self::op('getModeratorInbox', 'comments', 'Your moderator inbox', 'Comments on every event and organizer, newest first: by default only those you have not read. Listing does not mark them read: read the item\'s feed, or POST /moderation/inbox/read. Page with before=nextBefore.', parameters: [
                self::query('unread', ['type' => 'boolean', 'default' => true], 'Only comments you have not read; false for all'),
                self::query('limit', ['type' => 'integer', 'minimum' => 1, 'maximum' => 200, 'default' => 50], 'How many'),
                self::query('before', ['type' => 'integer', 'minimum' => 1], 'Only comments older than this comment id (nextBefore from the last page)'),
            ], responses: ['200' => self::ok('Inbox')], permission: 'MODERATOR')],
            ['POST', '/moderation/inbox/read', self::op('markCommentsRead', 'comments', 'Mark comments read', 'Marks the comments given, or every comment, read for you.', body: self::object([
                'ids' => ['type' => 'array', 'items' => ['type' => 'integer', 'minimum' => 1], 'maxItems' => 500, 'description' => 'Comment ids'],
                'all' => ['type' => 'boolean', 'description' => 'true to mark every comment read'],
            ], []) + ['additionalProperties' => false, 'minProperties' => 1], responses: ['200' => self::ok(self::object(['ok' => ['const' => true], 'markedRead' => ['type' => 'integer', 'description' => 'How many were newly marked read'], 'unreadCount' => ['type' => 'integer']]))], permission: 'MODERATOR', write: true)],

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

            ['GET', '/lpps.json', self::op('lppsExport', 'feeds', 'LPPS v2.2 export of every public organizer', 'An LPPS v2.2 document (https://github.com/jamesread/lan-party-publishing-standard) with lanlist as publisher, every public organizer with matching events in `organisations`, and `provenance` on each record. Upcoming, published, not cancelled events by default. Send the service account token as `X-API-Key` or a bearer token.', parameters: $lppsParams, responses: $lppsResponses, permission: 'LPPS_EXPORT')],
            ['GET', '/organizers/{id}/lpps.json', self::op('lppsOrganizerExport', 'feeds', 'LPPS v2.2 export of one organizer', 'As /lpps.json, for one public organizer, in `organisation`. 404 for an organizer that is not public.', parameters: [$id('organizer'), ...$lppsParams], responses: $lppsResponses + ['404' => self::ref('NotFound')], permission: 'LPPS_EXPORT')],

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
        bool $idempotent = false,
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
        if ($idempotent) {
            $parameters[] = ['$ref' => '#/components/parameters/IdempotencyKey'];
            $responses += [
                '400' => self::ref('BadRequest'),
                '409' => self::ref('Conflict'),
                '422' => self::ref('Invalid'),
            ];
            foreach ($responses as $status => $response) {
                if ((int) $status < 300 && isset($response['content'])) {
                    $responses[$status]['headers'] = ['Idempotent-Replayed' => ['$ref' => '#/components/headers/IdempotentReplayed']];
                }
            }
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

    /** @param array<string, mixed> $extra more properties of each candidate */
    private static function candidatesOf(string $key, string $schema, array $extra = []): array
    {
        return self::object([
            'ok' => ['const' => true],
            'candidates' => ['type' => 'array', 'maxItems' => 10, 'items' => self::object([
                'score' => ['type' => 'integer', 'minimum' => 40, 'maximum' => 100],
                'reasons' => ['type' => 'array', 'items' => ['type' => 'string']],
                ...$extra,
                $key => self::schemaRef($schema),
            ])],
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
        $writeDate = ['type' => 'string', 'description' => 'Local time at the venue, `YYYY-MM-DD HH:MM`; or `YYYY-MM-DD` with datePrecision `date`', 'examples' => ['2027-03-12 18:00']];
        $nullableChoice = static fn (array $values, string $description): array => ['type' => ['integer', 'null'], 'enum' => [...$values, null], 'description' => $description];
        $organizerRef = self::object(['id' => $int, 'title' => $string]);
        $localDate = ['type' => 'string', 'description' => 'Local time at the venue: `YYYY-MM-DD HH:MM:SS`, or `YYYY-MM-DD` when datePrecision is `date`', 'examples' => ['2027-03-12 18:00:00', '2027-03-12']];
        $ticketStatus = ['type' => ['string', 'null'], 'enum' => ['not_released', 'open', 'sold_out', 'closed', null], 'description' => 'Where ticket sales stand; null when not known. sold_out and closed clear the moderators\' "No tickets defined" issue.'];
        $timezone = ['type' => ['string', 'null'], 'description' => 'An IANA time zone, such as "Europe/Paris"', 'examples' => ['Europe/Paris']];
        $addressParts = [
            'streetAddress' => [255, 'Street and number, e.g. "12 Rue de la Paix"'],
            'locality' => [100, 'Town or city'],
            'region' => [100, 'Region, county or state'],
            'postalCode' => [20, 'Postcode or ZIP code, where the country has them'],
        ];
        $addressIn = [];
        $addressOut = [];
        foreach ($addressParts as $field => [$max, $description]) {
            $addressIn[$field] = ['type' => ['string', 'null'], 'maxLength' => $max, 'description' => $description . '. Optional; null or "" clears it.'];
            $addressOut[$field] = self::NULLABLE_STRING + ['description' => $description];
        }
        $addressOut['address'] = self::NULLABLE_STRING + ['description' => 'The address parts on one line (the country is separate), or null when there are none'];
        $userRef = self::object(['id' => $int, 'username' => $string]);
        $eventWriteFields = [
            'title' => ['type' => 'string', 'minLength' => 5, 'maxLength' => 128],
            'dateStart' => $writeDate,
            'dateFinish' => $writeDate + ['description' => 'Not before dateStart. Local time at the venue.'],
            'datePrecision' => ['type' => 'string', 'enum' => ['datetime', 'date'], 'default' => 'datetime', 'description' => '`date` when the dates are known but the hours are not: the times are dropped (stored as 00:00 and 23:59) and the site shows dates only.'],
            'website' => ['type' => ['string', 'null'], 'maxLength' => 256, 'description' => 'An http(s) URL'],
            'venue' => self::NULLABLE_INT,
            'organizer' => self::NULLABLE_INT + ['description' => 'Creating: only with CREATE_EVENTS. Editing: only with MODERATE_EVENTS, and a published event must keep an organizer.'],
            'published' => ['type' => 'boolean', 'description' => 'Creating: false saves it unpublished; true publishes it (see the operation). Editing: needs TOGGLE_EVENT_PUBLISHED, and an organizer to publish.'],
            'showers' => $nullableChoice([0, 1, 2], '0 not at venue, 1 at venue, 2 in private rooms'),
            'sleeping' => $nullableChoice([0, 1, 2, 3, 4, 5, 6], '0 not arranged, 1 not overnight, 2 private rooms, 3 indoors, 4 indoors and camping, 5 indoors, camping and private rooms, 6 indoors with camping and hotels nearby'),
            'alcohol' => $nullableChoice([0, 1, 2, 3], '0 not allowed, 1 bring your own, 2 bar, 3 bar and bring your own'),
            'smoking' => $nullableChoice([0, 1], '0 outside the venue, 1 smoking area'),
            'ageRestrictions' => ['type' => ['string', 'null'], 'enum' => ['Over 18s Only', 'Under 18s must be accompanied', 'Under 18s require parents consent', null]],
            'numberOfSeats' => ['type' => ['integer', 'null'], 'minimum' => 0, 'maximum' => 100000],
            'networkMbps' => ['type' => ['integer', 'null'], 'minimum' => 0, 'maximum' => 1000000],
            'internetMbps' => ['type' => ['integer', 'null'], 'minimum' => 0, 'maximum' => 1000000],
            'blurb' => ['type' => ['string', 'null'], 'maxLength' => 20000],
            'ticketUrl' => ['type' => ['string', 'null'], 'maxLength' => 1024, 'description' => 'Where to buy tickets or register, http(s)'],
            'ticketStatus' => $ticketStatus,
            'tickets' => ['type' => 'array', 'maxItems' => 20, 'description' => 'The ticket types and prices. Replaces all the event\'s tickets; [] removes them.', 'items' => [
                'type' => 'object',
                'additionalProperties' => false,
                'properties' => [
                    'title' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 64],
                    'cost' => ['type' => 'number', 'minimum' => 0, 'maximum' => 100000, 'description' => '0 for free'],
                    'currency' => ['type' => 'string', 'pattern' => '^[A-Z]{3}$'],
                ],
                'required' => ['title', 'cost', 'currency'],
            ]],
        ];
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
            'VenueRef' => self::object(['id' => $int, 'title' => $string, 'country' => self::NULLABLE_STRING, 'lat' => self::NULLABLE_NUMBER, 'lng' => self::NULLABLE_NUMBER, 'timezone' => self::NULLABLE_STRING, ...$addressOut]),
            'Event' => self::object([
                'id' => $int,
                'title' => $string,
                'published' => $bool,
                'url' => $string + ['description' => 'Its page on lanlist.info'],
                'dateStart' => $localDate,
                'dateFinish' => $localDate,
                'datePrecision' => ['type' => 'string', 'enum' => ['datetime', 'date'], 'description' => '`date` when the hours are not announced'],
                'timezone' => self::NULLABLE_STRING + ['description' => 'The venue\'s IANA time zone, or null when not known'],
                'dateStartUtc' => self::NULLABLE_STRING + ['description' => 'dateStart in UTC (ISO 8601), when the time zone and times are known'],
                'dateFinishUtc' => self::NULLABLE_STRING + ['description' => 'dateFinish in UTC (ISO 8601), when the time zone and times are known'],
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
                'ticketUrl' => self::NULLABLE_STRING,
                'ticketStatus' => $ticketStatus,
                'tickets' => ['type' => 'array', 'items' => self::schemaRef('Ticket')],
                'blurb' => self::NULLABLE_STRING,
                'createdDate' => $nullableDateTime,
                'lastVerification' => self::nullable('Verification') + ['description' => 'The latest check. Only for those who may see verifications (moderators, and those who may edit the event)'],
            ], [
                'id', 'title', 'published', 'url', 'dateStart', 'dateFinish', 'datePrecision', 'timezone', 'dateStartUtc', 'dateFinishUtc', 'website', 'organizer', 'venue',
                'showers', 'showersText', 'sleeping', 'sleepingText', 'alcohol', 'alcoholText', 'smoking', 'smokingText', 'ageRestrictions', 'numberOfSeats', 'networkMbps', 'internetMbps',
                'ticketsNotReleasedUntil', 'ticketUrl', 'ticketStatus', 'tickets', 'blurb', 'createdDate',
            ]),
            'Ticket' => self::object([
                'title' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 64, 'examples' => ['Standard', 'Early bird']],
                'cost' => ['type' => ['number', 'null'], 'minimum' => 0, 'maximum' => 100000, 'description' => '0 for free'],
                'currency' => ['type' => ['string', 'null'], 'pattern' => '^[A-Z]{3}$', 'examples' => ['EUR']],
            ]),
            'EventCreate' => [
                'type' => 'object',
                'additionalProperties' => false,
                'properties' => $eventWriteFields,
                'required' => ['title', 'dateStart', 'dateFinish'],
            ],
            'EventPatch' => [
                'type' => 'object',
                'additionalProperties' => false,
                'properties' => $eventWriteFields,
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
                'lastVerification' => self::nullable('Verification') + ['description' => 'The latest check. Only for those who may see verifications (moderators, and those who may edit the organizer)'],
            ], ['id', 'title', 'published', 'url', 'websiteUrl', 'steamGroupUrl', 'discordInviteUrl', 'genericEmail', 'lppsUrl', 'blurb', 'assumedStale', 'lastChecked', 'useFavicon', 'faviconRefetch', 'lppsAdminDisabled', 'created']),
            'OrganizerCreate' => [
                'type' => 'object',
                'additionalProperties' => false,
                'properties' => [
                    'title' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 128, 'description' => 'Unique'],
                    'websiteUrl' => ['type' => 'string', 'maxLength' => 255],
                    'blurb' => ['type' => 'string', 'maxLength' => 1024],
                ],
                'required' => ['title'],
            ],
            'OrganizerPatch' => [
                'type' => 'object',
                'additionalProperties' => false,
                'properties' => [
                    'title' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 128],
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
            'Venue' => self::object(['id' => $int, 'title' => $string, 'url' => $string, 'country' => self::NULLABLE_STRING, 'lat' => self::NULLABLE_NUMBER, 'lng' => self::NULLABLE_NUMBER, 'timezone' => self::NULLABLE_STRING + ['description' => 'IANA time zone; event dates at the venue are local to it'], ...$addressOut]),
            'VenueCreate' => [
                'type' => 'object',
                'additionalProperties' => false,
                'properties' => [
                    'title' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 48],
                    'lat' => ['type' => 'number', 'minimum' => -90, 'maximum' => 90],
                    'lng' => ['type' => 'number', 'minimum' => -180, 'maximum' => 180],
                    'country' => ['type' => 'string', 'description' => 'A name from GET /countries'],
                    'timezone' => $timezone,
                    ...$addressIn,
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
                    'timezone' => $timezone,
                    ...$addressIn,
                ],
            ],
            'Verification' => self::object([
                'id' => $int,
                'outcome' => $string,
                'sourceUrl' => self::NULLABLE_STRING,
                'note' => self::NULLABLE_STRING,
                'checkedAt' => $dateTime + ['description' => 'When the check was made, UTC'],
                'recordedAt' => $dateTime,
                'recordedBy' => ['oneOf' => [$userRef, ['type' => 'null']]],
            ]),
            'VerificationCreate' => [
                'type' => 'object',
                'additionalProperties' => false,
                'properties' => [
                    'outcome' => ['type' => 'string', 'description' => 'Events: details_confirmed, details_changed, postponed, cancelled, source_unreachable. Organizers: upcoming_events_listed, no_upcoming_events, details_confirmed, website_unreachable, organizer_inactive.'],
                    'sourceUrl' => ['type' => ['string', 'null'], 'maxLength' => 1024, 'description' => 'The page checked, http(s)'],
                    'note' => ['type' => ['string', 'null'], 'maxLength' => 1024, 'description' => 'What was seen, briefly'],
                    'checkedAt' => ['type' => 'string', 'description' => 'When the check was made, UTC (`YYYY-MM-DD HH:MM`); default now. Not in the future.'],
                ],
                'required' => ['outcome'],
            ],
            'VerificationList' => self::object([
                'ok' => ['const' => true],
                'items' => ['type' => 'array', 'items' => self::schemaRef('Verification')],
                'outcomes' => ['type' => 'object', 'additionalProperties' => $string, 'description' => 'The outcomes allowed, and what each means'],
            ]),
            'VerificationRecorded' => self::object([
                'ok' => ['const' => true],
                'verification' => self::schemaRef('Verification'),
                'organizerLastChecked' => $nullableDateTime + ['description' => 'Organizers only: lastChecked after recording'],
            ], ['ok', 'verification']),
            'Contact' => self::object([
                'id' => $int,
                'kind' => ['type' => 'string', 'enum' => ['email', 'phone', 'contact_url']],
                'value' => $string + ['description' => 'Email addresses are stored in lower case'],
                'label' => self::NULLABLE_STRING,
                'sourceUrl' => self::NULLABLE_STRING + ['description' => 'The page it was found on'],
                'note' => self::NULLABLE_STRING,
                'status' => ['type' => 'string', 'enum' => ['pending', 'approved', 'rejected']],
                'suppressed' => $bool + ['description' => 'The address unsubscribed or was blocked: it is never emailed'],
                'addedAt' => $dateTime + ['description' => 'UTC'],
                'addedBy' => ['oneOf' => [$userRef, ['type' => 'null']]],
                'reviewedAt' => $nullableDateTime,
                'reviewedBy' => ['oneOf' => [$userRef, ['type' => 'null']]],
                'lastEmailedAt' => $nullableDateTime + ['description' => 'When the site last emailed this contact, UTC'],
            ]),
            'ContactCreate' => [
                'type' => 'object',
                'additionalProperties' => false,
                'properties' => [
                    'kind' => ['type' => 'string', 'enum' => ['email', 'phone', 'contact_url']],
                    'value' => ['type' => 'string', 'description' => 'The address, number (digits, spaces, ( ) . - and an optional leading +) or http(s) URL'],
                    'label' => ['type' => ['string', 'null'], 'maxLength' => 64, 'description' => 'e.g. "Bookings"'],
                    'sourceUrl' => ['type' => ['string', 'null'], 'maxLength' => 1024, 'description' => 'The http(s) page it was found on. Required unless you are a moderator or a member of the organizer: emails to the address say where it came from'],
                    'note' => ['type' => ['string', 'null'], 'maxLength' => 1024],
                ],
                'required' => ['kind', 'value'],
            ],
            'ContactList' => self::object([
                'ok' => ['const' => true],
                'items' => ['type' => 'array', 'items' => self::schemaRef('Contact')],
                'kinds' => ['type' => 'object', 'additionalProperties' => $string],
            ]),
            'ContactAdded' => self::object(['ok' => ['const' => true], 'created' => $bool + ['description' => 'false when the organizer already had it'], 'contact' => self::schemaRef('Contact')]),
            'ContactReviewed' => self::object(['ok' => ['const' => true], 'contact' => self::schemaRef('Contact')]),
            'ContactQueue' => self::object([
                'ok' => ['const' => true],
                'items' => ['type' => 'array', 'items' => ['allOf' => [self::schemaRef('Contact'), self::object(['organizer' => self::object(['id' => $int, 'title' => self::NULLABLE_STRING])])]]],
                'pendingCount' => $int,
            ]),
            'Comment' => self::object([
                'id' => $int,
                'body' => $string + ['description' => 'Plain text'],
                'postedAt' => $dateTime + ['description' => 'UTC'],
                'author' => self::object(['id' => $int, 'username' => self::NULLABLE_STRING]),
                'isRead' => $bool + ['description' => 'Whether you had read it'],
            ]),
            'CommentCreate' => self::object(['body' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 4000, 'description' => 'Plain text; line breaks are kept']], ['body']),
            'CommentList' => self::object([
                'ok' => ['const' => true],
                'items' => ['type' => 'array', 'items' => self::schemaRef('Comment')],
                'markedRead' => $int + ['description' => 'How many this request marked read'],
                'unreadCount' => $int + ['description' => 'Your unread comments, everywhere'],
            ]),
            'CommentPosted' => self::object(['ok' => ['const' => true], 'comment' => self::schemaRef('Comment')]),
            'Inbox' => self::object([
                'ok' => ['const' => true],
                'items' => ['type' => 'array', 'items' => ['allOf' => [self::schemaRef('Comment'), self::object(['about' => self::object([
                    'type' => ['type' => 'string', 'enum' => ['event', 'organizer']],
                    'id' => $int,
                    'title' => self::NULLABLE_STRING + ['description' => 'Null if it has been deleted'],
                    'url' => self::NULLABLE_STRING + ['description' => 'Its page on the site'],
                ])])]]],
                'unreadCount' => $int,
                'nextBefore' => self::NULLABLE_INT + ['description' => 'Pass as before for the next page; null on the last'],
            ]),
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
                    'unreadComments' => $int + ['description' => 'Moderator comments you have not read (GET /moderation/inbox)'],
                    'pendingContacts' => $int + ['description' => 'Organizer contacts waiting for approval (GET /moderation/contacts)'],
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
