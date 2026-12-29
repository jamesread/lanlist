<?php

use libAllure\Session;
use libAllure\Database;

function fetchEventsFromOrganizerId($id)
{
    global $db;

    if (Session::isLoggedIn() && (Session::getUser()->hasPriv('SUPERUSER') || lanlistUserBelongsToOrganizer($id))) {
        $sql = 'SELECT e.id, e.title, e.dateStart, e.dateFinish, e.published, e.organizer AS organizerId FROM events e WHERE e.organizer = :id ORDER BY e.dateStart';
    } else {
        $sql = 'SELECT e.id, e.title, e.dateStart, e.dateFinish, e.published, e.organizer AS organizerId FROM events e WHERE e.organizer = :id AND e.published = 1 ORDER BY e.dateStart';
    }

    $stmt = $db->prepare($sql);
    $stmt->bindValue(':id', $id);
    $stmt->execute();

        $events = normalizeEvents($stmt->fetchAll());

    return $events;
}

function fetchEventsFromVenueId($id)
{
    global $db;

    $sql = 'SELECT e.title, e.dateStart, e.dateFinish, e.id, o.id AS organizerId FROM events e LEFT JOIN venues v ON v.id = e.venue INNER JOIN organizers o ON e.organizer = o.id WHERE e.venue = v.id AND e.dateStart >= now() AND v.id = :venueId AND ' . lanlistSqlPublicVisibleEventJoinConditions('e');
    $stmt = $db->prepare($sql);
    $stmt->bindValue('venueId', $id);
        $stmt->execute();

        $events = normalizeEvents($stmt->fetchAll());

    return $events;
}

function fromRequestRequireInt($name)
{
    if (isset($_REQUEST[$name])) {
        return intval($_REQUEST[$name]);
    } else {
        throw new Exception('Required variable not set.');
    }
}

function fetchOrganizer($id)
{
    global $db;
    $sql = <<<SQL
SELECT 
	o.id,
	o.title,
	o.published,
	o.websiteUrl,
	o.assumedStale,
	o.steamGroupUrl,
	o.discordInviteUrl,
	o.blurb,
        o.genericEmail,
        o.useFavicon,
        o.faviconRefetch,
        o.validBanner,
        o.lppsUrl,
        o.lppsLastCrawl,
        o.lppsCrawlSuccess,
        o.lppsCrawlResult,
        o.lppsAdminDisabled,
        o.sourceType,
        o.sourcePublisherId,
        o.sourceUrl,
        o.sourceTermsUrl,
        o.sourceVia

FROM 
	organizers o
WHERE 
	o.id = :id
GROUP BY 
	o.id
LIMIT 1
SQL;
    $stmt = $db->prepare($sql);
    $stmt->bindValue(':id', intval($id));
    $stmt->execute();

    if ($stmt->numRows() == 0) {
        throw new Exception('Organizer not found');
    } else {
        return $stmt->fetchRow();
    }
}

/**
 * Users linked to an organizer (users.organization), for its "Associated users" list.
 *
 * @return list<array{id: int|string, username: string, lastLogin: ?string, dormant: bool}>
 */
function fetchOrganizerAssociatedUsers(int $organizerId): array
{
    global $db;

    $stmt = $db->prepare('SELECT u.id, u.username, u.lastLogin FROM users u WHERE u.organization = :organizer');
    $stmt->bindValue(':organizer', $organizerId);
    $stmt->execute();

    $users = $stmt->fetchAll();
    foreach ($users as &$user) {
        $user['dormant'] = lanlistUserIsDormant($user['lastLogin'] ?? null);
    }

    return $users;
}

/** Events starting in the future, published or not: the "has upcoming events" test used for nags and inactivity. */
function fetchOrganizerUpcomingEventCount(int $organizerId): int
{
    global $db;

    $stmt = $db->prepare('SELECT COUNT(*) AS upcoming FROM events e WHERE e.organizer = :organizer AND e.dateStart > NOW()');
    $stmt->bindValue(':organizer', $organizerId);
    $stmt->execute();
    $row = $stmt->fetchRow();

    return (int) (is_array($row) ? ($row['upcoming'] ?? 0) : 0);
}

/** Years without a login after which a user is "dormant": never nagged, and labelled for moderators. */
const LANLIST_DORMANT_USER_YEARS = 3;

/** A user who hasn't logged in for LANLIST_DORMANT_USER_YEARS years, or never has. */
function lanlistUserIsDormant(?string $lastLogin, ?int $now = null): bool
{
    if ($lastLogin === null || $lastLogin === '' || str_starts_with($lastLogin, '0000')) {
        return true;
    }

    $ts = strtotime($lastLogin);

    return $ts === false || $ts < strtotime('-' . LANLIST_DORMANT_USER_YEARS . ' years', $now ?? time());
}

/** The parts of a venue's address (venues columns) and their longest lengths. The country is venues.country. */
const LANLIST_VENUE_ADDRESS_FIELDS = ['streetAddress' => 255, 'locality' => 100, 'region' => 100, 'postalCode' => 20];

