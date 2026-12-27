<?php

/**
 * XML sitemap: the main pages, country lists, and the events, organizers and venues search engines should
 * index (functionality/seo_sitemap.php). Served at /sitemap.xml; the old .xml.php URL still works.
 */

require_once __DIR__ . '/includes/common.php';

header('Content-Type: application/xml; charset=UTF-8');

$base = rtrim(SITE_BASE_URL, '/');

$h = static function ($string) {
    return htmlspecialchars((string)$string, ENT_XML1 | ENT_COMPAT, 'UTF-8');
};

echo '<?xml version="1.0" encoding="UTF-8"?>' . "\n";
echo '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">' . "\n";

$sitemapSeen = [];

foreach (
    [
        '/',
        '/' . ltrim(url('map'), '/'),
        '/' . ltrim(url('events'), '/'),
        '/' . ltrim(url('organizers'), '/'),
        '/' . ltrim(url('venues'), '/'),
        '/listNews.php',
        '/viewBlog.php',
        '/linkus.php',
        '/contact.php',
        '/usefulRelatedSites.php',
        '/lpps.php',
        '/licensing.php',
        '/cookies.php',
        '/privacy.php',
        '/jobAdverts.php',
        '/sitemap.php',
    ] as $path
) {
    // With friendly URLs the map is the home page: list it once.
    if ($path === '/' && isset($sitemapSeen['/'])) {
        continue;
    }
    $sitemapSeen[$path] = true;

    echo '  <url><loc>' . $h($base . $path) . "</loc></url>\n";
}

echo lanlistSitemapUrl(urlAbsolute('events', ['mode' => 'country']));

foreach (getCountriesWithPublishedEventCounts() as $row) {
    $country = (string) $row['country'];
    if ($country === 'Unknown') {
        continue;
    }
    echo lanlistSitemapUrl(urlAbsolute('events', ['mode' => 'country', 'country' => $country]));
}

foreach (lanlistSitemapEvents() as $row) {
    echo lanlistSitemapUrl(urlAbsolute('event', ['id' => $row['id'], 'title' => $row['title']]), $row['modified']);
}

foreach (lanlistSitemapOrganizers() as $row) {
    echo lanlistSitemapUrl(urlAbsolute('organizer', ['id' => $row['id'], 'title' => $row['title']]), $row['modified']);
}

foreach (lanlistSitemapVenues() as $row) {
    echo lanlistSitemapUrl(urlAbsolute('venue', ['id' => $row['id']]), $row['modified']);
}

echo "</urlset>\n";
