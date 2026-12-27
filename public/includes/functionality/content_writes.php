<?php

/**
 * Creating and editing events, organizers and venues, shared by the forms (FormNewEvent,
 * FormEditEvent, FormNewOrganizer, FormEditOrganizer, FormNewVenue, FormEditVenue) and the JSON
 * API (Lanlist\Api\V1\ContentController), so both follow the same rules: who may do what, what
 * gets published, and the notifications and audit entries that follow.
 *
 * They act as the logged-in user (a person, or a service account using a token), and take values
 * already validated by the caller.
 */

use libAllure\Logger;
use libAllure\Session;

require_once __DIR__ . '/edit_notifications.php';

/**
 * Who a new event belongs to, and whether it is published, unless the caller says otherwise:
 * with CREATE_EVENTS, $requestedOrganizer (published when there is one); otherwise the user's own
 * organizer (published if that is), or none, unpublished.
 *
 * @return array{organizer: ?int, published: bool, keepsVenue: bool}
 */
function lanlistNewEventPlacement(mixed $requestedOrganizer): array
{
    $user = Session::getUser();

    if ($user->hasPriv('CREATE_EVENTS')) {
        $organizerId = (int) ($requestedOrganizer ?? 0) ?: null;

        // An event needs an organizer before it can be published (lanlistEventPublishBlockers()).
        return ['organizer' => $organizerId, 'published' => $organizerId !== null, 'keepsVenue' => true];
    }

    if ($user->getData('organization') != null) {
        $organizer = fetchOrganizer($user->getData('organization'));

        return ['organizer' => (int) $organizer['id'], 'published' => !empty($organizer['published']), 'keepsVenue' => true];
    }

    return ['organizer' => null, 'published' => false, 'keepsVenue' => false];
}

/**
 * With datePrecision 'date' (hours not announced) the times are dropped: the start is stored at 00:00
 * and the finish at 23:59, so a one-day event still lasts a day and the checks see a real duration.
 *
 * @param array<string, mixed> $fields with dateStart, dateFinish and maybe datePrecision
 * @return array<string, mixed>
 */
function lanlistApplyDatePrecision(array $fields): array
{
    if (($fields['datePrecision'] ?? null) === 'date') {
        foreach (['dateStart' => '00:00:00', 'dateFinish' => '23:59:00'] as $field => $time) {
            if (is_string($fields[$field] ?? null) && strlen($fields[$field]) >= 10) {
                $fields[$field] = substr($fields[$field], 0, 10) . ' ' . $time;
            }
        }
    }

    return $fields;
}

/** Columns a new event may set besides title, dates, website, organizer and venue. */
const LANLIST_EVENT_CREATE_EXTRA_FIELDS = ['showers', 'sleeping', 'ageRestrictions', 'smoking', 'alcohol', 'numberOfSeats', 'networkMbps', 'internetMbps', 'blurb', 'datePrecision', 'ticketUrl', 'ticketStatus'];

/**
 * Creates an event, placed by lanlistNewEventPlacement(). Optional keys: LANLIST_EVENT_CREATE_EXTRA_FIELDS,
 * 'tickets' (see lanlistReplaceEventTickets()) and 'published': false keeps it unpublished, true
 * publishes it (the caller checks the user may; it needs an organizer).
 *
 * @param array{title: mixed, dateStart: mixed, dateFinish: mixed, website: mixed, organizer?: mixed, venue?: mixed, published?: ?bool, tickets?: list<array{title: string, cost: float, currency: string}>} $in
 * @return array{id: int, published: bool, organizer: ?int}
 */
