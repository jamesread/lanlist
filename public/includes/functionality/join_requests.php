<?php

declare(strict_types=1);

use libAllure\Logger;
use libAllure\Session;

/**
 * Requests from users to join an organizer, handled by staff with JOIN_REQUESTS
 * (joinRequests.php and /api/v1/moderation/join-requests).
 */

/** @return list<array<string, mixed>> */
function lanlistFetchJoinRequests(): array
{
    global $db;

    $sql = 'SELECT r.id, o.id AS organizerId, o.title AS organizerTitle, o.websiteUrl AS organizerUrl, u.id AS userId, u.username '
        . 'FROM organization_join_requests r JOIN organizers o ON r.organizer = o.id JOIN users u ON r.user = u.id ORDER BY r.id';
    $stmt = $db->prepare($sql);
    $stmt->execute();

    return $stmt->fetchAll();
}

/** @return array{id: int, organization: int, uid: int, username: string, organizerTitle: string, email: string, deleted: bool}|null */
function lanlistFetchJoinRequest(int $id): ?array
{
    global $db;

    $sql = 'SELECT r.id, r.organizer AS organization, r.user AS uid, u.username, u.email, u.deletedAt, o.title AS organizerTitle '
        . 'FROM organization_join_requests r '
        . 'JOIN users u ON r.user = u.id JOIN organizers o ON r.organizer = o.id WHERE r.id = :id';
    $stmt = $db->prepare($sql);
    $stmt->bindValue(':id', $id);
    $stmt->execute();
    $row = $stmt->fetch(\PDO::FETCH_ASSOC);

    if (!is_array($row)) {
        return null;
    }

    return [
        'id' => (int) $row['id'],
        'organization' => (int) $row['organization'],
        'uid' => (int) $row['uid'],
        'username' => (string) $row['username'],
        'organizerTitle' => (string) $row['organizerTitle'],
        'email' => trim((string) ($row['email'] ?? '')),
        'deleted' => ($row['deletedAt'] ?? null) !== null,
    ];
}

/**
 * Makes the user a member of the organizer and removes the request.
 *
 * @return array{id: int, organization: int, uid: int, username: string, organizerTitle: string}|null the request, or null if there is none
 */
function lanlistApproveJoinRequest(int $id): ?array
{
    global $db;

    $request = lanlistFetchJoinRequest($id);
    if ($request === null) {
        return null;
    }

    $stmt = $db->prepare('UPDATE users u SET u.organization = :organizationId WHERE u.id = :uid LIMIT 1');
    $stmt->bindValue(':organizationId', $request['organization']);
    $stmt->bindValue(':uid', $request['uid']);
    $stmt->execute();

    lanlistRemoveJoinRequest($id);

    Logger::messageAudit(
        'Join request #' . $id . ' approved by ' . Session::getUser()->getUsername()
        . ': user ' . $request['username'] . ' (' . $request['uid'] . ') → organizer '
        . $request['organizerTitle'] . ' (' . $request['organization'] . ')',
        'JOIN_REQUEST_APPROVED',
        ['relatedUser' => $request['uid'], 'relatedOrganizer' => $request['organization']]
    );

    lanlistSendJoinRequestDecisionEmail($request, true);

    return $request;
}

/**
 * Removes the request without making the user a member.
 *
 * @return array{id: int, organization: int, uid: int, username: string, organizerTitle: string}|null the request, or null if there is none
 */
function lanlistDenyJoinRequest(int $id): ?array
{
    $request = lanlistFetchJoinRequest($id);
    if ($request === null) {
        return null;
    }

    lanlistRemoveJoinRequest($id);

    Logger::messageAudit(
        'Join request #' . $id . ' denied by ' . Session::getUser()->getUsername()
        . ': user ' . $request['username'] . ' (' . $request['uid'] . ') for organizer '
        . $request['organizerTitle'] . ' (' . $request['organization'] . ')',
        'JOIN_REQUEST_DENIED',
        ['relatedUser' => $request['uid'], 'relatedOrganizer' => $request['organization']]
    );

    lanlistSendJoinRequestDecisionEmail($request, false);

    return $request;
}

/**
 * Tells the user who asked to join whether the request was approved or rejected.
 * Deleted (anonymised) users and users without an email address are skipped.
 *
 * @param array{id: int, organization: int, uid: int, username: string, organizerTitle: string, email: string, deleted: bool} $request
 */
function lanlistSendJoinRequestDecisionEmail(array $request, bool $approved): void
{
    global $tpl;

    if ($request['deleted'] || $request['email'] === '') {
        return;
    }

    $tpl->assign('username', $request['username']);
    $tpl->assign('organizerTitle', $request['organizerTitle']);
    $tpl->assign('organizerId', $request['organization']);
    $tpl->assign('approved', $approved);
    $tpl->assign('siteBaseUrl', SITE_BASE_URL);

    $subject = $approved
        ? 'You have joined ' . $request['organizerTitle']
        : 'Your request to join ' . $request['organizerTitle'] . ' was not approved';

    sendEmail($request['email'], $tpl->fetch('email.joinRequestDecision.tpl'), $subject);
}

function lanlistRemoveJoinRequest(int $id): void
{
    global $db;

    $stmt = $db->prepare('DELETE FROM organization_join_requests WHERE id = :id');
    $stmt->bindValue(':id', $id);
    $stmt->execute();
}
