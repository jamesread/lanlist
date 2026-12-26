<?php

declare(strict_types=1);

namespace Lanlist\Auth;

/**
 * API tokens for service accounts (docs/service-accounts.md).
 *
 * A token is "lanlist_svc_" and 43 random base64url characters (32 bytes). Only its SHA-256 is
 * stored, so a database copy does not give anyone a working token; with that much randomness a
 * plain hash is enough (no salt or slow hash needed, unlike passwords). The token is shown once.
 */
final class ServiceTokens
{
    public const PREFIX = 'lanlist_svc_';
    private const PREFIX_SHOWN = 20;
    /** lastUsedAt is written at most this often per token, so busy clients don't write on every request. */
    private const LAST_USED_EVERY_SECONDS = 60;

    public function __construct(private readonly \PDO $db)
    {
    }

    public static function hash(string $token): string
    {
        return hash('sha256', $token);
    }

    public static function looksLikeToken(string $token): bool
    {
        return (bool) preg_match('/^' . preg_quote(self::PREFIX, '/') . '[A-Za-z0-9_-]{43}$/', $token);
    }

    /**
     * Makes a token for a service account.
     *
     * @return array{id: int, token: string, prefix: string}
     */
    public function issue(int $userId, string $name, ?int $createdBy, ?int $expiresAt, ?int $now = null): array
    {
        if (!$this->isServiceAccount($userId)) {
            throw new \InvalidArgumentException('Tokens are only for service accounts.');
        }

        $name = trim($name);
        if ($name === '' || mb_strlen($name) > 64) {
            throw new \InvalidArgumentException('A token needs a name of 1 to 64 characters.');
        }

        $token = self::PREFIX . rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        $prefix = substr($token, 0, self::PREFIX_SHOWN);
        $now ??= time();

        $stmt = $this->db->prepare('INSERT INTO service_tokens (userId, name, tokenHash, tokenPrefix, createdBy, createdAt, expiresAt) VALUES (?, ?, ?, ?, ?, ?, ?)');
        $stmt->execute([$userId, $name, self::hash($token), $prefix, $createdBy, self::time($now), $expiresAt === null ? null : self::time($expiresAt)]);

        return ['id' => (int) $this->db->lastInsertId(), 'token' => $token, 'prefix' => $prefix];
    }

    /**
     * The service account a token belongs to, or null when the token is unknown, revoked, expired,
     * or its account is no longer a usable service account (deleted, or turned into something else).
     */
    public function authenticate(string $token, string $ip = '', ?int $now = null): ?int
    {
        if (!self::looksLikeToken($token)) {
            return null;
        }

        $now ??= time();
        $stmt = $this->db->prepare(
            'SELECT t.id, t.userId, t.expiresAt, t.revokedAt, t.lastUsedAt, u.accountType, u.deletedAt'
            . ' FROM service_tokens t JOIN users u ON u.id = t.userId WHERE t.tokenHash = ?'
        );
        $stmt->execute([self::hash($token)]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);

        if (!is_array($row) || $row['revokedAt'] !== null || $row['deletedAt'] !== null || $row['accountType'] !== 'service') {
            return null;
        }

        if ($row['expiresAt'] !== null && strtotime((string) $row['expiresAt'] . ' UTC') <= $now) {
            return null;
        }

        if ($row['lastUsedAt'] === null || strtotime((string) $row['lastUsedAt'] . ' UTC') <= $now - self::LAST_USED_EVERY_SECONDS) {
            $this->db->prepare('UPDATE service_tokens SET lastUsedAt = ?, lastUsedIp = ? WHERE id = ?')
                ->execute([self::time($now), $ip === '' ? null : substr($ip, 0, 45), (int) $row['id']]);
        }

        return (int) $row['userId'];
    }

    /** @return bool whether a token was revoked (false if it was already revoked or doesn't exist) */
    public function revoke(int $tokenId, ?int $now = null): bool
    {
        $stmt = $this->db->prepare('UPDATE service_tokens SET revokedAt = ? WHERE id = ? AND revokedAt IS NULL');
        $stmt->execute([self::time($now ?? time()), $tokenId]);

        return $stmt->rowCount() > 0;
    }

    public function revokeAllFor(int $userId, ?int $now = null): int
    {
        $stmt = $this->db->prepare('UPDATE service_tokens SET revokedAt = ? WHERE userId = ? AND revokedAt IS NULL');
        $stmt->execute([self::time($now ?? time()), $userId]);

        return $stmt->rowCount();
    }

    /** @return list<array<string, mixed>> a service account's tokens, newest first, without hashes */
    public function listFor(int $userId): array
    {
        $stmt = $this->db->prepare('SELECT id, userId, name, tokenPrefix, createdBy, createdAt, expiresAt, lastUsedAt, lastUsedIp, revokedAt FROM service_tokens WHERE userId = ? ORDER BY id DESC');
        $stmt->execute([$userId]);

        return $stmt->fetchAll(\PDO::FETCH_ASSOC);
    }

    private function isServiceAccount(int $userId): bool
    {
        $stmt = $this->db->prepare('SELECT accountType, deletedAt FROM users WHERE id = ?');
        $stmt->execute([$userId]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);

        return is_array($row) && $row['accountType'] === 'service' && $row['deletedAt'] === null;
    }

    private static function time(int $timestamp): string
    {
        return gmdate('Y-m-d H:i:s', $timestamp);
    }
}
