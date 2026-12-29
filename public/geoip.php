<?php

/**
 * The visitor's GeoIP country, as JSON, for pages that logged-out visitors get from a shared cache:
 * the map centres on it and the next-events box links to its events (resources/javascript/map.js).
 * Per visitor, so never cached.
 *
 * {"country": "United Kingdom", "eventsCountry": {"name": ..., "flag": ..., "url": ...} or null}
 */

require_once 'includes/common.php';

header('Content-Type: application/json; charset=UTF-8');
header('Cache-Control: private, no-store');

$eventsCountry = getGeoIpCountryWithUpcomingEvents();

echo json_encode([
    'country' => getGeoIpCountry(),
    'eventsCountry' => $eventsCountry === null ? null : [
        'name' => $eventsCountry,
        'flag' => html_entity_decode(getCountryFlagHtml($eventsCountry), ENT_QUOTES | ENT_HTML5, 'UTF-8'),
        'url' => url('events', ['mode' => 'country', 'country' => $eventsCountry]),
    ],
], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP);