function lanlistCreateEvent(array $in): array
{
    global $db;

    $in = lanlistApplyDatePrecision($in);
    $user = Session::getUser();
    $placement = lanlistNewEventPlacement($in['organizer'] ?? null);
    $organizerId = $placement['organizer'];
    $published = isset($in['published']) ? $in['published'] && $organizerId !== null : $placement['published'];

    $columns = [
        'title' => $in['title'],
        'dateStart' => $in['dateStart'],
        'dateFinish' => $in['dateFinish'],
        'organizer' => $organizerId,
        'venue' => $placement['keepsVenue'] ? ($in['venue'] ?? null) : null,
        'published' => $published ? 1 : 0,
        'website' => $in['website'],
        'createdBy' => $user->getId(),
    ];
    foreach (LANLIST_EVENT_CREATE_EXTRA_FIELDS as $column) {
        if (array_key_exists($column, $in)) {
            $columns[$column] = $in[$column];
        }
    }

    $stmt = $db->prepare('INSERT INTO events (' . implode(', ', array_keys($columns)) . ', createdDate) VALUES (:' . implode(', :', array_keys($columns)) . ', now())');
    foreach ($columns as $column => $value) {
        $stmt->bindValue(':' . $column, $value);
    }
    $stmt->execute();
    $eventId = (int) $db->lastInsertId();

    if (!empty($in['tickets'])) {
        lanlistReplaceEventTickets($eventId, $in['tickets']);
    }

    if ($organizerId) {
        lanlistSendNewEventNotifications($eventId, (int) $user->getId(), $user->getUsername(), (int) $user->getData('group'));
    }

    Logger::messageDebug('Event ' . $in['title'] . ' created by: ' . $user->getUsername(), 'CREATE_EVENT');

    return ['id' => $eventId, 'published' => $published, 'organizer' => $organizerId];
}

/** The columns lanlistUpdateEvent() always sets. */
const LANLIST_EVENT_EDIT_FIELDS = ['title', 'venue', 'dateStart', 'dateFinish', 'website', 'showers', 'sleeping', 'ageRestrictions', 'smoking', 'alcohol', 'numberOfSeats', 'networkMbps', 'internetMbps', 'blurb', 'organizer'];

/** The columns lanlistUpdateEvent() sets only when given. */
const LANLIST_EVENT_OPTIONAL_EDIT_FIELDS = ['datePrecision', 'ticketUrl', 'ticketStatus'];

/**
 * Saves an event's editable fields. $fields has every key of LANLIST_EVENT_EDIT_FIELDS, and may have
 * those of LANLIST_EVENT_OPTIONAL_EDIT_FIELDS and 'tickets' (which replaces the event's tickets).
 * organizer is only changed with MODERATE_EVENTS.
 *
 * @param array<string, mixed> $fields
 * @throws \libAllure\exceptions\SimpleFatalError when the user may not edit this event
 */
function lanlistUpdateEvent(int $eventId, array $fields): void
{
    global $db;

    $before = lanlistFetchEventRow($eventId);
    if ($before === null || !canEditEvent($before['organizer'])) {
        throw new \libAllure\exceptions\SimpleFatalError('You do not have permission to edit this event.');
    }

    if (!Session::hasPriv('MODERATE_EVENTS')) {
        $fields['organizer'] = $before['organizer'];
    }
    $fields = lanlistApplyDatePrecision($fields);

    $columns = LANLIST_EVENT_EDIT_FIELDS;
    foreach (LANLIST_EVENT_OPTIONAL_EDIT_FIELDS as $column) {
        if (array_key_exists($column, $fields)) {
            $columns[] = $column;
        }
    }

    $set = [];
    foreach ($columns as $column) {
        $set[] = $column . ' = :' . $column;
    }
    $stmt = $db->prepare('UPDATE events SET ' . implode(', ', $set) . ' WHERE id = :id');
    foreach ($columns as $column) {
        $stmt->bindValue(':' . $column, $fields[$column]);
    }
    $stmt->bindValue(':id', $eventId);
    $stmt->execute();

    $after = lanlistFetchEventRow($eventId);
    $changes = lanlistCollectEventEditChanges($before, $after ?? []);

    if (array_key_exists('tickets', $fields)) {
        $ticketsBefore = lanlistDescribeEventTickets(lanlistFetchEventTickets($eventId));
        lanlistReplaceEventTickets($eventId, $fields['tickets']);
        $ticketsAfter = lanlistDescribeEventTickets(lanlistFetchEventTickets($eventId));
        if ($ticketsBefore !== $ticketsAfter) {
            $changes[] = ['label' => 'Tickets', 'old' => $ticketsBefore, 'new' => $ticketsAfter];
        }
    }

    lanlistSendEventEditNotifications($eventId, Session::getUser()->getUsername(), $changes);

    Logger::messageAudit('Event ' . $fields['title'] . ' (' . $eventId . ') edited by: ' . Session::getUser()->getUsername() . '. ' . lanlistDescribeEditChanges($changes), 'EDIT_EVENT');
}

