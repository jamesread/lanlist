#!/usr/bin/env php
<?php
/**
 * Deliver queued emails from email_outbox (OliveTin actions "lanlist-send-email" and
 * "lanlist-send-email-scheduled"). See docs/olivetin-email-ops.md.
 *
 * --job-id N   async_jobs row created by the web request that queued the email (on-demand dispatch).
 *              Without it (scheduled safety-net run) a job row is created only if there is mail to send.
 *
 * Claims pending rows atomically, so concurrent runs never send the same row twice. Failed sends are
 * retried on a later run, up to LANLIST_EMAIL_OUTBOX_MAX_ATTEMPTS, then marked failed.
 * Exit code 1 when any email failed (so OliveTin shows the execution as failed).
 *
 * Example (from repo root):
 *   php scripts/run-email-send.php
 *   php scripts/run-email-send.php --job-id 42
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "Forbidden: CLI only.\n");
    exit(1);
}

$publicDir = dirname(__DIR__) . '/public';
if (!is_dir($publicDir)) {
    fwrite(STDERR, "ERROR: public/ not found at {$publicDir}\n");
    exit(1);
}

chdir($publicDir);

require_once 'includes/common.php';
require_once 'includes/functionality/email_outbox.php';

$jobIdArg = null;
$argv = $_SERVER['argv'] ?? [];
for ($i = 1, $n = count($argv); $i < $n; $i++) {
    $arg = $argv[$i];
    if (str_starts_with($arg, '--job-id=')) {
        $jobIdArg = (int) substr($arg, 9);
    } elseif ($arg === '--job-id' && isset($argv[$i + 1]) && is_numeric($argv[$i + 1])) {
        $jobIdArg = (int) $argv[++$i];
    }
}
if ($jobIdArg !== null && $jobIdArg <= 0) {
    $jobIdArg = null;
}

// Claim a few rows at a time: a run killed at its OliveTin timeout leaves fewer claimed rows behind
// (each waits 15 minutes to be reclaimed, and the one being sent at that moment could go out twice).
$batchSize = 10;
$maxPerRun = 500;

$jobId = $jobIdArg !== null ? lanlistEmailSendJobBegin($jobIdArg, ['source' => 'scripts/run-email-send.php']) : null;
$summary = ['sent' => 0, 'retrying' => 0, 'failed' => 0, 'sentOutboxIds' => []];

try {
    $processed = 0;
    while ($processed < $maxPerRun) {
        $rows = lanlistEmailOutboxClaim($batchSize, $jobId);
        if ($rows === []) {
            break;
        }

        if ($jobId === null) {
            $jobId = lanlistEmailSendJobBegin(null, ['source' => 'scripts/run-email-send.php (scheduled)']);
            lanlistEmailOutboxSetJob(array_map(static fn (array $r): int => (int) $r['id'], $rows), $jobId);
        }

        foreach ($rows as $row) {
            $outboxId = (int) $row['id'];
            $headers = json_decode((string) ($row['headers'] ?? ''), true);
            $error = lanlistDeliverEmail((string) $row['recipient'], (string) $row['body'], (string) $row['subject'], is_array($headers) ? $headers : []);

            if ($error === null) {
                lanlistEmailOutboxMarkSent($outboxId);
                $summary['sent']++;
                $summary['sentOutboxIds'][] = $outboxId;
            } elseif (lanlistEmailOutboxMarkAttemptFailed($outboxId, (int) $row['attempts'], $error) === 'failed') {
                $summary['failed']++;
            } else {
                $summary['retrying']++;
            }
            $processed++;
        }
    }

    if ($jobId === null) {
        fwrite(STDOUT, "OK nothing to send\n");
        exit(0);
    }

    $problems = $summary['failed'] + $summary['retrying'];
    lanlistEmailSendJobComplete(
        $jobId,
        $summary,
        $problems > 0 ? $problems . ' email(s) failed (' . $summary['retrying'] . ' will be retried, ' . $summary['failed'] . ' gave up)' : null
    );

    fwrite(STDOUT, 'OK email job_id=' . $jobId . ' sent=' . $summary['sent'] . ' retrying=' . $summary['retrying'] . ' failed=' . $summary['failed'] . "\n");
    exit($problems > 0 ? 1 : 0);
} catch (Throwable $e) {
    if ($jobId !== null) {
        lanlistEmailSendJobComplete($jobId, $summary, $e->getMessage());
    }
    fwrite(STDERR, 'ERROR: ' . $e->getMessage() . "\n");
    exit(1);
}
