<?php

declare(strict_types=1);

namespace Lanlist\Tests\Http;

use Lanlist\Routing\Urls;
use Lanlist\Tests\Support\AppTestCase;
use Lanlist\Tests\Support\Db;
use Lanlist\Tests\Support\TestServer;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Friendly URLs (Stage 2). Most need the front controller; the last tests check that pages run
 * directly (as nginx does until it sends requests to router.php) keep printing the old links.
 */
final class FriendlyUrlsTest extends AppTestCase
{
    private const EVENT = 778;
    private const ORGANIZER = 328;
    private const VENUE = 277;

    private function requireRouter(): void
    {
        if (!TestServer::usesRouter()) {
            $this->markTestSkipped('Runs only with the front controller (make test-router).');
        }
    }

    private static function eventPath(): string
    {
        return '/events/' . self::EVENT . '-' . Urls::slug(Db::value('SELECT title FROM events WHERE id = ' . self::EVENT));
    }

    private static function organizerPath(): string
    {
        return '/organizers/' . self::ORGANIZER . '-' . Urls::slug(Db::value('SELECT title FROM organizers WHERE id = ' . self::ORGANIZER));
    }

    private function assertCanonical(string $url, string $body): void
    {
        $this->assertMatchesRegularExpression('#<link rel\s*=\s*"canonical"\s+href\s*=\s*"' . preg_quote(htmlspecialchars($url, ENT_QUOTES), '#') . '"#', $body, 'canonical');
    }

    /** @return iterable<string, array{string, ?string, string}> path (null: computed), user, title */
    public static function pages(): iterable
    {
        yield 'home' => ['/', null, 'LAN Party map'];
        yield 'events' => ['/events', null, 'Events in a list'];
        yield 'past events' => ['/events?mode=past', null, 'Events in a list'];
        yield 'events in a country' => ['/events/country/united-kingdom', null, 'LAN parties United Kingdom'];
        yield 'privacy policy' => ['/privacy', null, 'Privacy policy'];
        yield 'link us' => ['/link-us', null, 'Link to us'];
        yield 'event' => ['event', null, 'Event: '];
        yield 'organizers' => ['/organizers', null, 'Organizers of LAN Parties'];
        yield 'organizer' => ['organizer', null, 'Organizer: '];
        yield 'venues' => ['/venues', null, 'List of venues'];
        yield 'venue' => ['/venues/' . self::VENUE, null, 'Venue: '];
        yield 'user' => ['/users/' . self::USER_ID, self::MODERATOR, 'User: pleb'];
    }

    #[DataProvider('pages')]
    public function testFriendlyUrlServesThePage(string $path, ?string $user, string $title): void
    {
        $this->requireRouter();
        $path = match ($path) {
            'event' => self::eventPath(),
            'organizer' => self::organizerPath(),
            default => $path,
        };

        $r = $this->get($path, $user);

        $this->assertSame(200, $r->status, $path);
        $this->assertMatchesRegularExpression('#<title>[^<]*' . preg_quote(htmlspecialchars($title, ENT_NOQUOTES), '#') . '#', $r->body);
        $this->assertCanonical('https://lanlist.info' . $path, $r->body);
        $this->assertStringContainsString('data-friendly-urls = "1"', $r->body);

        // Nested paths need <base> so the pages' relative links resolve from the site root; elsewhere it would break #anchors.
        if (substr_count(parse_url($path, PHP_URL_PATH), '/') > 1) {
            $this->assertStringContainsString('<base href = "/" />', $r->body, 'relative links resolve from the site root');
        } else {
            $this->assertStringNotContainsString('<base', $r->body);
        }
    }

    public function testLoginPage(): void
    {
        $this->requireRouter();
        $r = $this->get('/login?formLogin-username=pleb');

        $this->assertSame(200, $r->status);
        $this->assertStringContainsString('value = "pleb"', $r->body);
        $this->assertStringNotContainsString('<base', $r->body);
    }

