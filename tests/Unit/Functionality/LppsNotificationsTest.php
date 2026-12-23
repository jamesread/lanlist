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

    /** fetchEvent() for #760: unpublished until the publish UPDATE has run. */
    private function scriptEventPublishedAfterUpdate(int $organizerId = 319): void
    {
        $db = $this->db;
        $this->db->on('/FROM\s+events e\s+LEFT JOIN \(users u\)/', static function () use ($db, $organizerId): array {
            $published = array_filter($db->writes(), static fn (array $w): bool => str_starts_with($w['sql'], 'UPDATE events SET published')) !== [] ? 1 : 0;

            return [[
                'id' => 760,
                'published' => $published,
                'eventTitle' => 'Fake LAN Winter 2026',
                'organizerId' => $organizerId,
                'organizerTitle' => 'Test Organizer',
                'dateStart' => '2030-06-01 10:00:00',
                'dateFinish' => '2030-06-02 18:00:00',
            ]];
        });
    }

    public function testANewEventIsPublishedThroughThePublishPathAndSendsOneEmail(): void
    {
        $this->scriptEventPublishedAfterUpdate();

        $summary = lanlistSendLppsNotifications(['eventsCreated' => [['eventId' => 760, 'publish' => true]]]);

        $this->assertSame(1, $summary['eventsCreated']);
        $this->assertSame(1, $summary['publishChanges']);
        $this->assertSame(['UPDATE events SET published = :published WHERE id = :id LIMIT 1'], array_column($this->db->writes(), 'sql'));
        // Only the "New event" email (which says it is published), not a separate "published" one.
        $this->assertSame(['lanlist.info - New event: Fake LAN Winter 2026'], array_column($this->sentMail(), 'subject'));
        $audit = array_values(array_filter($this->appLog(), static fn (array $l): bool => str_contains(json_encode($l), 'TOGGLE_EVENT_PUBLISHED')));
        $this->assertCount(1, $audit);
        $this->assertStringContainsString('publish toggled by the LPPS feed sync: published 0 → 1', json_encode($audit[0], JSON_UNESCAPED_UNICODE));
    }

    public function testANewEventTheFeedDoesNotPublishStaysUnpublished(): void
    {
        $summary = lanlistSendLppsNotifications(['eventsCreated' => [['eventId' => 760, 'publish' => false]]]);

        $this->assertSame(0, $summary['publishChanges']);
        $this->assertSame([], $this->db->writes());
        $this->assertSame(['lanlist.info - New event: Fake LAN Winter 2026'], array_column($this->sentMail(), 'subject'));
    }

    public function testAnEventThePublishChecksBlockStaysUnpublishedAndIsLogged(): void
    {
        $this->scriptEvent(760, ['eventTitle' => 'Fake LAN Winter 2026', 'published' => 0, 'organizerId' => 0]);

        $summary = lanlistSendLppsNotifications(['publishRequests' => [['eventId' => 760, 'publish' => true]]]);

        $this->assertSame(1, $summary['publishBlocked']);
        $this->assertSame([], $this->db->writes());
        $this->assertStringContainsString(
            'left unpublished: An organizer must be set before this event can be published.',
            json_encode($this->appLog())
        );
    }

    public function testAnUpdatedEventSendsAnEditEmail(): void
    {
        $summary = lanlistSendLppsNotifications(['eventsUpdated' => [[
            'eventId' => 760,
            'before' => ['dateStart' => '2026-12-05 14:00:00', 'published' => 0],
            'after' => ['dateStart' => '2026-12-28 14:00:00', 'published' => 0],
        ]]]);

        $this->assertSame(['organizerEdits' => 0, 'eventsCreated' => 0, 'eventEdits' => 1, 'publishChanges' => 0, 'publishBlocked' => 0], $summary);
        $mail = $this->sentMail();
        $this->assertSame(['lanlist.info - Event updated: Fake LAN Winter 2026'], array_column($mail, 'subject'));
    }

    public function testAnUnpublishRequestSendsTheUnpublishedEmail(): void
    {
        $this->scriptEvent(760, ['eventTitle' => 'Fake LAN Winter 2026', 'published' => 1]);
        $db = $this->db;
        $this->db->on('/FROM\s+events e\s+LEFT JOIN \(users u\)/', static fn (): array => [[
            'id' => 760,
            'published' => $db->writes() === [] ? 1 : 0,
            'eventTitle' => 'Fake LAN Winter 2026',
            'organizerId' => 319,
            'organizerTitle' => 'Test Organizer',
            'dateStart' => '2030-06-01 10:00:00',
            'dateFinish' => '2030-06-02 18:00:00',
        ]]);

        $summary = lanlistSendLppsNotifications(['publishRequests' => [['eventId' => 760, 'publish' => false]]]);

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
