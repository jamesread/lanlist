<?php

declare(strict_types=1);

namespace Lanlist\Routing;

/**
 * Builds links to the site's main pages, as friendly URLs (/events/778-some-lan) or, until
 * every request goes through public/router.php, as the old *.php URLs (viewEvent.php?id=778).
 *
 * Friendly URLs are used when the request came through the router (router.php defines
 * LANLIST_ROUTED), or on the command line when config.php defines FRIENDLY_URLS as true.
 * A page run directly by nginx keeps printing the old URLs, because only the router can serve
 * the new ones: switching nginx to the router switches the links over with it.
 */
final class Urls
{
    /**
     * name => [friendly path, legacy script, path params]. The legacy URL passes path params
     * as query params of the same name; every other param is a query param in both forms.
     */
    private const PAGES = [
        'home' => ['/', 'index.php', []],
        'map' => ['/', 'eventsMap.php', []],
        'events' => ['/events', 'eventsList.php', []],
        'event' => ['/events/{id}', 'viewEvent.php', ['id']],
        'organizers' => ['/organizers', 'listOrganizers.php', []],
        'organizer' => ['/organizers/{id}', 'viewOrganizer.php', ['id']],
        'venues' => ['/venues', 'listVenues.php', []],
        'venue' => ['/venues/{id}', 'viewVenue.php', ['id']],
        'user' => ['/users/{id}', 'viewUser.php', ['id']],
        'login' => ['/login', 'login.php', []],
        'verifyEmail' => ['/verify-email', 'verifyEmail.php', []],
        'twoFactor' => ['/two-factor', 'twoFactor.php', []],
        'serviceAccounts' => ['/service-accounts', 'serviceAccounts.php', []],
        'syndicationPeers' => ['/lpps-peers', 'syndicationPeers.php', []],
        'claimListing' => ['/claim', 'claimListing.php', []],
        'unsubscribe' => ['/unsubscribe', 'unsubscribe.php', []],
        'moderation.contacts' => ['/moderation/contacts', 'moderatorContacts.php', []],
        'moderation' => ['/moderation', 'siteChecks.php', []],
        'moderation.random' => ['/moderation/random', 'moderation-rando.php', []],
        'moderation.inbox' => ['/moderation/inbox', 'moderatorInbox.php', []],
        'register' => ['/register', 'register.php', []],
        'news' => ['/news', 'listNews.php', []],
        'blog' => ['/blog', 'viewBlog.php', []],
        'contact' => ['/contact', 'contact.php', []],
        'privacy' => ['/privacy', 'privacy.php', []],
        'cookies' => ['/cookies', 'cookies.php', []],
        'linkUs' => ['/link-us', 'linkus.php', []],
        'licensing' => ['/licensing', 'licensing.php', []],
        'lpps' => ['/lpps', 'lpps.php', []],
        'jobs' => ['/jobs', 'jobAdverts.php', []],
        'relatedSites' => ['/related-sites', 'usefulRelatedSites.php', []],
        'sitemap' => ['/sitemap', 'sitemap.php', []],
    ];

    /**
     * API endpoints (Lanlist\Api\V1\Routes): name => [friendly path, legacy script, path params,
     * fixed legacy query params]. The legacy form is the shim that serves the same action.
     */
    private const API = [
        'api.event.publish' => ['/api/v1/events/{id}/publish', 'misc.php', ['id'], ['action' => 'toggleEvent']],
        'api.event.publish.json' => ['/api/v1/events/{id}/publish', 'json/setEventPublished.php', ['id'], []],
        'api.event.clone' => ['/api/v1/events/{id}/clone', 'misc.php', ['id'], ['action' => 'cloneEvent']],
        'api.event.delete' => ['/api/v1/events/{id}', 'misc.php', ['id'], ['action' => 'deleteEvent']],
        'api.event.ticketsNotReleased' => ['/api/v1/events/{id}/tickets-not-released', 'misc.php', ['id'], ['action' => 'markTicketsNotReleased']],
        'api.event.ticketsNotReleased.json' => ['/api/v1/events/{id}/tickets-not-released', 'json/markTicketsNotReleased.php', ['id'], []],
        'api.organizer.delete' => ['/api/v1/organizers/{id}', 'misc.php', ['id'], ['action' => 'deleteOrganizer']],
        'api.organizer.lastChecked' => ['/api/v1/organizers/{id}/last-checked', 'misc.php', ['id'], ['action' => 'updateOrganizerLastChecked']],
        'api.organizer.stale' => ['/api/v1/organizers/{id}/stale', 'misc.php', ['id'], ['action' => 'markOrganizerStale']],
        'api.organizer.inactive' => ['/api/v1/organizers/{id}/inactive', 'misc.php', ['id'], ['action' => 'markOrganizerInactive']],
        'api.organizer.active' => ['/api/v1/organizers/{id}/active', 'misc.php', ['id'], ['action' => 'markOrganizerActive']],
        'api.organizer.banner' => ['/api/v1/organizers/{id}/banner', 'misc.php', ['id'], ['action' => 'uploadOrganizerBanner']],
        'api.organizer.faviconFetch' => ['/api/v1/organizers/{id}/favicon-fetch', 'misc.php', ['id'], ['action' => 'enqueueOrganizerFaviconFetch']],
        'api.asyncJob.abandon' => ['/api/v1/async-jobs/{id}/abandon', 'misc.php', ['id'], ['action' => 'abandonAsyncJob']],
        'api.emailOutbox.retry' => ['/api/v1/email-outbox/{id}/retry', 'misc.php', ['id'], ['action' => 'retryEmailOutbox']],
        'api.inlineEdit' => ['/api/v1/inline-edit', 'json/inlineEdit.php', [], []],
        'api.events' => ['/api/v1/events.{format}', 'api.php', ['format'], ['function' => 'events']],
        'api.logs' => ['/api/v1/logs.{format}', 'api.php', ['format'], ['function' => 'logs']],
    ];