    /** @return iterable<string, array{string, string}> */
    public static function staleUrls(): iterable
    {
        yield 'no slug' => ['/events/' . self::EVENT, 'event'];
        yield 'empty slug' => ['/events/' . self::EVENT . '-', 'event'];
        yield 'wrong slug' => ['/events/' . self::EVENT . '-not-the-title', 'event'];
        yield 'organizer, wrong slug' => ['/organizers/' . self::ORGANIZER . '-old-name', 'organizer'];
    }

    #[DataProvider('staleUrls')]
    public function testStaleSlugRedirectsToTheCanonicalOne(string $path, string $which): void
    {
        $this->requireRouter();
        $expected = $which === 'event' ? self::eventPath() : self::organizerPath();

        $r = $this->get($path);

        $this->assertSame(301, $r->status);
        $this->assertSame($expected, $r->header('location'));
    }

    public function testRedirectKeepsTrackingParamsButCanonicalDropsThem(): void
    {
        $this->requireRouter();

        $r = $this->get('/viewEvent.php?id=' . self::EVENT . '&utm_source=newsletter&utm_campaign=x');
        $this->assertSame(301, $r->status);
        $this->assertSame(self::eventPath() . '?utm_source=newsletter&utm_campaign=x', $r->header('location'));

        $r = $this->get((string) $r->header('location'));
        $this->assertSame(200, $r->status, 'no redirect loop');
        $this->assertCanonical('https://lanlist.info' . self::eventPath(), $r->body);
    }

    public function testHeadRedirectsToo(): void
    {
        $this->requireRouter();
        $r = \Lanlist\Tests\Support\Http::request('HEAD', '/listOrganizers.php');

        $this->assertSame(301, $r->status);
        $this->assertSame('/organizers', $r->header('location'));
    }

    public function testPostToAnOldUrlIsNotRedirected(): void
    {
        $this->requireRouter();
        // viewEvent ignores the body; a 301 would turn the POST into a GET in most clients.
        $r = $this->post('/viewEvent.php?id=' . self::EVENT, ['x' => '1']);

        $this->assertSame(200, $r->status);
        $this->assertNull($r->header('location'));
    }

    public function testNotFoundPagesAreNotRedirected(): void
    {
        $this->requireRouter();

        $r = $this->get('/events/' . self::MISSING_ID . '-whatever');
        $this->assertSame(404, $r->status);
        $this->assertStringContainsString('Event not found', $r->body);

        $r = $this->get('/viewEvent.php?id=' . self::MISSING_ID);
        $this->assertSame(404, $r->status);
        $this->assertNull($r->header('location'));

        // Unpublished organizer's event: 404 for a guest at either URL, never a redirect that leaks the title.
        $r = $this->get('/events/' . self::EVENT_PUBLISHED);
        $this->assertSame(404, $r->status);
        $this->assertNull($r->header('location'));
    }

    public function testPagesWithNoFriendlyUrlAreServedAsBefore(): void
    {
        $this->requireRouter();
        $r = $this->get('/viewPermissions.php');

        $this->assertSame(200, $r->status);
        $this->assertStringNotContainsString('<base', $r->body, '#anchors keep working');
        $this->assertCanonical('https://lanlist.info/viewPermissions.php', $r->body);
    }

    public function testPagesLinkToFriendlyUrls(): void
    {
        $this->requireRouter();
        $r = $this->get('/events?mode=past');

        $this->assertMatchesRegularExpression('#href = "/events/\d+-[a-z0-9-]+"#', $r->body, 'event links');
        $this->assertMatchesRegularExpression('#href = "/organizers/\d+-[a-z0-9-]+"#', $r->body, 'organizer links');
        $this->assertStringNotContainsString('viewEvent.php?id=', $r->body);
        $this->assertStringNotContainsString('viewOrganizer.php?id=', $r->body);
        $this->assertStringContainsString('href = "/events"', $r->body, 'menu');

        $r = $this->get(self::eventPath());
        $this->assertMatchesRegularExpression('#href = "/venues/\d+"#', $r->body);
        $this->assertMatchesRegularExpression('#href = "/events/country/[a-z0-9-]+"#', $r->body, 'country link');
        $this->assertStringContainsString('href = "/privacy"', $r->body, 'footer links');
        $this->assertStringContainsString('"url":"https://lanlist.info' . self::eventPath() . '"', $r->body, 'JSON-LD');
    }

