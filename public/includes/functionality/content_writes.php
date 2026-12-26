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
 * Creates an event. With CREATE_EVENTS it goes to $in['organizer'] (published when there is one);
 * otherwise to the user's own organizer (published if that is), or to none, unpublished.
 *
 * @param array{title: mixed, dateStart: mixed, dateFinish: mixed, website: mixed, organizer?: mixed, venue?: mixed} $in
 * @return array{id: int, published: bool, organizer: ?int}
 */
function lanlistCreateEvent(array $in): array
{
    global $db;

    $user = Session::getUser();
    $organizerId = null;
    $published = 0;
    $venue = $in['venue'] ?? null;

    if ($user->hasPriv('CREATE_EVENTS')) {
        $organizerId = (int) ($in['organizer'] ?? 0) ?: null;
        // An event needs an organizer before it can be published (lanlistEventPublishBlockers()).
        $published = $organizerId ? 1 : 0;
    } elseif ($user->getData('organization') != null) {
        $organizer = fetchOrganizer($user->getData('organization'));
        $organizerId = (int) $organizer['id'];
        $published = $organizer['published'] ? 1 : 0;
    } else {
        $venue = null;
    }

    $stmt = $db->prepare('INSERT INTO events (title, dateStart, dateFinish, organizer, venue, published, website, createdDate, createdBy) VALUES (:title, :dateStart, :dateFinish, :organizer, :venue, :published, :website, now(), :createdBy)');
    $stmt->bindValue(':title', $in['title']);
    $stmt->bindValue(':dateStart', $in['dateStart']);
    $stmt->bindValue(':dateFinish', $in['dateFinish']);
    $stmt->bindValue(':website', $in['website']);
    $stmt->bindValue(':createdBy', $user->getId());
    $stmt->bindValue(':organizer', $organizerId);
    $stmt->bindValue(':published', $published);
    $stmt->bindValue(':venue', $venue);
    $stmt->execute();
    $eventId = (int) $db->lastInsertId();

    if ($organizerId) {
        lanlistSendNewEventNotifications($eventId, (int) $user->getId(), $user->getUsername(), (int) $user->getData('group'));
    }

    Logger::messageDebug('Event ' . $in['title'] . ' created by: ' . $user->getUsername(), 'CREATE_EVENT');

    return ['id' => $eventId, 'published' => $published === 1, 'organizer' => $organizerId];
}

/** The columns lanlistUpdateEvent() sets. */
const LANLIST_EVENT_EDIT_FIELDS = ['title', 'venue', 'dateStart', 'dateFinish', 'website', 'showers', 'sleeping', 'ageRestrictions', 'smoking', 'alcohol', 'numberOfSeats', 'networkMbps', 'internetMbps', 'blurb', 'organizer'];

/**
 * Saves an event's editable fields. $fields has every key of LANLIST_EVENT_EDIT_FIELDS; organizer
 * is only changed with MODERATE_EVENTS.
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

    $set = [];
    foreach (LANLIST_EVENT_EDIT_FIELDS as $column) {
        $set[] = $column . ' = :' . $column;
    }
    $stmt = $db->prepare('UPDATE events SET ' . implode(', ', $set) . ' WHERE id = :id');
    foreach (LANLIST_EVENT_EDIT_FIELDS as $column) {
        $stmt->bindValue(':' . $column, $fields[$column]);
    }
    $stmt->bindValue(':id', $eventId);
    $stmt->execute();

    $after = lanlistFetchEventRow($eventId);
    $changes = lanlistCollectEventEditChanges($before, $after ?? []);
    lanlistSendEventEditNotifications($eventId, Session::getUser()->getUsername(), $changes);

    Logger::messageAudit('Event ' . $fields['title'] . ' (' . $eventId . ') edited by: ' . Session::getUser()->getUsername() . '. ' . lanlistDescribeEditChanges($changes), 'EDIT_EVENT');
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
 * @param array{title: mixed, lat: mixed, lng: mixed, country: mixed} $in
 */
function lanlistCreateVenue(array $in): int
{
    global $db;

    $stmt = $db->prepare('INSERT INTO venues (title, lat, lng, country) VALUES (:title, :lat, :lng, :country)');
    $stmt->bindValue(':title', $in['title']);
    $stmt->bindValue(':lat', $in['lat']);
    $stmt->bindValue(':lng', $in['lng']);
    $stmt->bindValue(':country', $in['country']);
    $stmt->execute();
    $venueId = (int) $db->lastInsertId();

    Logger::messageAudit('Venue ' . $in['title'] . ' created by: ' . Session::getUser()->getUsername(), 'CREATE_VENUE');

    return $venueId;
}

function lanlistUserCanEditVenues(): bool
{
    return Session::hasPriv('EDIT_VENUE') || Session::hasPriv('SUPERUSER');
}

/**
 * @param array{title: mixed, lat: mixed, lng: mixed, country: mixed} $fields
 * @throws \libAllure\exceptions\SimpleFatalError without EDIT_VENUE
 */
function lanlistUpdateVenue(int $venueId, array $fields): void
{
    global $db;

    if (!lanlistUserCanEditVenues()) {
        throw new \libAllure\exceptions\SimpleFatalError('You do not have permission to edit venues.');
    }

    $stmt = $db->prepare('UPDATE venues SET title = :title, lat = :lat, lng = :lng, country = :country WHERE id = :id');
    $stmt->bindValue(':title', $fields['title']);
    $stmt->bindValue(':lat', $fields['lat']);
    $stmt->bindValue(':lng', $fields['lng']);
    $stmt->bindValue(':country', $fields['country']);
    $stmt->bindValue(':id', $venueId);
    $stmt->execute();

    Logger::messageAudit('Venue ' . $fields['title'] . ' (' . $venueId . ') edited by: ' . Session::getUser()->getUsername(), 'EDIT_VENUE');
}
