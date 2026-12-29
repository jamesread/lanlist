<?php

/**
 * Canonical URLs, meta defaults, structured data helpers.
 */

/** Query params that only track where a visit came from: never part of a canonical URL. */
function seoTrackingParams(): array
{
    return [
        'utm_source' => true,
        'utm_medium' => true,
        'utm_campaign' => true,
        'utm_term' => true,
        'utm_content' => true,
        'gclid' => true,
        'fbclid' => true,
        'msclkid' => true,
    ];
}

/**
 * The canonical URL of this page, unless the page set its own (CANONICAL_URL, e.g. with a slug).
 * With friendly URLs, a page that has one (see Lanlist\Routing\Urls) gets it here.
 */
function seoCurrentPageUrl(): string
{
    if (defined('CANONICAL_URL')) {
        return CANONICAL_URL;
    }

    $base = rtrim(SITE_BASE_URL, '/');
    $scriptName = isset($_SERVER['SCRIPT_NAME']) ? $_SERVER['SCRIPT_NAME'] : '/';

    if (\Lanlist\Routing\Urls::friendly()) {
        $params = array_diff_key($_GET, seoTrackingParams());
        $friendly = \Lanlist\Routing\Urls::fromLegacy($scriptName, $params);

        if ($friendly !== null) {
            return $base . $friendly;
        }
    }

    if (basename($scriptName) === 'eventsMap.php') {
        return $base . '/';
    }

    $query = '';

    if (!empty($_SERVER['QUERY_STRING'])) {
        $params = [];
        parse_str($_SERVER['QUERY_STRING'], $params);

        if (is_array($params) && $params !== []) {
            foreach (seoTrackingParams() as $key => $_) {
                unset($params[$key]);
            }

            if ($params !== []) {
                $query = '?' . http_build_query($params, '', '&', PHP_QUERY_RFC3986);
            }
        }
    }

    return $base . $scriptName . $query;
}

function seoDefaultMetaDescription(): string
{
    return 'A list of LAN Parties for the community.';
}

function seoTruncateMeta(string $text, int $maxLength = 160): string
{
    $text = trim(preg_replace('/\s+/', ' ', $text));

    if (strlen($text) <= $maxLength) {
        return $text;
    }

    return rtrim(mb_substr($text, 0, $maxLength - 3, 'UTF-8')) . '...';
}

function seoPlainDescriptionFromEvent(array $event, int $maxLength): string
{
    $fromBlurb = strip_tags(stripslashes($event['blurb'] ?? ''));
    $fromBlurb = trim(preg_replace('/\s+/', ' ', $fromBlurb));

    if ($fromBlurb !== '') {
        return seoTruncateMeta(html_entity_decode($fromBlurb, ENT_QUOTES | ENT_HTML5, 'UTF-8'), $maxLength);
    }

    return seoTruncateMeta(seoEventFactsDescription($event), $maxLength);
}

/**
 * The event's name as people know it: "Organizer — Event", or just the event title when it already
 * starts with the organizer's name ("The Basement LAN 2027", not "The Basement LAN — The Basement LAN 2027").
 */
function seoEventDisplayName(array $event, string $separator = ' — '): string
{
    $organizer = trim((string) ($event['organizerTitle'] ?? ''));
    $eventTitle = trim((string) ($event['eventTitle'] ?? ''));

    if ($eventTitle === '') {
        return $organizer !== '' ? $organizer : 'LAN party';
    }
    if ($organizer === '' || mb_stripos($eventTitle, $organizer, 0, 'UTF-8') === 0) {
        return $eventTitle;
    }

    return $organizer . $separator . $eventTitle;
}

/**
 * A description from what the site knows when there is no blurb: where, when, seats and age limit.
 * "The Basement LAN 2027: a LAN party at Westhoes, Netherlands. Fri 30th Apr 2027 – Sun 2nd May 2027. 120 seats."
 */
