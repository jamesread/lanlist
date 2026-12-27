<?php

/**
 * Moderator comments on events and organizers (moderator_comments): a private feed for moderators
 * and admins, never shown to organizers or visitors. moderator_comment_reads records who has read
 * which comment; a moderator's inbox is the comments they have not read. Your own comments are read.
 */

declare(strict_types=1);

use libAllure\Logger;
use libAllure\Session;

const LANLIST_MODERATOR_COMMENT_TYPES = ['event', 'organizer'];
const LANLIST_MODERATOR_COMMENT_MAX_LENGTH = 4000;

/** Whether the logged-in user may read and post moderator comments. */
function lanlistCanSeeModeratorComments(): bool
{
    return Session::isLoggedIn() && Session::hasPriv('MODERATOR');
}

/**
 * Posts a comment as the logged-in user, who has then read it.
 *
 * @param array{id: int, title: string, organizerId: ?int} $entity
 * @return int the new comment's id
 */
function lanlistPostModeratorComment(string $entityType, array $entity, string $body): int
{
    global $db;

    $user = Session::getUser();
    $stmt = $db->prepare('INSERT INTO moderator_comments (entityType, entityId, author, body, postedAt) VALUES (:type, :id, :author, :body, UTC_TIMESTAMP())');
    $stmt->bindValue(':type', $entityType);
    $stmt->bindValue(':id', $entity['id']);
    $stmt->bindValue(':author', $user->getId());
    $stmt->bindValue(':body', $body);
    $stmt->execute();
    $commentId = (int) $db->lastInsertId();

    lanlistMarkModeratorCommentsRead((int) $user->getId(), [$commentId]);

    // The text stays out of the log: the log is shown more widely than the comments are.
    Logger::messageNormal(
        'Moderator comment on ' . $entityType . ' ' . $entity['title'] . ' (' . $entity['id'] . ') by ' . $user->getUsername(),
        'MODERATOR_COMMENT',
        ['relatedOrganizer' => $entity['organizerId']]
    );

    return $commentId;
}

/**
 * An event's or organizer's comments, oldest first, with whether $userId has read each.
 *
 * @return list<array<string, mixed>>
 */
function lanlistFetchModeratorComments(string $entityType, int $entityId, int $userId): array
{
    global $db;

    $stmt = $db->prepare(
        'SELECT c.id, c.entityType, c.entityId, c.author, u.username AS authorUsername, c.body, c.postedAt, r.readAt IS NOT NULL AS isRead'
        . ' FROM moderator_comments c LEFT JOIN users u ON u.id = c.author'
        . ' LEFT JOIN moderator_comment_reads r ON r.commentId = c.id AND r.userId = :user'
        . ' WHERE c.entityType = :type AND c.entityId = :id ORDER BY c.postedAt, c.id'
    );
    $stmt->bindValue(':user', $userId);
    $stmt->bindValue(':type', $entityType);
    $stmt->bindValue(':id', $entityId);
    $stmt->execute();

    return $stmt->fetchAll(\PDO::FETCH_ASSOC);
}

/**
 * Marks comments read for $userId. Ids that do not exist are ignored.
 *
 * @param list<int> $commentIds
 * @return int how many were newly marked read
 */
function lanlistMarkModeratorCommentsRead(int $userId, array $commentIds): int
{
    global $db;

    $commentIds = array_values(array_unique(array_filter(array_map('intval', $commentIds), static fn (int $id): bool => $id > 0)));
    if ($commentIds === []) {
        return 0;
    }

    $placeholders = implode(', ', array_fill(0, count($commentIds), '?'));
    $stmt = $db->prepare('INSERT IGNORE INTO moderator_comment_reads (commentId, userId, readAt) SELECT c.id, ?, UTC_TIMESTAMP() FROM moderator_comments c WHERE c.id IN (' . $placeholders . ')');
    $stmt->execute([$userId, ...$commentIds]);

    return $stmt->rowCount();
}

/** Marks every comment read for $userId (the inbox's "mark all read"). */
function lanlistMarkAllModeratorCommentsRead(int $userId): int
{
    global $db;

    $stmt = $db->prepare('INSERT IGNORE INTO moderator_comment_reads (commentId, userId, readAt) SELECT c.id, :user, UTC_TIMESTAMP() FROM moderator_comments c LEFT JOIN moderator_comment_reads r ON r.commentId = c.id AND r.userId = :user2 WHERE r.commentId IS NULL');
    $stmt->bindValue(':user', $userId);
    $stmt->bindValue(':user2', $userId);
    $stmt->execute();

    return $stmt->rowCount();
}

