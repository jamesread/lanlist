#!/usr/bin/env php
<?php

/**
 * Daily "claim your listing" invitations to organizer contacts, run by OliveTin (action
 * "lanlist-contact-invites"). Emails approved contact addresses of publicly listed organizers that have no
 * site users: once per address and organizer, at most one contact email per address every 30 days, and at
 * most 20 per run. See public/includes/functionality/organizer_contacts.php.
 *
 * Sends only when config.php sets CONTACT_INVITES to true; otherwise (or with --dry-run) it only prints
 * who it would email, and sends and records nothing.
 *
 * Options: --dry-run; --job-id N when OliveTin passes a pre-created async_jobs row.
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "Forbidden: CLI only.\n");
    exit(1);
}

chdir(dirname(__DIR__) . '/public');

require_once 'includes/common.php';
require_once 'includes/functionality/async_jobs.php';
require_once 'includes/functionality/email.php';
require_once 'includes/functionality/organizer_contacts.php';

$jobIdArg = null;
$dryRun = false;
$argv = $_SERVER['argv'] ?? [];
for ($i = 1, $n = count($argv); $i < $n; $i++) {
    if ($argv[$i] === '--dry-run') {
        $dryRun = true;
    } elseif (str_starts_with($argv[$i], '--job-id=')) {
        $jobIdArg = (int) substr($argv[$i], 9);
    } elseif ($argv[$i] === '--job-id' && isset($argv[$i + 1]) && is_numeric($argv[$i + 1])) {
        $jobIdArg = (int) $argv[++$i];
    }
}

if (!$dryRun && !lanlistContactInvitesEnabled()) {
    fwrite(STDOUT, "CONTACT_INVITES is not switched on in config.php: dry run only, nothing will be sent.\n");
    $dryRun = true;
}

$print = static function (string $line): void {
    fwrite(STDOUT, $line . "\n");
};

$summaryLine = static function (int $jobId, array $s): string {
    return 'OK contact-invites job_id=' . $jobId
        . ' dry_run=' . ($s['dryRun'] ? 1 : 0)
        . ' candidates=' . $s['candidates']
        . ' sent=' . $s['sent']
        . ' cap_reached=' . ($s['capReached'] ? 1 : 0)
        . ' skipped=' . json_encode($s['skipped']) . "\n";
};

if ($dryRun) {
    try {
        fwrite(STDOUT, $summaryLine(0, lanlistRunContactInvites(true, LANLIST_CONTACT_INVITES_PER_RUN, $print)));
        exit(0);
    } catch (Throwable $e) {
        fwrite(STDERR, 'ERROR: ' . $e->getMessage() . "\n");
        exit(1);
    }
}

$jobId = null;
$metadata = ['source' => 'scripts/run-contact-invites.php'];

try {
    $jobId = lanlistStartAsyncJob(LANLIST_JOB_TYPE_CONTACT_INVITES, $jobIdArg, $metadata);
    $summary = lanlistRunContactInvites(false, LANLIST_CONTACT_INVITES_PER_RUN, $print);
    lanlistFinishAsyncJob($jobId, LANLIST_JOB_TYPE_CONTACT_INVITES, array_merge($metadata, $summary));
    fwrite(STDOUT, $summaryLine($jobId, $summary));
    exit(0);
} catch (Throwable $e) {
    if ($jobId !== null) {
        lanlistFailAsyncJob($jobId, LANLIST_JOB_TYPE_CONTACT_INVITES, $e->getMessage());
    }
    fwrite(STDERR, 'ERROR: ' . $e->getMessage() . "\n");
    exit(1);
}
