<?php

declare(strict_types=1);

namespace Lanlist\Tests\Http;

use Lanlist\Tests\Support\AppTestCase;
use Lanlist\Tests\Support\Db;
use Lanlist\Tests\Support\Friendly;
use Lanlist\Tests\Support\TestServer;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Each URL in tests/fixtures/legacy_urls.php answers the way it does today. Through the router
 * (make test-router), an old URL with a friendly equivalent must 301 to it, and the checks run there.
 */
final class LegacyUrlsTest extends AppTestCase
{
    /** @return iterable<string, array{array<string, mixed>}> */
    public static function cases(): iterable
    {
        foreach (require __DIR__ . '/../fixtures/legacy_urls.php' as $case) {
            yield 'GET ' . $case['path'] . ' as ' . ($case['user'] ?? 'guest') => [$case];
        }
    }

    /** @param array<string, mixed> $case */
    #[DataProvider('cases')]
    public function testLegacyUrl(array $case): void
    {
        $r = $this->get($case['path'], $case['user'] ?? null);
        $canonical = $case['canonical'] ?? null;
        $redirect = $case['redirect'] ?? null;

        if (TestServer::usesRouter()) {
            // Through the router, a page with a friendly URL 301s there (only a successful GET of an HTML page does).
            $friendly = Friendly::expectedLocation($case['path']);
            $isPage = ($case['status'] ?? 200) === 200 && !isset($case['type']) && $redirect === null && !isset($case['denied']) && !isset($case['error']);

            if ($friendly !== null && $isPage) {
                $this->assertSame(301, $r->status, 'old URL redirects');
                $location = (string) $r->header('location');
                $this->assertMatchesRegularExpression($friendly, $location, 'redirect target');
                if ($canonical !== null) {
                    $canonical = 'https://lanlist.info' . Friendly::withoutTracking($location);
                }
                $r = $this->get($location, $case['user'] ?? null);
            } elseif ($canonical !== null) {
                $canonical = Friendly::canonical($canonical);
            }

            if ($redirect !== null) {
                $redirect = Friendly::legacyToFriendly($redirect);
            }
        }

        $this->assertSame($case['status'] ?? 200, $r->status, 'status');

        if (isset($case['type'])) {
            $this->assertSame($case['type'], $r->contentType(), 'content type');
        }

        if (isset($case['title'])) {
            $this->assertMatchesRegularExpression('#<title>[^<]*' . preg_quote(htmlspecialchars($case['title'], ENT_NOQUOTES), '#') . '#', $r->body, 'title');
        }

        foreach (array_merge($case['contains'] ?? [], $case[TestServer::usesRouter() ? 'containsRouter' : 'containsDirect'] ?? []) as $needle) {
            $this->assertStringContainsString($needle, $r->body);
        }

        foreach ($case['notContains'] ?? [] as $needle) {
            $this->assertStringNotContainsString($needle, $r->body);
        }

        if (isset($case['dbText'])) {
            $this->assertStringContainsString(htmlspecialchars(Db::value($case['dbText']), ENT_QUOTES), $r->body, 'text from DB');
        }

        if ($canonical !== null) {
            $this->assertMatchesRegularExpression('#<link rel\s*=\s*"canonical"\s+href\s*=\s*"' . preg_quote(htmlspecialchars($canonical, ENT_QUOTES), '#') . '"#', $r->body, 'canonical');
        }

        if ($redirect !== null) {
            $this->assertSame($redirect, $r->metaRefreshUrl(), 'redirect target');
        }

        if (isset($case['denied'])) {
            $this->assertStringContainsString('Something went wrong while handling your request.', $r->body);
            $this->assertSimpleFatalError($case['denied']);
        }

        if (isset($case['error'])) {
            $this->assertAppErrorContains($case['error']);
        }
    }
}
