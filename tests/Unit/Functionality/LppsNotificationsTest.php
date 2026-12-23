<?php

declare(strict_types=1);

namespace Lanlist\Tests\Unit\Functionality;

use Lanlist\Tests\Support\ActionTestCase;

/** Emails for what the LPPS sync changed (lpps_notifications.php, scripts/send-lpps-notifications.php). */
final class LppsNotificationsTest extends ActionTestCase
{
    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        // From config.php in the app; any values do here (the sync has no group, so no site role).
        foreach (['ADMIN_GID' => 1, 'MODERATOR_GID' => 2] as $name => $value) {
            if (!defined($name)) {
                define($name, $value);
            }
        }
        require_once dirname(__DIR__, 3) . '/public/includes/functionality/lpps_notifications.php';
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->scriptEvent(760, ['eventTitle' => 'Fake LAN Winter 2026', 'published' => 0]);
        $this->db->on('/FROM users u WHERE u\.organization = :organization/', [[
            'id' => 543,
            'username' => 'James',
            'email' => 'james@example.com',
            'organizerUpdateEmails' => 'always',
            'eventUpdateEmails' => 'always',
            'lastLowPriorityEmailDate' => null,
            'lastPostEventReminderEmailDate' => null,
        ]]);
    }

    public function testANewEventSendsOneNewEventEmail(): void
    {
        $summary = lanlistSendLppsNotifications(['eventsCreated' => [760]]);

        $this->assertSame(1, $summary['eventsCreated']);
        $this->assertSame(['lanlist.info - New event: Fake LAN Winter 2026'], array_column($this->sentMail(), 'subject'));
    }

    public function testAnUpdatedEventSendsAnEditEmail(): void
    {
        $summary = lanlistSendLppsNotifications(['eventsUpdated' => [[
            'eventId' => 760,
            'before' => ['dateStart' => '2026-12-05 14:00:00', 'published' => 0],
            'after' => ['dateStart' => '2026-12-28 14:00:00', 'published' => 0],
        ]]]);

        $this->assertSame(['organizerEdits' => 0, 'eventsCreated' => 0, 'eventEdits' => 1, 'publishChanges' => 0], $summary);
        $mail = $this->sentMail();
        $this->assertSame(['lanlist.info - Event updated: Fake LAN Winter 2026'], array_column($mail, 'subject'));
    }

    public function testAPublishChangeSendsThePublishEmailToo(): void
    {
        $summary = lanlistSendLppsNotifications(['eventsUpdated' => [[
            'eventId' => 760,
            'before' => ['published' => 1],
            'after' => ['published' => 0],
        ]]]);

        $this->assertSame(0, $summary['eventEdits']);
        $this->assertSame(1, $summary['publishChanges']);
        $this->assertSame(['lanlist.info - Event: Fake LAN Winter 2026 has been unpublished.'], array_column($this->sentMail(), 'subject'));
    }

    public function testOrganizerFieldsThatDidNotChangeSendNothing(): void
    {
        $same = ['websiteUrl' => 'https://sxlan.de', 'blurb' => 'Hi'];
        $summary = lanlistSendLppsNotifications(['organizers' => [['organizerId' => 361, 'before' => $same, 'after' => $same]]]);

        $this->assertSame(0, $summary['organizerEdits']);
        $this->assertSame([], $this->sentMail());
    }
}
