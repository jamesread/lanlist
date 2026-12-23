#!/usr/bin/env php
<?php

/**
 * Sends the notifications for one LPPS sync (organizer and event changes, new events), reading the
 * changes as JSON on stdin. Run by scripts/lpps-crawl.py after each organizer's import; see
 * public/includes/functionality/lpps_notifications.php for the payload.
 *
 * Prints one line: OK lpps-notifications {...summary JSON...}
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "Forbidden: CLI only.\n");
    exit(1);
}

chdir(dirname(__DIR__) . '/public');

require_once 'includes/common.php';
require_once 'includes/functionality/lpps_notifications.php';

try {
    $payload = json_decode((string) stream_get_contents(STDIN), true, 64, JSON_THROW_ON_ERROR);
    if (!is_array($payload)) {
        throw new InvalidArgumentException('payload must be a JSON object');
    }

    fwrite(STDOUT, 'OK lpps-notifications ' . json_encode(lanlistSendLppsNotifications($payload)) . "\n");
    exit(0);
} catch (Throwable $e) {
    fwrite(STDERR, 'ERROR: ' . $e->getMessage() . "\n");
    exit(1);
}
