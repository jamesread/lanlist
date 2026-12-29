<?php

/**
 * The PHP half of the LPPS sync (scripts/lpps_import.py): publishing through the site's publish path
 * (lanlistSetEventPublished(): publish checks, audit log), and the notifications for what changed, sent
 * with the same senders, templates and email preferences as edits made on the site. The Python crawler
 * hands its results to scripts/send-lpps-notifications.php, which calls lanlistSendLppsNotifications().
 */

declare(strict_types=1);

require_once __DIR__ . '/edit_notifications.php';
require_once __DIR__ . '/event_publishing.php';

use libAllure\Logger;

/** How the sync is named in notification emails ("Created by ...", "edited by ..."). */
const LANLIST_LPPS_EDITOR_NAME = 'the LPPS feed sync';

/**
 * Payload, all keys optional:
 *   organizers: list of {organizerId, before, after}  (organizer fields the sync changed)
 *   eventsCreated: list of {eventId, publish}         (new events, inserted unpublished; publish = the feed
 *                                                      wants it published)
 *   eventsUpdated: list of {eventId, before, after}   (event fields the sync changed; never "published")
 *   publishRequests: list of {eventId, publish}       (e.g. unpublish an event the feed marks cancelled)
 *   editorName: how the sync is named in emails and the audit log (default "the LPPS feed sync"; the
 *               peer sync names the peer, e.g. "the LAN.party sync")
 *
 * @param array<string, mixed> $payload
 * @return array{organizerEdits: int, eventsCreated: int, eventEdits: int, publishChanges: int, publishBlocked: int}
 */
function lanlistSendLppsNotifications(array $payload): array
{
    $summary = ['organizerEdits' => 0, 'eventsCreated' => 0, 'eventEdits' => 0, 'publishChanges' => 0, 'publishBlocked' => 0];
    $editor = trim((string) ($payload['editorName'] ?? '')) !== '' ? mb_substr(trim((string) $payload['editorName']), 0, 64) : LANLIST_LPPS_EDITOR_NAME;

    foreach ($payload['organizers'] ?? [] as $change) {
        $changes = lanlistCollectOrganizerEditChanges((array) ($change['before'] ?? []), (array) ($change['after'] ?? []));
        if ($changes !== []) {
            lanlistSendOrganizerEditNotifications((int) $change['organizerId'], $editor, $changes);
            $summary['organizerEdits']++;
        }
    }

    foreach ($payload['eventsCreated'] ?? [] as $created) {
        $created = is_array($created) ? $created : ['eventId' => $created, 'publish' => false];
        $eventId = (int) $created['eventId'];

        // Publish first, without its own email: the one "New event" email says whether it is published.
        if (!empty($created['publish'])) {
            lanlistLppsSetEventPublished($eventId, true, false, $summary, $editor);
        }

        lanlistSendNewEventNotifications($eventId, 0, $editor, 0);
        $summary['eventsCreated']++;
    }

    foreach ($payload['eventsUpdated'] ?? [] as $change) {
        $eventId = (int) $change['eventId'];
        $before = (array) ($change['before'] ?? []);
        $after = (array) ($change['after'] ?? []);

        $changes = lanlistCollectEventEditChanges($before, $after);
        if ($changes !== []) {
            lanlistSendEventEditNotifications($eventId, $editor, $changes);
            $summary['eventEdits']++;
        }
    }

    foreach ($payload['publishRequests'] ?? [] as $request) {
        lanlistLppsSetEventPublished((int) $request['eventId'], !empty($request['publish']), true, $summary, $editor);
    }

    return $summary;
}

/**
 * Publishes or unpublishes through lanlistSetEventPublished(), so the publish checks apply; an event
 * they block stays unpublished, and the reason is logged against the organizer.
 *
 * @param array<string, int> $summary
 */
function lanlistLppsSetEventPublished(int $eventId, bool $publish, bool $notify, array &$summary, string $editor = LANLIST_LPPS_EDITOR_NAME): void
{
    $wasPublished = !empty((int) (fetchEvent($eventId)['published'] ?? 0));
    $result = lanlistSetEventPublished($eventId, $publish, $editor, $notify);

    if ($result['ok']) {
        if ($wasPublished !== $result['published']) {
            $summary['publishChanges']++;
        }
        return;
    }

    $summary['publishBlocked']++;
    $event = fetchEvent($eventId);
    Logger::messageWarning(
        'LPPS sync: event ' . $event['eventTitle'] . ' (#' . $eventId . ') left unpublished: ' . $result['message'],
        'LPPS_CRAWL',
        ['relatedOrganizer' => (int) ($event['organizerId'] ?? 0)]
    );
}