/**
 * A venue's address on one line, from the parts it has: "12 Rue de la Paix, Paris, Île-de-France, 75002".
 * $prefix reads prefixed keys, as fetchEvent() names them ("venue" → venueStreetAddress).
 *
 * @param array<string, mixed> $row
 */
function lanlistVenueAddressLine(array $row, string $prefix = ''): string
{
    $parts = [];
    foreach (array_keys(LANLIST_VENUE_ADDRESS_FIELDS) as $field) {
        $value = trim((string) ($row[$prefix === '' ? $field : $prefix . ucfirst($field)] ?? ''));
        if ($value !== '') {
            $parts[] = $value;
        }
    }

    return implode(', ', $parts);
}

function fetchVenue($id)
{
    global $db;

    $sql = <<<SQL
SELECT 
	v.id,
	v.title,
	v.lat,
	v.lng,
	v.country,
	v.timezone,
	v.streetAddress,
	v.locality,
	v.region,
	v.postalCode
FROM 
	venues v
WHERE 
	v.id = :id
LIMIT 1
SQL;

    $stmt = $db->prepare($sql);
    $stmt->bindValue(':id', intval($id), Database::PARAM_INT);
    $stmt->execute();

    if ($stmt->numRows() == 0) {
        throw new Exception('Venue not found ' . $id);
    }

    return $stmt->fetchRow();
}

function fetchEvent($id)
{
    global $db;

    $id = intval($id);

    $sql = <<<SQL
SELECT 
	e.id, 
	e.published, 
	e.title AS eventTitle, 
	e.website, 
	e.dateStart, 
	e.dateFinish, 
	e.priceOnDoor,
	e.priceInAdv,
	e.currency,
	e.showers,
	e.sleeping,
	e.smoking,
	e.alcohol,
	e.networkMbps,
	e.internetMbps,
	e.numberOfSeats,
	e.blurb,
	e.createdBy,
        e.createdDate,
        e.ageRestrictions,
        e.ticketsNotReleasedUntil,
        e.datePrecision,
        e.ticketUrl,
        e.ticketStatus,
        e.eventStatus,
        e.sourceType,
        e.sourcePublisherId,
        e.sourceUrl,
        e.sourceTermsUrl,
        e.sourceVia,
	u.username AS createdByUsername,
	o.title AS organizerTitle, 
	o.id AS organizerId, 
        o.websiteUrl AS organizerWebsiteUrl,
        o.useFavicon,
        o.steamGroupUrl,
        o.discordInviteUrl,
	v.id AS venueId,
	v.title AS venueTitle,
	v.country,
	v.lat AS venueLat,
	v.lng AS venueLng,
	v.timezone AS venueTimezone,
	v.streetAddress AS venueStreetAddress,
	v.locality AS venueLocality,
	v.region AS venueRegion,
	v.postalCode AS venuePostalCode
FROM 
	events e 
LEFT JOIN (users u) ON 
	e.createdBy = u.id
LEFT JOIN (organizers o) ON 
	e.organizer = o.id 
LEFT JOIN (venues v) ON 
	e.venue = v.id 
WHERE 
	e.id = :id LIMIT 1
SQL;

    $stmt = $db->prepare($sql);
    $stmt->bindValue(':id', $id, Database::PARAM_INT);
    $stmt->execute();

    if ($stmt->numRows() == 0) {
        throw new Exception('Event not found.');
    }

        $event = $stmt->fetchRow();
        $event = normalizeEvent($event);

	$sqlTickets = <<<SQL
SELECT
	t.id,
	t.cost,
	t.currency,
	t.event,
	t.title
FROM 
	tickets t
WHERE 
	t.event = :eventId
SQL;

	$stmt = $db->prepare($sqlTickets);
	$stmt->bindValue(':eventId', $id, Database::PARAM_INT);
	$stmt->execute();

	$event['tickets'] = $stmt->fetchAll();

    applyOrganizerPlatformInviteHrefs($event);

    return $event;
}

/**
 * Whether a user is an admin: in the admin group, or holding SUPERUSER through their primary group,
 * an extra group membership or a direct permission.
 */
function lanlistUserIsAdmin(int $userId): bool
{
    global $db;

    $stmt = $db->prepare(
        "SELECT 1 FROM users u WHERE u.id = :id AND (u.`group` = :adminGroup"
        . " OR EXISTS (SELECT 1 FROM privileges_g pg JOIN permissions p ON p.id = pg.permission WHERE pg.`group` = u.`group` AND p.`key` = 'SUPERUSER')"
        . " OR EXISTS (SELECT 1 FROM group_memberships gm JOIN privileges_g pg ON pg.`group` = gm.`group` JOIN permissions p ON p.id = pg.permission WHERE gm.user = u.id AND p.`key` = 'SUPERUSER')"
        . " OR EXISTS (SELECT 1 FROM privileges_u pu JOIN permissions p ON p.id = pu.permission WHERE pu.user = u.id AND p.`key` = 'SUPERUSER'))"
        . ' LIMIT 1'
    );
    $stmt->bindValue(':id', $userId, \PDO::PARAM_INT);
    $stmt->bindValue(':adminGroup', (int) ADMIN_GID, \PDO::PARAM_INT);
    $stmt->execute();

    return (bool) $stmt->fetchRow();
}

