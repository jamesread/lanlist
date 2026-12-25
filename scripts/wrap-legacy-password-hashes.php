#!/usr/bin/env php
<?php
/**
 * One-off: wrap every remaining unsalted sha1 password hash in bcrypt, so no plain sha1 is left in
 * the users table (see Lanlist\Auth\PasswordAuthBackend). Each "5baa61e4..." becomes
 * "sha1+bcrypt:" + password_hash("5baa61e4..."). Users notice nothing: the login code checks
 * password_verify(sha1(password)) for these, then stores a normal password_hash() at that login.
 *
 * Needs no passwords, only the stored hashes. Each row is only changed if it still holds the hash
 * that was read, so a login that upgrades a hash meanwhile is never overwritten. Safe to run again:
 * only 40-character hex hashes are touched. The web code must understand wrapped hashes before
 * this runs (commit "wrap old sha1 password hashes").
 *
 *   php scripts/wrap-legacy-password-hashes.php --dry-run   # count only
 *   php scripts/wrap-legacy-password-hashes.php
 */

declare(strict_types=1);

use Lanlist\Auth\PasswordAuthBackend;

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "Forbidden: CLI only.\n");
    exit(1);
}

$dryRun = in_array('--dry-run', $argv, true);

chdir(dirname(__DIR__) . '/public');
require_once 'includes/common.php';

$result = PasswordAuthBackend::wrapAllLegacyHashes($db, $dryRun);

if ($dryRun) {
    echo "Dry run: {$result['found']} sha1 password hashes would be wrapped.\n";
    exit(0);
}

echo "Wrapped {$result['wrapped']} of {$result['found']} sha1 password hashes ({$result['skipped']} changed meanwhile, left alone).\n";
\libAllure\Logger::messageAudit(
    'Wrapped ' . $result['wrapped'] . ' old sha1 password hashes in bcrypt (scripts/wrap-legacy-password-hashes.php).',
    'PASSWORD_HASH_WRAP'
);
