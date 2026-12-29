<?php

/**
 * Service accounts (docs/service-accounts.md): accounts for programs, mainly LLM agents, that call
 * /api/v1/ with a token instead of logging in. Each is a users row with accountType 'service',
 * owned by the admin who made it, with permissions from the usual groups and privileges. They
 * can never log in through the website, and can't be admins.
 */

use Lanlist\Api\TokenAuth;
use Lanlist\Auth\ServiceTokens;
use libAllure\Logger;

const LANLIST_SERVICE_NAME_PATTERN = '/^[a-z0-9][a-z0-9-]{1,27}$/';

/** Not a secret: in test mode only, "lanlist_svc_test_USERNAME" logs in as USERNAME (see below). */
const LANLIST_TEST_TOKEN_PREFIX = 'lanlist_svc_test_'; // notsecret: test-mode marker, not a token

function lanlistServiceTokens(): ServiceTokens
{
    global $db;

    return new ServiceTokens($db);
}

/** Groups a service account may be in: never admins. */
function lanlistServiceAccountGroups(): array
{
    return [LANLIST_PLAIN_USER_GID => 'Users', MODERATOR_GID => 'Moderators'];
}

/**
 * Logs a request in with its bearer token, if it sent one. Called from includes/common.php in place
 * of starting a session: a token request has no cookie and keeps no session.
 *
 * Answers 401 and stops for a bad token, or for a token sent anywhere but /api/v1/.
 *
 * @return bool whether the request is a token request (the caller then skips the session)
 */
function lanlistAuthenticateServiceToken(): bool
{
    $token = TokenAuth::bearerFrom($_SERVER);

    if ($token === '') {
        return false;
    }

    $_SESSION = [];

    if ($token === null) {
        lanlistRefuseToken('Send the token as "Authorization: Bearer <token>" or "X-API-Key: <token>".');
    }

    if (!TokenAuth::isApiPath($_SERVER)) {
        lanlistRefuseToken('Service account tokens only work under /api/v1/.');
    }

    $userId = lanlistResolveServiceToken($token);

    if ($userId === null) {
        lanlistRefuseToken('That token is not valid. It may have been revoked or expired.');
    }

    if (lanlistUserIsAdmin($userId)) {
        // Admin rights are never given to a token: someone made this service account an admin.
        Logger::messageWarning('Refused a token for service account #' . $userId . ': it has admin rights.', 'SERVICE_TOKEN_ADMIN');
        lanlistRefuseToken('Service accounts can\'t have admin rights. Ask an admin to remove them.', 403);
    }

    $user = \libAllure\User::getUserById($userId);
    $_SESSION['user'] = $user;
    $_SESSION['username'] = $user->getUsername();
    TokenAuth::set($userId);

    return true;
}

/**
 * The account a token logs in as. In test mode (LANLIST_TEST_MODE=1, set only by the test server)
 * the database is read-only, so "lanlist_svc_test_USERNAME" stands in for a real token.
 */
function lanlistResolveServiceToken(string $token): ?int
{
    if (lanlistIsTestMode()) {
        if (!str_starts_with($token, LANLIST_TEST_TOKEN_PREFIX)) {
            return null;
        }

        try {
            return (int) \libAllure\User::getUser(substr($token, strlen(LANLIST_TEST_TOKEN_PREFIX)))->getId();
        } catch (\Throwable) {
            return null;
        }
    }

    try {
        return lanlistServiceTokens()->authenticate($token, lanlistClientIp());
    } catch (\Throwable $e) {
        Logger::messageWarning('Could not check a service token: ' . $e->getMessage(), 'SERVICE_TOKEN_ERROR');

        return null;
    }
}

function lanlistRefuseToken(string $message, int $status = 401): never
{
    http_response_code($status);
    header('Content-Type: application/json');
    header('Cache-Control: no-store');
    if ($status === 401) {
        header('WWW-Authenticate: Bearer realm="lanlist"');
    }
    echo json_encode(['ok' => false, 'error' => $message]);
    exit;
}

/**
 * Creates a service account owned by $ownerId.
 *
 * @return int the new account's id
 * @throws \InvalidArgumentException with a message for the form
 */
function lanlistCreateServiceAccount(string $name, string $description, int $groupId, int $ownerId): int
{
    global $db;

    $name = strtolower(trim($name));
    if (!preg_match(LANLIST_SERVICE_NAME_PATTERN, $name)) {
        throw new \InvalidArgumentException('Names are 2 to 28 lower-case letters, numbers and dashes, starting with a letter or number.');
    }

    if (!array_key_exists($groupId, lanlistServiceAccountGroups())) {
        throw new \InvalidArgumentException('Service accounts can only be in the Users or Moderators group.');
    }

    $description = trim($description);
    if (mb_strlen($description) > 255) {
        throw new \InvalidArgumentException('The description can be at most 255 characters.');
    }

    $username = LANLIST_SERVICE_USERNAME_PREFIX . $name;
    $stmt = $db->prepare('SELECT 1 FROM users WHERE username = :username');
    $stmt->bindValue(':username', $username);
    $stmt->execute();
    if ($stmt->fetchColumn()) {
        throw new \InvalidArgumentException('There is already an account called ' . $username . '.');
    }

    $stmt = $db->prepare(
        'INSERT INTO users (username, password, `group`, registered, email, accountType, serviceOwner, serviceDescription,'
        . ' moderatorNewsletterFrequency, organizerUpdateEmails, eventUpdateEmails)'
        . " VALUES (:username, NULL, :group, NOW(), NULL, 'service', :owner, :description, 'never', 'never', 'never')"
    );
    $stmt->bindValue(':username', $username);
    $stmt->bindValue(':group', $groupId);
    $stmt->bindValue(':owner', $ownerId);
    $stmt->bindValue(':description', $description === '' ? null : $description);
    $stmt->execute();

    return (int) $db->lastInsertId();
}

/** @return list<array<string, mixed>> service accounts that still exist, with their owner and group */
function lanlistListServiceAccounts(): array
{
    global $db;

    $stmt = $db->prepare(
        'SELECT u.id, u.username, u.serviceDescription, u.registered, u.`group` AS groupId, g.title AS groupTitle, o.id AS ownerId, o.username AS ownerUsername'
        . " FROM users u LEFT JOIN `groups` g ON g.id = u.`group` LEFT JOIN users o ON o.id = u.serviceOwner WHERE u.accountType = 'service' AND u.deletedAt IS NULL ORDER BY u.username"
    );
    $stmt->execute();

    return $stmt->fetchAll(\PDO::FETCH_ASSOC);
}

/** @return array<string, mixed>|null */
function lanlistFetchServiceAccount(int $userId): ?array
{
    foreach (lanlistListServiceAccounts() as $account) {
        if ((int) $account['id'] === $userId) {
            return $account;
        }
    }

    return null;
}
