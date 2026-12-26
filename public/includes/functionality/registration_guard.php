<?php

/**
 * Anti-bot checks for the register form (FormRegister), in layers so that getting past one is not
 * enough:
 *
 * - Cloudflare Turnstile, checked on the server (only when TURNSTILE_SITE_KEY and
 *   TURNSTILE_SECRET_KEY are set, in config.php or /etc/lanlist/config.env);
 * - a honeypot field that people never see, and a time trap (the form must have been shown in this
 *   session, at least a few seconds and at most two hours before it was sent);
 * - rate limits per IP and site-wide, from the registration_attempts table;
 * - email checks: valid syntax, a domain that can receive mail, and not a throwaway domain.
 *
 * Accounts are then unverified until their email is confirmed (email_verification.php).
 */

use libAllure\Logger;

/** Usernames that start with this are service accounts (service_accounts.php); people can't register them. */
const LANLIST_SERVICE_USERNAME_PREFIX = 'svc-';

const LANLIST_REGISTER_MIN_SECONDS = 3;
const LANLIST_REGISTER_MAX_FORM_AGE_SECONDS = 7200;
const LANLIST_REGISTER_PER_IP_PER_HOUR = 3;
const LANLIST_REGISTER_SITE_WIDE_PER_HOUR = 20;
const LANLIST_REGISTER_ATTEMPT_KEEP_DAYS = 30;
const LANLIST_REGISTER_HONEYPOT_FIELD = 'website';
const LANLIST_REGISTER_SESSION_KEY = 'lanlistRegisterFormShownAt';
const LANLIST_TURNSTILE_VERIFY_URL = 'https://challenges.cloudflare.com/turnstile/v0/siteverify';
const LANLIST_TURNSTILE_ACTION = 'register';

/**
 * Cloudflare's published edge ranges (https://www.cloudflare.com/ips/). The origin also accepts
 * direct connections, so CF-Connecting-IP is only believed when the request came from one of these.
 */
const LANLIST_CLOUDFLARE_RANGES = [
    '173.245.48.0/20', '103.21.244.0/22', '103.22.200.0/22', '103.31.4.0/22', '141.101.64.0/18',
    '108.162.192.0/18', '190.93.240.0/20', '188.114.96.0/20', '197.234.240.0/22', '198.41.128.0/17',
    '162.158.0.0/15', '104.16.0.0/13', '104.24.0.0/14', '172.64.0.0/13', '131.0.72.0/22',
    '2400:cb00::/32', '2606:4700::/32', '2803:f800::/32', '2405:b500::/32', '2405:8100::/32',
    '2a06:98c0::/29', '2c0f:f248::/32',
];

/** Why a registration was refused, as logged and stored in registration_attempts.outcome. */
const LANLIST_REGISTER_BLOCK_MESSAGES = [
    'csrf' => 'Your session expired. Please fill in the form again.',
    'no_session' => 'Your session expired. Please fill in the form again.',
    'form_expired' => 'This form is too old. Please fill it in again.',
    'too_fast' => 'That was very quick. Please check the form and try again.',
    'turnstile' => 'Please complete the security check and try again.',
    'turnstile_unavailable' => 'We could not run the security check just now. Please try again in a few minutes.',
    'rate_limited_ip' => 'Too many accounts have been registered from your network recently. Please try again later.',
    'rate_limited_site' => 'Registration is busy right now. Please try again later.',
];

function lanlistIpInCidr(string $ip, string $cidr): bool
{
    [$subnet, $bits] = array_pad(explode('/', $cidr, 2), 2, null);
    $ipBin = @inet_pton($ip);
    $subnetBin = @inet_pton((string) $subnet);

    if ($ipBin === false || $subnetBin === false || strlen($ipBin) !== strlen($subnetBin)) {
        return false;
    }

    $bits = $bits === null ? strlen($ipBin) * 8 : (int) $bits;
    $wholeBytes = intdiv($bits, 8);

    if (strncmp($ipBin, $subnetBin, $wholeBytes) !== 0) {
        return false;
    }

    $remainder = $bits % 8;
    if ($remainder === 0) {
        return true;
    }

    $mask = (0xFF << (8 - $remainder)) & 0xFF;

    return (ord($ipBin[$wholeBytes]) & $mask) === (ord($subnetBin[$wholeBytes]) & $mask);
}

