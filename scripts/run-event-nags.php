#!/usr/bin/env php
<?php
/**
 * Daily "add your upcoming events" nag emails, run by OliveTin (action "lanlist-event-nags").
 * Emails the associated users of organizers that have no upcoming events, at most once per user every
 * 30 days and at most 25 organizers per run. See public/includes/functionality/event_nags.php.
 *
 * Sends only when config.php sets EVENT_NAGS to true; otherwise (or with --dry-run) it only prints who it
 * would email, and sends and records nothing.
 *
 * Options: --dry-run; --job-id N when OliveTin passes a pre-created async_jobs row.
 *
 * Example (from repo root):
 *   php scripts/run-event-nags.php --dry-run
 *   php scripts/run-event-nags.php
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
require_once 'includes/functionality/async_jobs.php';
require_once 'includes/functionality/event_nags.php';

$jobIdArg = null;
$dryRun = false;
$argv = $_SERVER['argv'] ?? [];
for ($i = 1, $n = count($argv); $i < $n; $i++) {
    $arg = $argv[$i];
    if ($arg === '--dry-run') {
        $dryRun = true;
    } elseif (str_starts_with($arg, '--job-id=')) {
        $jobIdArg = (int) substr($arg, 9);
    } elseif ($arg === '--job-id' && isset($argv[$i + 1]) && is_numeric($argv[$i + 1])) {
        $jobIdArg = (int) $argv[++$i];
    }
}

if (!$dryRun && !lanlistEventNagsEnabled()) {
    fwrite(STDOUT, "EVENT_NAGS is not switched on in config.php: dry run only, nothing will be sent.\n");
    $dryRun = true;
}

$print = static function (string $line): void {
    fwrite(STDOUT, $line . "\n");
};

$summaryLine = static function (int $jobId, array $s): string {
    return 'OK event-nags job_id=' . $jobId
        . ' dry_run=' . ($s['dryRun'] ? 1 : 0)
        . ' organizers_considered=' . $s['organizersConsidered']
        . ' organizers_emailed=' . $s['organizersEmailed']
        . ' emails_sent=' . $s['emailsSent']
        . ' organizers_no_recipients=' . $s['organizersSkippedNoRecipients']
        . ' cap_reached=' . ($s['capReached'] ? 1 : 0)
        . ' users_skipped=' . json_encode($s['usersSkipped']) . "\n";
};

// A dry run writes nothing, not even a job row.
if ($dryRun) {
    try {
        fwrite(STDOUT, $summaryLine(0, lanlistRunEventNags(true, null, LANLIST_EVENT_NAG_ORGANIZERS_PER_RUN, $print)));
        exit(0);
    } catch (Throwable $e) {
        fwrite(STDERR, 'ERROR: ' . $e->getMessage() . "\n");
        exit(1);
    }
}

$jobId = null;
$metadata = ['source' => 'scripts/run-event-nags.php'];

try {
    $jobId = lanlistStartAsyncJob(LANLIST_JOB_TYPE_EVENT_NAGS, $jobIdArg, $metadata);
    $summary = lanlistRunEventNags(false, $jobId, LANLIST_EVENT_NAG_ORGANIZERS_PER_RUN, $print);
    lanlistFinishAsyncJob($jobId, LANLIST_JOB_TYPE_EVENT_NAGS, array_merge($metadata, $summary));
    fwrite(STDOUT, $summaryLine($jobId, $summary));
    exit(0);
} catch (Throwable $e) {
    if ($jobId !== null) {
        lanlistFailAsyncJob($jobId, LANLIST_JOB_TYPE_EVENT_NAGS, $e->getMessage());
    }
    fwrite(STDERR, 'ERROR: ' . $e->getMessage() . "\n");
    exit(1);
}