    /** Pages whose friendly URL ends in -{slug}, made from the 'title' param. */
    private const SLUGGED = ['event' => true, 'organizer' => true];

    private static ?bool $forced = null;

    public static function friendly(): bool
    {
        if (self::$forced !== null) {
            return self::$forced;
        }

        if (defined('LANLIST_ROUTED')) {
            return true;
        }

        return PHP_SAPI === 'cli' && defined('FRIENDLY_URLS') && constant('FRIENDLY_URLS') === true;
    }

    /**
     * Whether a page at $requestUri needs <base href="/">: true for a nested friendly URL such as
     * /events/778-x, where the pages' relative links (formHandler.php?..., resources/...) would
     * otherwise resolve under /events/. Not on other pages, where it would only break #anchors.
     */
    public static function needsBaseHref(string $requestUri): bool
    {
        $path = (string) parse_url($requestUri, PHP_URL_PATH);

        return self::friendly() && substr_count(rtrim($path, '/'), '/') > 1;
    }

    /** For tests: pin the mode (null to go back to detecting it). */
    public static function force(?bool $friendly): void
    {
        self::$forced = $friendly;
    }

    /**
     * A site-relative link to page $name. Friendly links start with '/'; legacy links are written
     * the way the templates always wrote them (viewEvent.php?id=1), relative to the site root.
     *
     * @param array<string, scalar|null> $params 'id' etc.; 'title' (event and organizer) for the slug;
     *                                           anything else becomes the query string
     */
    public static function to(string $name, array $params = [], ?bool $friendly = null): string
    {
        if (isset(self::PAGES[$name])) {
            [$path, $script, $pathParams] = self::PAGES[$name];
            $fixed = [];
        } elseif (isset(self::API[$name])) {
            [$path, $script, $pathParams, $fixed] = self::API[$name];
        } else {
            throw new \InvalidArgumentException('Unknown page for url(): ' . $name);
        }

        $friendly ??= self::friendly();

        $title = $params['title'] ?? null;
        unset($params['title']);
        $params = array_filter($params, static fn ($v): bool => $v !== null && $v !== '');

        if (!$friendly) {
            return $script . self::query($fixed + $params);
        }

        // A country's events list: /events/country/united-kingdom (the router's eventsList.php?countrySlug=).
        if ($name === 'events' && ($params['mode'] ?? null) === 'country' && isset($params['country'])) {
            $countrySlug = self::slug((string) $params['country']);
            unset($params['mode'], $params['country']);
            if ($countrySlug !== '') {
                return '/events/country/' . $countrySlug . self::query($params);
            }
        }

        foreach ($pathParams as $p) {
            $path = str_replace('{' . $p . '}', rawurlencode((string) ($params[$p] ?? '')), $path);
            unset($params[$p]);
        }

        if (isset(self::SLUGGED[$name]) && $title !== null) {
            $slug = self::slug((string) $title);
            if ($slug !== '') {
                $path .= '-' . $slug;
            }
        }

        return $path . self::query($params);
    }

    /** to(), as an absolute URL on $base (e.g. SITE_BASE_URL), for emails, feeds and canonical tags. */
    public static function absolute(string $base, string $name, array $params = [], ?bool $friendly = null): string
    {
        return rtrim($base, '/') . '/' . ltrim(self::to($name, $params, $friendly), '/');
    }

    /**
     * The friendly path and query for a legacy script and its query params, or null if the
     * script has no friendly URL. Used for canonical URLs and to 301 the old URLs.
     *
     * @param array<string, mixed> $params
     */
    public static function fromLegacy(string $script, array $params): ?string
    {
        $script = ltrim($script, '/');

        foreach (self::PAGES as $name => [, $legacyScript, $pathParams]) {
            if ($legacyScript !== $script) {
                continue;
            }

            foreach ($pathParams as $p) {
                // Only a positive integer id has a friendly URL: anything else is the page's own 404.
                if (!isset($params[$p]) || !is_string($params[$p]) || !preg_match('/^[1-9][0-9]*$/', $params[$p])) {
                    return null;
                }
            }

            return self::to($name, array_filter($params, 'is_scalar'), true);
        }

        return null;
    }

    /** "Some LAN Party 2026!" => "some-lan-party-2026" (ASCII, at most 60 characters, cut at a word). */
    public static function slug(string $title): string
    {
        $s = html_entity_decode(strip_tags($title), ENT_QUOTES | ENT_HTML5, 'UTF-8');

        $ascii = function_exists('transliterator_transliterate')
            ? transliterator_transliterate('Any-Latin; Latin-ASCII; Lower()', $s)
            : false;
        $s = $ascii === false ? strtolower($s) : $ascii;

        $s = trim((string) preg_replace('/[^a-z0-9]+/', '-', $s), '-');

        if (strlen($s) > 60) {
            $cut = substr($s, 0, 61);
            $dash = strrpos($cut, '-');
            $s = rtrim($dash !== false && $dash > 20 ? substr($cut, 0, $dash) : substr($s, 0, 60), '-');
        }

        return $s;
    }

    /** @param array<string, scalar> $params */
    private static function query(array $params): string
    {
        return $params === [] ? '' : '?' . http_build_query($params, '', '&', PHP_QUERY_RFC3986);
    }
}
