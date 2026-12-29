<?php

/*
 * Pages that logged-out visitors can get from a shared cache (Cloudflare).
 *
 * A logged-out GET of one of LANLIST_SESSIONLESS_SCRIPTS starts no PHP session: no lanlistUser cookie
 * is set, and header.php marks a 200 response Cache-Control: public. Anyone with a lanlistUser cookie
 * (logged in, or a guest who has been to a form) gets their session and an uncached page as before.
 * The Cloudflare cache rule bypasses the cache for that cookie.
 *
 * Something on such a page that needs the session after all (a CSRF token, for one) calls
 * lanlistEnsureSession(), which starts it and stops the page from being cached.
 */

/** Scripts whose logged-out GETs skip the session. Their output must be the same for every logged-out visitor. */
const LANLIST_SESSIONLESS_SCRIPTS = [
    'index.php', 'eventsMap.php', 'eventsList.php', 'viewEvent.php', 'viewOrganizer.php', 'viewVenue.php',
    'listOrganizers.php', 'listVenues.php', 'listNews.php', 'viewBlog.php', 'privacy.php', 'cookies.php',
    'linkus.php', 'licensing.php', 'lpps.php', 'jobAdverts.php', 'usefulRelatedSites.php', 'sitemap.php',
    'sitemap.xml.php', 'geoip.php',
];

/** Browsers keep a cacheable page 5 minutes, Cloudflare 10. */
const LANLIST_PUBLIC_PAGE_CACHE_CONTROL = 'public, max-age=300, s-maxage=600';

/** Set when this request runs without a session (see lanlistRequestCanSkipSession()). */
$GLOBALS['lanlistSessionless'] = false;

/** Set when the page turned out to need the session, or otherwise must not be cached. */
$GLOBALS['lanlistPageUncacheable'] = false;

/**
 * @param array<string, mixed> $server $_SERVER
 * @param array<string, mixed> $cookies $_COOKIE
 */
function lanlistRequestCanSkipSession(array $server, array $cookies, string $sessionName): bool
{
    if (PHP_SAPI === 'cli' || !in_array($server['REQUEST_METHOD'] ?? '', ['GET', 'HEAD'], true)) {
        return false;
    }

    if (isset($cookies[$sessionName])) {
        return false;
    }

    // Tests log in with a header instead of a cookie.
    if (($server['HTTP_X_LANLIST_TEST_USER'] ?? '') !== '') {
        return false;
    }

    return in_array(basename((string) ($server['SCRIPT_NAME'] ?? '')), LANLIST_SESSIONLESS_SCRIPTS, true);
}

/** Starts the session if this request skipped it, keeping anything already put in $_SESSION. */
function lanlistEnsureSession(): void
{
    $GLOBALS['lanlistPageUncacheable'] = true;

    if (!$GLOBALS['lanlistSessionless'] || session_status() === PHP_SESSION_ACTIVE) {
        return;
    }

    if (headers_sent($file, $line)) {
        // Too late to send the cookie: whatever needed the session will not work for this visitor.
        error_log('lanlist: a session was needed on a sessionless page after output started (' . $file . ':' . $line . '), ' . ($_SERVER['REQUEST_URI'] ?? ''));

        return;
    }

    $pending = is_array($_SESSION ?? null) ? $_SESSION : [];
    \libAllure\Session::start();
    $_SESSION = $pending + $_SESSION;
    $GLOBALS['lanlistSessionless'] = false;

    // The session sends its own no-store headers; drop the public one if it was already set.
    header_remove('Cache-Control');
    header('Cache-Control: no-store, no-cache, must-revalidate');
}

/** Cache-Control for a page: public for a logged-out visitor's 200 on a sessionless page, nothing otherwise. */
function lanlistSendPageCacheHeaders(): void
{
    if (headers_sent() || !lanlistPageIsPubliclyCacheable(http_response_code())) {
        return;
    }

    header('Cache-Control: ' . LANLIST_PUBLIC_PAGE_CACHE_CONTROL);
}

function lanlistPageIsPubliclyCacheable(int|bool $status): bool
{
    return $GLOBALS['lanlistSessionless']
        && !$GLOBALS['lanlistPageUncacheable']
        && !\libAllure\Session::isLoggedIn()
        && ($status === 200 || $status === false);
}
