<?php

/*
 * Countries: flags, event counts per country, and the GeoIP guess.
 * Loaded by misc.php.
 */

function getCountryFlagHtml(string $country): string
{
    switch ($country) {
        // https://symbl.cc/en/emoji/flags/country-flag/
        case 'United Kingdom':
            return '&#127468;&#127463;';
        case 'Sweden':
            return '&#127480;&#127466;';
        case 'Switzerland':
            return '&#127464;&#127469;';
        case 'Netherlands':
            return '&#127475;&#127473;';
        case 'Norway':
            return '&#127475;&#127476;';
        case 'Germany':
            return '&#127465;&#127466;';
        case 'Italy':
            return '&#127470;&#127481;';
        case 'Ireland':
            return '&#127470;&#127466;';
        case 'Iceland':
            return '&#127470;&#127480;';
        case 'Poland':
            return '&#127477;&#127473;';
        case 'United States':
            return '&#127482;&#127480;';
        case 'Canada':
            return '&#127464;&#127462;';
        case 'Denmark':
            return '&#127465;&#127472;';
        case 'Finland':
            return '&#127467;&#127470;';
        case 'France':
            return '&#127467;&#127479;';
        case 'Austria':
            return '&#127462;&#127481;';
        case 'Australia':
            return '&#127462;&#127482;';
        case 'Belgium':
            return '&#127463;&#127466;';
        case 'Spain':
            return '&#127466;&#127480;';
        case 'Turkey':
            return '&#127481;&#127479;';
        default:
            return '';
    }
}

function echoCountryFlagOrName(string $country, bool $linkFlag = false): void
{
    $flag = getCountryFlagHtml($country);
    if ($flag !== '') {
        if ($linkFlag) {
            echo '<a href = "';
            echo htmlspecialchars(url('events', ['mode' => 'country', 'country' => $country]));
            echo '" title = "Upcoming events in ';
            echo htmlspecialchars($country, ENT_QUOTES | ENT_HTML5, 'UTF-8');
            echo '">';
            echo $flag;
            echo '</a>';
            return;
        }

        echo $flag;
        return;
    }

    echo htmlspecialchars($country, ENT_QUOTES | ENT_HTML5, 'UTF-8');
}

function getCountriesWithUpcomingEventCounts(): array
{
    global $db;

    $sql = 'SELECT v.country, COUNT(e.id) AS eventCount
        FROM events e
        INNER JOIN venues v ON e.venue = v.id
        INNER JOIN organizers o ON e.organizer = o.id
        WHERE e.published = 1
            AND e.dateStart > NOW()
            AND v.country IS NOT NULL
            AND v.country != \'\'' . lanlistSqlPublicOrganizerVisible('o') . '
        GROUP BY v.country
        HAVING eventCount > 0
        ORDER BY v.country ASC';

    return $db->query($sql)->fetchAll();
}

/**
 * Countries with any published public events. eventCount is upcoming only.
 *
 * @return array<int, array{country: string, eventCount: int, totalEventCount: int}>
 */
function getCountriesWithPublishedEventCounts(): array
{
    global $db;

    $sql = 'SELECT v.country,
            SUM(CASE WHEN e.dateStart > NOW() THEN 1 ELSE 0 END) AS eventCount,
            COUNT(e.id) AS totalEventCount
        FROM events e
        INNER JOIN venues v ON e.venue = v.id
        INNER JOIN organizers o ON e.organizer = o.id
        WHERE e.published = 1
            AND v.country IS NOT NULL
            AND v.country != \'\'' . lanlistSqlPublicOrganizerVisible('o') . '
        GROUP BY v.country
        HAVING totalEventCount > 0
        ORDER BY v.country ASC';

    return $db->query($sql)->fetchAll();
}

/**
 * @return array{organizerCount: int, pastEventCount: int, upcomingEventCount: int}
 */
