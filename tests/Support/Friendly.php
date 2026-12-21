<?php

declare(strict_types=1);

namespace Lanlist\Tests\Support;

use Lanlist\Routing\Urls;

/** What a legacy URL becomes with friendly URLs on: for checks made through the router. */
final class Friendly
{
    private const TRACKING = ['utm_source', 'utm_medium', 'utm_campaign', 'utm_term', 'utm_content', 'gclid', 'fbclid', 'msclkid'];

    /**
     * A regex the 301 Location for $legacyPath must match, or null if it has no friendly URL.
     * Event and organizer URLs end in a slug from the DB title, so any slug is allowed there;
     * tracking params must be carried over.
     */
    public static function expectedLocation(string $legacyPath): ?string
    {
        $url = parse_url($legacyPath);
        parse_str($url['query'] ?? '', $params);
        $script = ltrim($url['path'] ?? '/', '/');
        $tracking = array_intersect_key($params, array_flip(self::TRACKING));
        $friendly = Urls::fromLegacy($script === '' ? 'index.php' : $script, array_diff_key($params, $tracking));

        if ($friendly === null || $friendly === ($url['path'] ?? '/')) {
            return null;
        }

        [$path, $query] = array_pad(explode('?', $friendly, 2), 2, '');
        parse_str($query, $q);
        $q += $tracking;
        $query = $q === [] ? '' : '\?' . preg_quote(http_build_query($q, '', '&', PHP_QUERY_RFC3986), '#');
        $slug = preg_match('#^/(events|organizers)/\d+$#', $path) ? '(-[a-z0-9-]+)?' : '';

        return '#^' . preg_quote($path, '#') . $slug . $query . '$#';
    }

    /** 'login.php?x=1' (a target written the old way) => '/login?x=1'; unchanged if it has no friendly URL. */
    public static function legacyToFriendly(string $target): string
    {
        $url = parse_url($target);
        parse_str($url['query'] ?? '', $params);

        return Urls::fromLegacy($url['path'] ?? '', $params) ?? $target;
    }

    /** An absolute legacy canonical URL, as it is with friendly URLs. */
    public static function canonical(string $legacy): string
    {
        $url = parse_url($legacy);
        $origin = $url['scheme'] . '://' . $url['host'];
        $path = ($url['path'] ?? '/') . (isset($url['query']) ? '?' . $url['query'] : '');

        return $origin . (($path === '/' ? '/' : null) ?? self::legacyToFriendly(ltrim($path, '/')));
    }

    public static function withoutTracking(string $location): string
    {
        $url = parse_url($location);
        parse_str($url['query'] ?? '', $params);
        $params = array_diff_key($params, array_flip(self::TRACKING));

        return ($url['path'] ?? '/') . ($params === [] ? '' : '?' . http_build_query($params, '', '&', PHP_QUERY_RFC3986));
    }
}
