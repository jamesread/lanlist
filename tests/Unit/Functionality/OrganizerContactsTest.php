<?php

declare(strict_types=1);

namespace Lanlist\Tests\Unit\Functionality;

use Lanlist\Tests\Support\ActionTestCase;

/**
 * Organizer contacts (organizer_contacts.php): who may add and see them, which need approval, and the
 * "claim your listing" invitation job: who it skips, and that each email is recorded first and carries
 * a one-click unsubscribe.
 */
final class OrganizerContactsTest extends ActionTestCase
{
    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        $functionality = dirname(__DIR__, 3) . '/public/includes/functionality/';
        require_once $functionality . 'email.php';
        require_once $functionality . 'organizer_contacts.php';
    }

    /** @return array<string, mixed> an invitation candidate, as lanlistFetchContactInviteCandidates() reads it */
    private static function candidate(array $overrides = []): array
    {
        return $overrides + ['id' => 7, 'organizerId' => 338, 'email' => 'info@some.lan', 'sourceUrl' => 'https://some.lan/contact', 'organizerTitle' => 'Some LAN',
            'suppressed' => 0, 'alreadyInvited' => 0, 'lastEmailedAt' => null, 'hasAccount' => 0];
    }

    /** Sets a column on the logged-in user (loginAs() sets id, username and organization). */
    private function setUserData(string $field, mixed $value): void
    {
        $user = $_SESSION['user'];
        $data = new \ReflectionProperty($user, 'data');
        $data->setValue($user, [$field => $value] + $data->getValue($user));
    }

    public function testValuesAreNormalized(): void
    {
        $this->assertSame(['info@some.lan', null], lanlistNormalizeContactValue('email', ' Info@Some.LAN '));
        $this->assertNull(lanlistNormalizeContactValue('email', 'not an address')[0]);
        $this->assertSame(['+44 (0)1234 567-890', null], lanlistNormalizeContactValue('phone', '+44 (0)1234 567-890'));
        $this->assertNull(lanlistNormalizeContactValue('phone', 'call us')[0]);
        $this->assertSame(['https://some.lan/contact', null], lanlistNormalizeContactValue('contact_url', 'https://some.lan/contact'));
        $this->assertNull(lanlistNormalizeContactValue('contact_url', 'javascript:alert(1)')[0]);
        $this->assertNull(lanlistNormalizeContactValue('fax', '123')[0]);
    }

    public function testOnlyModeratorsAndMembersSkipApproval(): void
    {
        $this->loginAs('crawler', ['ADD_ORGANIZER_CONTACTS'], 40);
        $this->assertTrue(lanlistUserCanSeeOrganizerContacts(338));
        $this->assertFalse(lanlistContactAddedApproved(338), 'a crawler\'s contacts wait for a moderator');

        $this->loginAs('mod', ['MODERATOR'], 41);
        $this->assertTrue(lanlistUserCanSeeOrganizerContacts(338));
        $this->assertTrue(lanlistContactAddedApproved(338));

        $this->loginAs('member', [], 42, 338);
        $this->assertTrue(lanlistContactAddedApproved(338));
        $this->assertFalse(lanlistContactAddedApproved(339), 'only for its own organizer');

        $this->loginAs('pleb', [], 43);
        $this->assertFalse(lanlistUserCanSeeOrganizerContacts(338));
    }

    public function testServiceAccountsNeverApproveEvenAsModerators(): void
    {
        $this->loginAs('svc-bot', ['MODERATOR', 'ADD_ORGANIZER_CONTACTS'], 44, 338);
        $this->setUserData('accountType', 'service');
        $this->assertTrue(lanlistUserCanSeeOrganizerContacts(338));
        $this->assertFalse(lanlistContactAddedApproved(338), 'a bot\'s contacts wait, even with MODERATOR or membership');
        $this->assertFalse(lanlistUserCanApproveContacts());

        $contact = ['id' => 1, 'kind' => 'email', 'value' => 'info@some.lan', 'organizerId' => 338, 'organizerTitle' => 'Some LAN'];
        try {
            lanlistReviewOrganizerContact($contact, true);
            $this->fail('a service account approved a contact');
        } catch (\libAllure\exceptions\SimpleFatalError) {
            $this->assertSame([], $this->db->writes());
        }

        lanlistReviewOrganizerContact($contact, false, true);
        $this->assertSame('rejected', $this->db->writes()[0]['params'][':status'], 'rejecting and blocking only reduce email, so bots may');

        $this->loginAs('person', ['MODERATOR'], 45);
        $this->assertTrue(lanlistUserCanApproveContacts());
        $this->assertTrue(lanlistContactAddedApproved(338));
    }

    public function testOnlyContactsAPersonApprovedAreInvited(): void
    {
        $this->db->on('/FROM organizer_contacts c JOIN organizers o/', []);
        lanlistRunContactInvites(true, 20);

        $sql = implode("\n", array_column($this->db->executed, 'sql'));
        $this->assertStringContainsString("JOIN users reviewer ON reviewer.id = c.reviewedBy AND COALESCE(reviewer.accountType, '') <> 'service'", $sql);
    }

    public function testACrawlersContactIsPending(): void
    {
        $this->loginAs('crawler', ['ADD_ORGANIZER_CONTACTS'], 40);
        $this->db->on('/^INSERT IGNORE INTO organizer_contacts/', [], 1);

        $result = lanlistAddOrganizerContact(['id' => 338, 'title' => 'Some LAN'], ['kind' => 'email', 'value' => 'info@some.lan', 'label' => null, 'sourceUrl' => 'https://some.lan/contact', 'note' => null]);

        $this->assertTrue($result['created']);
        $insert = $this->db->writes()[0];
        $this->assertStringStartsWith('INSERT IGNORE INTO organizer_contacts', $insert['sql']);
        $this->assertSame('pending', $insert['params'][':status']);
        $this->assertNull($insert['params'][':reviewedBy']);
    }

    public function testInviteSkipReasons(): void
    {
        $now = strtotime('2026-12-27 12:00:00 UTC');
        $this->assertNull(lanlistContactInviteSkipReason(self::candidate(), $now));
        $this->assertSame('suppressed', lanlistContactInviteSkipReason(self::candidate(['suppressed' => 1]), $now));
        $this->assertSame('already_invited', lanlistContactInviteSkipReason(self::candidate(['alreadyInvited' => 1]), $now));
        $this->assertSame('recently_emailed', lanlistContactInviteSkipReason(self::candidate(['lastEmailedAt' => '2026-12-10 09:00:00']), $now));
        $this->assertNull(lanlistContactInviteSkipReason(self::candidate(['lastEmailedAt' => '2026-11-01 09:00:00']), $now));
        $this->assertSame('has_account', lanlistContactInviteSkipReason(self::candidate(['hasAccount' => 1]), $now));
    }

    public function testExtraHeadersAreLimitedAndHaveNoLineBreaks(): void
    {
        $this->assertSame(
            ['List-Unsubscribe' => '<https://x/u>Bcc: evil@x'],
            lanlistEmailExtraHeaders(['List-Unsubscribe' => "<https://x/u>\r\nBcc: evil@x", 'Bcc' => 'evil@x', 'List-Unsubscribe-Post' => ['x']])
        );
    }

    public function testADryRunSendsAndRecordsNothing(): void
    {
        $this->db->on('/FROM organizer_contacts c JOIN organizers o/', [self::candidate()]);

        $summary = lanlistRunContactInvites(true, 20);

        $this->assertSame(1, $summary['sent']);
        $this->assertSame([], $this->db->writes());
        $this->assertSame([], $this->sentMail());
    }

    public function testEachInvitationIsRecordedThenSentWithAOneClickUnsubscribe(): void
    {
        $this->db->on('/FROM organizer_contacts c JOIN organizers o/', [
            self::candidate(),
            self::candidate(['id' => 8, 'organizerId' => 339, 'organizerTitle' => 'Other LAN']), // same address: once per run
            self::candidate(['id' => 9, 'email' => 'gone@some.lan', 'suppressed' => 1]),
            self::candidate(['id' => 10, 'email' => 'b@other.lan']),
            self::candidate(['id' => 11, 'email' => 'c@other.lan']),
        ]);

        $summary = lanlistRunContactInvites(false, 2);

        $this->assertSame(2, $summary['sent']);
        $this->assertTrue($summary['capReached']);
        $this->assertSame(['recently_emailed' => 1, 'suppressed' => 1], $summary['skipped']);

        $inserts = array_values(array_filter($this->db->writes(), static fn (array $w): bool => str_starts_with($w['sql'], 'INSERT INTO organizer_contact_emails')));
        $this->assertCount(2, $inserts);
        $this->assertSame('info@some.lan', $inserts[0]['params'][':email']);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $inserts[0]['params'][':hash'], 'only the token\'s hash is stored');

        $mail = $this->sentMail();
        $this->assertSame(['info@some.lan', 'b@other.lan'], array_column($mail, 'to'));
        $this->assertMatchesRegularExpression('#^<https://[^>]+/unsubscribe\?t=[0-9a-f]{48}>$#', $mail[0]['headers']['List-Unsubscribe']);
        $this->assertSame('List-Unsubscribe=One-Click', $mail[0]['headers']['List-Unsubscribe-Post']);
        $this->assertStringContainsString('Some LAN is listed on', $mail[0]['subject']);
        $this->assertSame(hash('sha256', substr($mail[0]['headers']['List-Unsubscribe'], -49, 48)), $inserts[0]['params'][':hash'], 'the link\'s token is the one recorded');
    }

    public function testTokensAreCheckedBeforeTheDatabase(): void
    {
        $this->assertNull(lanlistFindContactEmailByToken('nonsense'));
        $this->assertNull(lanlistFindContactEmailByToken(str_repeat('z', 48)));
        $this->assertSame([], $this->db->writes());
    }
}
