<?php

/**
 * Password reset codes (FormRequestPasswordReset, FormResetPassword): 128 random bits, emailed to
 * the user; only a SHA-256 hash is stored in users.resetCode. A code works once, until
 * users.resetCodeExpiry (checked in SQL), and is cleared when used.
 */

const LANLIST_PASSWORD_RESET_MINUTES = 60;
const LANLIST_PASSWORD_RESET_CODE_LENGTH = 32;

function lanlistNewPasswordResetCode(): string
{
    return bin2hex(random_bytes(LANLIST_PASSWORD_RESET_CODE_LENGTH / 2));
}

function lanlistHashPasswordResetCode(string $code): string
{
    return hash('sha256', $code);
}

/** The user an unexpired code belongs to, or null. */
function lanlistUserIdByPasswordResetCode(string $code): ?int
{
    global $db;

    if (!preg_match('/^[a-f0-9]{' . LANLIST_PASSWORD_RESET_CODE_LENGTH . '}$/', $code)) {
        return null;
    }

    $stmt = $db->prepare('SELECT id FROM users WHERE resetCode = :code AND resetCodeExpiry > NOW() LIMIT 1');
    $stmt->bindValue(':code', lanlistHashPasswordResetCode($code));
    $stmt->execute();
    $row = $stmt->fetchRow();

    return is_array($row) ? (int) $row['id'] : null;
}

/**
 * Sets the new password and clears the code, in one statement so a code can't be used twice. A
 * reset also confirms an unconfirmed email: the user read the link in that inbox.
 *
 * @return bool false if the code was used or expired in the meantime
 */
function lanlistUsePasswordResetCode(int $userId, string $passwordHash): bool
{
    global $db;

    $stmt = $db->prepare(
        'UPDATE users SET password = :password, resetCode = NULL, resetCodeExpiry = NULL,'
        . ' emailVerified = COALESCE(emailVerified, NOW()), emailVerifyCode = NULL'
        . ' WHERE id = :id AND resetCode IS NOT NULL AND resetCodeExpiry > NOW() LIMIT 1'
    );
    $stmt->bindValue(':password', $passwordHash);
    $stmt->bindValue(':id', $userId, \PDO::PARAM_INT);
    $stmt->execute();

    if ($stmt->rowCount() !== 1) {
        return false;
    }

    \libAllure\Logger::messageAudit('Password reset with an emailed code.', 'PASSWORD_RESET', ['relatedUser' => $userId]);

    return true;
}