function lanlistIsCloudflareIp(string $ip): bool
{
    foreach (LANLIST_CLOUDFLARE_RANGES as $cidr) {
        if (lanlistIpInCidr($ip, $cidr)) {
            return true;
        }
    }

    return false;
}

/**
 * The visitor's IP: Cloudflare's CF-Connecting-IP when the request came through Cloudflare,
 * otherwise the connecting address.
 *
 * @param array<string, mixed>|null $server defaults to $_SERVER
 */
function lanlistClientIp(?array $server = null): string
{
    $server ??= $_SERVER;
    $remote = trim((string) ($server['REMOTE_ADDR'] ?? ''));
    $forwarded = trim((string) ($server['HTTP_CF_CONNECTING_IP'] ?? ''));

    if ($forwarded !== '' && filter_var($forwarded, FILTER_VALIDATE_IP) && lanlistIsCloudflareIp($remote)) {
        return $forwarded;
    }

    return $remote !== '' ? $remote : 'unknown';
}

/**
 * Settings from /etc/lanlist/config.env (KEY=value lines; managed outside this repo, also read by
 * the LPPS crawler). Not read in test mode, so tests never pick up real keys.
 *
 * @return array<string, string>
 */
function lanlistServerConfigEnv(?string $path = null): array
{
    static $cache = [];
    $path ??= '/etc/lanlist/config.env';

    if (!isset($cache[$path])) {
        $values = [];
        $lines = (lanlistIsTestMode() && func_num_args() === 0) ? [] : (@file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: []);
        foreach ($lines as $line) {
            $line = trim($line);
            if ($line === '' || $line[0] === '#' || !str_contains($line, '=')) {
                continue;
            }
            [$key, $value] = explode('=', $line, 2);
            $key = trim(preg_replace('/^export\s+/', '', $key));
            $value = trim($value);
            if (strlen($value) >= 2 && ($value[0] === '"' || $value[0] === "'") && substr($value, -1) === $value[0]) {
                $value = substr($value, 1, -1);
            }
            $values[$key] = $value;
        }
        $cache[$path] = $values;
    }

    return $cache[$path];
}

/** A Turnstile key: config.php's constant if set, else config.env (TURNSTILE_*, or the TURNSTYLE_* spelling). */
function lanlistTurnstileSetting(string $suffix, ?array $env = null): string
{
    $constant = 'TURNSTILE_' . $suffix;
    if (defined($constant) && trim((string) constant($constant)) !== '') {
        return trim((string) constant($constant));
    }

    $env ??= lanlistServerConfigEnv();

    return trim((string) ($env[$constant] ?? $env['TURNSTYLE_' . $suffix] ?? ''));
}

function lanlistTurnstileSiteKey(): string
{
    return lanlistTurnstileSetting('SITE_KEY');
}

function lanlistTurnstileSecretKey(): string
{
    return lanlistTurnstileSetting('SECRET_KEY');
}

/** Turnstile runs only when both keys are set (they aren't on dev or in tests). */
function lanlistTurnstileEnabled(): bool
{
    return lanlistTurnstileSiteKey() !== '' && lanlistTurnstileSecretKey() !== '';
}

/** The honeypot field, and the Turnstile widget when it is enabled. */
function lanlistRegistrationGuardHtml(): string
{
    // Off-screen rather than display:none, which some bots skip. Screen readers are told to ignore it.
    $html = '<div class="form-extra-field" aria-hidden="true" style="position: absolute; left: -10000px; width: 1px; height: 1px; overflow: hidden;">'
        . '<label for="' . LANLIST_REGISTER_HONEYPOT_FIELD . '">Leave this empty</label>'
        . '<input type="text" id="' . LANLIST_REGISTER_HONEYPOT_FIELD . '" name="' . LANLIST_REGISTER_HONEYPOT_FIELD . '" value="" tabindex="-1" autocomplete="off" />'
        . '</div>';
    $html .= smartyFunctionCsrf();

    return $html . lanlistTurnstileWidgetHtml(LANLIST_TURNSTILE_ACTION);
}

