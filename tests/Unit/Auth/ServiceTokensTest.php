<?php

declare(strict_types=1);

namespace Lanlist\Tests\Unit\Auth;

use Lanlist\Auth\ServiceTokens;
use PHPUnit\Framework\TestCase;

/** Service account tokens, against in-memory SQLite tables, never the shared database. */
final class ServiceTokensTest extends TestCase
{
    private const NOW = 1_800_000_000;

    private \PDO $db;
    private ServiceTokens $tokens;

    protected function setUp(): void
    {
        $this->db = new \PDO('sqlite::memory:', null, null, [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
        $this->db->exec("CREATE TABLE users (id INTEGER PRIMARY KEY, username TEXT, accountType TEXT NOT NULL DEFAULT 'human', deletedAt TEXT)");
        $this->db->exec('CREATE TABLE service_tokens (id INTEGER PRIMARY KEY AUTOINCREMENT, userId INTEGER NOT NULL, name TEXT NOT NULL, tokenHash TEXT NOT NULL UNIQUE, tokenPrefix TEXT NOT NULL,'
            . ' createdBy INTEGER, createdAt TEXT NOT NULL, expiresAt TEXT, lastUsedAt TEXT, lastUsedIp TEXT, revokedAt TEXT)');
        $this->db->exec("INSERT INTO users (id, username, accountType) VALUES (1, 'svc-bot', 'service'), (2, 'person', 'human'), (3, 'svc-other', 'service')");
        $this->tokens = new ServiceTokens($this->db);
    }

    private function column(string $sql): mixed
    {
        return $this->db->query($sql)->fetchColumn();
    }

    public function testIssuedTokensWorkAndOnlyTheirHashIsStored(): void
    {
        $issued = $this->tokens->issue(1, 'claude', 9, null, self::NOW);

        $this->assertMatchesRegularExpression('/^lanlist_svc_[A-Za-z0-9_-]{43}$/', $issued['token']);
        $this->assertTrue(ServiceTokens::looksLikeToken($issued['token']));
        $this->assertSame(substr($issued['token'], 0, 20), $issued['prefix']);
        $this->assertSame(hash('sha256', $issued['token']), $this->column('SELECT tokenHash FROM service_tokens'));
        $this->assertStringNotContainsString($issued['token'], json_encode($this->db->query('SELECT * FROM service_tokens')->fetchAll(\PDO::FETCH_ASSOC), JSON_THROW_ON_ERROR));
        $this->assertNotSame($issued['token'], $this->tokens->issue(1, 'second', 9, null, self::NOW)['token'], 'random');

        $this->assertSame(1, $this->tokens->authenticate($issued['token'], '203.0.113.5', self::NOW));
        $this->assertSame(gmdate('Y-m-d H:i:s', self::NOW), $this->column('SELECT lastUsedAt FROM service_tokens WHERE id = ' . $issued['id']));
        $this->assertSame('203.0.113.5', $this->column('SELECT lastUsedIp FROM service_tokens WHERE id = ' . $issued['id']));
    }

    public function testLastUsedIsWrittenAtMostOnceAMinute(): void
    {
        $issued = $this->tokens->issue(1, 'claude', null, null, self::NOW);
        $this->tokens->authenticate($issued['token'], '1.1.1.1', self::NOW);
        $this->tokens->authenticate($issued['token'], '2.2.2.2', self::NOW + 30);
        $this->assertSame('1.1.1.1', $this->column('SELECT lastUsedIp FROM service_tokens'));

        $this->tokens->authenticate($issued['token'], '3.3.3.3', self::NOW + 61);
        $this->assertSame('3.3.3.3', $this->column('SELECT lastUsedIp FROM service_tokens'));
    }

    public function testWrongOrMalformedTokensAreRefused(): void
    {
        $issued = $this->tokens->issue(1, 'claude', null, null, self::NOW);

        foreach (['', 'nope', substr($issued['token'], 0, -1), $issued['token'] . 'x', 'lanlist_svc_' . str_repeat('A', 43), strtoupper($issued['token'])] as $wrong) {
            $this->assertNull($this->tokens->authenticate($wrong, '', self::NOW), $wrong);
        }
    }

    public function testRevokedTokensStopWorking(): void
    {
        $issued = $this->tokens->issue(1, 'claude', null, null, self::NOW);

        $this->assertTrue($this->tokens->revoke($issued['id'], self::NOW));
        $this->assertFalse($this->tokens->revoke($issued['id'], self::NOW), 'already revoked');
        $this->assertNull($this->tokens->authenticate($issued['token'], '', self::NOW));
    }

    public function testRevokeAllForOneAccountOnly(): void
    {
        $a = $this->tokens->issue(1, 'a', null, null, self::NOW);
        $b = $this->tokens->issue(1, 'b', null, null, self::NOW);
        $other = $this->tokens->issue(3, 'c', null, null, self::NOW);

        $this->assertSame(2, $this->tokens->revokeAllFor(1, self::NOW));
        $this->assertNull($this->tokens->authenticate($a['token'], '', self::NOW));
        $this->assertNull($this->tokens->authenticate($b['token'], '', self::NOW));
        $this->assertSame(3, $this->tokens->authenticate($other['token'], '', self::NOW));
    }

    public function testExpiredTokensStopWorking(): void
    {
        $issued = $this->tokens->issue(1, 'claude', null, self::NOW + 3600, self::NOW);

        $this->assertSame(1, $this->tokens->authenticate($issued['token'], '', self::NOW + 3599));
        $this->assertNull($this->tokens->authenticate($issued['token'], '', self::NOW + 3600));
    }

    public function testTokensStopWorkingWhenTheAccountIsDeletedOrNoLongerAServiceAccount(): void
    {
        $issued = $this->tokens->issue(1, 'claude', null, null, self::NOW);

        $this->db->exec("UPDATE users SET accountType = 'human' WHERE id = 1");
        $this->assertNull($this->tokens->authenticate($issued['token'], '', self::NOW));

        $this->db->exec("UPDATE users SET accountType = 'service', deletedAt = '2026-12-26 00:00:00' WHERE id = 1");
        $this->assertNull($this->tokens->authenticate($issued['token'], '', self::NOW));
    }

    public function testOnlyServiceAccountsGetTokens(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->tokens->issue(2, 'person', null, null, self::NOW);
    }

    public function testTokensNeedAName(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->tokens->issue(1, '   ', null, null, self::NOW);
    }

    public function testListShowsNoHashes(): void
    {
        $this->tokens->issue(1, 'claude', null, null, self::NOW);
        $list = $this->tokens->listFor(1);

        $this->assertCount(1, $list);
        $this->assertSame('claude', $list[0]['name']);
        $this->assertArrayNotHasKey('tokenHash', $list[0]);
        $this->assertSame([], $this->tokens->listFor(3));
    }
}
