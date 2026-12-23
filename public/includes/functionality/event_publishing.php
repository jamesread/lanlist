<?php

declare(strict_types=1);

/**
 * Single source of truth for publishing / unpublishing events.
 *
 * Every path that sets events.published = 1 must respect lanlistEventPublishBlockers():
 * misc.php?action=toggleEvent (viewEvent.php admin sidebar), json/setEventPublished.php
 * (moderator control panel button), FormNewEvent, FormEditEvent, and the LPPS sync (which publishes
 * through lanlistSetEventPublished(), see lpps_notifications.php).
 */

use libAllure\Logger;
use libAllure\Session;

/**
 * True when the event row (from fetchEvent() or EventsChecker, which use different column
 * names) has an organizer set. Organizer 0 is what FormEditEvent stores for "(null)".
 *
 * @param array<string, mixed> $event
 */
function lanlistEventHasOrganizer(array $event): bool
{
    $organizerId = $event['organizerId'] ?? $event['organizer'] ?? null;

    return !empty($organizerId) && (int) $organizerId > 0;
}

/**
 * Hard rules that prevent an event from being published, whichever path publishes it.
 *
 * @param array<string, mixed> $event
 * @return array<int, string> Human-readable reasons; empty when the event may be published.
 */
function lanlistEventPublishBlockers(array $event): array
{
    $blockers = [];

    if (!lanlistEventHasOrganizer($event)) {
        $blockers[] = 'An organizer must be set before this event can be published.';
    }

    return $blockers;
}

/**
 * Set an event's published state, enforcing publish blockers, logging, and emailing the
 * organizer's users (as toggleEvent always has).
 *
 * $actorUsername names who did it in the audit log and email; null means the logged-in user. The LPPS
 * sync passes its own name, and $notify = false for a new event, whose "New event" email covers it.
 *
 * @return array{ok: bool, published: bool, message: string}
 */
function lanlistSetEventPublished(int $eventId, bool $publish, ?string $actorUsername = null, bool $notify = true): array
{
    global $db;

    $actorUsername ??= Session::getUser()->getUsername();

    $eventBefore = fetchEvent($eventId);
    $wasPublished = !empty((int) ($eventBefore['published'] ?? 0));

    if ($wasPublished === $publish) {
        return [
            'ok' => true,
            'published' => $publish,
            'message' => 'Event ' . $eventBefore['eventTitle'] . ' is already ' . ($publish ? 'published' : 'unpublished') . '.',
        ];
    }

    if ($publish) {
        $blockers = lanlistEventPublishBlockers($eventBefore);
        if ($blockers !== []) {
            return ['ok' => false, 'published' => false, 'message' => implode(' ', $blockers)];
        }
    }

    $stmt = $db->prepare('UPDATE events SET published = :published WHERE id = :id LIMIT 1');
    $stmt->bindValue(':published', $publish ? 1 : 0, \PDO::PARAM_INT);
    $stmt->bindValue(':id', $eventId, \PDO::PARAM_INT);
    $stmt->execute();

    $event = fetchEvent($eventId);
    $nowPublished = (int) ($event['published'] ?? 0);

    Logger::messageAudit(
        'Event ' . $event['eventTitle'] . ' (' . $eventId . ') publish toggled by '
        . $actorUsername . ': published ' . (int) $wasPublished . ' → ' . $nowPublished,
        'TOGGLE_EVENT_PUBLISHED',
        ['relatedOrganizer' => (int) $event['organizerId']]
    );

    if (!$notify) {
        return ['ok' => true, 'published' => (bool) $nowPublished, 'message' => $nowPublished ? 'Event published.' : 'Event unpublished.'];
    }

    lanlistSendEventPublishedNotifications($event, $actorUsername);

    return [
        'ok' => true,
        'published' => (bool) $nowPublished,
        'message' => $nowPublished ? 'Event published. Email sent to organizers.' : 'Event unpublished. Email sent to organizers.',
    ];
}

/**
 * Emails the organizer's users that the event was published or unpublished (its current state).
 * Used by moderator publish toggles and by the LPPS sync.
 *
 * @param array<string, mixed> $event a fetchEvent() row
 */
function lanlistSendEventPublishedNotifications(array $event, string $publisherUsername): void
{
    global $db, $tpl;

    if (!lanlistEventHasOrganizer($event)) {
        return;
    }

    $stmt = $db->prepare('SELECT u.id, u.username, u.email FROM users u WHERE u.organization = :organization');
    $stmt->bindValue(':organization', $event['organizerId']);
    $stmt->execute();

    $title = (int) ($event['published'] ?? 0)
        ? 'Event: ' . $event['eventTitle'] . ' has been published!'
        : 'Event: ' . $event['eventTitle'] . ' has been unpublished.';

    foreach ($stmt->fetchAll() as $orgieUser) {
        $tpl->assign('siteBaseUrl', SITE_BASE_URL);
        $tpl->assign('event', $event);
        $tpl->assign('publisherUsername', $publisherUsername);
        $tpl->assign('user', $orgieUser);
        sendEmail($orgieUser['email'], $tpl->fetch('email.eventToggled.tpl'), $title);
    }
}
