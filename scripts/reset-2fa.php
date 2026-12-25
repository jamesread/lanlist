<?php

/**
 * Turns two-factor login off for an account that has lost its phone and its recovery codes.
 * Run as root on the server, after checking who is asking:
 *
 *   php scripts/reset-2fa.php --user USERNAME
 *
 * The user can log in with just their password afterwards (staff are asked to set it up again).
 * Audited, and the account is emailed.
 */

chdir(__DIR__ . '/../public');
require_once 'includes/common.php';

$options = getopt('', ['user:']);
$username = trim((string) ($options['user'] ?? ''));

if ($username === '') {
    fwrite(STDERR, "Usage: php scripts/reset-2fa.php --user USERNAME\n");
    exit(2);
}

$userId = lanlistUserIdByUsername($username);
if ($userId === null) {
    fwrite(STDERR, "No user called " . $username . ".\n");
    exit(1);
}

$twoFactor = lanlistTwoFactor();
if (!$twoFactor->isEnabled($userId)) {
    echo "Two-factor login is already off for " . $username . ".\n";
    exit(0);
}

$twoFactor->disable($userId);
lanlistTwoFactorChanged($userId, $username, false, 'an admin on the server (scripts/reset-2fa.php)');

echo "Two-factor login is now off for " . $username . ".\n";
