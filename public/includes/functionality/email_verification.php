<?php

/**
 * Email verification for new accounts. FormRegister creates the account unverified and sends the
 * "confirm your email" link instead of the welcome email; the account can't log in until the link is
 * used (verifyEmail.php). Then the welcome email and the admins' "new user" email are sent.
 *
 * A password reset also counts as verification: it proves the user reads that inbox.
 * Accounts still unverified after LANLIST_UNVERIFIED_USER_DAYS are deleted by
 * lanlistPruneUnverifiedUsers(), which the register page runs.
 */

use libAllure\Logger;

const LANLIST_EMAIL_VERIFY_HOURS = 48;
const LANLIST_EMAIL_VERIFY_RESEND_MINUTES = 10;
const LANLIST_UNVERIFIED_USER_DAYS = 7;
const LANLIST_EMAIL_VERIFY_PENDING_KEY = 'lanlistPendingVerifyUserId';

function lanlistNewEmailVerifyCode(): string
{
    return bin2hex(random_bytes(32));
}

/** A user who has not confirmed their email yet, by username, or null. */
function lanlistUnverifiedUserByUsername(string $username): ?array
{
    global $db;

    $stmt = $db->prepare('SELECT id, username, email, emailVerifySent FROM users WHERE username = :username AND emailVerified IS NULL LIMIT 1');
    $stmt->bindValue(':username', $username);
    $stmt->execute();
    $row = $stmt->fetchRow();

    return is_array($row) ? $row : null;
}

function lanlistUnverifiedUserById(int $userId): ?array
{
    global $db;

    $stmt = $db->prepare('SELECT id, username, email, emailVerifySent FROM users WHERE id = :id AND emailVerified IS NULL LIMIT 1');
    $stmt->bindValue(':id', $userId, \PDO::PARAM_INT);
    $stmt->execute();
    $row = $stmt->fetchRow();

    return is_array($row) ? $row : null;
}

/**
 * The unverified user a confirmation link belongs to, while the link is still valid.
 */
function lanlistUserByEmailVerifyCode(string $code): ?array
{
    global $db;

    if (!preg_match('/^[a-f0-9]{64}$/', $code)) {
        return null;
    }

    $stmt = $db->prepare(
        'SELECT id, username, email FROM users WHERE emailVerifyCode = :code AND emailVerified IS NULL'
        . ' AND emailVerifySent > NOW() - INTERVAL ' . LANLIST_EMAIL_VERIFY_HOURS . ' HOUR LIMIT 1'
    );
    $stmt->bindValue(':code', $code);
    $stmt->execute();
    $row = $stmt->fetchRow();

    return is_array($row) ? $row : null;
}

/** Whether another confirmation email may be sent yet (one every few minutes at most). */
function lanlistCanResendEmailVerification(array $user, ?int $now = null): bool
{
    $sent = $user['emailVerifySent'] ?? null;
    if ($sent === null || $sent === '') {
        return true;
    }

    return strtotime((string) $sent) <= ($now ?? time()) - LANLIST_EMAIL_VERIFY_RESEND_MINUTES * 60;
}

/** Stores a new code for the user and emails them the confirmation link. */
function lanlistSendEmailVerification(array $user): void
{
    global $db, $tpl;

    $code = lanlistNewEmailVerifyCode();
    $stmt = $db->prepare('UPDATE users SET emailVerifyCode = :code, emailVerifySent = NOW() WHERE id = :id AND emailVerified IS NULL LIMIT 1');
    $stmt->bindValue(':code', $code);
    $stmt->bindValue(':id', (int) $user['id'], \PDO::PARAM_INT);
    $stmt->execute();

    $tpl->assign('siteBaseUrl', SITE_BASE_URL);
    $tpl->assign('siteTitle', SITE_TITLE);
    $tpl->assign('username', (string) $user['username']);
    $tpl->assign('verifyUrl', urlAbsolute('verifyEmail', ['code' => $code]));
    $tpl->assign('verifyHours', LANLIST_EMAIL_VERIFY_HOURS);
    sendEmail((string) $user['email'], $tpl->fetch('email.verifyEmail.tpl'), 'Please confirm your email address');

    Logger::messageDebug('Sent email confirmation link to ' . $user['username'], 'EMAIL_VERIFY_SENT', ['relatedUser' => (int) $user['id']]);
}

/** Marks the user's email as confirmed, then sends the welcome email and tells the admins. */
function lanlistConfirmEmail(array $user): void
{
    global $db, $tpl;

    $stmt = $db->prepare('UPDATE users SET emailVerified = NOW(), emailVerifyCode = NULL WHERE id = :id AND emailVerified IS NULL LIMIT 1');
    $stmt->bindValue(':id', (int) $user['id'], \PDO::PARAM_INT);
    $stmt->execute();

    $username = (string) $user['username'];
    Logger::messageNormal('New user registration: ' . $username . ' (email confirmed)', 'USER_REGISTERED', ['relatedUser' => (int) $user['id']]);
    sendEmailToAdmins('Username: ' . $username, 'New user registration: ' . $username);

    $tpl->assign('siteBaseUrl', SITE_BASE_URL);
    $tpl->assign('siteTitle', SITE_TITLE);
    $tpl->assign('username', $username);
    $tpl->assign('loginUrl', urlAbsolute('login', ['formLogin-username' => $username]));
    sendEmail((string) $user['email'], $tpl->fetch('email.welcome.tpl'), 'Welcome!');
}

/** A password reset proves the user reads that inbox, so it confirms an unconfirmed email too. */
function lanlistMarkEmailVerifiedByResetCode(string $resetCode): void
{
    global $db;

    $stmt = $db->prepare('UPDATE users SET emailVerified = NOW(), emailVerifyCode = NULL WHERE resetCode = :resetCode AND emailVerified IS NULL LIMIT 1');
    $stmt->bindValue(':resetCode', $resetCode);
    $stmt->execute();
}

/**
 * Deletes accounts whose email was never confirmed, once they are old enough. They can't have
 * logged in, so nothing should point at them; any that something does point at are kept.
 */
function lanlistPruneUnverifiedUsers(): int
{
    global $db;

    $stmt = $db->prepare(
        'DELETE FROM users WHERE emailVerified IS NULL AND lastLogin IS NULL AND organization IS NULL'
        . ' AND registered < NOW() - INTERVAL ' . LANLIST_UNVERIFIED_USER_DAYS . ' DAY'
        . ' AND NOT EXISTS (SELECT 1 FROM events e WHERE e.createdBy = users.id)'
        . ' AND NOT EXISTS (SELECT 1 FROM event_reviews r WHERE r.user = users.id)'
        . ' AND NOT EXISTS (SELECT 1 FROM group_memberships g WHERE g.user = users.id)'
        . ' AND NOT EXISTS (SELECT 1 FROM privileges_u p WHERE p.user = users.id)'
        . ' AND NOT EXISTS (SELECT 1 FROM organization_join_requests j WHERE j.user = users.id)'
        . ' AND NOT EXISTS (SELECT 1 FROM news n WHERE n.author = users.id)'
    );
    $stmt->execute();
    $deleted = $stmt->rowCount();

    if ($deleted > 0) {
        Logger::messageNormal('Deleted ' . $deleted . ' account(s) whose email was never confirmed.', 'PRUNE_UNVERIFIED_USERS');
    }

    return $deleted;
}