function seoEventFactsDescription(array $event): string
{
    $where = array_values(array_filter(array_map(
        static fn ($v): string => trim((string) $v),
        [$event['venueTitle'] ?? '', $event['venueLocality'] ?? '', ($event['country'] ?? '') === 'Unknown' ? '' : ($event['country'] ?? '')]
    ), static fn (string $v): bool => $v !== ''));

    $text = seoEventDisplayName($event) . ': a LAN party' . ($where === [] ? '' : ' at ' . implode(', ', array_unique($where))) . '.';

    $start = trim((string) ($event['dateStartHuman'] ?? ''));
    $finish = trim((string) ($event['dateFinishHuman'] ?? ''));
    if ($start !== '') {
        $text .= ' ' . ($finish !== '' && $finish !== $start ? $start . ' – ' . $finish : $start) . '.';
    }

    $seats = (int) ($event['numberOfSeats'] ?? 0);
    if ($seats > 0) {
        $text .= ' ' . $seats . ' seats.';
    }

    $age = trim((string) ($event['ageRestrictions'] ?? ''));
    if ($age !== '') {
        $text .= ' ' . rtrim($age, '.') . '.';
    }

    return $text;
}

function seoEventMetaDescription(array $event): string
{
    return seoPlainDescriptionFromEvent($event, 160);
}

function seoEventPageTitle(array $event): string
{
    return 'Event: ' . seoEventDisplayName($event, ' - ');
}

function buildWebSiteJsonLd(): array
{
    return seoJsonLdStripNulls([
        '@context' => 'https://schema.org',
        '@type' => 'WebSite',
        'name' => SITE_TITLE,
        'url' => rtrim(SITE_BASE_URL, '/') . '/',
        'description' => seoDefaultMetaDescription(),
    ]);
}

function seoCountryEventsListUrl(string $country): string
{
    return urlAbsolute('events', ['mode' => 'country', 'country' => trim($country)]);
}

function seoCountryEventsPageTitle(string $country): string
{
    $country = trim($country);

    return 'LAN parties ' . $country . ' — upcoming events';
}

/**
 * @param array{organizerCount?: int, pastEventCount?: int, upcomingEventCount?: int}|null $stats
 */
function seoCountryEventsMetaDescription(string $country, ?array $stats = null): string
{
    $country = trim($country);
    $text = 'Find LAN parties in ' . $country . '. Browse upcoming gaming LAN events';

    if (is_array($stats)) {
        $upcoming = (int) ($stats['upcomingEventCount'] ?? 0);
        $organizers = (int) ($stats['organizerCount'] ?? 0);

        if ($upcoming > 0) {
            $text = 'LAN parties in ' . $country . ': ' . $upcoming . ' upcoming gaming LAN event'
                . ($upcoming === 1 ? '' : 's');

            if ($organizers > 0) {
                $text .= ' from ' . $organizers . ' organizer' . ($organizers === 1 ? '' : 's');
            }
        }
    }

    return seoTruncateMeta($text . ' with venues, dates and seating on lanlist.', 160);
}

function seoCountryEventsIndexMetaDescription(): string
{
    return seoTruncateMeta(
        'Find LAN parties by country. Browse upcoming gaming LAN events worldwide with organizers, venues, dates and seating.',
        160
    );
}

/**
 * @param array<int, array<string, mixed>> $events
 * @param array{organizerCount?: int, pastEventCount?: int, upcomingEventCount?: int}|null $stats
 *
 * @return array<string, mixed>
 */