/** @return list<array{id: int, title: string, cost: ?float, currency: ?string}> the event's tickets, in order */
function lanlistFetchEventTickets(int $eventId): array
{
    global $db;

    $stmt = $db->prepare('SELECT t.id, t.title, t.cost, t.currency FROM tickets t WHERE t.event = :event ORDER BY t.id');
    $stmt->bindValue(':event', $eventId);
    $stmt->execute();

    return array_map(static fn (array $t): array => [
        'id' => (int) $t['id'],
        'title' => (string) $t['title'],
        'cost' => $t['cost'] === null ? null : (float) $t['cost'],
        'currency' => $t['currency'] === null || $t['currency'] === '' ? null : (string) $t['currency'],
    ], $stmt->fetchAll(\PDO::FETCH_ASSOC));
}

/**
 * Replaces the event's tickets with $tickets, in that order.
 *
 * @param list<array{title: string, cost: float, currency: string}> $tickets
 */
function lanlistReplaceEventTickets(int $eventId, array $tickets): void
{
    global $db;

    $stmt = $db->prepare('DELETE FROM tickets WHERE event = :event');
    $stmt->bindValue(':event', $eventId);
    $stmt->execute();

    $stmt = $db->prepare('INSERT INTO tickets (event, title, cost, currency) VALUES (:event, :title, :cost, :currency)');
    foreach ($tickets as $ticket) {
        $stmt->bindValue(':event', $eventId);
        $stmt->bindValue(':title', $ticket['title']);
        $stmt->bindValue(':cost', $ticket['cost']);
        $stmt->bindValue(':currency', $ticket['currency']);
        $stmt->execute();
    }
}

/** @param list<array{title: string, cost: ?float, currency: ?string}> $tickets */
function lanlistDescribeEventTickets(array $tickets): string
{
    if ($tickets === []) {
        return '(none)';
    }

    return implode(', ', array_map(static fn (array $t): string => $t['title'] . ' ' . number_format((float) $t['cost'], 2, '.', '') . ' ' . $t['currency'], $tickets));
}

/** @return array<string, mixed>|null the events row as stored */
function lanlistFetchEventRow(int $eventId): ?array
{
    global $db;

    $stmt = $db->prepare('SELECT e.* FROM events e WHERE e.id = :id LIMIT 1');
    $stmt->bindValue(':id', $eventId);
    $stmt->execute();
    $row = $stmt->fetch(\PDO::FETCH_ASSOC);

    return is_array($row) ? $row : null;
}

/** Why an event may not have this organizer: a published event must keep one (lanlistEventPublishBlockers()). */
function lanlistEventOrganizerError(array $event, mixed $organizerId): ?string
{
    if (!empty($event['published']) && (int) $organizerId <= 0) {
        return 'A published event must have an organizer. Unpublish the event first to remove its organizer.';
    }

    return null;
}

function lanlistOrganizerTitleTaken(string $title, ?int $exceptId = null): bool
{
    global $db;

    $stmt = $db->prepare('SELECT id FROM organizers WHERE title = :title' . ($exceptId === null ? '' : ' AND id <> :id') . ' LIMIT 1');
    $stmt->bindValue(':title', $title);
    if ($exceptId !== null) {
        $stmt->bindValue(':id', $exceptId);
    }
    $stmt->execute();

    return (bool) $stmt->fetchColumn();
}

/**
 * Creates an organizer. With CREATE_ORGANIZERS it is published straight away; otherwise it is
 * unpublished, waiting for approval, and becomes the user's own organizer.
 *
 * @param array{title: mixed, websiteUrl: mixed, blurb: mixed} $in
 * @return array{id: int, published: bool}
 */
function lanlistCreateOrganizer(array $in): array
{
    global $db;

    $user = Session::getUser();
    $published = $user->hasPriv('CREATE_ORGANIZERS');

    $stmt = $db->prepare('INSERT INTO organizers (title, websiteUrl, published, blurb, useFavicon, faviconRefetch, created) VALUES (:title, :websiteUrl, :published, :blurb, 1, 1, now())');
    $stmt->bindValue(':title', $in['title']);
    $stmt->bindValue(':websiteUrl', $in['websiteUrl']);
    $stmt->bindValue(':blurb', $in['blurb']);
    $stmt->bindValue(':published', $published ? 1 : 0);
    $stmt->execute();
    $orgId = (int) $db->lastInsertId();

    if ($published) {
        Logger::messageAudit('Organizer ' . $in['title'] . ' (' . $orgId . ') created (published) by ' . $user->getUsername(), 'CREATE_ORGANIZER', ['relatedOrganizer' => $orgId]);
    } else {
        $stmt = $db->prepare('UPDATE users SET organization = :organization WHERE id = :userId LIMIT 1');
        $stmt->bindValue(':organization', $orgId);
        $stmt->bindValue(':userId', $user->getId());
        $stmt->execute();

        // Refresh the cached organizer.
        $user->getData('organization', false);
    }

    return ['id' => $orgId, 'published' => $published];
}

