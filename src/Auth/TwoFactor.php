<?php

declare(strict_types=1);

namespace Lanlist\Auth;

/**
 * Two-factor login with an authenticator app (migration 25): the encrypted TOTP secret and last used
 * step in users, and single-use recovery codes in user_recovery_codes (only their SHA-256 is kept;
 * each is 50 random bits, so a slow hash is not needed).
 *
 * Staff (anyone whose group or own permissions include SUPERUSER or MODERATOR) must use it.
 */
final class TwoFactor
{
    public const RECOVERY_CODE_COUNT = 10;
    public const METHOD_APP = 'app';
    public const METHOD_RECOVERY = 'recovery';

    /** No 0/O or 1/I/L, so codes copied from paper are read right. */
    private const RECOVERY_ALPHABET = 'ABCDEFGHJKMNPQRSTUVWXYZ23456789';

    /** @var \Closure(): int */
    private \Closure $now;

    /** @param (\Closure(): int)|null $now the current Unix time, for tests */
    public function __construct(private readonly \PDO $db, private readonly SecretBox $box, ?\Closure $now = null)
    {
        $this->now = $now ?? static fn (): int => time();
    }

    public function isEnabled(int $userId): bool
    {
        $stmt = $this->db->prepare('SELECT totpSecret FROM users WHERE id = ?');
        $stmt->execute([$userId]);

        return (string) $stmt->fetchColumn() !== '';
    }

    public function isStaff(int $userId): bool
    {
        $stmt = $this->db->prepare(
            "SELECT COUNT(*) FROM users u WHERE u.id = ? AND ("
            . " EXISTS (SELECT 1 FROM privileges_g pg JOIN permissions p ON p.id = pg.permission WHERE pg.`group` = u.`group` AND p.`key` IN ('SUPERUSER', 'MODERATOR'))"
            . " OR EXISTS (SELECT 1 FROM privileges_u pu JOIN permissions p ON p.id = pu.permission WHERE pu.user = u.id AND p.`key` IN ('SUPERUSER', 'MODERATOR')))"
        );
        $stmt->execute([$userId]);

        return (int) $stmt->fetchColumn() > 0;
    }

    /**
     * Turns two-factor on with a secret the user has just proved by entering a code for it.
     *
     * @return list<string> the new recovery codes, to show once
     */
    public function enable(int $userId, string $secret, int $confirmedStep): array
    {
        // Recovery codes first: if setting the secret then fails, nothing is turned on.
        $codes = $this->newRecoveryCodes($userId);

        $stmt = $this->db->prepare('UPDATE users SET totpSecret = ?, totpEnabledAt = ?, totpLastStep = ? WHERE id = ?');
        $stmt->execute([$this->box->encrypt($secret), $this->timestamp(), $confirmedStep, $userId]);

        return $codes;
    }

    public function disable(int $userId): void
    {
        $this->db->prepare('UPDATE users SET totpSecret = NULL, totpEnabledAt = NULL, totpLastStep = NULL WHERE id = ?')->execute([$userId]);
        $this->db->prepare('DELETE FROM user_recovery_codes WHERE userId = ?')->execute([$userId]);
    }

    /**
     * Checks an app code or a recovery code, and uses it up.
     *
     * @return self::METHOD_*|null which kind of code worked, or null
     */
    public function verify(int $userId, string $code): ?string
    {
        $stmt = $this->db->prepare('SELECT totpSecret, totpLastStep FROM users WHERE id = ?');
        $stmt->execute([$userId]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);

        if (!is_array($row) || (string) $row['totpSecret'] === '') {
            return null;
        }

        $lastStep = $row['totpLastStep'] === null ? null : (int) $row['totpLastStep'];
        $step = Totp::matchingStep($this->box->decrypt((string) $row['totpSecret']), $code, ($this->now)(), $lastStep);

        if ($step !== null) {
            // Only one request can move the step on, so the same code can't log in twice.
            $update = $this->db->prepare('UPDATE users SET totpLastStep = ? WHERE id = ? AND (totpLastStep IS NULL OR totpLastStep < ?)');
            $update->execute([$step, $userId, $step]);

            return $update->rowCount() === 1 ? self::METHOD_APP : null;
        }

        return $this->useRecoveryCode($userId, $code) ? self::METHOD_RECOVERY : null;
    }

    /**
     * Replaces the user's recovery codes.
     *
     * @return list<string>
     */
    public function newRecoveryCodes(int $userId): array
    {
        $this->db->prepare('DELETE FROM user_recovery_codes WHERE userId = ?')->execute([$userId]);

        $insert = $this->db->prepare('INSERT INTO user_recovery_codes (userId, codeHash, createdAt) VALUES (?, ?, ?)');
        $codes = [];
        for ($i = 0; $i < self::RECOVERY_CODE_COUNT; $i++) {
            $code = self::newRecoveryCode();
            $insert->execute([$userId, self::hashRecoveryCode($code), $this->timestamp()]);
            $codes[] = $code;
        }

        return $codes;
    }

    public function remainingRecoveryCodes(int $userId): int
    {
        $stmt = $this->db->prepare('SELECT COUNT(*) FROM user_recovery_codes WHERE userId = ? AND usedAt IS NULL');
        $stmt->execute([$userId]);

        return (int) $stmt->fetchColumn();
    }

    public static function newRecoveryCode(): string
    {
        $chars = '';
        for ($i = 0; $i < 10; $i++) {
            $chars .= self::RECOVERY_ALPHABET[random_int(0, strlen(self::RECOVERY_ALPHABET) - 1)];
        }

        return substr($chars, 0, 5) . '-' . substr($chars, 5);
    }

    public static function hashRecoveryCode(string $code): string
    {
        return hash('sha256', strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $code) ?? ''));
    }

    private function useRecoveryCode(int $userId, string $code): bool
    {
        $normalised = preg_replace('/[^A-Za-z0-9]/', '', $code) ?? '';
        if (strlen($normalised) !== 10) {
            return false;
        }

        $stmt = $this->db->prepare('UPDATE user_recovery_codes SET usedAt = ? WHERE userId = ? AND codeHash = ? AND usedAt IS NULL');
        $stmt->execute([$this->timestamp(), $userId, self::hashRecoveryCode($normalised)]);

        return $stmt->rowCount() === 1;
    }

    private function timestamp(): string
    {
        return date('Y-m-d H:i:s', ($this->now)());
    }
}
