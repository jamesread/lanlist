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
 */
final class PasswordAuthBackend extends AuthBackendDatabase
{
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

    /** Whether $password matches the stored hash, in either format. */
    public static function verify(string $password, string $stored): bool
    {
        if (self::isLegacyHash($stored)) {
            return hash_equals(strtolower($stored), sha1($password));
        }

        return str_starts_with($stored, '$') && password_verify($password, $stored);
    }

    public function checkCredentials($username, $password)
    {
        $stmt = $this->db->prepare('SELECT u.id, u.password FROM users u WHERE u.username = :username LIMIT 1');
        $stmt->bindValue(':username', (string) $username);
        $stmt->execute();

        $row = $stmt->fetchRow();

        if (!is_array($row)) {
            throw new UserNotFoundException();
        }

        $stored = (string) $row['password'];

        if (!self::verify((string) $password, $stored)) {
            throw new IncorrectPasswordException();
        }

        if (self::isLegacyHash($stored) || password_needs_rehash($stored, PASSWORD_DEFAULT)) {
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
