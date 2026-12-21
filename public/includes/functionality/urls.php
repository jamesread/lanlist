<?php

/**
 * Links to the main pages. Use these instead of writing viewEvent.php?id= etc. by hand:
 * they print friendly URLs (/events/778-some-lan) once requests go through router.php,
 * and the old URLs until then. See Lanlist\Routing\Urls and docs/routing.md.
 */

use Lanlist\Routing\Urls;

/**
 * Site-relative link to a page: url('event', ['id' => 1, 'title' => $title]), url('events', ['mode' => 'past']).
 * Not HTML-escaped: escape it when writing it into HTML.
 *
 * @param array<string, scalar|null> $params
 */
function url(string $name, array $params = []): string
{
    return Urls::to($name, $params);
}

/** Absolute link on SITE_BASE_URL, for emails, feeds and structured data. */
function urlAbsolute(string $name, array $params = []): string
{
    return Urls::absolute(SITE_BASE_URL, $name, $params);
}

/**
 * Smarty: {url to=event id=$event.id title=$event.title}, {url to=events mode=country country=$c},
 * {url to=organizer id=$o.id absolute=true}. Prints the link HTML-escaped, ready for an attribute.
 *
 * @param array<string, mixed> $params
 */
function smartyFunctionUrl(array $params): string
{
    $name = (string) ($params['to'] ?? '');
    $absolute = !empty($params['absolute']);
    unset($params['to'], $params['absolute']);

    $link = $absolute ? urlAbsolute($name, $params) : url($name, $params);

    return htmlspecialchars($link, ENT_QUOTES, 'UTF-8');
}

/**
 * On a friendly-URL request for a page whose canonical path is not the one requested (an old
 * *.php URL, or a stale slug), send a 301 to the canonical URL and stop. Only for successful
 * GET/HEAD page views; tracking params (utm_* etc.) are carried over.
 */
function lanlistRedirectToCanonical(string $canonicalUrl): void
{
    $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

    if (!Urls::friendly() || !in_array($method, ['GET', 'HEAD'], true) || http_response_code() !== 200 || headers_sent()) {
        return;
    }

    $requested = (string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH);
    $canonical = parse_url($canonicalUrl);
    $canonicalPath = $canonical['path'] ?? '/';

    if (rawurldecode($requested) === rawurldecode($canonicalPath)) {
        return;
    }

    parse_str($canonical['query'] ?? '', $query);
    foreach ($_GET as $key => $value) {
        if (isset(seoTrackingParams()[$key])) {
            $query[$key] = $value;
        }
    }

    $location = $canonicalPath . ($query === [] ? '' : '?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986));

    http_response_code(301);
    header('Location: ' . $location);
    exit;
}
