<?php

declare(strict_types=1);

namespace Lanlist\Tests\Unit\Functionality;

use Lanlist\Tests\Support\ActionTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/** The "add your upcoming events" nag job (event_nags.php, scripts/run-event-nags.php). */
final class EventNagsTest extends ActionTestCase
{
    private const NOW = 1798000000; // 2026-12-23

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        require_once dirname(__DIR__, 3) . '/public/includes/functionality/event_nags.php';
    }

    /** @param array<string, mixed> $overrides */
    private static function user(array $overrides = []): array
    {
        return array_merge([
            'id' => 7,
            'username' => 'orgie',
            'email' => 'orgie@example.com',
            'lastLogin' => date('Y-m-d H:i:s', self::NOW - 86400 * 100),
            'organizerUpdateEmails' => 'always',
            'lastPostEventReminderEmailDate' => null,
            'lastNaggedAt' => null,
        ], $overrides);
    }

    private static function daysAgo(int $days): string
    {
        return date('Y-m-d H:i:s', self::NOW - 86400 * $days);
    }

    public function testAnActiveUserWithAnEmailIsNagged(): void
    {
        $this->assertNull(lanlistEventNagSkipReason(self::user(), self::NOW));
    }

    /** @return iterable<string, array{array<string, mixed>, string}> */
    public static function skipped(): iterable
    {
        yield 'no email' => [['email' => ''], 'no_email'];
        yield 'invalid email' => [['email' => 'not-an-email'], 'no_email'];
        yield 'opted out' => [['organizerUpdateEmails' => 'never'], 'opted_out'];
        yield 'no login for over 3 years' => [['lastLogin' => self::daysAgo(365 * 3 + 5)], 'dormant'];
        yield 'never logged in' => [['lastLogin' => null], 'dormant'];
        yield 'nagged 10 days ago' => [['lastNaggedAt' => self::daysAgo(10)], 'recently_nagged'];
        yield 'post-event reminder 10 days ago' => [['lastPostEventReminderEmailDate' => self::daysAgo(10)], 'recent_post_event_reminder'];
    }

    /** @param array<string, mixed> $overrides */
    #[DataProvider('skipped')]
    public function testSkipReasons(array $overrides, string $reason): void
    {
        $this->assertSame($reason, lanlistEventNagSkipReason(self::user($overrides), self::NOW));
    }

    public function testAnEmailSavedWithATrailingSpaceIsStillValidAndIsSentTrimmed(): void
    {
        $this->assertNull(lanlistEventNagSkipReason(self::user(['email' => 'orgie@example.com ']), self::NOW));

        sendEmail(' orgie@example.com ', '<p>Hi</p>', 'Test');

        $this->assertSame(['orgie@example.com'], array_column($this->sentMail(), 'to'));
    }

    public function testCooldownsEndAfter30Days(): void
    {
        $this->assertNull(lanlistEventNagSkipReason(self::user([
            'lastNaggedAt' => self::daysAgo(31),
            'lastPostEventReminderEmailDate' => self::daysAgo(31),
        ]), self::NOW));
    }

    public function testAUserWhoLoggedInJustUnder3YearsAgoIsNotDormant(): void
    {
        $this->assertFalse(lanlistUserIsDormant(self::daysAgo(365 * 3 - 5), self::NOW));
        $this->assertTrue(lanlistUserIsDormant('0000-00-00 00:00:00', self::NOW));
    }

    /** @param list<list<array<string, mixed>>> $usersPerOrganizer */
    private function scriptRun(array $organizers, array $usersPerOrganizer): void
    {
        $this->db->on('/FROM organizers o\s+WHERE o\.assumedStale IS NULL/', $organizers);
        $this->db->on('/FROM users u WHERE u\.organization = :organizer ORDER BY/', static fn (int $call): array => $usersPerOrganizer[$call] ?? []);
        $this->db->on('/ORDER BY e\.dateStart DESC LIMIT 1/', [['id' => 55, 'title' => 'Old LAN', 'dateStart' => '2025-03-01 10:00:00']]);
    }

    public function testSendsToEligibleUsersAndRecordsEachNag(): void
    {
        $this->scriptRun(
            [['id' => 319, 'title' => 'Test Organizer']],
            [[self::user(), self::user(['id' => 8, 'username' => 'quiet', 'organizerUpdateEmails' => 'never'])]]
        );

        $summary = lanlistRunEventNags(false, 42);

        $this->assertSame(1, $summary['organizersEmailed']);
        $this->assertSame(1, $summary['emailsSent']);
        $this->assertSame(1, $summary['usersSkipped']['opted_out']);

        $mail = $this->sentMail();
        $this->assertCount(1, $mail);
        $this->assertSame('orgie@example.com', $mail[0]['to']);
        $this->assertSame('lanlist.info - Any upcoming events for Test Organizer?', $mail[0]['subject']);
        $this->assertStringContainsString('email.addUpcomingEvents.tpl', $mail[0]['content']);

        $writes = $this->db->writes();
        $this->assertCount(1, $writes);
        $this->assertStringStartsWith('INSERT INTO organizer_event_nags', $writes[0]['sql']);
        $this->assertSame([':organizer' => 319, ':user' => 7, ':job' => 42], $writes[0]['params']);

        $log = $this->appLog();
        $this->assertSame('EVENT_NAG_EMAIL', $log[0]['type'] ?? $log[0]['eventType'] ?? null);
    }

    public function testADryRunSendsAndRecordsNothing(): void
    {
        $this->scriptRun([['id' => 319, 'title' => 'Test Organizer']], [[self::user()]]);
        $lines = [];

        $summary = lanlistRunEventNags(true, null, 25, function (string $line) use (&$lines): void {
            $lines[] = $line;
        });

        $this->assertSame(1, $summary['organizersEmailed']);
        $this->assertSame(0, $summary['emailsSent']);
        $this->assertSame([], $this->sentMail());
        $this->assertSame([], $this->db->writes());
        $this->assertSame(['would send organizer_id=319 username=orgie email=orgie@example.com'], $lines);
    }

    public function testOrganizersWithNoEligibleUsersAreSkippedAndDontCountTowardsTheCap(): void
    {
        $this->scriptRun(
            [['id' => 1, 'title' => 'A'], ['id' => 2, 'title' => 'B'], ['id' => 3, 'title' => 'C']],
            [
                [self::user(['lastLogin' => null])],
                [self::user(['id' => 8, 'email' => 'b@example.com'])],
                [self::user(['id' => 9, 'email' => 'c@example.com'])],
            ]
        );

        $summary = lanlistRunEventNags(false, null, 1);

        $this->assertSame(1, $summary['organizersSkippedNoRecipients']);
        $this->assertSame(1, $summary['usersSkipped']['dormant']);
        $this->assertSame(1, $summary['organizersEmailed']);
        $this->assertTrue($summary['capReached']);
        $this->assertSame(['b@example.com'], array_column($this->sentMail(), 'to'));
    }
}
