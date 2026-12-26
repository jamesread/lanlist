<?php

declare(strict_types=1);

namespace Lanlist\Tests\Http;

use Lanlist\Tests\Support\AppTestCase;
use Lanlist\Tests\Support\TestServer;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * /api/v1/ (Lanlist\Api\V1\Routes), served only through the router, on the paths that stop before
 * writing. Each route gives what its old misc.php / json/*.php / api.php URL gives: JSON for JSON
 * callers, the same HTML pages for forms. Write paths are in tests/Unit/Api.
 */
final class ApiV1Test extends AppTestCase
{
    private const CSRF_ERROR = 'Your form or page is out of date (missing or invalid security token). Reload the page and try again.';

    protected function setUp(): void
    {
        if (!TestServer::usesRouter()) {
            $this->markTestSkipped('/api/v1/ is only served through router.php (make test-router).');
        }

        parent::setUp();
    }

    /** @return iterable<string, array{string, string, ?string, int, string}> method, path, user, status, error */
    public static function refusals(): iterable
    {
        $e = self::EVENT_PUBLISHED;
        $o = self::ORGANIZER_ID;
        $m = self::MISSING_ID;
        $guest = null;
        $plain = self::PLAIN_USER;
        $orgUser = self::ORGANIZER_USER;
        $login = 'You are not logged in.';

        $rows = [
            ['POST', "/api/v1/events/$e/publish", $guest, 401, $login],
            ['POST', "/api/v1/events/$e/publish", $plain, 403, 'You dont have the TOGGLE_EVENT_PUBLISHED permission.'],
            ['POST', "/api/v1/events/$e/clone", $guest, 401, $login],
            ['POST', "/api/v1/events/$e/clone", $plain, 403, 'You cannot clone that event, because you are not the organizer.'],
            ['POST', "/api/v1/events/$e/clone", $orgUser, 403, 'You cannot clone that event, because you are not the organizer.'],
            ['DELETE', "/api/v1/events/$e", $guest, 401, $login],
            ['DELETE', "/api/v1/events/$e", $orgUser, 403, 'You cannot delete that event, because you are not the organizer.'],
            ['POST', "/api/v1/events/$e/tickets-not-released", $guest, 401, $login],
            ['POST', "/api/v1/events/$e/tickets-not-released", $plain, 403, 'You dont have the MODERATOR permission.'],
            ['DELETE', "/api/v1/organizers/$o", $guest, 401, $login],
            ['DELETE', "/api/v1/organizers/$o", $plain, 403, 'You dont have the DELETE_ORGANIZER permission.'],
            ['POST', "/api/v1/organizers/$o/last-checked", $plain, 403, 'You dont have the MODERATOR permission.'],
            ['POST', "/api/v1/organizers/$o/stale", $guest, 401, $login],
            ['POST', "/api/v1/organizers/$o/stale", $plain, 403, 'You dont have the MODERATOR permission.'],
            ['POST', "/api/v1/organizers/$o/inactive", $guest, 401, $login],
            ['POST', "/api/v1/organizers/$o/inactive", $plain, 403, 'You do not have permission to edit this organization.'],
            ['POST', "/api/v1/organizers/$o/active", $guest, 401, $login],
            ['POST', "/api/v1/organizers/$o/active", $plain, 403, 'You do not have permission to edit this organization.'],
            ['POST', "/api/v1/organizers/$o/banner", $guest, 401, $login],
            ['POST', "/api/v1/organizers/$o/banner", $plain, 403, 'You do not have permission to edit this organization.'],
            ['POST', '/api/v1/organizers/' . self::OTHER_ORGANIZER_ID . '/banner', $orgUser, 400, 'No image was uploaded.'],
            ['POST', "/api/v1/organizers/$o/favicon-fetch", $plain, 403, 'You dont have the MODERATOR permission.'],
            ['POST', "/api/v1/async-jobs/$m/abandon", $plain, 403, 'You dont have the SCHEDULER_LIST permission.'],
            ['POST', "/api/v1/email-outbox/$m/retry", $guest, 401, $login],
            ['POST', "/api/v1/email-outbox/$m/retry", $plain, 403, 'You dont have the SCHEDULER_LIST permission.'],
            ['POST', '/api/v1/inline-edit', $guest, 401, $login],
            ['POST', '/api/v1/inline-edit', $plain, 400, 'entity, id, and field are required.'],
            ['GET', '/api/v1/join-requests', $guest, 401, $login],
            ['GET', '/api/v1/join-requests', $plain, 403, 'You dont have the JOIN_REQUESTS permission.'],
            ['GET', '/api/v1/logs.csv', $plain, 403, 'You dont have the VIEW_LOGS permission.'],
            ['GET', '/api/v1/moderation', $guest, 401, $login],
            ['GET', '/api/v1/moderation', $orgUser, 403, 'You dont have the MODERATOR permission.'],
            ['GET', '/api/v1/moderation/events-with-issues', $guest, 401, $login],
            ['GET', '/api/v1/moderation/events-with-issues', $orgUser, 403, 'You dont have the MODERATOR permission.'],
            ['GET', '/api/v1/moderation/silenced-ticket-warnings', $guest, 401, $login],
            ['GET', '/api/v1/moderation/silenced-ticket-warnings', $orgUser, 403, 'You dont have the MODERATOR permission.'],
            ['GET', '/api/v1/moderation/unpublished-organizers', $guest, 401, $login],
            ['GET', '/api/v1/moderation/unpublished-organizers', $orgUser, 403, 'You dont have the MODERATOR permission.'],
            ['GET', '/api/v1/moderation/organizers-without-events', $guest, 401, $login],
            ['GET', '/api/v1/moderation/organizers-without-events', $orgUser, 403, 'You dont have the MODERATOR permission.'],
            ['GET', '/api/v1/moderation/queue/next', $guest, 401, $login],
            ['GET', '/api/v1/moderation/queue/next', $orgUser, 403, 'You dont have the MODERATOR permission.'],
            ['GET', '/api/v1/moderation/impact', $guest, 401, $login],
            ['GET', '/api/v1/moderation/impact', $orgUser, 403, 'You dont have the MODERATOR permission.'],
            ['GET', '/api/v1/moderation/join-requests', $guest, 401, $login],
            ['GET', '/api/v1/moderation/join-requests', $plain, 403, 'You dont have the JOIN_REQUESTS permission.'],
            ['POST', "/api/v1/moderation/join-requests/$m/approve", $guest, 401, $login],
            ['POST', "/api/v1/moderation/join-requests/$m/approve", $plain, 403, 'You dont have the JOIN_REQUESTS permission.'],
            ['POST', "/api/v1/moderation/join-requests/$m/deny", $guest, 401, $login],
            ['POST', "/api/v1/moderation/join-requests/$m/deny", $orgUser, 403, 'You dont have the JOIN_REQUESTS permission.'],
        ];

        foreach ($rows as $row) {
            yield $row[0] . ' ' . $row[1] . ' as ' . ($row[2] ?? 'guest') => $row;
        }
    }

