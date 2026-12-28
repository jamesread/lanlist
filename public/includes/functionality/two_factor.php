<?php

/**
 * Two-factor login (src/Auth/TwoFactor.php) as the login and two-factor pages use it.
 *
 * After a right password, an account with two-factor on, or a staff account without it, is not
 * logged in yet: it gets a "pending login" in the session, and twoFactor.php asks for a code (or,
 * for staff without it, sets it up). The pending login lasts a few minutes.
 */

use Lanlist\Api\Csrf;
use Lanlist\Auth\SecretBox;
use Lanlist\Auth\Totp;
use Lanlist\Auth\TwoFactor;
use libAllure\Logger;
use libAllure\Session;

const LANLIST_PENDING_LOGIN_KEY = 'lanlistPendingLogin';
const LANLIST_TOTP_SETUP_KEY = 'lanlistTotpSetupSecret';
const LANLIST_RECOVERY_CODES_KEY = 'lanlistNewRecoveryCodes';
const LANLIST_PENDING_LOGIN_SECONDS = 300;
const LANLIST_PENDING_SETUP_SECONDS = 900;
const LANLIST_PENDING_VERIFY = 'verify';
const LANLIST_PENDING_SETUP = 'setup';

/**
 * Not a secret: a fixed, made-up key, public on purpose, for test mode only. Test mode is on only
 * when the process has the LANLIST_TEST_MODE=1 environment variable (set by tests/Support/TestServer.php,
 * never by php-fpm), so no request can switch it on. The test database is read-only, so nothing is
 * ever stored encrypted with this key. Real 2FA secrets use LANLIST_SECRET_KEY from
 * /etc/lanlist/config.env, which is a different key and is never committed.
 */
const LANLIST_TEST_SECRET_KEY = '00112233445566778899aabbccddeeff00112233445566778899aabbccddeeff'; // notsecret: dummy test-mode key, see above

function lanlistSecretKeyHex(): string
{
    if (lanlistIsTestMode()) {
        return LANLIST_TEST_SECRET_KEY;
    }

    if (defined('LANLIST_SECRET_KEY') && trim((string) constant('LANLIST_SECRET_KEY')) !== '') {
        return trim((string) constant('LANLIST_SECRET_KEY'));
    }

    return trim((string) (lanlistServerConfigEnv()['LANLIST_SECRET_KEY'] ?? ''));
}

/**
 * @throws \libAllure\exceptions\SimpleFatalError when LANLIST_SECRET_KEY is not set up: two-factor
 *         can't work, and logins that need it are refused rather than let through
 */
function lanlistTwoFactor(): TwoFactor
{
    global $db;

    try {
        $box = new SecretBox(lanlistSecretKeyHex());
    } catch (\RuntimeException $e) {
        throw new \libAllure\exceptions\SimpleFatalError('Two-factor login is not available right now. Please try again later, or contact the site admins.');
    }

    return new TwoFactor($db, $box);
}

/**
 * Called after a right password, for an account whose email is confirmed. Logs in straight away
 * when no second step is needed, else starts a pending login and sends the visitor on.
 */
function lanlistLoginAfterPassword(int $userId, string $username): void
{
    $twoFactor = lanlistTwoFactor();
    $mode = null;

    if ($twoFactor->isEnabled($userId)) {
        $mode = LANLIST_PENDING_VERIFY;
    } elseif ($twoFactor->isStaff($userId)) {
        $mode = LANLIST_PENDING_SETUP;
    }

    if ($mode === null) {
        lanlistCompleteLogin($username);
        redirect(url('home'), 'You have logged in.');
    }

    session_regenerate_id(true);
    unset($_SESSION[LANLIST_TOTP_SETUP_KEY]);
    $_SESSION[LANLIST_PENDING_LOGIN_KEY] = ['userId' => $userId, 'username' => $username, 'mode' => $mode, 'at' => time()];

    redirect(url('twoFactor'), $mode === LANLIST_PENDING_VERIFY
        ? 'Password accepted. Now enter the code from your authenticator app.'
        : 'Password accepted. Staff accounts need two-factor login: please set it up now.');
}

