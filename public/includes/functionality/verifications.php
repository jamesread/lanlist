<?php

/**
 * Evidence from checking an event or an organizer against its source (the verifications table):
 * what was found, where, and when. Recorded through the API (VerificationsController) by people and
 * agents who maintain listings, so the next check knows what the last one saw.
 */

declare(strict_types=1);

use libAllure\Logger;
use libAllure\Session;

/** @return array<string, string> outcome => what it means, for each entity type */
function lanlistVerificationOutcomes(string $entityType): array
{
    return match ($entityType) {
        'event' => [
            'details_confirmed' => 'The source matches the listing',
            'details_changed' => 'The source differs; the listing was or should be updated',
            'postponed' => 'The source says the event moved to other dates',
            'cancelled' => 'The source says the event is cancelled',
            'source_unreachable' => 'The source could not be read',
        ],
        'organizer' => [
            'upcoming_events_listed' => 'The organizer has upcoming events, and they are listed here',
            'no_upcoming_events' => 'The organizer has no upcoming events announced',
            'details_confirmed' => 'The organizer\'s details match its website',
            'website_unreachable' => 'The organizer\'s website could not be read',
            'organizer_inactive' => 'The organizer appears to have stopped running events',
        ],
        default => [],
    };
}

/** Organizer outcomes that count as a completed check: they set organizers.lastChecked, as "mark checked" does. */
const LANLIST_ORGANIZER_OUTCOMES_THAT_CHECK = ['upcoming_events_listed', 'no_upcoming_events', 'details_confirmed'];

/**
 * Records a check. For an organizer, an outcome in LANLIST_ORGANIZER_OUTCOMES_THAT_CHECK also moves
 * lastChecked forward to $checkedAt, which takes it out of the moderation queue for 45 days.
 *
 * @param array{outcome: string, sourceUrl: ?string, note: ?string, checkedAt: string} $in validated by the caller
 * @param array{id: int, title: string, organizerId: ?int} $entity
 * @return int the new verification's id
 */
function lanlistRecordVerification(string $entityType, array $entity, array $in): int
{
    global $db;

    $user = Session::getUser();
    $stmt = $db->prepare('INSERT INTO verifications (entityType, entityId, outcome, sourceUrl, note, checkedAt, createdBy, createdAt) VALUES (:type, :id, :outcome, :sourceUrl, :note, :checkedAt, :createdBy, NOW())');
    $stmt->bindValue(':type', $entityType);
    $stmt->bindValue(':id', $entity['id']);
    $stmt->bindValue(':outcome', $in['outcome']);
    $stmt->bindValue(':sourceUrl', $in['sourceUrl']);
    $stmt->bindValue(':note', $in['note']);
    $stmt->bindValue(':checkedAt', $in['checkedAt']);
    $stmt->bindValue(':createdBy', $user->getId());
    $stmt->execute();
    $verificationId = (int) $db->lastInsertId();

    if ($entityType === 'organizer' && in_array($in['outcome'], LANLIST_ORGANIZER_OUTCOMES_THAT_CHECK, true)) {
        $stmt = $db->prepare('UPDATE organizers SET lastChecked = :checkedAt WHERE id = :id AND (lastChecked IS NULL OR lastChecked < :checkedAt2)');
        $stmt->bindValue(':checkedAt', $in['checkedAt']);
        $stmt->bindValue(':checkedAt2', $in['checkedAt']);
        $stmt->bindValue(':id', $entity['id']);
        $stmt->execute();
    }

    Logger::messageNormal(
        ucfirst($entityType) . ' ' . $entity['title'] . ' (' . $entity['id'] . ') verified by ' . $user->getUsername()
        . ' (' . $in['outcome'] . ($in['sourceUrl'] !== null ? '; source: ' . $in['sourceUrl'] : '') . ')',
        strtoupper($entityType) . '_VERIFIED',
        ['relatedOrganizer' => $entity['organizerId']]
    );

    return $verificationId;
}

/** @return list<array<string, mixed>> newest check first */
function lanlistFetchVerifications(string $entityType, int $entityId, int $limit = 50): array
{
    global $db;

    $stmt = $db->prepare('SELECT v.id, v.outcome, v.sourceUrl, v.note, v.checkedAt, v.createdAt, v.createdBy, u.username AS createdByUsername FROM verifications v LEFT JOIN users u ON u.id = v.createdBy WHERE v.entityType = :type AND v.entityId = :id ORDER BY v.checkedAt DESC, v.id DESC LIMIT ' . max(1, min(200, $limit)));
    $stmt->bindValue(':type', $entityType);
    $stmt->bindValue(':id', $entityId);
    $stmt->execute();

    return $stmt->fetchAll(\PDO::FETCH_ASSOC);
}

/** @return array<string, mixed>|null the most recent check, or null if there is none */
function lanlistFetchLatestVerification(string $entityType, int $entityId): ?array
{
    return lanlistFetchVerifications($entityType, $entityId, 1)[0] ?? null;
}
