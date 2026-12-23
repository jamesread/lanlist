<?php

/*
 * Event rows for display, the next events, ratings, map markers and edit rights.
 * Loaded for every page by misc.php.
 */

use libAllure\Session;

function normalizeEvents($events)
{
    foreach ($events as $k => $event) {
        $events[$k] = normalizeEvent($event);
    }

    return $events;
}

function normalizeEvent($event)
{
    $dateStart = date_create($event['dateStart']);
    $dateFinish = date_create($event['dateFinish']);

    $event['dateStartHuman'] = date_format($dateStart, 'D jS M Y');
    $event['dateFinishHuman'] = date_format($dateFinish, 'D jS M Y');
    $event['dayStartHuman'] = date_format($dateStart, 'D jS');
    $event['dayFinishHuman'] = date_format($dateFinish, 'D jS');
    $event['dateTag'] = date_format(date_create($event['dateStart']), 'M Y');
    // null when the organizer has no logo file, so callers (e.g. the map popup) skip the image.
    $event['bannerUrl'] = lanlistOrganizerHasLogo($event['organizerId'] ?? 0) ? getOrganizerLogoUrl($event['organizerId']) : null;
    $event['organizerHasFavicon'] = lanlistOrganizerHasFavicon($event['organizerId'] ?? 0);
    $event['organizerFaviconUrl'] = lanlistOrganizerFaviconUrl($event['organizerId'] ?? 0);
    $event['networkMbpsHuman'] = formatConnectionMbpsHuman($event['networkMbps'] ?? null);
    $event['internetMbpsHuman'] = formatConnectionMbpsHuman($event['internetMbps'] ?? null);

    return $event;
}

/** Human-readable Mbps for event pages; DB stays integer. Returns null when unknown/not set. */
function formatConnectionMbpsHuman($mbps): ?string
{
    if ($mbps === null || $mbps === '') {
        return null;
    }

    $n = (int) $mbps;

    if ($n === 0) {
        return 'None';
    }

    if ($n === 1000) {
        return 'Gigabit';
    }

    if ($n === 10000) {
        return '10-Gig';
    }

    return $n . ' Mbps';
}

function getListOfNextEvents($count = 10)
{
    global $db;

    $count = intval($count);

    $sql = 'SELECT e.id, e.title, e.dateStart, e.dateFinish, v.country, o.id AS organizerId, o.title AS organizerTitle, o.useFavicon FROM events e LEFT JOIN venues v ON e.venue = v.id LEFT JOIN organizers o ON e.organizer = o.id WHERE e.published = 1 AND e.dateFinish > now()' . lanlistSqlPublicOrganizerVisible('o') . ' ORDER BY dateStart ASC LIMIT ' . $count;

    $events = $db->query($sql)->fetchAll();
    $events = normalizeEvents($events);

    $eventsByMonth = [];

    foreach ($events as $event) {
        $tag = $event['dateTag'];

        if (!isset($eventsByMonth[$tag])) {
            $eventsByMonth[$tag] = [];
        }

        $eventsByMonth[$tag][] = $event;
    }

    return $eventsByMonth;
}

function getNextEvent($organizerId = null)
{
    global $db;

    if (empty($organizerId)) {
        $sql = 'SELECT e.id, e.title, e.dateStart FROM events e INNER JOIN organizers o ON e.organizer = o.id WHERE e.published = 1 AND e.dateStart > now()' . lanlistSqlPublicOrganizerVisible('o') . ' ORDER BY dateStart ASC limit 1';
        $result = $db->query($sql);

        return $result->fetchRow();
    } else {
        $sql = 'SELECT e.id, e.title FROM events e WHERE e.organizer = :organizer AND e.published = 1 AND e.dateStart > now() ORDER BY e.dateStart ASC LIMIT 1';
        $stmt = $db->prepare($sql);
        $stmt->bindValue(':organizer', $organizerId);
        $stmt->execute();

        return $stmt->fetchRow();
    }
}

function getEventRating($eventId)
{
    global $db;

    $sql = 'SELECT ((r.rat_venue + r.rat_vfm + r.rat_activities) / 3) AS avg FROM event_reviews r  WHERE r.event = :eventId';
    $stmt = $db->prepare($sql);
    $stmt->bindValue(':eventId', $eventId);
    $stmt->execute();

    $allRatings = $stmt->fetchAll();
    $allRatings = array_flatten($allRatings);

    if (count($allRatings) === 0) {
        return 0;
    } else {
        $average = (array_sum($allRatings) / count($allRatings));
    }

    return $average;
}

function jsForEvents()
{
    global $db;

    $sql = 'SELECT e.id, o.id AS organizerId, o.title AS organizerTitle, e.numberOfSeats, e.title AS eventTitle, v.lat as venueLat, v.lng as venueLng, e.dateStart, e.dateFinish, o.useFavicon FROM events e LEFT JOIN (venues v) ON e.venue = v.id LEFT JOIN (organizers o) ON e.organizer = o.id WHERE e.published = 1 AND e.dateFinish > now()' . lanlistSqlPublicOrganizerVisible('o') . ' ORDER BY e.dateStart DESC';
    $stmt = $db->prepare($sql);
    $stmt->execute();

    $events = normalizeEvents($stmt->fetchAll());

    foreach ($events as $event) {
        $json = json_encode($event);

        echo "addMarkerEvent({$json});\n";
    }
}

function jsMapMarker($event, $focus = false)
{
    $focus = intval($focus);

    $event = json_encode($event);

    return "addMarkerEvent({$event}, {$focus});";
}

function canEditEvent($eventOrganizerId) {
    if (!Session::isLoggedIn()) {
        return false;
    }

    if (Session::getUser()->hasPriv('MODERATE_EVENTS')) {
        return true;
    }

    if (Session::getUser()->getData('organization') == $eventOrganizerId) {
        return true;
    }

    if (empty($eventOrganizerId)) {
        return false;
    }

    return false;
}