/** @return array{userId: int, username: string, mode: string, at: int}|null */
function lanlistPendingLogin(?int $now = null): ?array
{
    $pending = $_SESSION[LANLIST_PENDING_LOGIN_KEY] ?? null;
    if (!is_array($pending) || !isset($pending['userId'], $pending['username'], $pending['mode'], $pending['at'])) {
        return null;
    }

    $limit = $pending['mode'] === LANLIST_PENDING_SETUP ? LANLIST_PENDING_SETUP_SECONDS : LANLIST_PENDING_LOGIN_SECONDS;
    if (($now ?? time()) - (int) $pending['at'] > $limit) {
        lanlistClearPendingLogin();

        return null;
    }

    return $pending;
}

function lanlistClearPendingLogin(): void
{
    unset($_SESSION[LANLIST_PENDING_LOGIN_KEY], $_SESSION[LANLIST_TOTP_SETUP_KEY]);
}

/** Logs in, with a new session id and CSRF token. */
function lanlistCompleteLogin(string $username): void
{
    lanlistClearPendingLogin();
    unset($_SESSION[LANLIST_EMAIL_VERIFY_PENDING_KEY]);

    Session::performLogin($username);
    session_regenerate_id(true);
    unset($_SESSION['lanlistCsrfToken']);
    Csrf::token();
}

/** The secret being set up in this session (made on first use), as raw bytes. */
function lanlistTotpSetupSecret(): string
{
    $stored = $_SESSION[LANLIST_TOTP_SETUP_KEY] ?? null;
    if (!is_string($stored) || $stored === '') {
        $stored = Totp::base32Encode(Totp::newSecret());
        $_SESSION[LANLIST_TOTP_SETUP_KEY] = $stored;
    }

    return Totp::base32Decode($stored);
}

/** The size, in CSS pixels, the QR code is drawn at even when main.css has not loaded (issue #18). */
const LANLIST_TOTP_QR_SIZE = 200;

/**
 * The QR code for an authenticator app, as inline SVG made on this server.
 *
 * The library's SVG has only a viewBox, so without .two-factor-qr from main.css (a stale cached copy,
 * a failed load) it filled the whole page and phones could not scan it. A width and height of its own
 * keep it a scannable size; the stylesheet's width: 100% still overrides them when it loads.
 */
function lanlistTotpQrSvg(string $secret, string $username): string
{
    $options = new \chillerlan\QRCode\QROptions([
        'outputType' => \chillerlan\QRCode\Output\QROutputInterface::MARKUP_SVG,
        'outputBase64' => false,
        'addQuietzone' => true,
        'svgAddXmlHeader' => false,
    ]);

    $svg = (new \chillerlan\QRCode\QRCode($options))->render(Totp::provisioningUri($secret, $username, SITE_TITLE));

    return (string) preg_replace(
        '/^<svg\b/',
        '<svg width="' . LANLIST_TOTP_QR_SIZE . '" height="' . LANLIST_TOTP_QR_SIZE . '"',
        $svg,
        1
    );
}

/** The secret in groups of four, for typing into an app by hand. */
function lanlistTotpSecretForDisplay(string $secret): string
{
    return trim(chunk_split(Totp::base32Encode($secret), 4, ' '));
}

function lanlistUserEmailById(int $userId): ?string
{
    global $db;

    $stmt = $db->prepare('SELECT email FROM users WHERE id = :id');
    $stmt->bindValue(':id', $userId);
    $stmt->execute();
    $email = $stmt->fetchColumn();

    return is_string($email) && trim($email) !== '' ? $email : null;
}

/** Emails the account when two-factor is turned on or off, and audits it. */
function lanlistTwoFactorChanged(int $userId, string $username, bool $enabled, string $by = 'the user'): void
{
    $what = $enabled ? 'turned on' : 'turned off';
    Logger::messageAudit('Two-factor login ' . $what . ' for ' . $username . ' by ' . $by . '.', $enabled ? 'TWO_FACTOR_ENABLED' : 'TWO_FACTOR_DISABLED', ['relatedUser' => $userId]);

    $email = lanlistUserEmailById($userId);
    if ($email === null) {
        return;
    }

    $body = '<p>Two-factor login was ' . $what . ' for your account <strong>' . htmlspecialchars($username, ENT_QUOTES, 'UTF-8') . '</strong>.</p>'
        . '<p>If this was not you, reset your password straight away and contact the site admins.</p>';

    sendEmail($email, $body, 'Two-factor login ' . $what);
}