    /** JSON callers get {"ok": false, "error"} with the status. */
    #[DataProvider('refusals')]
    public function testJsonRefusal(string $method, string $path, ?string $user, int $status, string $error): void
    {
        $headers = ['Content-Type' => 'application/json', 'Accept' => 'application/json'];
        if ($method !== 'GET') {
            $headers += $this->csrfHeaders();
        }

        $r = $this->request($method, $path, $method === 'GET' ? null : '{}', $user, $headers);

        $this->assertSame($status, $r->status);
        $this->assertSame('application/json', $r->contentType());
        $this->assertSame(['ok' => false, 'error' => $error], json_decode($r->body, true));
        $this->assertNothingHappened();
    }

    /** Forms get the pages misc.php always showed: the login redirect, or "Something went wrong". */
    #[DataProvider('refusals')]
    public function testHtmlFormRefusal(string $method, string $path, ?string $user, int $status, string $error): void
    {
        if ($path === '/api/v1/inline-edit') {
            $this->markTestSkipped('inline-edit takes a JSON body only.');
        }
        if ($status === 400) {
            $this->markTestSkipped('A bad request gets the generic error page from a form (Kernel::renderError()).');
        }

        $session = $this->csrfHeaders();
        $form = $method === 'GET' ? null : ['csrfToken' => $session['X-CSRF-Token']] + ($method === 'DELETE' ? ['_method' => 'DELETE'] : []);

        $r = $this->request($method === 'GET' ? 'GET' : 'POST', $path, $form, $user, ['Cookie' => $session['Cookie']]);

        $this->assertSame(200, $r->status);
        if ($status === 401) {
            $this->assertSame('/login', $r->metaRefreshUrl());
        } else {
            $this->assertStringContainsString('Something went wrong while handling your request.', $r->body);
            $this->assertSimpleFatalError($error);
        }
        $this->assertNothingHappened();
    }