/** The columns lanlistUpdateOrganizer() sets (lppsAdminDisabled only for LPPS admins). */
const LANLIST_ORGANIZER_EDIT_FIELDS = ['published', 'title', 'websiteUrl', 'assumedStale', 'genericEmail', 'steamGroupUrl', 'discordInviteUrl', 'lppsUrl', 'blurb', 'useFavicon', 'faviconRefetch', 'lppsAdminDisabled'];

/**
 * Saves an organizer's editable fields. Without PUBLISH_ORGANIZERS an edit unpublishes it (it goes
 * back for approval); assumedStale changes only for moderators, lppsAdminDisabled only for LPPS admins.
 *
 * @param array<string, mixed> $fields every key of LANLIST_ORGANIZER_EDIT_FIELDS
 * @param callable(): list<array{label: string, old: string, new: string}>|null $afterSave runs after the
 *        update and before the notifications (the form saves the banner there); returns extra changes to report
 * @throws \libAllure\exceptions\SimpleFatalError when the user may not edit this organizer
 */
function lanlistUpdateOrganizer(int $organizerId, array $fields, ?callable $afterSave = null): void
{
    global $db;

    require_once __DIR__ . '/inline_edit.php';
    require_once __DIR__ . '/lpps.php';

    if (!lanlistUserCanEditOrganizer($organizerId)) {
        throw new \libAllure\exceptions\SimpleFatalError('You do not have permission to edit this organization.');
    }

    $user = Session::getUser();
    $before = fetchOrganizer($organizerId);
    $lppsAdmin = lanlistUserCanAdministerOrganizerLpps();

    $sql = 'UPDATE organizers SET published = :published, title = :title, websiteUrl = :websiteUrl, assumedStale = :assumedStale, genericEmail = :genericEmail, steamGroupUrl = :steamGroupUrl, discordInviteUrl = :discordInviteUrl, lppsUrl = :lppsUrl, blurb = :blurb, useFavicon = :useFavicon, faviconRefetch = :faviconRefetch';
    if ($lppsAdmin) {
        $sql .= ', lppsAdminDisabled = :lppsAdminDisabled';
    }
    $stmt = $db->prepare($sql . ' WHERE id = :id LIMIT 1');
    $stmt->bindValue(':id', $organizerId);
    $stmt->bindValue(':title', $fields['title']);
    $stmt->bindValue(':websiteUrl', $fields['websiteUrl']);
    $stmt->bindValue(':assumedStale', $user->hasPriv('MODERATOR') ? $fields['assumedStale'] : $before['assumedStale']);
    $stmt->bindValue(':genericEmail', $fields['genericEmail']);
    $stmt->bindValue(':steamGroupUrl', $fields['steamGroupUrl']);
    $stmt->bindValue(':discordInviteUrl', $fields['discordInviteUrl']);
    $stmt->bindValue(':lppsUrl', trim((string) $fields['lppsUrl']) ?: null);
    $stmt->bindValue(':blurb', $fields['blurb']);
    $stmt->bindValue(':useFavicon', $fields['useFavicon']);
    $stmt->bindValue(':faviconRefetch', $fields['faviconRefetch']);
    $stmt->bindValue(':published', $user->hasPriv('PUBLISH_ORGANIZERS') ? $fields['published'] : 0);
    if ($lppsAdmin) {
        $stmt->bindValue(':lppsAdminDisabled', $fields['lppsAdminDisabled'] ? 1 : 0);
    }
    $stmt->execute();

    $extraChanges = $afterSave === null ? [] : $afterSave();

    $after = fetchOrganizer($organizerId);
    lanlistSendOrganizerEditNotifications($organizerId, $user->getUsername(), array_merge(lanlistCollectOrganizerEditChanges($before, $after), $extraChanges));

    Logger::messageAudit('Organizer ' . $fields['title'] . ' (' . $organizerId . ') edited by: ' . $user->getUsername(), 'EDIT_ORGANIZER');
}

