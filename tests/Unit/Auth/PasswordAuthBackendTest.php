<?php

declare(strict_types=1);

namespace Lanlist\Tests\Unit\Auth;

use Lanlist\Auth\PasswordAuthBackend;
use libAllure\Database;
use libAllure\exceptions\IncorrectPasswordException;
use libAllure\exceptions\UserNotFoundException;
use PHPUnit\Framework\TestCase;

/**
 * password_hash() for new passwords, and old sha1 hashes upgraded at login. Runs against an
 * in-memory SQLite users table, never the shared database.
 */
final class PasswordAuthBackendTest extends TestCase
{
    private Database $db;
    private PasswordAuthBackend $backend;

    protected function setUp(): void
    {
        $this->db = new class ('sqlite::memory:') extends Database {
            public function __construct(string $dsn)
            {
                \PDO::__construct($dsn, null, null);
                $this->setAttribute(\PDO::ATTR_STATEMENT_CLASS, ['\libAllure\DatabaseStatement', [$this]]);
                $this->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
            }
        };
        $this->db->exec("CREATE TABLE users (id INTEGER PRIMARY KEY, username TEXT, password TEXT, deletedAt TEXT, accountType TEXT NOT NULL DEFAULT 'human')");
        $this->db->exec("INSERT INTO users (id, username, password, deletedAt) VALUES (1, 'legacy', '" . sha1('old-secret') . "', null)");
        $this->db->exec("INSERT INTO users (id, username, password, deletedAt) VALUES (2, 'modern', '" . password_hash('new-secret', PASSWORD_DEFAULT) . "', null)");
        $this->db->exec("INSERT INTO users (id, username, password, deletedAt) VALUES (3, 'wrapped', '" . PasswordAuthBackend::wrapLegacyHash(sha1('dormant-secret')) . "', null)");
        $this->db->exec("INSERT INTO users (id, username, password, deletedAt) VALUES (4, 'deleted user #4', '" . password_hash('kept-somehow', PASSWORD_DEFAULT) . "', '2026-12-26 10:00:00')");
        $this->backend = new PasswordAuthBackend($this->db);
    }

    public function testAServiceAccountCannotLogIn(): void
    {
        $this->db->exec("INSERT INTO users (id, username, password, accountType) VALUES (5, 'svc-bot', '" . password_hash('a-password', PASSWORD_DEFAULT) . "', 'service')");

        $this->expectException(UserNotFoundException::class);
        $this->backend->checkCredentials('svc-bot', 'a-password');
    }

    public function testADeletedAccountCannotLogIn(): void
    {
        // Deleting clears the password anyway; deletedAt refuses it even if a hash were left behind.
        $this->expectException(UserNotFoundException::class);
        $this->backend->checkCredentials('deleted user #4', 'kept-somehow');
    }

    private function storedHash(int $id): string
    {
        return (string) $this->db->query('SELECT password FROM users WHERE id = ' . $id)->fetchColumn();
    }

    public function testNewPasswordsUsePasswordHash(): void
    {
        $hash = $this->backend->hashPassword('hunter22');

        $this->assertStringStartsWith('$2y$', $hash);
        $this->assertTrue(password_verify('hunter22', $hash));
        $this->assertNotSame($hash, $this->backend->hashPassword('hunter22'), 'salted');
        $this->assertLessThanOrEqual(255, strlen($hash), 'fits migration 23');
    }

    public function testLegacyHashLogsInAndIsUpgraded(): void
    {
        $this->assertTrue($this->backend->checkCredentials('legacy', 'old-secret'));

        $stored = $this->storedHash(1);
        $this->assertFalse(PasswordAuthBackend::isLegacyHash($stored));
        $this->assertTrue(password_verify('old-secret', $stored));

        // And the next login uses the new hash.
        $this->assertTrue($this->backend->checkCredentials('legacy', 'old-secret'));
        $this->assertSame($stored, $this->storedHash(1), 'not rehashed again');
    }

    public function testWrongPasswordOnLegacyHashIsRefusedAndNotUpgraded(): void
    {
        try {
            $this->backend->checkCredentials('legacy', 'guess');
            $this->fail('expected IncorrectPasswordException');
        } catch (IncorrectPasswordException) {
        }

        $this->assertSame(sha1('old-secret'), $this->storedHash(1));
    }

    public function testModernHash(): void
    {
        $this->assertTrue($this->backend->checkCredentials('modern', 'new-secret'));

        $this->expectException(IncorrectPasswordException::class);
        $this->backend->checkCredentials('modern', 'old-secret');
    }

    public function testUnknownUser(): void
    {
        $this->expectException(UserNotFoundException::class);
        $this->backend->checkCredentials('nobody', 'x');
    }

    public function testAStoredSha1OfThePasswordIsNotAPasswordHash(): void
    {
        // Someone who learned an old sha1 hash cannot log in by sending it as the password.
        $this->expectException(IncorrectPasswordException::class);
        $this->backend->checkCredentials('legacy', sha1('old-secret'));
    }

    public function testFailedUpgradeStillLogsIn(): void
    {
        // As before migration 23: the column is too short, so the UPDATE fails. Login must not.
        $this->db->exec('CREATE TRIGGER refuse BEFORE UPDATE ON users BEGIN SELECT RAISE(ABORT, \'Data too long\'); END');

        $this->assertTrue($this->backend->checkCredentials('legacy', 'old-secret'));
        $this->assertSame(sha1('old-secret'), $this->storedHash(1));
    }

    public function testWrappedHashLogsInAndIsUpgraded(): void
    {
        $this->assertStringStartsWith('sha1+bcrypt:$2y$', $this->storedHash(3));
        $this->assertStringNotContainsString(sha1('dormant-secret'), $this->storedHash(3), 'no plain sha1 left');

        $this->assertTrue($this->backend->checkCredentials('wrapped', 'dormant-secret'));

        $stored = $this->storedHash(3);
        $this->assertStringStartsWith('$2y$', $stored, 'now a normal password_hash()');
        $this->assertTrue(password_verify('dormant-secret', $stored));
    }

    public function testWrappedHashRefusesWrongPasswordsAndTheOldHashItself(): void
    {
        foreach (['guess', sha1('dormant-secret')] as $attempt) {
            try {
                $this->backend->checkCredentials('wrapped', $attempt);
                $this->fail('expected IncorrectPasswordException for ' . $attempt);
            } catch (IncorrectPasswordException) {
            }
        }

        $this->assertStringStartsWith(PasswordAuthBackend::WRAPPED_PREFIX, $this->storedHash(3), 'unchanged');
    }

    public function testOnlySha1HashesCanBeWrapped(): void
    {
        $this->assertLessThanOrEqual(255, strlen(PasswordAuthBackend::wrapLegacyHash(sha1('x'))));

        $this->expectException(\InvalidArgumentException::class);
        PasswordAuthBackend::wrapLegacyHash(password_hash('x', PASSWORD_DEFAULT));
    }
}