    /** @return iterable<string, array{string, string}> */
    public static function writeRoutes(): iterable
    {
        $seen = [];
        foreach (self::refusals() as [$method, $path]) {
            if ($method !== 'GET' && !isset($seen[$method . ' ' . $path])) {
                $seen[$method . ' ' . $path] = true;
                yield $method . ' ' . $path => [$method, $path];
            }
        }
    }

    /** Without the session's token nothing runs, for any user, JSON or form. */
    #[DataProvider('writeRoutes')]
    public function testCsrfTokenRequired(string $method, string $path): void
    {
        $session = $this->csrfHeaders();

        $r = $this->request($method, $path, '{}', self::ADMIN, ['Content-Type' => 'application/json', 'Cookie' => $session['Cookie'], 'X-CSRF-Token' => str_repeat('0', 64)]);
        $this->assertSame(403, $r->status);
        $this->assertSame(['ok' => false, 'error' => self::CSRF_ERROR], json_decode($r->body, true));

        $form = $method === 'DELETE' ? ['_method' => 'DELETE'] : [];
        $r = $this->request('POST', $path, $form, self::ADMIN, ['Cookie' => $session['Cookie']]);
        $this->assertSame(403, $r->status);
        $this->assertStringContainsString('missing or invalid security token', $r->body);

        $this->assertNothingHappened();
    }

    public function testWriteRoutesRefuseGet(): void
    {
        foreach (self::writeRoutes() as [$method, $path]) {
            // DELETE /events/{id} and /organizers/{id} share their path with the content API's GET.
            if ($method === 'DELETE' && preg_match('#^/api/v1/(events|organizers)/\d+$#', $path)) {
                continue;
            }
            $r = $this->get($path, self::ADMIN);
            $this->assertSame(405, $r->status, $path);
        }

        $this->assertNothingHappened();
    }

    public function testUnknownFeedFormatIs404(): void
    {
        $this->assertSame(404, $this->get('/api/v1/events.xml')->status);
        $this->assertSame(404, $this->get('/api/v1/logs.json', self::ADMIN)->status);
    }

    /** @return iterable<string, array{string, string, ?string}> */
    public static function feeds(): iterable
    {
        foreach (['json', 'rss', 'ical', 'csv'] as $format) {
            yield 'events ' . $format => ['/api.php?function=events&format=' . $format, '/api/v1/events.' . $format, null];
        }
        foreach (['json', 'ical', 'csv'] as $format) {
            yield 'events ' . $format . ' includePast' => ['/api.php?function=events&format=' . $format . '&includePast=1', '/api/v1/events.' . $format . '?includePast=1', null];
        }
        yield 'logs csv' => ['/api.php?function=logs&format=csv', '/api/v1/logs.csv', self::ADMIN];
        yield 'join requests' => ['/json/joinRequests.php', '/api/v1/join-requests', self::MODERATOR];
    }

    /** The old URL and its /api/v1/ path send the same bytes and headers (the RSS build time aside). */
    #[DataProvider('feeds')]
    public function testSameOutputAsOldUrl(string $old, string $new, ?string $user): void
    {
        $a = $this->get($old, $user);
        $b = $this->get($new, $user);

        $this->assertSame(200, $a->status);
        $this->assertSame(200, $b->status);
        $this->assertSame($a->header('content-type'), $b->header('content-type'));
        $this->assertSame($a->header('content-disposition'), $b->header('content-disposition'));

        $mask = static fn (string $s): string => (string) preg_replace('#<(lastBuildDate|pubDate)>[^<]*</\1>\n(?=\s*<item>|\s*</channel>)#', '', preg_replace('#(<channel>.*?)<lastBuildDate>[^<]*</lastBuildDate>\s*<pubDate>[^<]*</pubDate>#s', '$1', $s));
        $this->assertSame($mask($a->body), $mask($b->body));
        $this->assertNotSame('', $b->body);
    }

    /** @param array<string, string>|string|null $body */
    private function request(string $method, string $path, $body, ?string $user, array $headers): \Lanlist\Tests\Support\Response
    {
        return \Lanlist\Tests\Support\Http::request($method, $path, $user, $body, $headers);
    }

    private function assertNothingHappened(): void
    {
        // Nothing was audited or logged as done, and nothing was mailed: the action did not happen.
        $this->assertSame([], array_values(array_filter($this->appLog(), static fn (array $e): bool => $e['priority'] === 'AUDIT' || ($e['eventType'] ?? '') !== '')));
        $this->assertSame([], $this->sentMail());
    }
}
