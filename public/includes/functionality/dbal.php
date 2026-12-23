<?php

use libAllure\Session;
use libAllure\Database;

function fetchEventsFromOrganizerId($id)
{
    global $db;

    if (Session::isLoggedIn() && (Session::getUser()->hasPriv('SUPERUSER') || Session::getUser()->getData('organization') == $id)) {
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
        o.lppsAdminDisabled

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
 * @return list<array{id: int|string, username: string, lastLogin: ?string}>
 */
function fetchOrganizerAssociatedUsers(int $organizerId): array
{
    global $db;

    $stmt = $db->prepare('SELECT u.id, u.username, u.lastLogin FROM users u WHERE u.organization = :organizer');
    $stmt->bindValue(':organizer', $organizerId);
    $stmt->execute();

    return $stmt->fetchAll();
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
	v.country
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
	u.username AS createdByUsername,
	o.title AS organizerTitle, 
	o.id AS organizerId, 
        o.useFavicon,
        o.steamGroupUrl,
        o.discordInviteUrl,
	v.id AS venueId,
	v.title AS venueTitle,
	v.country,
	v.lat AS venueLat,
	v.lng AS venueLng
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
