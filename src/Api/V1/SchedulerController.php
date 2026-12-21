<?php

declare(strict_types=1);

namespace Lanlist\Api\V1;

use Lanlist\Api\App;
use Lanlist\Api\Auth;
use Lanlist\Api\Result;
use libAllure\Logger;

/** Scheduler page actions: abandon an async job, retry a failed email (were misc.php actions). */
final class SchedulerController
{
    private const RETURN_TO = 'listSchedulerTasks.php';

    public function abandonAsyncJob(int $jobId): Result
    {
        $user = Auth::requirePriv('SCHEDULER_LIST');
        App::load('async_jobs.php');

        $deleted = lanlistAbandonAsyncJob($jobId);
        if ($deleted === false) {
            return Result::action('Completed jobs cannot be abandoned.', self::RETURN_TO, ['ok' => false, 'error' => 'Completed jobs cannot be abandoned.'], 409);
        }
        if ($deleted === null) {
            return Result::action('Job not found.', self::RETURN_TO, ['ok' => false, 'error' => 'Job not found.'], 404);
        }

        Logger::messageAudit(
            'Async job #' . $jobId . ' (' . $deleted['job_type'] . ', ' . $deleted['status'] . ') abandoned by '
            . $user->getUsername(),
            'ABANDON_ASYNC_JOB'
        );

        return Result::action('Job #' . $jobId . ' abandoned.', self::RETURN_TO);
    }

    public function retryEmail(int $outboxId): Result
    {
        $user = Auth::requirePriv('SCHEDULER_LIST');
        App::load('email_outbox.php');

        if (!lanlistEmailOutboxRetry($outboxId)) {
            $message = 'Email #' . $outboxId . ' is not in the failed state, nothing to retry.';

            return Result::action($message, self::RETURN_TO, ['ok' => false, 'error' => $message], 409);
        }

        Logger::messageNormal(
            'Email outbox #' . $outboxId . ' requeued by ' . $user->getUsername(),
            'SEND_EMAIL_RETRY'
        );

        return Result::action('Email #' . $outboxId . ' queued for another attempt.', self::RETURN_TO);
    }
}
