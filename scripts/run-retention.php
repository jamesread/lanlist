#!/usr/bin/env php
<?php
/**
 * Deletes personal data past the retention periods in the privacy policy
 * (public/includes/functionality/retention.php). Meant to run daily from OliveTin.
 *
 *   php scripts/run-retention.php --dry-run   # only count what would go
 *   php scripts/run-retention.php
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "Forbidden: CLI only.\n");
    exit(1);
}

chdir(dirname(__DIR__) . '/public');
require_once 'includes/common.php';
require_once 'includes/functionality/retention.php';

use libAllure\Logger;

$dryRun = in_array('--dry-run', $argv, true);

global $db;
$results = lanlistRunRetention($db, $dryRun);

$total = 0;
$parts = [];
foreach ($results as $table => $result) {
    $total += $result['rows'];
    $parts[] = $table . ' ' . $result['rows'];
    printf("%-22s %6d  %s older than %d days\n", $table, $result['rows'], $result['what'], $result['days']);
}

printf("%s %d rows in total.\n", $dryRun ? 'Would delete' : 'Deleted', $total);

if (!$dryRun) {
    Logger::messageDebug('Retention: deleted ' . $total . ' rows past their retention period (' . implode(', ', $parts) . ').', 'RETENTION');
}
