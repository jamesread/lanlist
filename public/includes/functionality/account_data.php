<?php

/**
 * "Download my data" and "Delete my account" (src/Account/UserData.php), and the moderators'
 * Delete user page, which uses the same deletion.
 */

use Lanlist\Account\UserData;
use libAllure\Logger;

const LANLIST_DELETE_CONFIRM_WORD = 'DELETE';

/** The "Users" group, with no privileges: where a deleted account is moved. */
const LANLIST_PLAIN_USER_GID = 2;

function lanlistUserData(): UserData
{
    global $db;

    return new UserData($db, LANLIST_PLAIN_USER_GID);
}

/** @return array{id: int, username: string, email: string, organization: int, deleted: bool}|null */
function lanlistAccountSummary(int $userId): ?array
{
    global $db;

    $stmt = $db->prepare('SELECT id, username, email, organization, deletedAt FROM users WHERE id = :id');
    $stmt->bindValue(':id', $userId);
    $stmt->execute();
    $row = $stmt->fetch(\PDO::FETCH_ASSOC);

    if (!is_array($row)) {
        return null;
    }

    return ['id' => (int) $row['id'], 'username' => (string) $row['username'], 'email' => trim((string) $row['email']), 'organization' => (int) $row['organization'], 'deleted' => $row['deletedAt'] !== null];
}

/** The organizer's title, when this user is its only member (deleting them leaves it with none). */
function lanlistOrganizerLeftWithoutMembers(int $userId): ?string
{
    global $db;

    $stmt = $db->prepare(
        'SELECT o.title FROM users u JOIN organizers o ON o.id = u.organization'
        . ' WHERE u.id = :id AND (SELECT COUNT(*) FROM users m WHERE m.organization = o.id) = 1'
    );
    $stmt->bindValue(':id', $userId);
    $stmt->execute();
    $title = $stmt->fetchColumn();

    return is_string($title) ? $title : null;
}

/**
 * Deletes an account and its personal data, audits it without the user's name, and emails the
 * old address.
 *
 * @param string|null $byModerator the moderator's username, or null when the user deletes their own
 * @throws \libAllure\exceptions\SimpleFatalError for admins (an admin must give up admin rights first)
 */
function lanlistDeleteAccount(int $userId, ?string $byModerator = null): void
{
    $account = lanlistAccountSummary($userId);
    if ($account === null) {
        throw new \libAllure\exceptions\SimpleFatalError('That account does not exist.');
    }

    if ($account['deleted']) {
        throw new \libAllure\exceptions\SimpleFatalError('That account has already been deleted.');
    }

    if (lanlistUserIsAdmin($userId)) {
        throw new \libAllure\exceptions\SimpleFatalError('Admin accounts can\'t be deleted. Remove the admin rights first, so the site always keeps an admin.');
    }

    $counts = lanlistUserData()->delete($userId);
    $changed = array_sum($counts);

    Logger::messageAudit(
        UserData::placeholderName($userId) . ': account anonymised and personal data deleted ' . ($byModerator === null ? 'by its owner' : 'by ' . $byModerator)
            . ' (' . $changed . ' rows changed).',
        'DELETE_USER'
    );

    if ($account['email'] !== '') {
        $body = '<p>Your ' . htmlspecialchars(SITE_TITLE, ENT_QUOTES, 'UTF-8') . ' account <strong>' . htmlspecialchars($account['username'], ENT_QUOTES, 'UTF-8') . '</strong> has been deleted'
            . ($byModerator === null ? '' : ' by the site staff') . ', with the personal data we held about you.</p>'
            . '<p>Events and organizers you added stay listed, without your name. If you did not ask for this, please contact us.</p>';

        sendEmail($account['email'], $body, 'Your account has been deleted', false);
    }
}

/**
 * Ends the session of an account deleted since it logged in (a moderator deleted it, or it was
 * deleted from another browser). libAllure keeps the user in the session, so check each request.
 */
function lanlistEndSessionOfDeletedAccount(): void
{
    global $db;

    if (!\libAllure\Session::isLoggedIn()) {
        return;
    }

    try {
        $stmt = $db->prepare('SELECT deletedAt FROM users WHERE id = :id');
        $stmt->bindValue(':id', (int) \libAllure\Session::getUser()->getId());
        $stmt->execute();
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
    } catch (\Throwable) {
        return;
    }

    if (!is_array($row) || $row['deletedAt'] !== null) {
        session_unset();
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_regenerate_id(true);
        }
    }
}
