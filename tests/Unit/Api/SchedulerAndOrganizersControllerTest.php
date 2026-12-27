<?php

declare(strict_types=1);

namespace Lanlist\Tests\Unit\Api;

use Lanlist\Api\ApiException;
use Lanlist\Api\V1\OrganizersController;
use Lanlist\Api\V1\SchedulerController;
use Lanlist\Tests\Support\ActionTestCase;

/** Write paths of the scheduler and organizer actions, against FakeDb. */
final class SchedulerAndOrganizersControllerTest extends ActionTestCase
{
    public function testRetryRequeuesAFailedEmail(): void
    {
        $this->loginAs('admin', ['SCHEDULER_LIST']);
        $this->db->on('/^UPDATE email_outbox SET status/', [], 1);

        $result = (new SchedulerController())->retryEmail(55);

        $writes = $this->db->writes();
        $this->assertCount(1, $writes);
        $this->assertStringStartsWith("UPDATE email_outbox SET status = 'pending', attempts = 0", $writes[0]['sql']);
        $this->assertStringEndsWith("WHERE id = :id AND status = 'failed' LIMIT 1", $writes[0]['sql']);
        $this->assertSame([':id' => 55], $writes[0]['params']);
        $this->assertSame('Email #55 queued for another attempt.', $result->message);
        $this->assertSame('listSchedulerTasks.php', $result->redirect);
        $this->assertSame('SEND_EMAIL_RETRY', $this->appLog()[0]['eventType']);
    }

    public function testRetryOfAnEmailThatHasNotFailed(): void
    {
        $this->loginAs('admin', ['SCHEDULER_LIST']);
        $this->db->on('/^UPDATE email_outbox SET status/', [], 0);

        $result = (new SchedulerController())->retryEmail(55);

        $this->assertSame(409, $result->status);
        $this->assertSame('Email #55 is not in the failed state, nothing to retry.', $result->message);
        $this->assertSame([], $this->appLog());
    }

    public function testAbandonDeletesAPendingJobAndAudits(): void
    {
        $this->loginAs('admin', ['SCHEDULER_LIST']);
        $this->db->on('/^SELECT id, job_type, organizer_id, status FROM async_jobs/', [['id' => 9, 'job_type' => 'email_send', 'organizer_id' => null, 'status' => 'pending']]);
        $this->db->on('/^DELETE FROM async_jobs/', [], 1);

        $result = (new SchedulerController())->abandonAsyncJob(9);

        $this->assertSame(
            [['sql' => "DELETE FROM async_jobs WHERE id = :id AND status != 'completed' LIMIT 1", 'params' => [':id' => 9]]],
            $this->db->writes()
        );
        $this->assertSame('Job #9 abandoned.', $result->message);
        $log = $this->appLog();
        $this->assertSame(['AUDIT', 'ABANDON_ASYNC_JOB', 'Async job #9 (email_send, pending) abandoned by admin'], [$log[0]['priority'], $log[0]['eventType'], $log[0]['content']]);
    }

    public function testAbandonRefusesCompletedAndMissingJobs(): void
    {
        $this->loginAs('admin', ['SCHEDULER_LIST']);
        $this->db->on('/^SELECT id, job_type, organizer_id, status FROM async_jobs/', static fn (int $call): array => $call === 0
            ? [['id' => 9, 'job_type' => 'email_send', 'organizer_id' => null, 'status' => 'completed']]
            : []);

        $completed = (new SchedulerController())->abandonAsyncJob(9);
        $missing = (new SchedulerController())->abandonAsyncJob(10);

        $this->assertSame(['Completed jobs cannot be abandoned.', 409], [$completed->message, $completed->status]);
        $this->assertSame(['Job not found.', 404], [$missing->message, $missing->status]);
        $this->assertSame([], $this->db->writes());
    }

    public function testSchedulerActionsNeedThePermission(): void
    {
        $this->loginAs('pleb');

        foreach (['retryEmail', 'abandonAsyncJob'] as $action) {
            try {
                (new SchedulerController())->$action(1);
                $this->fail('expected a refusal');
            } catch (ApiException $e) {
                $this->assertSame('You dont have the SCHEDULER_LIST permission.', $e->getMessage());
            }
        }

        $this->assertSame([], $this->db->executed);
    }

