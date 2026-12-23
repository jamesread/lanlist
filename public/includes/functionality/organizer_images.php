<?php

/*
 * Organizers' logo and favicon files and their URLs.
 * Loaded for every page by misc.php.
 */

function lanlistOrganizerFaviconPath(int $organizerId): string
{
    return 'resources/images/organizer-favicons/' . $organizerId . '.png';
}

/**
 * Whether a collected favicon PNG exists (and is non-empty) for the organizer. A missing file means
 * the favicon job has not run yet or the fetch failed. Cached per request.
 */
function lanlistOrganizerHasFavicon($organizerId): bool
{
    static $cache = [];

    $organizerId = (int) $organizerId;
    if ($organizerId <= 0) {
        return false;
    }

    if (!array_key_exists($organizerId, $cache)) {
        $fsPath = dirname(__DIR__, 2) . '/' . lanlistOrganizerFaviconPath($organizerId);
        $cache[$organizerId] = is_file($fsPath) && filesize($fsPath) > 0;
    }

    return $cache[$organizerId];
}

/**
 * URL of the organizer's favicon, or a generic LAN party icon when the favicon is missing (failed fetch).
 */
function lanlistOrganizerFaviconUrl($organizerId): string
{
    if (lanlistOrganizerHasFavicon($organizerId)) {
        return lanlistOrganizerFaviconPath((int) $organizerId);
    }

    return 'resources/images/icons/lanparty.png';
}

/**
 * Whether the organizer's banner/logo JPG exists (and is non-empty) on disk. Cached per request.
 */
function lanlistOrganizerHasLogo($organizerId): bool
{
    static $cache = [];

    $organizerId = (int) $organizerId;
    if ($organizerId <= 0) {
        return false;
    }

    if (!array_key_exists($organizerId, $cache)) {
        $fsPath = dirname(__DIR__, 2) . '/' . getOrganizerLogoUrl($organizerId);
        $cache[$organizerId] = is_file($fsPath) && filesize($fsPath) > 0;
    }

    return $cache[$organizerId];
}

function getOrganizerLogoUrl($organizerId)
{
    $organizerId = intval($organizerId);
    $baseUrl = 'resources/images/organizer-logos/';

    return $baseUrl . $organizerId . '.jpg';
}
