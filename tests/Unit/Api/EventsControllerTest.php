<?php

declare(strict_types=1);

namespace Lanlist\Tests\Unit\Api;

use Lanlist\Api\ApiException;
use Lanlist\Api\V1\EventsController;
use Lanlist\Tests\Support\ActionTestCase;

/** Write paths of the event actions, against FakeDb. Refusals over HTTP are in ApiV1Test and MiscActionsTest. */
final class EventsControllerTest extends ActionTestCase
{
    public function testCloneCopiesTheEventAndAudits(): void
    {
        $this->loginAs('orgie', [], 42, 319);
        $this->scriptEvent(760);
        $this->db->nextInsertId = 1234;
        $this->db->on('/^INSERT INTO tickets/', [], 3);

        $result = (new EventsController())->clone(760);

        $writes = $this->db->writes();
        $this->assertCount(3, $writes);
        $this->assertStringStartsWith('INSERT INTO events (title, organizer, venue,', $writes[0]['sql']);
        $this->assertStringContainsString('FROM events e2 WHERE e2.id = :id', $writes[0]['sql']);
        $this->assertSame([':id' => 760, ':uid' => 42], $writes[0]['params']);
        $this->assertSame('UPDATE events SET title = concat(title, " (cloned)"), createdDate = now(), createdBy = :user WHERE id = :id', $writes[1]['sql']);
        $this->assertSame([':id' => 1234, ':user' => 42], $writes[1]['params']);
        $this->assertSame('INSERT INTO tickets (event, cost, currency, title) SELECT :newEvent, cost, currency, title FROM tickets WHERE event = :event ORDER BY id', $writes[2]['sql']);
        $this->assertSame([':newEvent' => 1234, ':event' => 760], $writes[2]['params']);

        $this->assertSame('Event Cloned', $result->message);
        $this->assertSame('viewEvent.php?id=1234', $result->redirect);
        $this->assertSame(['ok' => true, 'id' => 1234, 'message' => 'Event Cloned'], $result->json);

        $log = $this->appLog();
        $this->assertSame('AUDIT', $log[0]['priority']);
        $this->assertSame('CLONE_EVENT', $log[0]['eventType']);
        $this->assertSame('Event Test LAN (760) cloned to #1234 with 3 tickets by orgie', $log[0]['content']);
    }

    public function testCloneByModeratorOfAnotherOrganizer(): void
    {
        $this->loginAs('mod', ['EVENT_CLONE'], 7, 0);
        $this->scriptEvent(760);

        (new EventsController())->clone(760);

        $this->assertCount(3, $this->db->writes());
        $this->assertSame('Event Test LAN (760) cloned to #1000 with 0 tickets by mod', $this->appLog()[0]['content']);
    }

    public function testCloneRefusedForAnotherOrganizerWritesNothing(): void
    {
        $this->loginAs('other', [], 8, 322);
        $this->scriptEvent(760);

        try {
            (new EventsController())->clone(760);
            $this->fail('expected a refusal');
        } catch (ApiException $e) {
            $this->assertSame(ApiException::FORBIDDEN, $e->kind);
            $this->assertSame('You cannot clone that event, because you are not the organizer.', $e->getMessage());
        }

        $this->assertSame([], $this->db->writes());
        $this->assertSame([], $this->appLog());
    }

    public function testGuestIsAskedToLogInBeforeAnyQuery(): void
    {
        foreach (['clone', 'delete'] as $action) {
            try {
                (new EventsController())->$action(760);
                $this->fail('expected a refusal');
            } catch (ApiException $e) {
                $this->assertSame(ApiException::NOT_LOGGED_IN, $e->kind, $action);
            }
        }

        $this->assertSame([], $this->db->executed);
    }

    public function testDeleteRemovesTheEventAndAudits(): void
    {
        $this->loginAs('orgie', [], 42, 319);
        $this->scriptEvent(760);

        $result = (new EventsController())->delete(760);

        $this->assertSame([['sql' => 'DELETE FROM events WHERE id = :id', 'params' => [':id' => 760]]], $this->db->writes());
        $this->assertSame('Event deleted', $result->message);
        $this->assertSame('index.php', $result->redirect);

        $log = $this->appLog();
        $this->assertSame(['AUDIT', 'DELETE_EVENT', 'Event Test LAN (760) deleted by orgie'], [$log[0]['priority'], $log[0]['eventType'], $log[0]['content']]);
        $this->assertSame(['relatedOrganizer' => 319], $log[0]['metadata']);
    }

    public function testPublishToggleSetsPublishedAuditsAndMailsTheOrganizer(): void
    {
        $this->loginAs('mod', ['TOGGLE_EVENT_PUBLISHED'], 7);
        // Unpublished before the update, published after it.
        $this->db->on('/FROM\s+events e\s+LEFT JOIN \(users u\)/', static fn (int $call): array => [[
            'id' => 587, 'published' => $call < 2 ? 0 : 1, 'eventTitle' => 'Test LAN', 'organizerId' => 319,
            'dateStart' => '2030-06-01 10:00:00', 'dateFinish' => '2030-06-02 18:00:00',
        ]]);
        $this->db->on('/FROM users u WHERE u.organization = :organization/', [['id' => 1, 'username' => 'orgie', 'email' => 'orgie@example.com']]);

        $result = (new EventsController())->publish(587, null);

        $this->assertSame(
            [['sql' => 'UPDATE events SET published = :published WHERE id = :id LIMIT 1', 'params' => [':published' => 1, ':id' => 587]]],
            $this->db->writes()
        );
        $this->assertSame('Event published. Email sent to organizers.', $result->message);
        $this->assertSame('viewEvent.php?id=587', $result->redirect);
        $this->assertSame(['ok' => true, 'published' => true, 'message' => 'Event published. Email sent to organizers.', 'doneText' => '✓ Published'], $result->json);

        $this->assertSame('TOGGLE_EVENT_PUBLISHED', $this->appLog()[0]['eventType']);
        $mail = $this->sentMail();
        $this->assertCount(1, $mail, json_encode($this->appLog()));
        $this->assertSame('orgie@example.com', $mail[0]['to']);
        $this->assertSame('lanlist.info - Event: Test LAN has been published!', $mail[0]['subject']);
    }

    public function testPublishBlockedWithoutOrganizerWritesNothing(): void
    {
        $this->loginAs('mod', ['TOGGLE_EVENT_PUBLISHED'], 7);
        $this->scriptEvent(587, ['organizerId' => 0]);

        $result = (new EventsController())->publish(587, true);

        $this->assertSame([], $this->db->writes());
        $this->assertSame(409, $result->status);
        $this->assertSame(['ok' => false, 'error' => 'An organizer must be set before this event can be published.'], $result->json);
        $this->assertSame('viewEvent.php?id=587', $result->redirect, 'HTML callers are sent back to the event with the message, as before');
    }
}
