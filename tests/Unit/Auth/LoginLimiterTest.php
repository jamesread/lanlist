<?php

declare(strict_types=1);

namespace Lanlist\Tests\Unit\Auth;

use Lanlist\Auth\LoginLimiter;
use PHPUnit\Framework\TestCase;

/** Login limits, against an in-memory SQLite login_attempts table, never the shared database. */
final class LoginLimiterTest extends TestCase
{
    private \PDO $db;
    private int $now = 1_800_000_000;
    private LoginLimiter $limiter;

    protected function setUp(): void
    {
        $this->db = new \PDO('sqlite::memory:', null, null, [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
        $this->db->exec('CREATE TABLE login_attempts (id INTEGER PRIMARY KEY, kind TEXT, ip TEXT, username TEXT, success INTEGER, attemptedAt TEXT)');
        $this->limiter = new LoginLimiter($this->db, fn (): int => $this->now);
    }

    private function failLogin(string $ip, string $username, int $times = 1, string $kind = LoginLimiter::KIND_LOGIN): void
    {
        for ($i = 0; $i < $times; $i++) {
            $this->limiter->record($kind, $ip, $username, false);
        }
    }

    public function testFreshVisitorIsOk(): void
    {
        $this->assertSame(LoginLimiter::OK, $this->limiter->loginIpStatus('1.2.3.4'));
        $this->assertSame(LoginLimiter::OK, $this->limiter->loginStatus('1.2.3.4', 'pleb'));
    }

    public function testIpChallengeThenBlock(): void
    {
        $this->failLogin('1.2.3.4', 'a', LoginLimiter::LOGIN_IP_CHALLENGE - 1);
        $this->assertSame(LoginLimiter::OK, $this->limiter->loginIpStatus('1.2.3.4'));

        $this->failLogin('1.2.3.4', 'b');
        $this->assertSame(LoginLimiter::CHALLENGE, $this->limiter->loginIpStatus('1.2.3.4'));
        $this->assertSame(LoginLimiter::OK, $this->limiter->loginIpStatus('5.6.7.8'), 'other IPs unaffected');

        $this->failLogin('1.2.3.4', 'c', LoginLimiter::LOGIN_IP_BLOCK - LoginLimiter::LOGIN_IP_CHALLENGE);
        $this->assertSame(LoginLimiter::BLOCKED, $this->limiter->loginStatus('1.2.3.4', 'anyone'));
    }

    public function testIpWindowsExpire(): void
    {
        $this->failLogin('1.2.3.4', 'a', LoginLimiter::LOGIN_IP_BLOCK);

        $this->now += 16 * 60;
        $this->assertSame(LoginLimiter::BLOCKED, $this->limiter->loginIpStatus('1.2.3.4'), 'blocked for the hour');

        $this->now += 45 * 60;
        $this->assertSame(LoginLimiter::OK, $this->limiter->loginIpStatus('1.2.3.4'));
    }

    public function testAccountChallengeFromManyIpsButNoLockout(): void
    {
        for ($i = 1; $i <= LoginLimiter::LOGIN_ACCOUNT_CHALLENGE; $i++) {
            $this->failLogin('10.0.0.' . $i, 'Pleb');
        }

        $this->assertSame(LoginLimiter::CHALLENGE, $this->limiter->loginStatus('9.9.9.9', 'pleb'), 'case-insensitive, any IP');
        $this->assertSame(LoginLimiter::OK, $this->limiter->loginIpStatus('9.9.9.9'));
        $this->assertSame(LoginLimiter::OK, $this->limiter->loginStatus('9.9.9.9', 'someone-else'));

        // Many more failures still only ask for Turnstile: the account itself is never refused.
        for ($i = 0; $i < 50; $i++) {
            $this->failLogin('10.1.' . $i . '.1', 'pleb');
        }
        $this->assertSame(LoginLimiter::CHALLENGE, $this->limiter->loginStatus('9.9.9.9', 'pleb'));
    }

    public function testSuccessClearsTheAccountCounter(): void
    {
        $this->failLogin('1.1.1.1', 'pleb', LoginLimiter::LOGIN_ACCOUNT_CHALLENGE);
        $this->now += 1;
        $this->limiter->record(LoginLimiter::KIND_LOGIN, '2.2.2.2', 'pleb', true);
        $this->now += 1;

        $this->assertSame(0, $this->limiter->accountFailures(LoginLimiter::KIND_LOGIN, 'pleb', 15));
        $this->assertSame(LoginLimiter::OK, $this->limiter->loginStatus('2.2.2.2', 'pleb'));
        $this->assertSame(LoginLimiter::LOGIN_ACCOUNT_CHALLENGE, $this->limiter->failuresFromIp(LoginLimiter::KIND_LOGIN, '1.1.1.1', 15), 'the IP still counts');
    }

    public function testKindsAreSeparate(): void
    {
        $this->failLogin('1.2.3.4', 'pleb', LoginLimiter::LOGIN_IP_BLOCK, LoginLimiter::KIND_TWO_FACTOR);
        $this->assertSame(LoginLimiter::OK, $this->limiter->loginStatus('1.2.3.4', 'pleb'));
    }

    public function testTwoFactorCodesAreBlockedPerAccount(): void
    {
        $this->failLogin('1.1.1.1', 'pleb', LoginLimiter::TWO_FACTOR_ACCOUNT_BLOCK - 1, LoginLimiter::KIND_TWO_FACTOR);
        $this->assertSame(LoginLimiter::OK, $this->limiter->twoFactorStatus('2.2.2.2', 'pleb'));

        $this->failLogin('2.2.2.2', 'pleb', 1, LoginLimiter::KIND_TWO_FACTOR);
        $this->assertSame(LoginLimiter::BLOCKED, $this->limiter->twoFactorStatus('3.3.3.3', 'pleb'));
        $this->assertSame(LoginLimiter::OK, $this->limiter->loginStatus('3.3.3.3', 'pleb'), 'password logins are counted apart');

        $this->now += 16 * 60;
        $this->assertSame(LoginLimiter::OK, $this->limiter->twoFactorStatus('3.3.3.3', 'pleb'));
    }

    public function testResetLimitsPerIpAndPerAddress(): void
    {
        for ($i = 0; $i < LoginLimiter::RESET_EMAIL_BLOCK; $i++) {
            $this->assertSame(LoginLimiter::OK, $this->limiter->resetStatus('1.1.1.' . $i, 'Someone@Example.com'));
            $this->limiter->record(LoginLimiter::KIND_RESET, '1.1.1.' . $i, 'Someone@Example.com', $i === 0);
        }
        $this->assertSame(LoginLimiter::BLOCKED, $this->limiter->resetStatus('8.8.8.8', 'someone@example.com'), 'per address, success or not');

        for ($i = 0; $i < LoginLimiter::RESET_IP_BLOCK; $i++) {
            $this->limiter->record(LoginLimiter::KIND_RESET, '7.7.7.7', 'x' . $i . '@example.com', false);
        }
        $this->assertSame(LoginLimiter::BLOCKED, $this->limiter->resetStatus('7.7.7.7', 'new@example.com'), 'per IP');

        $this->now += 61 * 60;
        $this->assertSame(LoginLimiter::OK, $this->limiter->resetStatus('7.7.7.7', 'someone@example.com'));
    }

    public function testDatabaseErrorsLetTheRequestOn(): void
    {
        $this->db->exec('DROP TABLE login_attempts');
        $errors = [];
        $limiter = new LoginLimiter($this->db, fn (): int => $this->now, function (string $message) use (&$errors): void {
            $errors[] = $message;
        });

        $limiter->record(LoginLimiter::KIND_LOGIN, '1.2.3.4', 'pleb', false);
        $this->assertSame(LoginLimiter::OK, $limiter->loginStatus('1.2.3.4', 'pleb'));
        $this->assertSame(LoginLimiter::OK, $limiter->resetStatus('1.2.3.4', 'a@example.com'));
        $this->assertNotEmpty($errors);
        $this->assertStringContainsString('could not record a login attempt', $errors[0]);
    }

    public function testLongNamesAndIpsAreCut(): void
    {
        $this->limiter->record(LoginLimiter::KIND_LOGIN, str_repeat('1', 60), str_repeat('A', 300), false);
        $row = $this->db->query('SELECT ip, username FROM login_attempts')->fetch(\PDO::FETCH_ASSOC);

        $this->assertSame(45, strlen($row['ip']));
        $this->assertSame(str_repeat('a', 128), $row['username']);
    }
}