/** The Turnstile widget for a form, or '' when Turnstile is not set up. */
function lanlistTurnstileWidgetHtml(string $action): string
{
    if (!lanlistTurnstileEnabled()) {
        return '';
    }

    return '<script src="https://challenges.cloudflare.com/turnstile/v0/api.js" async defer></script>'
        . '<div class="cf-turnstile" data-sitekey="' . htmlspecialchars(lanlistTurnstileSiteKey(), ENT_QUOTES, 'UTF-8') . '"'
        . ' data-action="' . htmlspecialchars($action, ENT_QUOTES, 'UTF-8') . '"></div>';
}

/**
 * Asks Cloudflare whether a Turnstile token is good.
 *
 * @param callable|null $post fn(string $url, array $fields): ?string, the response body or null if
 *                            the request failed (tests pass a fake)
 * @param string $action the widget's data-action, which Cloudflare reports back
 * @return string|null null when the token is good, else 'turnstile' or 'turnstile_unavailable'
 */
function lanlistTurnstileVerify(string $token, string $ip, ?callable $post = null, string $action = LANLIST_TURNSTILE_ACTION): ?string
{
    if ($token === '' || strlen($token) > 2048) {
        return 'turnstile';
    }

    $post ??= 'lanlistHttpPostForm';
    $body = $post(LANLIST_TURNSTILE_VERIFY_URL, [
        'secret' => lanlistTurnstileSecretKey(),
        'response' => $token,
        'remoteip' => $ip,
    ]);

    if (!is_string($body) || $body === '') {
        return 'turnstile_unavailable';
    }

    $result = json_decode($body, true);
    if (!is_array($result)) {
        return 'turnstile_unavailable';
    }

    if (($result['success'] ?? false) !== true) {
        $codes = (array) ($result['error-codes'] ?? []);
        // Our secret or Cloudflare is the problem, not the visitor.
        if (array_intersect($codes, ['missing-input-secret', 'invalid-input-secret', 'internal-error']) !== []) {
            return 'turnstile_unavailable';
        }

        return 'turnstile';
    }

    if (isset($result['action']) && $result['action'] !== $action) {
        return 'turnstile';
    }

    return null;
}

/** @param array<string, string> $fields */
function lanlistHttpPostForm(string $url, array $fields): ?string
{
    $context = stream_context_create([
        'http' => [
            'method' => 'POST',
            'header' => "Content-Type: application/x-www-form-urlencoded\r\n",
            'content' => http_build_query($fields),
            'timeout' => 10,
            'ignore_errors' => true,
        ],
    ]);

    $body = @file_get_contents($url, false, $context);

    return $body === false ? null : $body;
}

/** Called when the form is shown: starts the time trap. */
function lanlistRegistrationMarkFormShown(?int $now = null): void
{
    $_SESSION[LANLIST_REGISTER_SESSION_KEY] = $now ?? time();
}

/** @return string|null null when the timing looks human, else no_session, too_fast or form_expired */
function lanlistRegistrationTimingProblem(mixed $shownAt, int $now): ?string
{
    if (!is_int($shownAt)) {
        return 'no_session';
    }

    $age = $now - $shownAt;
    if ($age < LANLIST_REGISTER_MIN_SECONDS) {
        return 'too_fast';
    }

    if ($age > LANLIST_REGISTER_MAX_FORM_AGE_SECONDS) {
        return 'form_expired';
    }

    return null;
}

/** @return string|null null when under both limits, else rate_limited_ip or rate_limited_site */
function lanlistRegistrationRateLimitProblem(string $ip): ?string
{
    global $db;

    $stmt = $db->prepare(
        "SELECT COUNT(*) AS total, COALESCE(SUM(ip = :ip), 0) AS fromIp FROM registration_attempts"
        . " WHERE outcome = 'registered' AND created_at > NOW() - INTERVAL 1 HOUR"
    );
    $stmt->bindValue(':ip', $ip);
    $stmt->execute();
    $row = $stmt->fetchRow() ?: [];

    if ((int) ($row['fromIp'] ?? 0) >= LANLIST_REGISTER_PER_IP_PER_HOUR) {
        return 'rate_limited_ip';
    }

    if ((int) ($row['total'] ?? 0) >= LANLIST_REGISTER_SITE_WIDE_PER_HOUR) {
        return 'rate_limited_site';
    }

    return null;
}