    public function testDeleteOrganizerAudits(): void
    {
        $this->loginAs('admin', ['DELETE_ORGANIZER']);
        $this->db->on('/FROM\s+organizers o/', [['id' => 319, 'title' => 'Test Organizer']]);

        $result = (new OrganizersController())->delete(319);

        $this->assertSame([
            ['sql' => 'DELETE FROM organizers WHERE id = :id LIMIT 1', 'params' => [':id' => 319]],
            ['sql' => 'DELETE FROM organizer_contacts WHERE organizerId = :id', 'params' => [':id' => 319]],
            ['sql' => 'DELETE FROM organizer_contact_emails WHERE organizerId = :id', 'params' => [':id' => 319]],
        ], $this->db->writes());
        $this->assertSame(['Organizer deleted', 'listOrganizers.php'], [$result->message, $result->redirect]);
        $this->assertSame('DELETE_ORGANIZER', $this->appLog()[0]['eventType']);
    }

    public function testMarkLastCheckedReturnsToTheOrganizerWhenAsked(): void
    {
        $this->loginAs('mod', ['MODERATOR']);
        $this->db->on('/FROM\s+organizers o/', [['id' => 319, 'title' => 'Test Organizer']]);

        $toPanel = (new OrganizersController())->markLastChecked(319);
        $toOrganizer = (new OrganizersController())->markLastChecked(319, 'organizer');

        $this->assertSame('UPDATE organizers SET lastChecked = now() WHERE id = :id', $this->db->writes()[0]['sql']);
        $this->assertSame('siteChecks.php', $toPanel->redirect);
        $this->assertSame('viewOrganizer.php?id=319', $toOrganizer->redirect);
        $this->assertSame('Updated last checked field for organizer: Test Organizer', $toPanel->message);
    }

    public function testMarkLastCheckedGivesJsonCallersTheNewValueAndCanReturnToTheQueue(): void
    {
        $this->loginAs('mod', ['MODERATOR']);
        $this->db->on('/FROM\s+organizers o/', [['id' => 319, 'title' => 'Test Organizer']]);
        $this->db->on('/^SELECT lastChecked FROM organizers/', [['lastChecked' => '2026-12-23 15:00:00']]);

        $result = (new OrganizersController())->markLastChecked(319, 'random');

        $this->assertSame('moderation-rando.php', $result->redirect);
        $this->assertSame(['ok' => true, 'message' => 'Updated last checked field for organizer: Test Organizer', 'lastChecked' => '2026-12-23 15:00:00'], $result->json);
    }

    public function testMarkStaleMarksTheOrganizerAndMovesToTheNextOne(): void
    {
        $this->loginAs('mod', ['MODERATOR']);
        $this->db->on('/FROM\s+organizers o/', [['id' => 319, 'title' => 'Test Organizer']]);

        $toQueue = (new OrganizersController())->markStale(319);
        $toOrganizer = (new OrganizersController())->markStale(319, 'organizer');

        $this->assertSame([':id' => 319], $this->db->writes()[0]['params']);
        $this->assertSame('UPDATE organizers SET assumedStale = now() WHERE id = :id', $this->db->writes()[0]['sql']);
        $this->assertSame('moderation-rando.php', $toQueue->redirect);
        $this->assertSame('viewOrganizer.php?id=319', $toOrganizer->redirect);
        $this->assertSame('Marked organizer as stale: Test Organizer', $toQueue->message);

        $log = $this->appLog();
        $this->assertSame(['MODERATION_MARK_STALE', 'Organizer Test Organizer (319) marked stale by mod', 319], [$log[0]['eventType'], $log[0]['content'], $log[0]['metadata']['relatedOrganizer']]);
    }

    public function testMarkStaleNeedsTheModeratorPermission(): void
    {
        $this->loginAs('pleb');

        try {
            (new OrganizersController())->markStale(319);
            $this->fail('expected a refusal');
        } catch (ApiException $e) {
            $this->assertSame(ApiException::FORBIDDEN, $e->kind);
        }

        $this->assertSame([], $this->db->writes());
    }

    /** @param array<string, mixed> $overrides */
    private function scriptOrganizer322(array $overrides = [], int $upcoming = 0): void
    {
        $this->db->on('/FROM\s+organizers o/', [array_merge(['id' => 322, 'title' => 'Their Organizer', 'assumedStale' => null], $overrides)]);
        $this->db->on('/AS upcoming FROM events/', [['upcoming' => $upcoming]]);
    }

    public function testAnOrganizersOwnUserCanMarkItInactive(): void
    {
        $this->loginAs('orgie', [], 42, 322);
        $this->scriptOrganizer322();

        $result = (new OrganizersController())->markInactive(322);

        $this->assertSame('UPDATE organizers SET assumedStale = NOW() WHERE id = :id LIMIT 1', $this->db->writes()[0]['sql']);
        $this->assertSame([':id' => 322], $this->db->writes()[0]['params']);
        $this->assertStringContainsString('as inactive', $result->message);
        $this->assertSame('viewOrganizer.php?id=322', $result->redirect);
        $log = $this->appLog();
        $this->assertSame(['ORGANIZER_MARK_INACTIVE', 'Organizer Their Organizer (322) marked inactive by orgie', 322], [$log[0]['eventType'], $log[0]['content'], $log[0]['metadata']['relatedOrganizer']]);
    }

