<?php

/**
 * Notifications for what the LPPS sync (scripts/lpps_import.py) changed, sent with the same senders,
 * templates and email preferences as edits made on the site. The Python crawler hands its changes to
 * scripts/send-lpps-notifications.php, which calls lanlistSendLppsNotifications().
 */

declare(strict_types=1);

require_once __DIR__ . '/edit_notifications.php';
require_once __DIR__ . '/event_publishing.php';

/** How the sync is named in notification emails ("Created by ...", "edited by ..."). */
const LANLIST_LPPS_EDITOR_NAME = 'the LPPS feed sync';

/**
 * Payload, all keys optional:
 *   organizers: list of {organizerId, before, after}  (organizer fields the sync changed)
 *   eventsCreated: list of event ids
 *   eventsUpdated: list of {eventId, before, after}   (event fields the sync changed)
 *
 * @param array<string, mixed> $payload
 * @return array{organizerEdits: int, eventsCreated: int, eventEdits: int, publishChanges: int}
 */
function lanlistSendLppsNotifications(array $payload): array
{
    $summary = ['organizerEdits' => 0, 'eventsCreated' => 0, 'eventEdits' => 0, 'publishChanges' => 0];

    foreach ($payload['organizers'] ?? [] as $change) {
        $changes = lanlistCollectOrganizerEditChanges((array) ($change['before'] ?? []), (array) ($change['after'] ?? []));
        if ($changes !== []) {
            lanlistSendOrganizerEditNotifications((int) $change['organizerId'], LANLIST_LPPS_EDITOR_NAME, $changes);
            $summary['organizerEdits']++;
        }
    }

    foreach ($payload['eventsCreated'] ?? [] as $eventId) {
        // One email per new event; it says whether the event is already published.
        lanlistSendNewEventNotifications((int) $eventId, 0, LANLIST_LPPS_EDITOR_NAME, 0);
        $summary['eventsCreated']++;
    }

    foreach ($payload['eventsUpdated'] ?? [] as $change) {
        $eventId = (int) $change['eventId'];
        $before = (array) ($change['before'] ?? []);
        $after = (array) ($change['after'] ?? []);

        $changes = lanlistCollectEventEditChanges($before, $after);
        if ($changes !== []) {
            lanlistSendEventEditNotifications($eventId, LANLIST_LPPS_EDITOR_NAME, $changes);
            $summary['eventEdits']++;
        }

        if (!lanlistEditValuesEqual($before['published'] ?? null, $after['published'] ?? null)) {
            lanlistSendEventPublishedNotifications(fetchEvent($eventId), LANLIST_LPPS_EDITOR_NAME);
            $summary['publishChanges']++;
        }
    }

    return $summary;
}