function buildCountryEventsListJsonLd(string $country, array $events, ?array $stats = null): array
{
    $country = trim($country);
    $pageUrl = seoCountryEventsListUrl($country);
    $description = seoCountryEventsMetaDescription($country, $stats);
    $upcoming = is_array($stats) ? (int) ($stats['upcomingEventCount'] ?? count($events)) : count($events);
    $base = rtrim(SITE_BASE_URL, '/');
    $items = [];
    $position = 1;

    foreach ($events as $event) {
        if ($position > 25) {
            break;
        }

        $nameParts = array_filter([
            (string) ($event['organizerTitle'] ?? ''),
            (string) ($event['title'] ?? ''),
        ]);
        $name = implode(' — ', $nameParts) ?: ((string) ($event['title'] ?? 'LAN party'));

        $items[] = seoJsonLdStripNulls([
            '@type' => 'ListItem',
            'position' => $position,
            'url' => urlAbsolute('event', ['id' => (int) ($event['id'] ?? 0), 'title' => $event['title'] ?? null]),
            'name' => $name,
        ]);
        $position++;
    }

    return seoJsonLdStripNulls([
        '@context' => 'https://schema.org',
        '@type' => 'CollectionPage',
        'name' => seoCountryEventsPageTitle($country),
        'description' => $description,
        'url' => $pageUrl,
        'inLanguage' => 'en',
        'isPartOf' => [
            '@type' => 'WebSite',
            'name' => SITE_TITLE,
            'url' => rtrim(SITE_BASE_URL, '/') . '/',
        ],
        'about' => [
            '@type' => 'Country',
            'name' => $country,
        ],
        'mainEntity' => seoJsonLdStripNulls([
            '@type' => 'ItemList',
            'name' => 'Upcoming LAN parties in ' . $country,
            'numberOfItems' => $upcoming > 0 ? $upcoming : count($items),
            'itemListElement' => $items,
        ]),
    ]);
}

function seoOrganizerMetaDescription(array $organizer): string
{
    $fromBlurb = strip_tags(stripslashes($organizer['blurb'] ?? ''));
    $fromBlurb = trim(preg_replace('/\s+/', ' ', $fromBlurb));

    if ($fromBlurb !== '') {
        return seoTruncateMeta(html_entity_decode($fromBlurb, ENT_QUOTES | ENT_HTML5, 'UTF-8'), 160);
    }

    $title = (string)($organizer['title'] ?? '');
    $fallback = $title !== ''
        ? 'LAN party organizer: ' . $title . '. Upcoming events and details on lanlist.'
        : 'LAN party organizer profile on lanlist.';

    return seoTruncateMeta($fallback, 160);
}

function seoVenueMetaDescription(array $venue): string
{
    $title = trim((string)($venue['title'] ?? ''));
    $country = trim((string)($venue['country'] ?? ''));

    $parts = ['LAN party venue'];

    if ($title !== '') {
        $parts[] = $title;
    }

    if ($country !== '') {
        $parts[] = $country;
    }

    return seoTruncateMeta(
        implode(' — ', $parts) . '. Find upcoming LAN events at this location on lanlist.',
        160
    );
}

function seoOrganizerOpenGraphAbsoluteImageUrl(?int $organizerId): ?string
{
    $organizerId = intval($organizerId);

    if ($organizerId < 1) {
        return null;
    }

    try {
        $organizer = fetchOrganizer($organizerId);
    } catch (Throwable) {
        return null;
    }

    if (empty((int) ($organizer['validBanner'] ?? 0))) {
        return null;
    }

    return rtrim(SITE_BASE_URL, '/') . '/' . getOrganizerLogoUrl($organizerId);
}

/**
 * Strip null subtree values for cleaner JSON-LD.
 *
 * @param array<string, mixed>|array<mixed>|mixed $node
 *
 * @return array<string, mixed>|array<mixed>|mixed
 */
function seoJsonLdStripNulls($node)
{
    if (!is_array($node)) {
        return $node;
    }

    foreach ($node as $k => $v) {
        if ($v === null) {
            unset($node[$k]);
        } elseif (is_array($v)) {
            $node[$k] = seoJsonLdStripNulls($v);

            if ($node[$k] === []) {
                unset($node[$k]);
            }
        }
    }

    return $node;
}

/**
 * @param array<mixed>|null $coords [ lat, lng ] or associative
 */