function fetchCountryEventStats(string $country): array
{
    global $db;

    $sql = 'SELECT
            COUNT(DISTINCT o.id) AS organizerCount,
            SUM(CASE WHEN e.dateStart <= NOW() THEN 1 ELSE 0 END) AS pastEventCount,
            SUM(CASE WHEN e.dateStart > NOW() THEN 1 ELSE 0 END) AS upcomingEventCount
        FROM events e
        INNER JOIN venues v ON e.venue = v.id
        INNER JOIN organizers o ON e.organizer = o.id
        WHERE e.published = 1
            AND v.country = :country' . lanlistSqlPublicOrganizerVisible('o');

    $stmt = $db->prepare($sql);
    $stmt->bindValue(':country', $country);
    $stmt->execute();
    $row = $stmt->fetch() ?: [];

    return [
        'organizerCount' => (int) ($row['organizerCount'] ?? 0),
        'pastEventCount' => (int) ($row['pastEventCount'] ?? 0),
        'upcomingEventCount' => (int) ($row['upcomingEventCount'] ?? 0),
    ];
}

function getGeoIpCountry(): string
{
    $default = 'United Kingdom';
    $ip = null;

    if (!empty($_SERVER['HTTP_X_FORWARDED_FOR'])) {
        $ip = trim(explode(',', (string) $_SERVER['HTTP_X_FORWARDED_FOR'])[0]);
    } elseif (!empty($_SERVER['REMOTE_ADDR'])) {
        $ip = (string) $_SERVER['REMOTE_ADDR'];
    }

    if ($ip !== null && $ip !== '' && function_exists('geoip_country_name_by_name')) {
        $resolved = geoip_country_name_by_name($ip);
        if (!empty($resolved)) {
            return (string) $resolved;
        }
    }

    return $default;
}

/**
 * GeoIP-estimated country when that country has upcoming events and a supported flag emoji.
 */
function getGeoIpCountryWithUpcomingEvents(): ?string
{
    $geoCountry = getGeoIpCountry();

    if (getCountryFlagHtml($geoCountry) === '') {
        return null;
    }

    foreach (getCountriesWithUpcomingEventCounts() as $row) {
        if ((string) ($row['country'] ?? '') === $geoCountry && (int) ($row['eventCount'] ?? 0) > 0) {
            return $geoCountry;
        }
    }

    return null;
}

/**
 * Country names as the site stores them (venues.country) => ISO 3166-1 alpha-2, for structured data.
 * Covers every country in use; a name not here (or "Unknown") has no code.
 */
const LANLIST_COUNTRY_ISO_CODES = [
    'Australia' => 'AU', 'Austria' => 'AT', 'Bangladesh' => 'BD', 'Belgium' => 'BE', 'Brazil' => 'BR',
    'Canada' => 'CA', 'Croatia' => 'HR', 'Czech Republic' => 'CZ', 'Czechia' => 'CZ', 'Denmark' => 'DK',
    'Estonia' => 'EE', 'Finland' => 'FI', 'France' => 'FR', 'Germany' => 'DE', 'Greece' => 'GR',
    'Hungary' => 'HU', 'Iceland' => 'IS', 'India' => 'IN', 'Ireland' => 'IE', 'Italy' => 'IT',
    'Latvia' => 'LV', 'Lithuania' => 'LT', 'Luxembourg' => 'LU', 'Malaysia' => 'MY', 'Netherlands' => 'NL',
    'New Zealand' => 'NZ', 'Norway' => 'NO', 'Pakistan' => 'PK', 'Poland' => 'PL', 'Portugal' => 'PT',
    'Qatar' => 'QA', 'Romania' => 'RO', 'Singapore' => 'SG', 'Slovakia' => 'SK', 'Slovenia' => 'SI',
    'South Africa' => 'ZA', 'Spain' => 'ES', 'Sweden' => 'SE', 'Switzerland' => 'CH', 'Turkey' => 'TR',
    'United Kingdom' => 'GB', 'United States' => 'US',
];

function lanlistCountryIsoCode(?string $country): ?string
{
    return LANLIST_COUNTRY_ISO_CODES[trim((string) $country)] ?? null;
}

/** The country (as venues store it) with published events whose URL slug is $slug, or null. */
function lanlistCountryFromSlug(string $slug): ?string
{
    foreach (getCountriesWithPublishedEventCounts() as $row) {
        $country = (string) $row['country'];
        if ($country !== 'Unknown' && \Lanlist\Routing\Urls::slug($country) === $slug) {
            return $country;
        }
    }

    return null;
}
