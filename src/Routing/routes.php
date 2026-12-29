<?php

declare(strict_types=1);

use FastRoute\RouteCollector;

/*
 * New routes. A handler is a callable taking (array $vars), ['legacy' => 'script.php'], which runs
 * that legacy page with the route's vars (except 'slug') added to $_GET, or ['api' => callable], an
 * API action run by Lanlist\Api\Kernel::handleRoute() (see Lanlist\Api\V1\Routes).
 *
 * Legacy *.php URLs need no entry: the router serves them from their files, and each page
 * listed here 301s its old URL to the friendly one (see lanlistRedirectToCanonical()).
 * Build links with url() / {url}, which know both forms (Lanlist\Routing\Urls).
 */
return static function (RouteCollector $r): void {
    $page = static function (string $path, string $script) use ($r): void {
        $r->addRoute(['GET', 'POST'], $path, ['legacy' => $script]);
    };

    $page('/events', 'eventsList.php');
    $page('/events/country/{countrySlug:[a-z0-9-]+}', 'eventsList.php');
    $page('/events/{id:[0-9]+}[-{slug:[A-Za-z0-9-]*}]', 'viewEvent.php');
    $page('/organizers', 'listOrganizers.php');
    $page('/organizers/{id:[0-9]+}[-{slug:[A-Za-z0-9-]*}]', 'viewOrganizer.php');
    $page('/venues', 'listVenues.php');
    $page('/venues/{id:[0-9]+}', 'viewVenue.php');
    $page('/users/{id:[0-9]+}', 'viewUser.php');
    $page('/login', 'login.php');
    $page('/verify-email', 'verifyEmail.php');
    $page('/two-factor', 'twoFactor.php');
    $page('/service-accounts', 'serviceAccounts.php');
    $page('/lpps-peers', 'syndicationPeers.php');
    $page('/moderation', 'siteChecks.php');
    $page('/moderation/random', 'moderation-rando.php');
    $page('/moderation/inbox', 'moderatorInbox.php');
    $page('/moderation/contacts', 'moderatorContacts.php');
    $page('/claim', 'claimListing.php');
    $page('/unsubscribe', 'unsubscribe.php');
    $page('/sitemap.xml', 'sitemap.xml.php');
    $page('/sitemap', 'sitemap.php');
    $page('/register', 'register.php');
    $page('/news', 'listNews.php');
    $page('/blog', 'viewBlog.php');
    $page('/contact', 'contact.php');
    $page('/privacy', 'privacy.php');
    $page('/cookies', 'cookies.php');
    $page('/link-us', 'linkus.php');
    $page('/licensing', 'licensing.php');
    $page('/lpps', 'lpps.php');
    $page('/jobs', 'jobAdverts.php');
    $page('/related-sites', 'usefulRelatedSites.php');

    \Lanlist\Api\V1\Routes::register($r);
};
