<?php

declare(strict_types=1);

namespace Lanlist\Tests\Unit\Functionality;

use PHPUnit\Framework\TestCase;

/** Retention (privacy policy periods), against in-memory SQLite tables, never the shared database. */
final class RetentionTest extends TestCase
{
    private \PDO $db;
    private int $now = 1_800_000_000;

    public static function setUpBeforeClass(): void
    {
        require_once dirname(__DIR__, 3) . '/public/includes/functionality/retention.php';
    }

    protected function setUp(): void
    {
        $this->db = new \PDO('sqlite::memory:', null, null, [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
        foreach (lanlistRetentionRules() as $table => [$column]) {
            $this->db->exec('CREATE TABLE ' . $table . ' (id INTEGER PRIMARY KEY, ' . $column . ' TEXT, status TEXT)');
        }
    }

    private function add(string $table, int $daysAgo, ?string $status = null): void
    {
        $column = lanlistRetentionRules()[$table][0];
        $stmt = $this->db->prepare('INSERT INTO ' . $table . ' (' . $column . ', status) VALUES (?, ?)');
        $stmt->execute([date('Y-m-d H:i:s', $this->now - $daysAgo * 86400), $status]);
    }

    private function left(string $table): int
    {
        return (int) $this->db->query('SELECT COUNT(*) FROM ' . $table)->fetchColumn();
    }

    public function testPeriodsMatchThePrivacyPolicy(): void
    {
        $days = array_map(static fn (array $rule): int => $rule[1], lanlistRetentionRules());

        $this->assertSame(365, $days['logs']);
        $this->assertSame(365, $days['email_log']);
        $this->assertSame(30, $days['login_attempts']);
        $this->assertSame(30, $days['registration_attempts']);

        $policy = (string) file_get_contents(dirname(__DIR__, 3) . '/public/includes/templates/privacy.tpl');
        $this->assertStringContainsString('30 days', $policy);
        $this->assertStringContainsString('12 months', $policy);
    }

    public function testDeletesOnlyWhatIsOlderThanItsPeriod(): void
    {
        $this->add('logs', 400);
        $this->add('logs', 300);
        $this->add('login_attempts', 31);
        $this->add('login_attempts', 29);
        $this->add('email_outbox', 40, 'sent');
        $this->add('email_outbox', 40, 'queued');
        $this->add('email_outbox', 10, 'sent');
        $this->add('async_jobs', 400, 'running');
        $this->add('async_jobs', 400, 'completed');

        $counted = lanlistRunRetention($this->db, true, $this->now);
        $this->assertSame(1, $counted['logs']['rows']);
        $this->assertSame(9, $this->left('logs') + $this->left('login_attempts') + $this->left('email_outbox') + $this->left('async_jobs'), 'a dry run deletes nothing');

        $deleted = lanlistRunRetention($this->db, false, $this->now);

        $this->assertSame(['logs' => 1, 'email_log' => 0, 'login_attempts' => 1, 'registration_attempts' => 0, 'email_outbox' => 1, 'async_jobs' => 1], array_map(static fn (array $r): int => $r['rows'], $deleted));
        $this->assertSame(1, $this->left('logs'));
        $this->assertSame(1, $this->left('login_attempts'));
        $this->assertSame(2, $this->left('email_outbox'), 'unsent emails are kept');
        $this->assertSame(1, $this->left('async_jobs'), 'unfinished jobs are kept');
    }
}