/**
 * $in['timezone'] (an IANA name, or null) is optional; without it the venue gets its country's time
 * zone when the country keeps one (lanlistTimezoneForCountry()).
 *
 * The address parts (LANLIST_VENUE_ADDRESS_FIELDS) are optional too.
 *
 * @param array{title: mixed, lat: mixed, lng: mixed, country: mixed, timezone?: ?string, streetAddress?: ?string, locality?: ?string, region?: ?string, postalCode?: ?string} $in
 */
function lanlistCreateVenue(array $in): int
{
    global $db;

    $stmt = $db->prepare('INSERT INTO venues (title, lat, lng, country, timezone, streetAddress, locality, region, postalCode) VALUES (:title, :lat, :lng, :country, :timezone, :streetAddress, :locality, :region, :postalCode)');
    foreach (array_keys(LANLIST_VENUE_ADDRESS_FIELDS) as $field) {
        $stmt->bindValue(':' . $field, lanlistBlankToNull($in[$field] ?? null));
    }
    $stmt->bindValue(':title', $in['title']);
    $stmt->bindValue(':lat', $in['lat']);
    $stmt->bindValue(':lng', $in['lng']);
    $stmt->bindValue(':country', $in['country']);
    $stmt->bindValue(':timezone', array_key_exists('timezone', $in) ? $in['timezone'] : lanlistTimezoneForCountry((string) $in['country']));
    $stmt->execute();
    $venueId = (int) $db->lastInsertId();

    Logger::messageAudit('Venue ' . $in['title'] . ' created by: ' . Session::getUser()->getUsername(), 'CREATE_VENUE');

    return $venueId;
}

/** Trimmed text, or null for nothing (so empty address parts are stored as NULL). */
function lanlistBlankToNull(mixed $value): ?string
{
    $value = trim((string) ($value ?? ''));

    return $value === '' ? null : $value;
}

function lanlistUserCanEditVenues(): bool
{
    return Session::hasPriv('EDIT_VENUE') || Session::hasPriv('SUPERUSER');
}

/**
 * $fields['timezone'] is optional: given, it is set (null clears it); otherwise a venue without one
 * gets its country's, as lanlistCreateVenue() does. Address parts are set only when given.
 *
 * @param array{title: mixed, lat: mixed, lng: mixed, country: mixed, timezone?: ?string} $fields
 * @throws \libAllure\exceptions\SimpleFatalError without EDIT_VENUE
 */
function lanlistUpdateVenue(int $venueId, array $fields): void
{
    global $db;

    if (!lanlistUserCanEditVenues()) {
        throw new \libAllure\exceptions\SimpleFatalError('You do not have permission to edit venues.');
    }

    $address = '';
    foreach (array_keys(LANLIST_VENUE_ADDRESS_FIELDS) as $field) {
        if (array_key_exists($field, $fields)) {
            $address .= ', ' . $field . ' = :' . $field;
        }
    }
    $given = array_key_exists('timezone', $fields);
    $stmt = $db->prepare('UPDATE venues SET title = :title, lat = :lat, lng = :lng, country = :country, timezone = ' . ($given ? ':timezone' : 'COALESCE(timezone, :timezone)') . $address . ' WHERE id = :id');
    foreach (array_keys(LANLIST_VENUE_ADDRESS_FIELDS) as $field) {
        if (array_key_exists($field, $fields)) {
            $stmt->bindValue(':' . $field, lanlistBlankToNull($fields[$field]));
        }
    }
    $stmt->bindValue(':timezone', $given ? $fields['timezone'] : lanlistTimezoneForCountry((string) $fields['country']));
    $stmt->bindValue(':title', $fields['title']);
    $stmt->bindValue(':lat', $fields['lat']);
    $stmt->bindValue(':lng', $fields['lng']);
    $stmt->bindValue(':country', $fields['country']);
    $stmt->bindValue(':id', $venueId);
    $stmt->execute();

    Logger::messageAudit('Venue ' . $fields['title'] . ' (' . $venueId . ') edited by: ' . Session::getUser()->getUsername(), 'EDIT_VENUE');
}
