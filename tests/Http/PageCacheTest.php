<?php

declare(strict_types=1);

namespace Lanlist\Tests\Http;

use Lanlist\Tests\Support\AppTestCase;

/**
 * Public pages that logged-out visitors can get from a shared cache (functionality/page_cache.php):
 * no session cookie and Cache-Control: public for them, the old uncached page for everyone else.
 */
final class PageCacheTest extends AppTestCase
{
    private const PUBLIC = 'public, max-age=300, s-maxage=600';

    /** @return array<string, array{string}> */
    public static function publicPages(): array
    {
        return [
            'map' => ['/index.php'],
            'events' => ['/eventsList.php'],
            'event' => ['/viewEvent.php?id=778'],
            'organizer' => ['/viewOrganizer.php?id=328'],
            'venue' => ['/viewVenue.php?id=277'],
            'privacy' => ['/privacy.php'],
            'sitemap.xml' => ['/sitemap.xml.php'],
        ];
    }

    /** GET, following the router's one 301 from a legacy URL to its friendly form. */
    private function getPage(string $path, ?string $user = null, array $headers = []): \Lanlist\Tests\Support\Response
    {
        $r = $this->get($path, $user, $headers);
        if ($r->status === 301) {
            $to = parse_url((string) $r->header('location'));
            $r = $this->get(($to['path'] ?? '/') . (isset($to['query']) ? '?' . $to['query'] : ''), $user, $headers);
        }

        return $r;
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('publicPages')]
    public function testLoggedOutVisitorsGetACacheablePageWithoutACookie(string $path): void
    {
        $r = $this->getPage($path);

        $this->assertSame(200, $r->status);
        $this->assertNull($r->header('set-cookie'), 'no session for a logged-out visitor');
        $this->assertSame(self::PUBLIC, $r->header('cache-control'));
    }

    public function testFormsStillGetASessionAndAreNotCached(): void
    {
        $r = $this->get('/formHandler.php?formClazz=FormRequestPasswordReset');

        $this->assertMatchesRegularExpression('/^lanlistUser=/', (string) $r->header('set-cookie'));
        $this->assertStringContainsString('no-store', (string) $r->header('cache-control'));
    }

    public function testAVisitorWithASessionGetsAnUncachedPage(): void
    {
        $session = explode(';', (string) $this->get('/formHandler.php?formClazz=FormRequestPasswordReset')->header('set-cookie'))[0];

        $r = $this->getPage('/eventsList.php', null, ['Cookie' => $session]);

        $this->assertNotSame(self::PUBLIC, $r->header('cache-control'));
        $this->assertStringContainsString('no-store', (string) $r->header('cache-control'));
    }

    public function testLoggedInPagesAreNeverPublic(): void
    {
        $r = $this->getPage('/eventsList.php', self::PLAIN_USER);

        $this->assertNotSame(self::PUBLIC, $r->header('cache-control'));
        $this->assertStringContainsString('csrf-token', $r->body);
    }

    public function testMissingPagesAreNotMarkedCacheable(): void
    {
        $r = $this->get('/viewEvent.php?id=' . self::MISSING_ID);

        $this->assertSame(404, $r->status);
        $this->assertNotSame(self::PUBLIC, $r->header('cache-control'));
    }

    public function testTheVisitorsCountryComesFromAnUncachedRequest(): void
    {
        $r = $this->get('/geoip.php');

        $this->assertSame('private, no-store', $r->header('cache-control'));
        $this->assertNull($r->header('set-cookie'));
        $json = json_decode($r->body, true, 512, JSON_THROW_ON_ERROR);
        $this->assertIsString($json['country']);
        $this->assertArrayHasKey('eventsCountry', $json);

        $map = $this->getPage('/index.php');
        $this->assertStringNotContainsString('renderMap("', $map->body, 'the cached map page names no country');
        $this->assertStringContainsString('lanlistGeoGuess()', $map->body);
    }
}