function buildEventJsonLdArray(array $event, ?array $coords = null): array
{
    $base = rtrim(SITE_BASE_URL, '/');
    $eventUrl = urlAbsolute('event', ['id' => (int)$event['id'], 'title' => $event['eventTitle'] ?? null]);

    $name = seoEventDisplayName($event);

    $description = seoPlainDescriptionFromEvent($event, 2800);

    $node = [
        '@context' => 'https://schema.org',
        '@type' => 'Event',
        'name' => $name,
        'url' => $eventUrl,
        'startDate' => seoEventDate((string) $event['dateStart'], $event),
        'endDate' => seoEventDate((string) $event['dateFinish'], $event),
        'eventStatus' => 'https://schema.org/EventScheduled',
        'eventAttendanceMode' => 'https://schema.org/OfflineEventAttendanceMode',
    ];

    if ($description !== '') {
        $node['description'] = $description;
    }

    $ogImage = seoOrganizerOpenGraphAbsoluteImageUrl(isset($event['organizerId']) ? (int)$event['organizerId'] : null);

    // Google wants an image for event results: the organizer's banner, or the site's social banner.
    $node['image'] = [$ogImage ?? seoSocialBannerUrl()];

    $offers = seoEventOffers($event, $eventUrl);
    if ($offers !== []) {
        $node['offers'] = count($offers) === 1 ? $offers[0] : $offers;
    }

    if (!empty($event['organizerTitle'])) {
        $org = [
            '@type' => 'Organization',
            'name' => (string)$event['organizerTitle'],
        ];

        // The organizer's own website. The event's website is often a ticket page, so it is not used here.
        $organizerWebsite = seoExternalUrl($event['organizerWebsiteUrl'] ?? null);
        if ($organizerWebsite !== null) {
            $org['url'] = $organizerWebsite;
        }

        if (!empty($event['organizerId'])) {
            $org['sameAs'] = urlAbsolute('organizer', ['id' => (int) $event['organizerId'], 'title' => $event['organizerTitle']]);
        }

        $node['organizer'] = $org;
    }

    if (!empty($event['venueTitle'])) {
        $place = [
            '@type' => 'Place',
            'name' => (string)$event['venueTitle'],
        ];

        if ($coords !== null) {
            $geo = seoGeoCoordinates(
                isset($coords['lat']) ? $coords['lat'] : ($coords[0] ?? null),
                isset($coords['lng']) ? $coords['lng'] : ($coords[1] ?? null)
            );
            if ($geo !== null) {
                $place['geo'] = $geo;
            }
        }

        $address = seoPostalAddress(
            $event['venueStreetAddress'] ?? null,
            $event['venueLocality'] ?? null,
            $event['venueRegion'] ?? null,
            $event['venuePostalCode'] ?? null,
            $event['country'] ?? null
        );
        if ($address !== null) {
            $place['address'] = $address;
        }

        $node['location'] = $place;
    }

    return seoJsonLdStripNulls($node);
}

function seoSocialBannerUrl(): string
{
    return rtrim(SITE_BASE_URL, '/') . '/resources/images/social-banner.jpg';
}

/** schema.org availability for the event's ticket status, or null when unknown. */
const LANLIST_TICKET_STATUS_AVAILABILITY = [
    'open' => 'https://schema.org/InStock',
    'sold_out' => 'https://schema.org/SoldOut',
    'not_released' => 'https://schema.org/PreOrder',
    'closed' => 'https://schema.org/Discontinued',
];

/**
 * schema.org Offers for an event: one per ticket type with a price in a real currency code, or one from
 * the ticket link and status when there are none. Empty when there is nothing to say.
 *
 * @return list<array<string, mixed>>
 */
