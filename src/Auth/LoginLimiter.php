<?php

declare(strict_types=1);

namespace Lanlist\Auth;

/**
 * Limits on password guessing, from the login_attempts table (migration 24).
 *
 * Login:
 * - an IP with LOGIN_IP_CHALLENGE failures in 15 minutes must pass Turnstile;
 * - an IP with LOGIN_IP_BLOCK failures in an hour is refused until they age out;
 * - an account with LOGIN_ACCOUNT_CHALLENGE failures in 15 minutes since its last good login needs
 *   Turnstile for every login. Accounts are never locked, so nobody can lock out a real user by
 *   guessing wrongly on purpose.
 *
 * Two-factor codes: an account with TWO_FACTOR_ACCOUNT_BLOCK wrong codes in 15 minutes (since its
 * last good code), or an IP at the login IP block, is refused until they age out. The password was
 * right, so this can only be someone who knows it.
 *
 * Password reset requests: RESET_IP_BLOCK an hour per IP, RESET_EMAIL_BLOCK an hour per address.
 *
 * Times come from PHP's clock for both writing and counting, so the database's time zone doesn't
 * matter. A database error never stops a login: it is logged and the limiter lets the request on
 * (the table may not exist yet, and tests run against a read-only database).
 */
final class LoginLimiter
{
    public const OK = 'ok';
    public const CHALLENGE = 'challenge';
    public const BLOCKED = 'blocked';

    public const KIND_LOGIN = 'login';
    public const KIND_TWO_FACTOR = '2fa';
    public const KIND_RESET = 'reset';

    public const LOGIN_IP_CHALLENGE = 10;
    public const LOGIN_IP_CHALLENGE_MINUTES = 15;
    public const LOGIN_IP_BLOCK = 30;
    public const LOGIN_IP_BLOCK_MINUTES = 60;
    public const LOGIN_ACCOUNT_CHALLENGE = 5;
    public const LOGIN_ACCOUNT_CHALLENGE_MINUTES = 15;

    public const TWO_FACTOR_ACCOUNT_BLOCK = 5;
    public const TWO_FACTOR_MINUTES = 15;

    public const RESET_IP_BLOCK = 5;
    public const RESET_EMAIL_BLOCK = 3;
    public const RESET_MINUTES = 60;

    /** @var \Closure(): int */
    private \Closure $now;

    /** @var \Closure(string): void */
    private \Closure $onError;

    /**
     * @param (\Closure(): int)|null $now the current Unix time, for tests
     * @param (\Closure(string): void)|null $onError where database errors are reported, default error_log
     */
    public function __construct(private readonly \PDO $db, ?\Closure $now = null, ?\Closure $onError = null)
    {
        $this->now = $now ?? static fn (): int => time();
        $this->onError = $onError ?? static function (string $message): void {
            error_log($message);
        };
    }

    public static function normaliseName(string $name): string
    {
        return mb_substr(mb_strtolower(trim($name)), 0, 128);
    }

    /** For showing the login form, before a username is known: only the IP counts. */
    public function loginIpStatus(string $ip): string
    {
        if ($this->failuresFromIp(self::KIND_LOGIN, $ip, self::LOGIN_IP_BLOCK_MINUTES) >= self::LOGIN_IP_BLOCK) {
            return self::BLOCKED;
        }

        if ($this->failuresFromIp(self::KIND_LOGIN, $ip, self::LOGIN_IP_CHALLENGE_MINUTES) >= self::LOGIN_IP_CHALLENGE) {
            return self::CHALLENGE;
        }

        return self::OK;
    }

    public function loginStatus(string $ip, string $username): string
    {
        $ipStatus = $this->loginIpStatus($ip);
        if ($ipStatus !== self::OK) {
            return $ipStatus;
        }

        if ($username !== '' && $this->accountFailures(self::KIND_LOGIN, $username, self::LOGIN_ACCOUNT_CHALLENGE_MINUTES) >= self::LOGIN_ACCOUNT_CHALLENGE) {
            return self::CHALLENGE;
        }

        return self::OK;
    }

    /** OK or BLOCKED. */
    public function twoFactorStatus(string $ip, string $username): string
    {
        if ($this->failuresFromIp(self::KIND_TWO_FACTOR, $ip, self::LOGIN_IP_BLOCK_MINUTES) >= self::LOGIN_IP_BLOCK
            || $this->accountFailures(self::KIND_TWO_FACTOR, $username, self::TWO_FACTOR_MINUTES) >= self::TWO_FACTOR_ACCOUNT_BLOCK) {
            return self::BLOCKED;
        }

        return self::OK;
    }

    /** OK or BLOCKED: every request counts, whether or not the address has an account. */
    public function resetStatus(string $ip, string $email): string
    {
        $since = $this->since(self::RESET_MINUTES);

        $fromIp = $this->count('SELECT COUNT(*) FROM login_attempts WHERE kind = ? AND ip = ? AND attemptedAt >= ?', [self::KIND_RESET, $ip, $since]);
        $forEmail = $this->count('SELECT COUNT(*) FROM login_attempts WHERE kind = ? AND username = ? AND attemptedAt >= ?', [self::KIND_RESET, self::normaliseName($email), $since]);

        return ($fromIp >= self::RESET_IP_BLOCK || $forEmail >= self::RESET_EMAIL_BLOCK) ? self::BLOCKED : self::OK;
    }

    public function record(string $kind, string $ip, string $username, bool $success): void
    {
        try {
            $stmt = $this->db->prepare('INSERT INTO login_attempts (kind, ip, username, success, attemptedAt) VALUES (?, ?, ?, ?, ?)');
            $stmt->execute([$kind, substr($ip, 0, 45), self::normaliseName($username), $success ? 1 : 0, $this->since(0)]);
        } catch (\PDOException $e) {
            ($this->onError)('LoginLimiter: could not record a ' . $kind . ' attempt: ' . $e->getMessage());
        }
    }

    public function failuresFromIp(string $kind, string $ip, int $minutes): int
    {
        return $this->count(
            'SELECT COUNT(*) FROM login_attempts WHERE kind = ? AND ip = ? AND success = 0 AND attemptedAt >= ?',
            [$kind, $ip, $this->since($minutes)]
        );
    }

    /** Failures for an account in the window, after its most recent success. */
    public function accountFailures(string $kind, string $username, int $minutes): int
    {
        $name = self::normaliseName($username);

        return $this->count(
            'SELECT COUNT(*) FROM login_attempts WHERE kind = ? AND username = ? AND success = 0 AND attemptedAt >= ?'
            . ' AND attemptedAt > COALESCE((SELECT MAX(s.attemptedAt) FROM login_attempts s WHERE s.kind = ? AND s.username = ? AND s.success = 1), ?)',
            [$kind, $name, $this->since($minutes), $kind, $name, '1970-01-01 00:00:00']
        );
    }

    private function since(int $minutes): string
    {
        return date('Y-m-d H:i:s', ($this->now)() - $minutes * 60);
    }

    /** @param list<string|int> $params */
    private function count(string $sql, array $params): int
    {
        try {
            $stmt = $this->db->prepare($sql);
            $stmt->execute($params);

            return (int) $stmt->fetchColumn();
        } catch (\PDOException $e) {
            ($this->onError)('LoginLimiter: could not count attempts: ' . $e->getMessage());

            return 0;
        }
    }
}