/** How many comments $userId has not read. */
function lanlistUnreadModeratorCommentCount(int $userId): int
{
    global $db;

    $stmt = $db->prepare('SELECT COUNT(*) FROM moderator_comments c LEFT JOIN moderator_comment_reads r ON r.commentId = c.id AND r.userId = :user WHERE r.commentId IS NULL');
    $stmt->bindValue(':user', $userId);
    $stmt->execute();

    return (int) $stmt->fetchColumn();
}

/**
 * The inbox: comments on every event and organizer, newest first, with what they are about.
 * $unreadOnly keeps only those $userId has not read; $beforeId pages (comments older than it).
 *
 * @return list<array<string, mixed>>
 */
function lanlistModeratorInbox(int $userId, bool $unreadOnly, int $limit, ?int $beforeId = null): array
{
    global $db;

    $sql = 'SELECT c.id, c.entityType, c.entityId, c.author, u.username AS authorUsername, c.body, c.postedAt, r.readAt IS NOT NULL AS isRead,'
        . ' CASE c.entityType WHEN \'event\' THEN e.title ELSE o.title END AS entityTitle'
        . ' FROM moderator_comments c LEFT JOIN users u ON u.id = c.author'
        . ' LEFT JOIN moderator_comment_reads r ON r.commentId = c.id AND r.userId = :user'
        . ' LEFT JOIN events e ON c.entityType = \'event\' AND e.id = c.entityId'
        . ' LEFT JOIN organizers o ON c.entityType = \'organizer\' AND o.id = c.entityId'
        . ' WHERE 1 = 1' . ($unreadOnly ? ' AND r.commentId IS NULL' : '') . ($beforeId !== null ? ' AND c.id < :before' : '')
        . ' ORDER BY c.id DESC LIMIT ' . max(1, min(200, $limit));
    $stmt = $db->prepare($sql);
    $stmt->bindValue(':user', $userId);
    if ($beforeId !== null) {
        $stmt->bindValue(':before', $beforeId);
    }
    $stmt->execute();

    return $stmt->fetchAll(\PDO::FETCH_ASSOC);
}

/**
 * The event or organizer a comment feed belongs to, or null when there is none.
 *
 * @return array{id: int, title: string, organizerId: ?int}|null
 */
function lanlistModeratorCommentEntity(string $entityType, int $entityId): ?array
{
    global $db;

    if (!in_array($entityType, LANLIST_MODERATOR_COMMENT_TYPES, true)) {
        return null;
    }

    $stmt = $db->prepare($entityType === 'event'
        ? 'SELECT e.id, e.title, e.organizer AS organizerId FROM events e WHERE e.id = :id'
        : 'SELECT o.id, o.title, o.id AS organizerId FROM organizers o WHERE o.id = :id');
    $stmt->bindValue(':id', $entityId);
    $stmt->execute();
    $row = $stmt->fetch(\PDO::FETCH_ASSOC);

    if (!is_array($row)) {
        return null;
    }

    return ['id' => (int) $row['id'], 'title' => (string) $row['title'], 'organizerId' => $row['organizerId'] === null ? null : (int) $row['organizerId']];
}

/**
 * Shows an event's or organizer's comments and the comment form (moderatorComments.tpl), for
 * moderators only, and marks the comments shown as read.
 */
function lanlistDisplayModeratorComments(object $tpl, string $entityType, int $entityId): void
{
    if (!lanlistCanSeeModeratorComments()) {
        return;
    }

    $userId = (int) Session::getUser()->getId();
    $comments = lanlistFetchModeratorComments($entityType, $entityId, $userId);

    $tpl->assign('moderatorComments', $comments);
    $tpl->assign('moderatorCommentsType', $entityType);
    $tpl->assign('moderatorCommentsId', $entityId);
    $tpl->display('moderatorComments.tpl');

    lanlistMarkModeratorCommentsRead($userId, array_map(static fn (array $c): int => (int) $c['id'], $comments));
}
