<?php

declare(strict_types=1);

namespace Lanlist\Tests\Unit\Account;

use Lanlist\Account\UserData;
use PHPUnit\Framework\TestCase;

/** Data export and account deletion, against in-memory SQLite tables, never the shared database. */
final class UserDataTest extends TestCase
{
    private \PDO $db;
    private UserData $data;

    protected function setUp(): void
    {
        $this->db = new \PDO('sqlite::memory:', null, null, [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
        foreach ([
            'CREATE TABLE users (id INTEGER PRIMARY KEY, username TEXT, email TEXT, password TEXT, "group" INTEGER, organization INTEGER, usernameSteam TEXT, discordUser TEXT,'
                . ' resetCode TEXT, resetCodeExpiry TEXT, emailVerifyCode TEXT, totpSecret TEXT, totpLastStep INTEGER, totpEnabledAt TEXT,'
                . " registered TEXT, lastLogin TEXT, location TEXT, selectsAsLists INTEGER, moderatorNewsletterFrequency TEXT NOT NULL DEFAULT 'daily',"
                . " organizerUpdateEmails TEXT NOT NULL DEFAULT 'always', eventUpdateEmails TEXT NOT NULL DEFAULT 'always', lastLowPriorityEmailDate TEXT,"
                . ' lastPostEventReminderEmailDate TEXT, emailVerified TEXT, emailVerifySent TEXT, deletedAt TEXT)',
            'CREATE TABLE "groups" (id INTEGER PRIMARY KEY, title TEXT)',
            'CREATE TABLE group_memberships (user INTEGER, "group" INTEGER)',
            'CREATE TABLE permissions (id INTEGER PRIMARY KEY, "key" TEXT)',
            'CREATE TABLE privileges_u (user INTEGER, permission INTEGER)',
            'CREATE TABLE organizers (id INTEGER PRIMARY KEY, title TEXT)',
            'CREATE TABLE organization_join_requests (id INTEGER PRIMARY KEY, user INTEGER, organization INTEGER)',
            'CREATE TABLE events (id INTEGER PRIMARY KEY, title TEXT, dateStart TEXT, dateFinish TEXT, createdDate TEXT, createdBy INTEGER)',
            'CREATE TABLE event_reviews (id INTEGER PRIMARY KEY, user INTEGER, event INTEGER)',
            'CREATE TABLE news (id INTEGER PRIMARY KEY, title TEXT, author INTEGER)',
            'CREATE TABLE verifications (id INTEGER PRIMARY KEY, entityType TEXT, entityId INTEGER, outcome TEXT, sourceUrl TEXT, note TEXT, checkedAt TEXT, createdBy INTEGER, createdAt TEXT)',
            'CREATE TABLE moderator_comments (id INTEGER PRIMARY KEY, entityType TEXT, entityId INTEGER, author INTEGER, body TEXT, postedAt TEXT)',
            'CREATE TABLE moderator_comment_reads (commentId INTEGER, userId INTEGER, readAt TEXT)',
            'CREATE TABLE organizer_contacts (id INTEGER PRIMARY KEY, organizerId INTEGER, kind TEXT, value TEXT, sourceUrl TEXT, status TEXT, addedAt TEXT)',
            'CREATE TABLE organizer_contact_emails (id INTEGER PRIMARY KEY, organizerId INTEGER, kind TEXT, email TEXT, sentAt TEXT, claimedAt TEXT)',
            'CREATE TABLE email_suppressions (email TEXT PRIMARY KEY, reason TEXT, createdAt TEXT)',
            'CREATE TABLE organizer_event_nags (id INTEGER PRIMARY KEY, organizer_id INTEGER, user_id INTEGER, sent_at TEXT)',
            'CREATE TABLE user_recovery_codes (id INTEGER PRIMARY KEY, userId INTEGER, codeHash TEXT, usedAt TEXT)',
            'CREATE TABLE email_log (id INTEGER PRIMARY KEY, emailAddress TEXT, subject TEXT, sent TEXT)',
            'CREATE TABLE email_outbox (id INTEGER PRIMARY KEY, recipient TEXT, subject TEXT, body TEXT, status TEXT, created_at TEXT, sent_at TEXT)',
            'CREATE TABLE logs (id INTEGER PRIMARY KEY, "timestamp" TEXT, eventType TEXT, content TEXT, relatedUser INTEGER)',
            'CREATE TABLE login_attempts (id INTEGER PRIMARY KEY, kind TEXT, ip TEXT, username TEXT, success INTEGER, attemptedAt TEXT)',
            'CREATE TABLE registration_attempts (id INTEGER PRIMARY KEY, ip TEXT, username TEXT, outcome TEXT, created_at TEXT)',
        ] as $sql) {
            $this->db->exec($sql);
        }

        $cols = '(id, username, email, password, "group", organization, usernameSteam, discordUser, resetCode, resetCodeExpiry, emailVerifyCode, totpSecret, totpLastStep, totpEnabledAt,'
            . ' registered, lastLogin, location, selectsAsLists, lastLowPriorityEmailDate, lastPostEventReminderEmailDate, emailVerified, emailVerifySent)';
        $this->db->exec('INSERT INTO users ' . $cols . " VALUES (5, 'Pleb', 'pleb@example.com', 'hash', 7, 9, 'steamy', '1234', 'rc', '2026-01-01', 'vc', 'v1:secret', 99, '2026-12-01',"
            . " '2020-01-01 00:00:00', '2026-12-20 00:00:00', 'Leeds', 1, '2026-11-01', '2026-11-02', '2020-01-01', '2020-01-01'),"
            . " (6, 'other', 'other@example.com', 'hash2', 2, 9, null, null, null, null, null, null, null, null, null, null, null, null, null, null, null, null)");
        $this->db->exec("INSERT INTO \"groups\" VALUES (2, 'Users'), (7, 'Helpers')");
        $this->db->exec('INSERT INTO group_memberships VALUES (5, 7), (6, 7)');
        $this->db->exec("INSERT INTO permissions VALUES (1, 'EVENT_EDIT')");
        $this->db->exec('INSERT INTO privileges_u VALUES (5, 1)');
        $this->db->exec("INSERT INTO organizers VALUES (9, 'Some LAN')");
        $this->db->exec('INSERT INTO organization_join_requests VALUES (1, 5, 9)');
        $this->db->exec("INSERT INTO events VALUES (100, 'Pleb LAN', '2026-01-01', '2026-01-02', '2025-12-01', 5), (101, 'Other LAN', '2026-01-01', '2026-01-02', '2025-12-01', 6)");
        $this->db->exec('INSERT INTO event_reviews VALUES (1, 5, 100)');
        $this->db->exec("INSERT INTO news VALUES (1, 'Hello', 5)");
        $this->db->exec("INSERT INTO organizer_contacts VALUES (1, 9, 'email', 'pleb@example.com', 'https://some.lan', 'approved', '2026-12-01'), (2, 9, 'email', 'other@example.com', NULL, 'approved', '2026-12-01')");
        $this->db->exec("INSERT INTO organizer_contact_emails VALUES (1, 9, 'claim_invite', 'pleb@example.com', '2026-12-02', NULL)");
        $this->db->exec("INSERT INTO email_suppressions VALUES ('pleb@example.com', 'unsubscribed', '2026-12-03')");
        $this->db->exec("INSERT INTO moderator_comments VALUES (1, 'event', 101, 5, 'Dates look wrong', '2026-12-02'), (2, 'event', 101, 6, 'Fixed', '2026-12-03')");
        $this->db->exec("INSERT INTO moderator_comment_reads VALUES (2, 5, '2026-12-04'), (1, 6, '2026-12-04')");
        $this->db->exec("INSERT INTO verifications VALUES (1, 'organizer', 9, 'no_upcoming_events', 'https://some.lan', NULL, '2026-12-01', 5, '2026-12-01'), (2, 'event', 101, 'details_confirmed', NULL, NULL, '2026-12-01', 6, '2026-12-01')");
        $this->db->exec("INSERT INTO organizer_event_nags VALUES (1, 9, 5, '2026-11-01')");
        $this->db->exec("INSERT INTO user_recovery_codes VALUES (1, 5, 'h1', null), (2, 5, 'h2', '2026-12-02'), (3, 6, 'h3', null)");
        $this->db->exec("INSERT INTO email_log VALUES (1, 'pleb@example.com', 'Welcome', '2026-11-01'), (2, 'other@example.com', 'Hi', '2026-11-01')");
        $this->db->exec("INSERT INTO email_outbox VALUES (1, 'pleb@example.com', 'Welcome', 'body', 'sent', '2026-11-01', '2026-11-01')");
        $this->db->exec("INSERT INTO logs VALUES"
            . " (1, '2026-11-01', 'LOGIN_FAILURE_PASSWORD', 'Failed login for Pleb, password wrong.', 5),"
            . " (2, '2026-11-01', 'EVENT_EDIT', 'pleb edited event Pleb LAN (sent to pleb@example.com)', 6),"
            . " (3, '2026-11-01', 'X', 'Plebeian and plebs are not Pleb.ish', null),"
            . " (4, '2026-11-01', 'X', 'other did something', 6)");
        $this->db->exec("INSERT INTO login_attempts VALUES (1, 'login', '1.2.3.4', 'pleb', 0, '2026-12-01'), (2, 'reset', '1.2.3.4', 'pleb@example.com', 0, '2026-12-01'), (3, 'login', '1.2.3.4', 'other', 0, '2026-12-01')");
        $this->db->exec("INSERT INTO registration_attempts VALUES (1, '1.2.3.4', 'Pleb', 'registered', '2026-01-01')");

        $this->data = new UserData($this->db);
    }

    private function rows(string $sql): int
    {
        return (int) $this->db->query($sql)->fetchColumn();
    }

    public function testExportHasEverythingButSecrets(): void
    {
        $export = $this->data->export(5, 1_800_000_000);
        $json = json_encode($export, JSON_THROW_ON_ERROR);

        $this->assertSame('Pleb', $export['account']['username']);
        $this->assertSame('steamy', $export['account']['usernameSteam']);
        $this->assertTrue($export['account']['twoFactorEnabled']);
        foreach (['password', 'resetCode', 'resetCodeExpiry', 'emailVerifyCode', 'totpSecret', 'totpLastStep'] as $secret) {
            $this->assertArrayNotHasKey($secret, $export['account']);
        }
        $this->assertStringNotContainsString('v1:secret', $json);
        $this->assertStringNotContainsString('"hash"', $json);

        $this->assertSame('Helpers', $export['group']['title']);
        $this->assertSame([['id' => 7, 'title' => 'Helpers']], $export['extraGroups']);
        $this->assertSame(['EVENT_EDIT'], $export['permissions']);
        $this->assertSame('Some LAN', $export['organizer']['title']);
        $this->assertCount(1, $export['organizerJoinRequests']);
        $this->assertSame([100], array_column($export['eventsCreated'], 'id'));
        $this->assertCount(1, $export['eventReviews']);
        $this->assertCount(1, $export['newsWritten']);
        $this->assertSame([['entityType' => 'event', 'entityId' => 101, 'body' => 'Dates look wrong', 'postedAt' => '2026-12-02']], $export['moderatorComments']);
        $this->assertSame([['organizerId' => 9, 'kind' => 'email', 'value' => 'pleb@example.com', 'sourceUrl' => 'https://some.lan', 'status' => 'approved', 'addedAt' => '2026-12-01']], $export['organizerContactsWithYourEmail']);
        $this->assertSame([['organizerId' => 9, 'kind' => 'claim_invite', 'sentAt' => '2026-12-02', 'claimedAt' => null]], $export['organizerContactEmailsToYou']);
        $this->assertSame(['reason' => 'unsubscribed', 'createdAt' => '2026-12-03'], $export['emailSuppressed']);
        $this->assertSame([['entityType' => 'organizer', 'entityId' => 9, 'outcome' => 'no_upcoming_events', 'sourceUrl' => 'https://some.lan', 'note' => null, 'checkedAt' => '2026-12-01', 'createdAt' => '2026-12-01']], $export['verificationsRecorded']);
        $this->assertCount(1, $export['organizerReminderEmails']);
        $this->assertSame(1, $export['unusedRecoveryCodes']);
        $this->assertSame(['Welcome'], array_column($export['emailsSent'], 'subject'));
        $this->assertArrayNotHasKey('body', $export['emailsQueued'][0]);
        $this->assertSame(['LOGIN_FAILURE_PASSWORD'], array_column($export['activityLog'], 'eventType'), 'entries linked to the user');
        $this->assertSame(['login', 'reset'], array_column($export['loginAttempts'], 'kind'));
        $this->assertCount(1, $export['registrationAttempts']);
    }

    public function testDeleteAnonymisesTheAccountAndKeepsItsId(): void
    {
        $counts = $this->data->delete(5, 1_800_000_000);

        $this->assertSame(1, $counts['users']);
        $user = $this->db->query('SELECT * FROM users WHERE id = 5')->fetch(\PDO::FETCH_ASSOC);
        $this->assertIsArray($user, 'the row stays, so the id still means something');
        $this->assertSame('deleted user #5', $user['username']);
        $this->assertSame(gmdate('Y-m-d H:i:s', 1_800_000_000), $user['deletedAt']);
        $this->assertSame(2, (int) $user['group'], 'moved to plain users');
        foreach (['email', 'password', 'organization', 'usernameSteam', 'discordUser', 'location', 'selectsAsLists', 'resetCode', 'resetCodeExpiry',
            'emailVerifyCode', 'emailVerified', 'emailVerifySent', 'totpSecret', 'totpEnabledAt', 'totpLastStep', 'lastLowPriorityEmailDate',
            'lastPostEventReminderEmailDate'] as $column) {
            $this->assertNull($user[$column], $column);
        }
        foreach (['moderatorNewsletterFrequency', 'organizerUpdateEmails', 'eventUpdateEmails'] as $column) {
            $this->assertSame('never', $user[$column], $column);
        }
        $this->assertSame('2020-01-01 00:00:00', $user['registered'], 'dates alone say nothing about who it was');
        $this->assertStringNotContainsString('Pleb', json_encode($user, JSON_THROW_ON_ERROR));
        $this->assertStringNotContainsString('pleb', json_encode($user, JSON_THROW_ON_ERROR));

        foreach (['group_memberships WHERE user = 5', 'privileges_u WHERE user = 5', 'organization_join_requests WHERE user = 5',
            'organizer_event_nags WHERE user_id = 5', 'user_recovery_codes WHERE userId = 5', 'moderator_comment_reads WHERE userId = 5', "email_log WHERE emailAddress = 'pleb@example.com'",
            "email_outbox WHERE recipient = 'pleb@example.com'", "login_attempts WHERE username IN ('pleb', 'pleb@example.com')", "registration_attempts WHERE username = 'Pleb'"] as $where) {
            $this->assertSame(0, $this->rows('SELECT COUNT(*) FROM ' . $where), $where);
        }

        // What the account did still points at it.
        $this->assertSame(5, (int) $this->db->query('SELECT createdBy FROM events WHERE id = 100')->fetchColumn());
        $this->assertSame(1, $this->rows('SELECT COUNT(*) FROM event_reviews WHERE user = 5'));
        $this->assertSame(1, $this->rows('SELECT COUNT(*) FROM news WHERE author = 5'));
        $this->assertSame(1, $this->rows('SELECT COUNT(*) FROM moderator_comments WHERE author = 5'), 'comments stay, by the anonymised account');
        $this->assertSame(1, $this->rows('SELECT COUNT(*) FROM moderator_comment_reads WHERE userId = 6'));

        $logs = $this->db->query('SELECT id, content, relatedUser FROM logs ORDER BY id')->fetchAll(\PDO::FETCH_ASSOC);
        $this->assertSame('Failed login for deleted user #5, password wrong.', $logs[0]['content']);
        $this->assertSame(5, (int) $logs[0]['relatedUser'], 'still linked to the id');
        // Name and email, in any case. A title that contains the name as a word loses it too: the
        // text can't tell them apart, so it errs on the side of removing it.
        $this->assertSame('deleted user #5 edited event deleted user #5 LAN (sent to deleted user #5)', $logs[1]['content']);
        $this->assertSame(6, (int) $logs[1]['relatedUser'], 'another user stays linked');
        $this->assertSame('Plebeian and plebs are not deleted user #5.ish', $logs[2]['content'], 'whole words only');
        $this->assertSame('other did something', $logs[3]['content']);

        // The other account is untouched.
        $this->assertSame('other@example.com', $this->db->query('SELECT email FROM users WHERE id = 6')->fetchColumn());
        $this->assertSame(1, $this->rows('SELECT COUNT(*) FROM group_memberships WHERE user = 6'));
        $this->assertSame(1, $this->rows('SELECT COUNT(*) FROM user_recovery_codes WHERE userId = 6'));
        $this->assertSame(1, $this->rows("SELECT COUNT(*) FROM login_attempts WHERE username = 'other'"));
        $this->assertSame(1, $this->rows("SELECT COUNT(*) FROM email_log WHERE emailAddress = 'other@example.com'"));
    }

    public function testAnAccountIsDeletedOnlyOnce(): void
    {
        $this->data->delete(5);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('already been deleted');
        $this->data->delete(5);
    }

    public function testAFailureRollsEverythingBack(): void
    {
        $this->db->exec('DROP TABLE registration_attempts');

        try {
            $this->data->delete(5);
            $this->fail('expected the missing table to stop it');
        } catch (\PDOException $e) {
        }

        $this->assertSame(1, $this->rows('SELECT COUNT(*) FROM users WHERE id = 5'));
        $this->assertSame(1, $this->rows('SELECT COUNT(*) FROM group_memberships WHERE user = 5'), 'earlier steps undone');
        $this->assertSame('Pleb', $this->db->query('SELECT username FROM users WHERE id = 5')->fetchColumn());
        $this->assertSame('Failed login for Pleb, password wrong.', $this->db->query('SELECT content FROM logs WHERE id = 1')->fetchColumn());
    }

    public function testUnknownUser(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->data->delete(404);
    }
}