function lanlistRecordRegistrationAttempt(string $ip, string $outcome, ?string $username): void
{
    global $db;

    $stmt = $db->prepare('INSERT INTO registration_attempts (ip, username, outcome, created_at) VALUES (:ip, :username, :outcome, NOW())');
    $stmt->bindValue(':ip', substr($ip, 0, 45));
    $stmt->bindValue(':username', $username === null ? null : mb_substr($username, 0, 64));
    $stmt->bindValue(':outcome', $outcome);
    $stmt->execute();
}

/** Records and logs a refused registration. The log is at debug level, so it raises no alerts. */
function lanlistRegistrationBlocked(string $reason, string $ip, ?string $username): void
{
    lanlistRecordRegistrationAttempt($ip, $reason, $username);
    Logger::messageDebug(
        'Registration blocked (' . $reason . ') from ' . $ip . ($username ? ' for username ' . $username : ''),
        'REGISTRATION_BLOCKED'
    );
}

function lanlistPruneRegistrationAttempts(): void
{
    global $db;

    $db->prepare('DELETE FROM registration_attempts WHERE created_at < NOW() - INTERVAL ' . LANLIST_REGISTER_ATTEMPT_KEEP_DAYS . ' DAY')->execute();
}

/** The domain part of an address, lower case, or '' when there isn't one. */
function lanlistEmailDomain(string $email): string
{
    $at = strrpos($email, '@');

    return $at === false ? '' : strtolower(rtrim(substr($email, $at + 1), '.'));
}

/** @return array<string, true> */
function lanlistDisposableEmailDomains(): array
{
    static $domains = null;

    if ($domains === null) {
        $lines = @file(dirname(__DIR__) . '/data/disposable_email_domains.txt', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        $domains = array_fill_keys(array_map('strtolower', $lines ?: []), true);
    }

    return $domains;
}

/**
 * Whether the address is at a throwaway-email domain, or a subdomain of one.
 *
 * @param array<string, true>|null $domains defaults to includes/data/disposable_email_domains.txt
 */
function lanlistEmailIsDisposable(string $email, ?array $domains = null): bool
{
    $domains ??= lanlistDisposableEmailDomains();
    $parts = explode('.', lanlistEmailDomain($email));

    while (count($parts) >= 2) {
        if (isset($domains[implode('.', $parts)])) {
            return true;
        }
        array_shift($parts);
    }

    return false;
}

/**
 * Whether the domain has an MX record, or an A/AAAA record (mail falls back to it).
 *
 * @param callable|null $dnsCheck fn(string $host, string $type): bool, defaults to checkdnsrr
 */
function lanlistEmailDomainAcceptsMail(string $domain, ?callable $dnsCheck = null): bool
{
    if ($domain === '') {
        return false;
    }

    $dnsCheck ??= 'checkdnsrr';
    $host = $domain . '.';

    return $dnsCheck($host, 'MX') || $dnsCheck($host, 'A') || $dnsCheck($host, 'AAAA');
}

/**
 * What's wrong with a new account's email, as a message for the form, or null if it is fine.
 *
 * @param callable|null $dnsCheck see lanlistEmailDomainAcceptsMail()
 */
function lanlistRegistrationEmailProblem(string $email, ?callable $dnsCheck = null): ?string
{
    if ($email === '' || strlen($email) > 128 || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
        return 'Please enter a valid email address.';
    }

    if (lanlistEmailIsDisposable($email)) {
        return 'Please use a permanent email address, not a temporary one.';
    }

    if (!lanlistEmailDomainAcceptsMail(lanlistEmailDomain($email), $dnsCheck)) {
        return 'That email address\'s domain can\'t receive email. Please check it.';
    }

    return null;
}
