<?php

declare(strict_types=1);

/**
 * Email outbox: web requests queue email here instead of talking to SMTP during the page load.
 *
 * Flow (EMAIL_DELIVERY = 'olivetin'):
 *   sendEmail() -> lanlistEmailOutboxQueue() inserts a row and registers one shutdown dispatch per request
 *   -> after the response is sent, lanlistEmailOutboxDispatch() creates an async_jobs row and starts the
 *      OliveTin action (OLIVETIN_BINDING_EMAIL_SEND, default "lanlist-send-email") with that job id
 *   -> scripts/run-email-send.php claims pending rows, delivers them via lanlistDeliverEmail(), and marks
 *      them sent / pending (retry) / failed. A scheduled OliveTin action runs the same script every few
 *      minutes as a safety net. See docs/olivetin-email-ops.md.
 */

use libAllure\Logger;

require_once __DIR__ . '/async_jobs.php';
require_once __DIR__ . '/olivetin.php';

const LANLIST_EMAIL_OUTBOX_MAX_ATTEMPTS = 3;
const LANLIST_EMAIL_OUTBOX_RETRY_MINUTES = 5;
const LANLIST_EMAIL_OUTBOX_STALE_CLAIM_MINUTES = 15;

/**
 * Whether sendEmail() should queue instead of sending inline. CLI scripts (newsletter, reminders,
 * the outbox sender itself) already run inside OliveTin, so they always send inline.
 */
function lanlistEmailShouldQueue(): bool
{
    return defined('EMAIL_DELIVERY') && EMAIL_DELIVERY === 'olivetin' && PHP_SAPI !== 'cli';
}

function lanlistEmailSendOliveTinBindingId(): string
{
    if (defined('OLIVETIN_BINDING_EMAIL_SEND') && (string) OLIVETIN_BINDING_EMAIL_SEND !== '') {
        return (string) OLIVETIN_BINDING_EMAIL_SEND;
    }

    return 'lanlist-send-email';
}

/**
 * Queue an email (subject, footer and wrapping already applied by sendEmail()). Returns the outbox id.
 */
function lanlistEmailOutboxQueue(string $recipient, string $subject, string $body, array $headers = []): int
{
    global $db;

    $stmt = $db->prepare('INSERT INTO email_outbox (recipient, subject, body, status, headers) VALUES (:r, :s, :b, \'pending\', :h)');
    $stmt->bindValue(':h', $headers === [] ? null : json_encode($headers, JSON_THROW_ON_ERROR));
    $stmt->bindValue(':r', $recipient);
    $stmt->bindValue(':s', mb_substr($subject, 0, 255));
    $stmt->bindValue(':b', $body);
    $stmt->execute();

    $outboxId = (int) $db->lastInsertId();
    lanlistEmailOutboxRequestDispatch($outboxId);

    return $outboxId;
}

/**
 * Remember an outbox id for this request and register the end-of-request dispatch (once).
 */
function lanlistEmailOutboxRequestDispatch(int $outboxId): void
{
    $GLOBALS['lanlistEmailOutboxQueuedIds'][] = $outboxId;

    if (empty($GLOBALS['lanlistEmailOutboxShutdownRegistered'])) {
        $GLOBALS['lanlistEmailOutboxShutdownRegistered'] = true;
        register_shutdown_function('lanlistEmailOutboxShutdown');
    }
}

/**
 * Runs after the page has been generated. Finishes the HTTP response first, so the OliveTin call
 * (which has no client-side timeout) can never delay the page; then dispatches once for the request.
 */
function lanlistEmailOutboxShutdown(): void
{
    $outboxIds = array_values(array_unique($GLOBALS['lanlistEmailOutboxQueuedIds'] ?? []));
    if ($outboxIds === []) {
        return;
    }

    if (session_status() === PHP_SESSION_ACTIVE) {
        session_write_close();
    }
    if (function_exists('fastcgi_finish_request')) {
        fastcgi_finish_request();
    }

    try {
        lanlistEmailOutboxDispatch($outboxIds, (string) ($_SERVER['REQUEST_URI'] ?? ''));
    } catch (Throwable $e) {
        // Rows stay pending; the scheduled run will deliver them.
        Logger::messageWarning(
            'Email outbox dispatch failed (' . count($outboxIds) . ' queued, will be sent by the scheduled run): ' . $e->getMessage(),
            'SEND_EMAIL_DISPATCH_ERROR'
        );
    }
}

/**
 * Create an async_jobs row and start the OliveTin send action for it.
 *
 * @param array<int, int> $outboxIds For the job record only; the sender drains every pending row.
 * @return int The async_jobs id.
 */
