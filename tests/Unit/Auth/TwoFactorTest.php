<?php

declare(strict_types=1);

namespace Lanlist\Tests\Unit\Auth;

use Lanlist\Auth\SecretBox;
use Lanlist\Auth\Totp;
use Lanlist\Auth\TwoFactor;
use PHPUnit\Framework\TestCase;

/** Two-factor storage and checks, against in-memory SQLite tables, never the shared database. */
final class TwoFactorTest extends TestCase
{
    private \PDO $db;
    private int $now = 1_800_000_015;
    private TwoFactor $twoFactor;
    private string $secret;

    protected function setUp(): void
    {
        $this->db = new \PDO('sqlite::memory:', null, null, [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
        $this->db->exec('CREATE TABLE users (id INTEGER PRIMARY KEY, username TEXT, "group" INTEGER, totpSecret TEXT, totpEnabledAt TEXT, totpLastStep INTEGER)');
        $this->db->exec('CREATE TABLE user_recovery_codes (id INTEGER PRIMARY KEY, userId INTEGER, codeHash TEXT, createdAt TEXT, usedAt TEXT)');
        $this->db->exec('CREATE TABLE permissions (id INTEGER PRIMARY KEY, "key" TEXT)');
        $this->db->exec('CREATE TABLE privileges_g ("group" INTEGER, permission INTEGER)');
        $this->db->exec('CREATE TABLE privileges_u (user INTEGER, permission INTEGER)');
        $this->db->exec("INSERT INTO permissions VALUES (10, 'SUPERUSER'), (28, 'MODERATOR'), (5, 'EVENT_EDIT')");
        $this->db->exec('INSERT INTO privileges_g VALUES (102, 10), (103, 28), (2, 5)');
        $this->db->exec("INSERT INTO users (id, username, \"group\") VALUES (1, 'admin', 102), (2, 'mod', 103), (3, 'pleb', 2), (4, 'special', 2)");
        $this->db->exec('INSERT INTO privileges_u VALUES (4, 28)');

        $this->twoFactor = new TwoFactor($this->db, new SecretBox(str_repeat('ab', 32)), fn (): int => $this->now);
        $this->secret = '12345678901234567890';
    }

    private function code(int $stepOffset = 0): string
    {
        return Totp::codeAt($this->secret, Totp::stepAt($this->now) + $stepOffset);
    }

    public function testStaffByGroupOrOwnPermission(): void
    {
        $this->assertTrue($this->twoFactor->isStaff(1));
        $this->assertTrue($this->twoFactor->isStaff(2));
        $this->assertFalse($this->twoFactor->isStaff(3));
        $this->assertTrue($this->twoFactor->isStaff(4));
        $this->assertFalse($this->twoFactor->isStaff(999));
    }

    public function testEnableStoresAnEncryptedSecretAndRecoveryCodes(): void
    {
        $this->assertFalse($this->twoFactor->isEnabled(3));

        $codes = $this->twoFactor->enable(3, $this->secret, Totp::stepAt($this->now) - 1);

        $this->assertTrue($this->twoFactor->isEnabled(3));
        $this->assertCount(10, $codes);
        $this->assertCount(10, array_unique($codes));
        $this->assertMatchesRegularExpression('/^[A-HJ-NP-Z2-9]{5}-[A-HJ-NP-Z2-9]{5}$/', $codes[0]);
        $this->assertSame(10, $this->twoFactor->remainingRecoveryCodes(3));

        $stored = (string) $this->db->query('SELECT totpSecret FROM users WHERE id = 3')->fetchColumn();
        $this->assertStringStartsWith('v1:', $stored);
        $this->assertStringNotContainsString(Totp::base32Encode($this->secret), $stored);
        $hashes = $this->db->query('SELECT codeHash FROM user_recovery_codes')->fetchAll(\PDO::FETCH_COLUMN);
        $this->assertNotContains($codes[0], $hashes, 'only hashes are kept');
    }

    public function testAppCodeWorksOnce(): void
    {
        $this->twoFactor->enable(3, $this->secret, Totp::stepAt($this->now) - 5);

        $this->assertSame(TwoFactor::METHOD_APP, $this->twoFactor->verify(3, $this->code()));
        $this->assertNull($this->twoFactor->verify(3, $this->code()), 'replay refused');
        $this->assertNull($this->twoFactor->verify(3, $this->code(-1)), 'older codes refused after a newer one');

        $this->now += 30;
        $this->assertSame(TwoFactor::METHOD_APP, $this->twoFactor->verify(3, $this->code()));
    }

    public function testTheCodeUsedToConfirmSetupCannotLogIn(): void
    {
        $step = Totp::stepAt($this->now);
        $this->twoFactor->enable(3, $this->secret, $step);

        $this->assertNull($this->twoFactor->verify(3, $this->code()));
    }

    public function testRecoveryCodesWorkOnceInAnyFormat(): void
    {
        $codes = $this->twoFactor->enable(3, $this->secret, 0);

        $this->assertSame(TwoFactor::METHOD_RECOVERY, $this->twoFactor->verify(3, strtolower(str_replace('-', ' ', $codes[2]))));
        $this->assertNull($this->twoFactor->verify(3, $codes[2]), 'used up');
        $this->assertSame(9, $this->twoFactor->remainingRecoveryCodes(3));
        $this->assertNull($this->twoFactor->verify(1, $codes[3]), 'another user cannot use them');
        $this->assertNull($this->twoFactor->verify(3, 'AAAAA-AAAAA'));

        $fresh = $this->twoFactor->newRecoveryCodes(3);
        $this->assertNull($this->twoFactor->verify(3, $codes[3]), 'old codes replaced');
        $this->assertSame(TwoFactor::METHOD_RECOVERY, $this->twoFactor->verify(3, $fresh[0]));
    }

    public function testWrongCodesAndDisabledAccounts(): void
    {
        $this->assertNull($this->twoFactor->verify(3, $this->code()), 'not enabled');

        $this->twoFactor->enable(3, $this->secret, 0);
        $valid = [$this->code(-1), $this->code(), $this->code(1)];
        $wrong = in_array('000000', $valid, true) ? '111111' : '000000';
        $this->assertNull($this->twoFactor->verify(3, $wrong));
        $this->assertNull($this->twoFactor->verify(3, ''));

        $this->twoFactor->disable(3);
        $this->assertFalse($this->twoFactor->isEnabled(3));
        $this->assertSame(0, $this->twoFactor->remainingRecoveryCodes(3));
        $this->assertNull($this->twoFactor->verify(3, $this->code()));
    }
}
