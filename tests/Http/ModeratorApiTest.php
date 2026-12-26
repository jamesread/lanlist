<?php

declare(strict_types=1);

namespace Lanlist\Tests\Http;

use Lanlist\Tests\Support\AppTestCase;
use Lanlist\Tests\Support\Http;
use Lanlist\Tests\Support\Response;
use Lanlist\Tests\Support\TestServer;

/**
 * The moderator control panel as JSON (ModeratorController, /api/v1/moderation/), and the OpenAPI
 * document, through the router. Uses the test-mode token stand-in (see ServiceAccountsApiTest).
 * Refusals for guests and plain users are in ApiV1Test::refusals().
 */
final class ModeratorApiTest extends AppTestCase
{
    protected function setUp(): void
    {
        if (!TestServer::usesRouter()) {
            $this->markTestSkipped('/api/v1/ is only served through router.php (make test-router).');
        }

        parent::setUp();
    }

    /** @return array<string, mixed> */
    private function apiJson(string $method, string $path, ?string $tokenUser, int $status): array
    {
        $headers = ['Accept' => 'application/json'];
        if ($tokenUser !== null) {
            $headers['Authorization'] = 'Bearer lanlist_svc_test_' . $tokenUser; // notsecret: test-mode stand-in
        }
        $r = Http::request($method, $path, null, null, $headers);

        return $this->decode($r, $status);
    }

    /** @return array<string, mixed> */
    private function decode(Response $r, int $status): array
    {
        $this->assertSame($status, $r->status, $r->body);
        $this->assertSame('application/json', $r->contentType());

        return json_decode($r->body, true, 512, JSON_THROW_ON_ERROR);
    }

    public function testSummaryCountsMatchTheLists(): void
    {
        $summary = $this->apiJson('GET', '/api/v1/moderation', self::MODERATOR, 200);

        $this->assertTrue($summary['ok']);
        $this->assertSame($summary['siteHealth']['currentIssueCount'] > 0, $summary['newsletterWillSend']);
        $this->assertIsInt($summary['counts']['joinRequests'], 'moderators have JOIN_REQUESTS');

        foreach (['eventsWithIssues', 'silencedTicketWarnings', 'unpublishedOrganizers', 'organizersWithoutEvents', 'joinRequests'] as $list) {
            $items = $this->apiJson('GET', $summary['lists'][$list], self::MODERATOR, 200)['items'];
            $this->assertCount($summary['counts'][$list], $items, $list);
        }

        $this->assertSame(
            $summary['counts']['eventsWithIssues'] + $summary['counts']['unpublishedOrganizers'] + $summary['counts']['organizersWithoutEvents'],
            $summary['siteHealth']['currentIssueCount']
        );
    }

    public function testEventsWithIssuesListTheIssues(): void
    {
        $items = $this->apiJson('GET', '/api/v1/moderation/events-with-issues', self::MODERATOR, 200)['items'];

        foreach ($items as $event) {
            $this->assertSame(['id', 'title', 'published', 'url', 'dateStart', 'dateFinish', 'organizer', 'issues', 'ticketsMissing', 'canPublish', 'ticketsNotReleasedUntil'], array_keys($event));
            $this->assertNotEmpty($event['issues']);
            $this->assertSame(!$event['published'], in_array('Event not published', $event['issues'], true));
            $this->assertSame(in_array('No tickets defined for event', $event['issues'], true), $event['ticketsMissing']);
            if ($event['canPublish']) {
                $this->assertSame(['Event not published'], $event['issues']);
            }
        }
        $starts = array_column($items, 'dateStart');
        $sorted = $starts;
        sort($sorted);
        $this->assertSame($sorted, $starts, 'ordered by start');
    }

    public function testOrganizerListsHaveTheirFields(): void
    {
        foreach (['unpublished-organizers' => false, 'organizers-without-events' => true] as $list => $published) {
            foreach ($this->apiJson('GET', '/api/v1/moderation/' . $list, self::MODERATOR, 200)['items'] as $organizer) {
                $this->assertSame(['id', 'title', 'published', 'url', 'websiteUrl', 'lastChecked', 'assumedStale', 'membersWithEmail'], array_keys($organizer));
                $this->assertSame($published, $organizer['published'], $list);
            }
        }
    }

    public function testQueueGivesAnOrganizerAndItsActions(): void
    {
        $queue = $this->apiJson('GET', '/api/v1/moderation/queue/next', self::MODERATOR, 200);

        if ($queue['organizer'] === null) {
            $this->assertSame('No organizers need moderation at this time.', $queue['message']);

            return;
        }

        $organizer = $queue['organizer'];
        $this->assertNull($organizer['assumedStale'], 'stale organizers are not queued');
        foreach ($organizer['members'] as $member) {
            $this->assertSame(['id', 'username', 'lastLogin', 'dormant'], array_keys($member), 'no email addresses');
        }
        foreach ($organizer['futureEvents'] as $event) {
            $this->assertTrue($event['dateStart'] === null || $event['dateStart'] <= gmdate('Y-m-d H:i:s', time() + 86400), 'queued organizers have no upcoming events');
        }
        $this->assertSame('POST /api/v1/organizers/' . $organizer['id'] . '/last-checked', $queue['actions']['markChecked']);
    }

    public function testImpactIsTheCallersOwn(): void
    {
        $impact = $this->apiJson('GET', '/api/v1/moderation/impact', self::MODERATOR, 200);

        $this->assertSame(self::MODERATOR, $impact['personal']['username']);
        $this->assertSame(30, $impact['team']['days']);
        $this->assertContains(self::MODERATOR, array_column($impact['team']['byModerator'], 'username'));
    }

    public function testJoinRequests(): void
    {
        foreach ($this->apiJson('GET', '/api/v1/moderation/join-requests', self::MODERATOR, 200)['items'] as $request) {
            $this->assertSame(['id', 'user', 'organizer'], array_keys($request));
        }

        foreach (['approve', 'deny'] as $action) {
            $body = $this->apiJson('POST', '/api/v1/moderation/join-requests/' . self::MISSING_ID . '/' . $action, self::MODERATOR, 404);
            $this->assertSame(['ok' => false, 'error' => 'No join request ' . self::MISSING_ID . '.'], $body);
        }
        $this->assertSame([], array_filter($this->appLog(), static fn (array $e): bool => str_starts_with((string) $e['eventType'], 'JOIN_REQUEST')));
    }

    public function testPlainTokensAreRefused(): void
    {
        $this->assertSame(['ok' => false, 'error' => 'You dont have the MODERATOR permission.'], $this->apiJson('GET', '/api/v1/moderation', self::PLAIN_USER, 403));
        $this->assertSame(['ok' => false, 'error' => 'You dont have the JOIN_REQUESTS permission.'], $this->apiJson('POST', '/api/v1/moderation/join-requests/1/approve', self::PLAIN_USER, 403));
    }

    public function testTheOpenApiDocumentIsPublic(): void
    {
        $spec = $this->decode(Http::request('GET', '/api/v1/openapi.json'), 200);

        $this->assertSame('3.1.0', $spec['openapi']);
        $this->assertSame('MODERATOR', $spec['paths']['/moderation']['get']['x-lanlist-permission']);
        $this->assertSame(json_decode((string) file_get_contents(dirname(__DIR__, 2) . '/docs/openapi.json'), true), $spec);
    }
}