function seoEventOffers(array $event, string $eventUrl): array
{
    $status = (string) ($event['ticketStatus'] ?? '');
    $ticketUrl = preg_replace('/\s+/', '', (string) ($event['ticketUrl'] ?? ''));
    $ticketUrl = $ticketUrl !== '' && filter_var($ticketUrl, FILTER_VALIDATE_URL) && preg_match('#^https?://#i', $ticketUrl) ? $ticketUrl : null;

    $common = array_filter([
        '@type' => 'Offer',
        'url' => $ticketUrl ?? $eventUrl,
        'availability' => LANLIST_TICKET_STATUS_AVAILABILITY[$status] ?? null,
    ]);
    if ($status === 'not_released' && !empty($event['ticketsNotReleasedUntil'])) {
        $common['validFrom'] = seoEventDate((string) $event['ticketsNotReleasedUntil'], ['venueTimezone' => $event['venueTimezone'] ?? null]);
    }

    $offers = [];
    foreach ((array) ($event['tickets'] ?? []) as $ticket) {
        $currency = strtoupper(trim((string) ($ticket['currency'] ?? '')));
        if (!isset($ticket['cost']) || !is_numeric($ticket['cost']) || !preg_match('/^[A-Z]{3}$/', $currency)) {
            continue;
        }
        $offers[] = $common + array_filter([
            'name' => trim((string) ($ticket['title'] ?? '')),
            'price' => number_format((float) $ticket['cost'], 2, '.', ''),
            'priceCurrency' => $currency,
        ], static fn (string $v): bool => $v !== '');
    }

    if ($offers === [] && ($ticketUrl !== null || isset($common['availability']))) {
        $offers[] = $common;
    }

    return $offers;
}

/**
 * An event date for schema.org: the date alone when the hours are not announced; otherwise ISO 8601
 * with the venue's UTC offset when its time zone is known (event dates are local to the venue), or
 * without an offset when it is not.
 *
 * @param array<string, mixed> $event a fetchEvent() row
 */
function seoEventDate(string $local, array $event): string
{
    if (($event['datePrecision'] ?? 'datetime') === 'date') {
        return substr($local, 0, 10);
    }

    $timezone = (string) ($event['venueTimezone'] ?? '');
    if ($timezone !== '') {
        try {
            return (new DateTimeImmutable($local, new DateTimeZone($timezone)))->format('c');
        } catch (Exception) {
            // An unknown zone: fall through to no offset.
        }
    }

    return date('Y-m-d\\TH:i:s', strtotime($local));
}

/** Size of resources/images/social-banner.jpg, for og:image:width and og:image:height. */
const LANLIST_SOCIAL_BANNER_SIZE = [1200, 630];

/**
 * An http(s) URL that organizers typed in, as a link we can publish, or null. A missing
 * scheme gets https://, as on the organizer page; anything else (javascript:, mailto:) is dropped.
 */
function seoExternalUrl(?string $url): ?string
{
    $url = preg_replace('/\s+/', '', (string) $url) ?? '';
    if ($url === '') {
        return null;
    }

    if (preg_match('#^[a-z][a-z0-9+.-]*:#i', $url) !== 1) {
        $url = 'https://' . ltrim($url, '/');
    }

    $scheme = strtolower((string) parse_url($url, PHP_URL_SCHEME));
    if (!in_array($scheme, ['http', 'https'], true) || filter_var($url, FILTER_VALIDATE_URL) === false) {
        return null;
    }

    return $url;
}

/** @return array<string, mixed>|null schema.org GeoCoordinates, or null without a usable position */
function seoGeoCoordinates(mixed $lat, mixed $lng): ?array
{
    if (!is_numeric($lat) || !is_numeric($lng)) {
        return null;
    }

    return ['@type' => 'GeoCoordinates', 'latitude' => (float) $lat, 'longitude' => (float) $lng];
}

/** @return array<string, string>|null schema.org PostalAddress, or null when every part is empty */
function seoPostalAddress(?string $street, ?string $locality, ?string $region, ?string $postalCode, ?string $country): ?array
{
    $address = array_filter([
        'streetAddress' => trim((string) $street),
        'addressLocality' => trim((string) $locality),
        'addressRegion' => trim((string) $region),
        'postalCode' => trim((string) $postalCode),
        'addressCountry' => (string) lanlistCountryIsoCode($country),
    ], static fn (string $v): bool => $v !== '');

    return $address === [] ? null : ['@type' => 'PostalAddress'] + $address;
}

