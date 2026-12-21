<?php

declare(strict_types=1);

/**
 * Test mode: active only when the process environment has LANLIST_TEST_MODE=1.
 *
 * Only the test runner's `php -S` server sets this. php-fpm clears the environment
 * (clear_env=yes), so dev and prod web requests never enter test mode.
 *
 * In test mode:
 *  - the DB session is READ ONLY: any INSERT/UPDATE/DELETE raises an error, which protects the shared production DB;
 *  - sendEmail() writes to LANLIST_TEST_MAIL_LOG instead of sending or queueing;
 *  - Apprise error notifications are not sent, errors go to LANLIST_TEST_ERROR_LOG;
 *  - OliveTin calls are refused;
 *  - the X-Lanlist-Test-User header picks the logged-in user (no password, no login write).
 */

function lanlistIsTestMode(): bool
{
    return getenv('LANLIST_TEST_MODE') === '1';
}

function lanlistTestModeAppendLog(string $envVar, array $record): void
{
    $path = getenv($envVar);

    if ($path === false || $path === '') {
        return;
    }

    file_put_contents($path, json_encode($record, JSON_UNESCAPED_SLASHES) . "\n", FILE_APPEND | LOCK_EX);
}

function lanlistTestModeBootstrap(\PDO $db): void
{
    $db->exec('SET SESSION TRANSACTION READ ONLY');

    // The test suite refuses to run unless it sees this header, so a server that is not in test mode is never used.
    header('X-Lanlist-Test-Mode: read-only');

    $username = $_SERVER['HTTP_X_LANLIST_TEST_USER'] ?? '';

    unset($_SESSION['user'], $_SESSION['username']);

    if ($username !== '') {
        $_SESSION['user'] = \libAllure\User::getUser($username);
        $_SESSION['username'] = $username;
    }
}

/**
 * Compiled templates go to a separate dir in test mode, so the test server (often run as root)
 * never writes into the apache-owned cache that dev and prod use.
 */
function lanlistTestModeSmartyCacheDir(): string
{
    $dir = getenv('LANLIST_TEST_SMARTY_DIR');

    if ($dir === false || $dir === '') {
        $dir = sys_get_temp_dir() . '/lanlist-test-smarty';
    }

    if (!is_dir($dir)) {
        mkdir($dir, 0700, true);
    }

    return rtrim($dir, '/') . '/';
}