    public function testRedirectTargetsAreFriendly(): void
    {
        $this->requireRouter();
        $r = $this->get('/users/' . self::USER_ID);

        $this->assertSame('/login', $r->metaRefreshUrl());
        $this->assertStringContainsString('<base href = "/" />', $r->body, 'the redirect page sits at a nested URL too');
    }

    public function testTheSitemapListsOnlyWhatShouldBeIndexed(): void
    {
        $this->requireRouter();

        $r = $this->get('/sitemap.xml');
        $this->assertSame(200, $r->status);
        $xml = simplexml_load_string($r->body);
        $this->assertNotFalse($xml, 'well-formed XML');

        $eventIds = [];
        $withLastmod = 0;
        foreach ($xml->url as $url) {
            if (preg_match('#/events/(\d+)#', (string) $url->loc, $m)) {
                $eventIds[] = (int) $m[1];
            }
            if (isset($url->lastmod)) {
                $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/', (string) $url->lastmod);
                $withLastmod++;
            }
        }
        $this->assertNotEmpty($eventIds);
        $this->assertGreaterThan(count($eventIds), $withLastmod, 'events, organizers and venues say when they changed');
        $this->assertSame(
            0,
            (int) Db::value('SELECT COUNT(*) FROM events WHERE dateFinish < UTC_TIMESTAMP() - INTERVAL 12 MONTH AND id IN (' . implode(',', $eventIds) . ')'),
            'events that ended over a year ago are left out'
        );
        $this->assertStringContainsString('Sitemap: https://lanlist.info/sitemap.xml', $this->get('/robots.txt')->body);
    }

    public function testFeedsUseFriendlyLinks(): void
    {
        $this->requireRouter();

        $sitemap = $this->get('/sitemap.xml.php')->body;
        $this->assertStringContainsString('<loc>https://lanlist.info' . self::eventPath() . '</loc>', $sitemap);
        $this->assertStringContainsString('<loc>https://lanlist.info/events</loc>', $sitemap);
        $this->assertStringNotContainsString('.php?id=', $sitemap);

        $ical = $this->get('/api.php?function=events&format=ical&includePast=1')->body;
        $this->assertMatchesRegularExpression('#\r\nURL: https://lanlist\.info/events/\d+(-[a-z0-9-]+)?\r\n#', $ical);
    }

    public function testDirectPagesKeepTheOldLinks(): void
    {
        if (TestServer::usesRouter()) {
            $this->markTestSkipped('Checks pages run directly (make test-direct).');
        }

        $r = $this->get('/eventsList.php?mode=past');

        $this->assertSame(200, $r->status);
        $this->assertStringContainsString('href = "viewEvent.php?id=', $r->body);
        $this->assertStringNotContainsString('<base', $r->body);
        $this->assertStringNotContainsString('data-friendly-urls', $r->body);
        $this->assertStringNotContainsString('href = "/events', $r->body);
    }

    public function testDirectOldUrlsAreNotRedirected(): void
    {
        if (TestServer::usesRouter()) {
            $this->markTestSkipped('Checks pages run directly (make test-direct).');
        }

        // Until nginx sends requests to router.php, the friendly URLs would 404: never send anyone there.
        $r = $this->get('/viewEvent.php?id=' . self::EVENT);
        $this->assertSame(200, $r->status);
        $this->assertNull($r->header('location'));
    }
}