function lanlistEmailOutboxDispatch(array $outboxIds, string $requestedFrom): int
{
    global $db;

    if (!lanlistOliveTinConfigured()) {
        throw new RuntimeException('OliveTin is not configured (OLIVETIN_BASE_URL / OLIVETIN_API_KEY).');
    }

    $metadata = [
        'outboxIds' => array_map('intval', $outboxIds),
        'requestedFrom' => $requestedFrom,
        'bindingId' => lanlistEmailSendOliveTinBindingId(),
    ];

    $ins = $db->prepare('INSERT INTO async_jobs (job_type, organizer_id, status, metadata) VALUES (:jt, NULL, \'pending\', :meta)');
    $ins->bindValue(':jt', LANLIST_JOB_TYPE_EMAIL_SEND);
    $ins->bindValue(':meta', json_encode($metadata, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
    $ins->execute();
    $jobId = (int) $db->lastInsertId();

    try {
        $started = lanlistOliveTinClient()->startAction(
            lanlistEmailSendOliveTinBindingId(),
            ['jobId' => (string) $jobId]
        );
    } catch (Throwable $e) {
        lanlistEmailSendJobFail($jobId, 'OliveTin dispatch failed: ' . $e->getMessage());
        throw $e;
    }

    $traceId = $started['executionTrackingId'] ?? null;
    if (is_string($traceId) && $traceId !== '') {
        $up = $db->prepare(
            'UPDATE async_jobs SET execution_tracking_id = :tid WHERE id = :id AND job_type = :jt AND execution_tracking_id IS NULL LIMIT 1'
        );
        $up->bindValue(':tid', $traceId);
        $up->bindValue(':id', $jobId, \PDO::PARAM_INT);
        $up->bindValue(':jt', LANLIST_JOB_TYPE_EMAIL_SEND);
        $up->execute();
    }

    return $jobId;
}

/**
 * Atomically claim deliverable rows: pending ones that are due, plus rows stuck in "sending"
 * (a sender that crashed mid-run). Each claim counts as an attempt.
 *
 * @return array<int, array<string, mixed>>
 */
function lanlistEmailOutboxClaim(int $limit, ?int $jobId): array
{
    global $db;

    $token = bin2hex(random_bytes(16));
    $limit = max(1, min(500, $limit));

    $up = $db->prepare(
        'UPDATE email_outbox
         SET status = \'sending\', claim_token = :tok, claimed_at = NOW(), attempts = attempts + 1, async_job_id = :jid
         WHERE (status = \'pending\' AND (next_attempt_at IS NULL OR next_attempt_at <= NOW()))
            OR (status = \'sending\' AND claimed_at < NOW() - INTERVAL ' . LANLIST_EMAIL_OUTBOX_STALE_CLAIM_MINUTES . ' MINUTE)
         ORDER BY id
         LIMIT ' . $limit
    );
    $up->bindValue(':tok', $token);
    $up->bindValue(':jid', $jobId, $jobId === null ? \PDO::PARAM_NULL : \PDO::PARAM_INT);
    $up->execute();

    $sel = $db->prepare('SELECT id, recipient, subject, body, attempts, headers FROM email_outbox WHERE claim_token = :tok ORDER BY id');
    $sel->bindValue(':tok', $token);
    $sel->execute();

    return $sel->fetchAll();
}

function lanlistEmailOutboxSetJob(array $outboxIds, int $jobId): void
{
    global $db;

    if ($outboxIds === []) {
        return;
    }

    $db->query(
        'UPDATE email_outbox SET async_job_id = ' . (int) $jobId
        . ' WHERE id IN (' . implode(',', array_map('intval', $outboxIds)) . ')'
    );
}

function lanlistEmailOutboxMarkSent(int $outboxId): void
{
    global $db;

    $up = $db->prepare('UPDATE email_outbox SET status = \'sent\', sent_at = NOW(), last_error = NULL, claim_token = NULL WHERE id = :id LIMIT 1');
    $up->bindValue(':id', $outboxId, \PDO::PARAM_INT);
    $up->execute();
}

/**
 * Record a failed attempt: back to pending (retry later) until the attempt limit, then failed.
 *
 * @return string The new status ("pending" or "failed").
 */
function lanlistEmailOutboxMarkAttemptFailed(int $outboxId, int $attempts, string $error): string
{
    global $db;

    $status = $attempts >= LANLIST_EMAIL_OUTBOX_MAX_ATTEMPTS ? 'failed' : 'pending';

    $up = $db->prepare(
        'UPDATE email_outbox SET status = :st, last_error = :err, claim_token = NULL,
         next_attempt_at = NOW() + INTERVAL ' . LANLIST_EMAIL_OUTBOX_RETRY_MINUTES . ' MINUTE
         WHERE id = :id LIMIT 1'
    );
    $up->bindValue(':st', $status);
    $up->bindValue(':err', mb_substr($error, 0, 2000));
    $up->bindValue(':id', $outboxId, \PDO::PARAM_INT);
    $up->execute();

    return $status;
}

/**
 * Put a failed email back in the queue (admin retry). Returns false if it was not failed.
 */
function lanlistEmailOutboxRetry(int $outboxId): bool
{
    global $db;

    $up = $db->prepare(
        'UPDATE email_outbox SET status = \'pending\', attempts = 0, next_attempt_at = NULL, claim_token = NULL
         WHERE id = :id AND status = \'failed\' LIMIT 1'
    );
    $up->bindValue(':id', $outboxId, \PDO::PARAM_INT);
    $up->execute();

    if ($up->rowCount() < 1) {
        return false;
    }

    if (defined('EMAIL_DELIVERY') && EMAIL_DELIVERY === 'olivetin') {
        lanlistEmailOutboxRequestDispatch($outboxId);
    }

    return true;
}

/**
 * Counts for the admin jobs page, or null when the outbox table does not exist yet.
 *
 * @return array{pending: int, sending: int, failed: int, sentLast24h: int, oldestPending: ?string}|null
 */
function lanlistEmailOutboxStats(): ?array
{
    global $db;

    try {
        $row = $db->query(
            'SELECT
                SUM(status = \'pending\') AS pending,
                SUM(status = \'sending\') AS sending,
                SUM(status = \'failed\') AS failed,
                SUM(status = \'sent\' AND sent_at > NOW() - INTERVAL 1 DAY) AS sentLast24h,
                MIN(CASE WHEN status = \'pending\' THEN created_at END) AS oldestPending
             FROM email_outbox'
        )->fetchRow();
    } catch (Throwable $e) {
        return null;
    }

    return [
        'pending' => (int) ($row['pending'] ?? 0),
        'sending' => (int) ($row['sending'] ?? 0),
        'failed' => (int) ($row['failed'] ?? 0),
        'sentLast24h' => (int) ($row['sentLast24h'] ?? 0),
        'oldestPending' => $row['oldestPending'] ?? null,
    ];
}

/**
 * Failed emails and pending ones that have already failed at least once, newest first.
 *
 * @return array<int, array<string, mixed>>
 */
function lanlistEmailOutboxProblems(int $limit = 20): array
{
    global $db;

    try {
        return $db->query(
            'SELECT id, recipient, subject, status, attempts, last_error, created_at, next_attempt_at, async_job_id
             FROM email_outbox
             WHERE status = \'failed\' OR (status = \'pending\' AND last_error IS NOT NULL)
             ORDER BY id DESC
             LIMIT ' . max(1, min(200, $limit))
        )->fetchAll();
    } catch (Throwable $e) {
        return [];
    }
}

/**
 * @param array<string, mixed> $metadata
 */
function lanlistEmailSendJobBegin(?int $jobId, array $metadata): int
{
    global $db;

    $metadataJson = json_encode($metadata, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);

    if ($jobId !== null && $jobId > 0) {
        $up = $db->prepare(
            'UPDATE async_jobs SET status = \'processing\', started_at = NOW(), error_message = NULL,
             metadata = JSON_MERGE_PATCH(metadata, :meta)
             WHERE id = :id AND job_type = :jt LIMIT 1'
        );
        $up->bindValue(':meta', $metadataJson);
        $up->bindValue(':id', $jobId, \PDO::PARAM_INT);
        $up->bindValue(':jt', LANLIST_JOB_TYPE_EMAIL_SEND);
        $up->execute();

        return $jobId;
    }

    $ins = $db->prepare(
        'INSERT INTO async_jobs (job_type, organizer_id, status, metadata, started_at) VALUES (:jt, NULL, \'processing\', :meta, NOW())'
    );
    $ins->bindValue(':jt', LANLIST_JOB_TYPE_EMAIL_SEND);
    $ins->bindValue(':meta', $metadataJson);
    $ins->execute();

    return (int) $db->lastInsertId();
}

/**
 * @param array<string, mixed> $summary
 */
function lanlistEmailSendJobComplete(int $jobId, array $summary, ?string $error): void
{
    global $db;

    $up = $db->prepare(
        'UPDATE async_jobs SET status = :st, finished_at = NOW(), error_message = :err,
         metadata = JSON_MERGE_PATCH(metadata, :meta)
         WHERE id = :id AND job_type = :jt LIMIT 1'
    );
    $up->bindValue(':st', $error === null ? 'completed' : 'failed');
    $up->bindValue(':err', $error === null ? null : mb_substr($error, 0, 62000));
    $up->bindValue(':meta', json_encode($summary, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
    $up->bindValue(':id', $jobId, \PDO::PARAM_INT);
    $up->bindValue(':jt', LANLIST_JOB_TYPE_EMAIL_SEND);
    $up->execute();
}

function lanlistEmailSendJobFail(int $jobId, string $message): void
{
    lanlistEmailSendJobComplete($jobId, [], $message);
}