    public function testAnOrganizerWithUpcomingEventsCannotBeMarkedInactive(): void
    {
        $this->loginAs('orgie', [], 42, 322);
        $this->scriptOrganizer322([], 1);

        try {
            (new OrganizersController())->markInactive(322);
            $this->fail('expected a refusal');
        } catch (ApiException $e) {
            $this->assertSame(ApiException::CONFLICT, $e->kind);
            $this->assertStringContainsString('has upcoming events', $e->getMessage());
        }

        $this->assertSame([], $this->db->writes());
    }

    public function testMarkingActiveClearsInactive(): void
    {
        $this->loginAs('orgie', [], 42, 322);
        $this->scriptOrganizer322(['assumedStale' => '2026-12-01 10:00:00']);

        $result = (new OrganizersController())->markActive(322);

        $this->assertSame('UPDATE organizers SET assumedStale = NULL WHERE id = :id LIMIT 1', $this->db->writes()[0]['sql']);
        $this->assertSame('Marked Their Organizer as active again.', $result->message);
        $this->assertSame('ORGANIZER_MARK_ACTIVE', $this->appLog()[0]['eventType']);
    }

    public function testMarkingInactiveOrActiveTwiceChangesNothing(): void
    {
        $this->loginAs('orgie', [], 42, 322);
        $this->scriptOrganizer322(['assumedStale' => '2026-12-01 10:00:00']);
        $this->assertSame('Their Organizer is already marked as inactive.', (new OrganizersController())->markInactive(322)->message);

        $this->scriptOrganizer322();
        $this->assertSame('Their Organizer is already active.', (new OrganizersController())->markActive(322)->message);

        $this->assertSame([], $this->db->writes());
    }

    public function testInactiveRefusals(): void
    {
        $this->scriptOrganizer322();
        $cases = [
            'guest' => [null, ApiException::NOT_LOGGED_IN],
            'not their organizer' => [['orgie', [], 42, 319], ApiException::FORBIDDEN],
        ];

        foreach ($cases as $name => [$login, $kind]) {
            foreach (['markInactive', 'markActive'] as $method) {
                unset($_SESSION['user'], $_SESSION['username']);
                if ($login !== null) {
                    $this->loginAs(...$login);
                }

                try {
                    (new OrganizersController())->$method(322);
                    $this->fail('expected a refusal: ' . $name . ' ' . $method);
                } catch (ApiException $e) {
                    $this->assertSame($kind, $e->kind, $name . ' ' . $method);
                }
            }
        }

        $this->assertSame([], $this->db->writes());
    }

    public function testBannerUploadRefusals(): void
    {
        $cases = [
            'guest' => [null, 319, ApiException::NOT_LOGGED_IN],
            'not their organizer' => [['orgie', [], 42, 322], 319, ApiException::FORBIDDEN],
            'no file' => [['orgie', [], 42, 322], 322, ApiException::BAD_REQUEST],
        ];
        $this->db->on('/FROM\s+organizers o/', [['id' => 322, 'title' => 'Their Organizer']]);
        $_FILES = [];

        foreach ($cases as $name => [$login, $organizerId, $kind]) {
            unset($_SESSION['user'], $_SESSION['username']);
            if ($login !== null) {
                $this->loginAs(...$login);
            }

            try {
                (new OrganizersController())->uploadBanner($organizerId);
                $this->fail('expected a refusal: ' . $name);
            } catch (ApiException $e) {
                $this->assertSame($kind, $e->kind, $name);
            }
        }

        $this->assertSame([], $this->db->writes());
    }

    public function testBannerUploadThatIsNotARealUploadIsRefused(): void
    {
        $this->loginAs('mod', ['MODERATOR']);
        $this->db->on('/FROM\s+organizers o/', [['id' => 319, 'title' => 'Test Organizer']]);
        $_FILES = ['banner' => ['name' => 'x.png', 'type' => 'image/png', 'tmp_name' => __FILE__, 'error' => 0, 'size' => 1]];

        try {
            (new OrganizersController())->uploadBanner(319);
            $this->fail('expected a refusal');
        } catch (ApiException $e) {
            $this->assertSame(ApiException::BAD_REQUEST, $e->kind);
        } finally {
            $_FILES = [];
        }

        $this->assertSame([], $this->db->writes());
        $this->assertSame([], $this->appLog());
    }
}
