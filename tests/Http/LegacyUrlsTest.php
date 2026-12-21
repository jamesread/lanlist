<?php

declare(strict_types=1);

namespace Lanlist\Tests\Http;

use Lanlist\Tests\Support\AppTestCase;
use Lanlist\Tests\Support\Db;
use PHPUnit\Framework\Attributes\DataProvider;

/** Each URL in tests/fixtures/legacy_urls.php answers the way it does today. */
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

        $this->assertSame($case['status'] ?? 200, $r->status, 'status');

        if (isset($case['type'])) {
            $this->assertSame($case['type'], $r->contentType(), 'content type');
        }

        if (isset($case['title'])) {
            $this->assertMatchesRegularExpression('#<title>[^<]*' . preg_quote(htmlspecialchars($case['title'], ENT_NOQUOTES), '#') . '#', $r->body, 'title');
        }

        foreach ($case['contains'] ?? [] as $needle) {
            $this->assertStringContainsString($needle, $r->body);
        }

        if (isset($case['dbText'])) {
            $this->assertStringContainsString(htmlspecialchars(Db::value($case['dbText']), ENT_QUOTES), $r->body, 'text from DB');
        }

        if (isset($case['canonical'])) {
            $this->assertMatchesRegularExpression('#<link rel\s*=\s*"canonical"\s+href\s*=\s*"' . preg_quote(htmlspecialchars($case['canonical'], ENT_QUOTES), '#') . '"#', $r->body, 'canonical');
        }

        if (isset($case['redirect'])) {
            $this->assertSame($case['redirect'], $r->metaRefreshUrl(), 'redirect target');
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
