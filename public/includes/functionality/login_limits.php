<?php

/**
 * Login limits (src/Auth/LoginLimiter.php) as the login and password reset pages use them.
 */

use Lanlist\Auth\LoginLimiter;

const LANLIST_LOGIN_FAILED_MESSAGE = 'Username or password is incorrect.';
const LANLIST_LOGIN_BLOCKED_MESSAGE = 'Too many failed logins from your network. Please try again in an hour, or reset your password.';
const LANLIST_LOGIN_TURNSTILE_ACTION = 'login';
const LANLIST_RESET_BLOCKED_MESSAGE = 'Too many reset requests. Please try again in an hour.';
const LANLIST_RESET_SENT_MESSAGE = 'If an account uses that address, we have emailed it a reset code. Please check your inbox and spam folder.';

function lanlistLoginLimiter(): LoginLimiter
{
    global $db;

    // Tests run against a read-only database, so recording an attempt always fails there: don't
    // report it. Elsewhere a failure goes to the PHP error log and the login goes on.
    $quiet = lanlistIsTestMode() ? static function (string $message): void {
    } : null;

    return new LoginLimiter($db, null, $quiet);
}

/**
 * Whether a login must pass Turnstile first. Only when Turnstile is set up: without it (dev, tests)
 * the IP block is the only limit.
 */
function lanlistLoginNeedsTurnstile(string $status): bool
{
    return $status === LoginLimiter::CHALLENGE && lanlistTurnstileEnabled();
}
