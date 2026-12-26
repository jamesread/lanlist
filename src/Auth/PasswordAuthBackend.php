<?php

declare(strict_types=1);

namespace Lanlist\Auth;

use libAllure\AuthBackendDatabase;
use libAllure\Database;
use libAllure\DatabaseFactory;
use libAllure\exceptions\IncorrectPasswordException;
use libAllure\exceptions\UserNotFoundException;
use libAllure\Logger;

/**
 * libAllure's database login, with password_hash() in place of unsalted sha1.
 *
 * New passwords are stored with password_hash(). Old sha1 hashes still log in, and are replaced
 * with a password_hash() of the same password at that login, so accounts move over as people log
 * in. A legacy hash is exactly 40 hex characters; a password_hash() one starts with "$".
 *
 * Old sha1 hashes of accounts that had not logged in yet were wrapped (scripts/wrap-legacy-password-
 * hashes.php): stored as "sha1+bcrypt:" + password_hash(sha1 hex), so no plain sha1 is left in the
 * table. They log in by password_verify(sha1(password)) and are then upgraded like the others.
 */
final class PasswordAuthBackend extends AuthBackendDatabase
{
    public const WRAPPED_PREFIX = 'sha1+bcrypt:';

    private Database $db;

    public function __construct(?Database $database = null)
    {
        parent::__construct($database);
        $this->db = $database ?? DatabaseFactory::getInstance();
    }

    /** @return string password_hash() of the password (bcrypt by default). */
    public function hashPassword($password)
    {
        return password_hash((string) $password, PASSWORD_DEFAULT);
    }

    public static function isLegacyHash(string $stored): bool
    {
        return preg_match('/^[0-9a-f]{40}$/i', $stored) === 1;
    }

    public static function isWrappedHash(string $stored): bool
    {
        return str_starts_with($stored, self::WRAPPED_PREFIX);
    }

    /** "sha1+bcrypt:" + password_hash() of an old sha1 hash: what the wrap script stores in its place. */
    public static function wrapLegacyHash(string $sha1Hex): string
    {
        if (!self::isLegacyHash($sha1Hex)) {
            throw new \InvalidArgumentException('Not a sha1 hash.');
        }

        return self::WRAPPED_PREFIX . password_hash(strtolower($sha1Hex), PASSWORD_DEFAULT);
    }

    /**
     * Wrap every remaining sha1 hash (scripts/wrap-legacy-password-hashes.php). MariaDB only (REGEXP).
     *
     * @return array{found: int, wrapped: int, skipped: int}
     */
    public static function wrapAllLegacyHashes(Database $db, bool $dryRun = false): array
    {
        $rows = $db->query("SELECT id, password FROM users WHERE password REGEXP '^[0-9a-fA-F]{40}$'")->fetchAll();
        $result = ['found' => count($rows), 'wrapped' => 0, 'skipped' => 0];

        if ($dryRun) {
            return $result;
        }

        $update = $db->prepare('UPDATE users SET password = :new WHERE id = :id AND password = :old');
        foreach ($rows as $row) {
            $old = (string) $row['password'];
            $new = self::wrapLegacyHash($old);

            // Never store something the login code would not accept.
            if (!password_verify(strtolower($old), substr($new, strlen(self::WRAPPED_PREFIX)))) {
                throw new \RuntimeException('Wrapped hash did not verify for user ' . $row['id'] . '; stopping.');
            }

            $update->execute(['new' => $new, 'id' => (int) $row['id'], 'old' => $old]);
            if ($update->rowCount() === 1) {
                $result['wrapped']++;
            } else {
                $result['skipped']++;
            }
        }

        return $result;
    }

    /** Whether $password matches the stored hash, in any of the three formats. */
    public static function verify(string $password, string $stored): bool
    {
        if (self::isLegacyHash($stored)) {
            return hash_equals(strtolower($stored), sha1($password));
        }

        if (self::isWrappedHash($stored)) {
            return password_verify(sha1($password), substr($stored, strlen(self::WRAPPED_PREFIX)));
        }

        return str_starts_with($stored, '$') && password_verify($password, $stored);
    }

    private static function timingDummyHash(): string
    {
        static $hash = null;

        return $hash ??= password_hash('lanlist-timing-dummy', PASSWORD_DEFAULT);
    }

    public function checkCredentials($username, $password)
    {
        $stmt = $this->db->prepare('SELECT u.id, u.password, u.deletedAt, u.accountType FROM users u WHERE u.username = :username LIMIT 1');
        $stmt->bindValue(':username', (string) $username);
        $stmt->execute();

        $row = $stmt->fetchRow();

        // A deleted account (UserData::delete) has no password, and a service account uses API tokens
        // only (docs/service-accounts.md): treat either as not there at all.
        if (!is_array($row) || ($row['deletedAt'] ?? null) !== null || ($row['accountType'] ?? 'human') !== 'human') {
            // Take as long as a real check, so the time taken doesn't tell which usernames exist.
            password_verify((string) $password, self::timingDummyHash());
            throw new UserNotFoundException();
        }

        $stored = (string) $row['password'];

        if (!self::verify((string) $password, $stored)) {
            throw new IncorrectPasswordException();
        }

        if (self::isLegacyHash($stored) || self::isWrappedHash($stored) || password_needs_rehash($stored, PASSWORD_DEFAULT)) {
            $this->upgrade((int) $row['id'], $stored, (string) $password);
        }

        return true;
    }

    /** Store a password_hash() in place of the old hash. A failure here never stops the login. */
    private function upgrade(int $userId, string $oldHash, string $password): void
    {
        try {
            $stmt = $this->db->prepare('UPDATE users SET password = :new WHERE id = :id AND password = :old');
            $stmt->bindValue(':new', $this->hashPassword($password));
            $stmt->bindValue(':id', $userId);
            $stmt->bindValue(':old', $oldHash);
            $stmt->execute();
        } catch (\Throwable $e) {
            try {
                Logger::messageWarning('Could not upgrade the password hash for user ' . $userId . ': ' . $e->getMessage(), 'PASSWORD_HASH_UPGRADE');
            } catch (\Throwable) {
                error_log('lanlist: could not upgrade the password hash for user ' . $userId);
            }
        }
    }
}
