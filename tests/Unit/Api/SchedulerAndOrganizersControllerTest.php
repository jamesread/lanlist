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

        $this->assertSame([['sql' => 'DELETE FROM organizers WHERE id = :id LIMIT 1', 'params' => [':id' => 319]]], $this->db->writes());
        $this->assertSame(['Organizer deleted', 'listOrganizers.php'], [$result->message, $result->redirect]);
        $this->assertSame('DELETE_ORGANIZER', $this->appLog()[0]['eventType']);
    }

    public function testMarkLastCheckedReturnsToTheOrganizerWhenAsked(): void
    {
        $this->loginAs('mod', ['MODERATOR']);
        $this->db->on('/FROM\s+organizers o/', [['id' => 319, 'title' => 'Test Organizer']]);

        $toPanel = (new OrganizersController())->markLastChecked(319, false);
        $toOrganizer = (new OrganizersController())->markLastChecked(319, true);

        $this->assertSame('UPDATE organizers SET lastChecked = now() WHERE id = :id', $this->db->writes()[0]['sql']);
        $this->assertSame('siteChecks.php', $toPanel->redirect);
        $this->assertSame('viewOrganizer.php?id=319', $toOrganizer->redirect);
        $this->assertSame('Updated last checked field for organizer: Test Organizer', $toPanel->message);
    }
}