/**
 * The organizer as a schema.org Organization: its own website as url, Steam and Discord as
 * sameAs, its banner as logo.
 *
 * @param array<string, mixed> $organizer a fetchOrganizer() row
 *
 * @return array<string, mixed>
 */
function buildOrganizerJsonLd(array $organizer): array
{
    $pageUrl = urlAbsolute('organizer', ['id' => (int) $organizer['id'], 'title' => $organizer['title'] ?? null]);
    $website = seoExternalUrl($organizer['websiteUrl'] ?? null);

    $node = [
        '@context' => 'https://schema.org',
        '@type' => 'Organization',
        '@id' => $pageUrl . '#organization',
        'name' => (string) $organizer['title'],
        'url' => $website ?? $pageUrl,
        'mainEntityOfPage' => $pageUrl,
        'logo' => seoOrganizerOpenGraphAbsoluteImageUrl((int) $organizer['id']),
    ];

    $description = seoTruncateMeta(trim(html_entity_decode(strip_tags((string) ($organizer['blurb'] ?? '')), ENT_QUOTES | ENT_HTML5, 'UTF-8')), 500);
    if ($description !== '') {
        $node['description'] = $description;
    }

    $sameAs = array_values(array_filter([
        seoExternalUrl($organizer['steamGroupUrl'] ?? null),
        seoExternalUrl($organizer['discordInviteUrl'] ?? null),
    ]));
    if ($sameAs !== []) {
        $node['sameAs'] = $sameAs;
    }

    return seoJsonLdStripNulls($node);
}

/**
 * The venue as a schema.org Place, with its address and position.
 *
 * @param array<string, mixed> $venue a fetchVenue() row
 *
 * @return array<string, mixed>
 */
function buildVenueJsonLd(array $venue): array
{
    $pageUrl = urlAbsolute('venue', ['id' => (int) $venue['id']]);

    $node = [
        '@context' => 'https://schema.org',
        '@type' => 'Place',
        '@id' => $pageUrl . '#place',
        'name' => (string) $venue['title'],
        'url' => $pageUrl,
        'address' => seoPostalAddress(
            $venue['streetAddress'] ?? null,
            $venue['locality'] ?? null,
            $venue['region'] ?? null,
            $venue['postalCode'] ?? null,
            $venue['country'] ?? null
        ),
        'geo' => seoGeoCoordinates($venue['lat'] ?? null, $venue['lng'] ?? null),
    ];

    return seoJsonLdStripNulls($node);
}

/**
 * A schema.org BreadcrumbList. The last crumb is the page itself.
 *
 * @param list<array{0: string, 1: string}> $crumbs [name, absolute URL] from the home page down
 *
 * @return array<string, mixed>
 */
function buildBreadcrumbJsonLd(array $crumbs): array
{
    $items = [];
    foreach (array_values($crumbs) as $i => [$name, $url]) {
        $items[] = ['@type' => 'ListItem', 'position' => $i + 1, 'name' => $name, 'item' => $url];
    }

    return ['@context' => 'https://schema.org', '@type' => 'BreadcrumbList', 'itemListElement' => $items];
}

/**
 * Breadcrumbs from the home page: lanlist › Events › {country} for a country we list events for.
 *
 * @return list<array{0: string, 1: string}>
 */
function seoCountryBreadcrumbs(?string $country): array
{
    $crumbs = [[SITE_TITLE, urlAbsolute('home')], ['Events', urlAbsolute('events')]];

    $country = trim((string) $country);
    if ($country !== '' && $country !== 'Unknown') {
        $crumbs[] = [$country, seoCountryEventsListUrl($country)];
    }

    return $crumbs;
}

/** JSON-LD for a <script type="application/ld+json">: one node, or a list of nodes. */
function seoJsonLdEncode(array $payload): string
{
    $flags = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_INVALID_UTF8_SUBSTITUTE;

    return (string) json_encode($payload, $flags);
}
