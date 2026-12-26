<?php

declare(strict_types=1);

namespace Lanlist\Tests\Http;

use Lanlist\Tests\Support\AppTestCase;
use Lanlist\Tests\Support\Http;
use Lanlist\Tests\Support\Response;
use Lanlist\Tests\Support\TestServer;

/**
 * Service account tokens and the content API (ContentController), through the router.
 *
 * The test database is read-only, so real tokens can't be issued here (ServiceTokensTest covers
 * them). In test mode "lanlist_svc_test_USERNAME" logs in as that user instead
 * (lanlistResolveServiceToken()). Writes stop at the read-only database: reaching it shows every
 * check before it passed.
 */
final class ServiceAccountsApiTest extends AppTestCase
{
    protected function setUp(): void
    {
        if (!TestServer::usesRouter()) {
            $this->markTestSkipped('/api/v1/ is only served through router.php (make test-router).');
        }

        parent::setUp();
    }

    private static function token(string $username): string
    {
        return 'lanlist_svc_test_' . $username; // notsecret: test-mode stand-in
    }

    /** @param array<mixed>|null $json */
    private function api(string $method, string $path, ?string $tokenUser, ?array $json = null, array $headers = []): Response
    {
        if ($tokenUser !== null) {
            $headers['Authorization'] = 'Bearer ' . self::token($tokenUser);
        }
        if ($json !== null) {
            $headers['Content-Type'] = 'application/json';
        }

        return Http::request($method, $path, null, $json === null ? null : json_encode($json, JSON_THROW_ON_ERROR), $headers);
    }

    /** @return array<string, mixed> */
    private function json(Response $r, int $status): array
    {
        $this->assertSame($status, $r->status, $r->body);
        $this->assertSame('application/json', $r->contentType());

        return json_decode($r->body, true, 512, JSON_THROW_ON_ERROR);
    }

    // Token login

    public function testTheApiNeedsALogin(): void
    {
        $this->assertSame(['ok' => false, 'error' => 'You are not logged in.'], $this->json($this->api('GET', '/api/v1/me', null, null, ['Accept' => 'application/json']), 401));
    }

    public function testATokenLogsInWithoutASession(): void
    {
        $r = $this->api('GET', '/api/v1/me', self::MODERATOR);
        $me = $this->json($r, 200);

        $this->assertSame(self::MODERATOR, $me['username']);
        $this->assertSame('token', $me['authenticatedWith']);
        $this->assertContains('MODERATOR', $me['permissions']);
        $this->assertNull($r->header('set-cookie'), 'no session cookie');
    }

    public function testBadTokensAreRefused(): void
    {
        foreach (['Bearer lanlist_svc_wrong', 'Bearer lanlist_svc_test_nosuchuser', 'Basic dXNlcjpwYXNz'] as $header) {
            $r = Http::request('GET', '/api/v1/me', null, null, ['Authorization' => $header]);
            $body = $this->json($r, 401);

            $this->assertFalse($body['ok']);
            $this->assertSame('Bearer realm="lanlist"', $r->header('www-authenticate'));
        }
    }

    public function testTokensOnlyWorkOnTheApi(): void
    {
        $r = Http::request('GET', '/account.php', null, null, ['Authorization' => 'Bearer ' . self::token(self::PLAIN_USER)]);

        $this->assertSame(['ok' => false, 'error' => 'Service account tokens only work under /api/v1/.'], $this->json($r, 401));
    }

    public function testAdminAccountsNeverGetTokenAccess(): void
    {
        $body = $this->json($this->api('GET', '/api/v1/me', self::ADMIN), 403);

        $this->assertSame("Service accounts can't have admin rights. Ask an admin to remove them.", $body['error']);
        $this->assertAppLogContains('it has admin rights.');
    }

    public function testATokenNeedsNoCsrfToken(): void
    {
        $r = $this->api('POST', '/api/v1/events/' . self::EVENT_PUBLISHED . '/publish', self::MODERATOR, ['published' => false]);

        // Past the CSRF and permission checks to the UPDATE, which the read-only test database
        // refuses; EventsController::publish() reports that as a 500 without the cause.
        $this->assertSame(['ok' => false, 'error' => 'Could not change the published state of this event.'], $this->json($r, 500));
    }

    public function testASessionStillNeedsTheCsrfToken(): void
    {
        $session = $this->csrfHeaders();
        $r = Http::request('PATCH', '/api/v1/venues/' . self::VENUE_ID, self::MODERATOR, '{"title": "x"}', ['Cookie' => $session['Cookie'], 'Content-Type' => 'application/json']);

        $this->assertStringContainsString('security token', $this->json($r, 403)['error']);
    }

    // Reading

    public function testEventsListAndDetail(): void
    {
        $list = $this->json($this->api('GET', '/api/v1/events?from=2000-01-01&limit=5', self::PLAIN_USER), 200);
        $this->assertTrue($list['ok']);
        $this->assertLessThanOrEqual(5, count($list['items']));
        $this->assertSame(5, $list['limit']);
        foreach ($list['items'] as $event) {
            $this->assertTrue($event['published'], 'a plain user sees published events only');
        }

        // Organizer 319 is the test organizer, hidden from the public (MODERATION_EXCLUDED_ORGANIZER_IDS).
        $this->json($this->api('GET', '/api/v1/events/' . self::EVENT_PUBLISHED, self::PLAIN_USER), 404);
        $event = $this->json($this->api('GET', '/api/v1/events/' . self::EVENT_PUBLISHED, self::MODERATOR), 200)['event'];
        $this->assertSame(self::EVENT_PUBLISHED, $event['id']);
        $this->assertSame(self::ORGANIZER_ID, $event['organizer']['id']);
        $this->assertSame(self::VENUE_ID, $event['venue']['id']);
        $this->assertStringStartsWith('https://lanlist.info/events/' . self::EVENT_PUBLISHED, $event['url']);
        $this->assertArrayNotHasKey('createdBy', $event);
    }

    public function testUnpublishedEventsAreForModerators(): void
    {
        $this->json($this->api('GET', '/api/v1/events/' . self::EVENT_UNPUBLISHED, self::PLAIN_USER), 404);
        $this->assertFalse($this->json($this->api('GET', '/api/v1/events/' . self::EVENT_UNPUBLISHED, self::MODERATOR), 200)['event']['published']);
    }

    public function testListFiltersAreChecked(): void
    {
        $body = $this->json($this->api('GET', '/api/v1/events?limit=1000&from=soon', self::PLAIN_USER), 422);

        $this->assertSame(['from', 'limit'], array_keys($body['fields']));
    }

    public function testOrganizersAndVenues(): void
    {
        $this->assertSame(self::ORGANIZER_ID, $this->json($this->api('GET', '/api/v1/organizers/' . self::ORGANIZER_ID, self::MODERATOR), 200)['organizer']['id']);
        $this->assertIsArray($this->json($this->api('GET', '/api/v1/organizers?limit=3', self::PLAIN_USER), 200)['items']);
        $this->assertSame(self::VENUE_ID, $this->json($this->api('GET', '/api/v1/venues/' . self::VENUE_ID, self::PLAIN_USER), 200)['venue']['id']);
        $this->assertContains('United Kingdom', $this->json($this->api('GET', '/api/v1/countries', self::PLAIN_USER), 200)['countries']);
        $this->json($this->api('GET', '/api/v1/venues/' . self::MISSING_ID, self::PLAIN_USER), 404);
    }

    // Writing

    public function testCreateEventChecksEveryField(): void
    {
        $body = $this->json($this->api('POST', '/api/v1/events', self::PLAIN_USER, ['title' => 'LAN', 'dateStart' => '2027-05-02 10:00', 'dateFinish' => '2027-05-01 10:00', 'organizer' => self::ORGANIZER_ID, 'colour' => 'red']), 422);

        $this->assertSame(['colour', 'title', 'dateFinish', 'organizer'], array_keys($body['fields']));
        $this->assertStringContainsString('CREATE_EVENTS', $body['fields']['organizer']);
    }

    public function testCreateEvent(): void
    {
        $this->api('POST', '/api/v1/events', self::PLAIN_USER, ['title' => 'Test LAN 2027', 'dateStart' => '2027-05-01 10:00', 'dateFinish' => '2027-05-02 18:00', 'venue' => self::VENUE_ID]);

        $this->assertReachedDbWrite();
    }

    public function testEditEventNeedsPermission(): void
    {
        $body = $this->json($this->api('PATCH', '/api/v1/events/' . self::EVENT_PUBLISHED, self::PLAIN_USER, ['title' => 'Renamed LAN']), 403);

        $this->assertStringContainsString('MODERATE_EVENTS', $body['error']);
    }

    public function testEditEvent(): void
    {
        $body = $this->json($this->api('PATCH', '/api/v1/events/' . self::EVENT_PUBLISHED, self::MODERATOR, ['showers' => 9, 'organizer' => null]), 422);
        $this->assertSame(['showers', 'organizer'], array_keys($body['fields']));
        $this->assertStringContainsString('A published event must have an organizer.', $body['fields']['organizer']);

        $this->api('PATCH', '/api/v1/events/' . self::EVENT_PUBLISHED, self::MODERATOR, ['showers' => 1, 'numberOfSeats' => 120]);
        $this->assertReachedDbWrite();
    }

    public function testEditOrganizer(): void
    {
        $this->json($this->api('PATCH', '/api/v1/organizers/' . self::ORGANIZER_ID, self::PLAIN_USER, ['blurb' => 'x']), 403);

        $body = $this->json($this->api('PATCH', '/api/v1/organizers/' . self::ORGANIZER_ID, self::MODERATOR, ['websiteUrl' => 'not a url', 'genericEmail' => 'nope']), 422);
        $this->assertSame(['websiteUrl', 'genericEmail'], array_keys($body['fields']));
    }

    public function testVenues(): void
    {
        $body = $this->json($this->api('POST', '/api/v1/venues', self::PLAIN_USER, ['title' => 'Hall', 'lat' => 95, 'lng' => 0, 'country' => 'Atlantis']), 422);
        $this->assertSame(['lat', 'country'], array_keys($body['fields']));

        $this->json($this->api('PATCH', '/api/v1/venues/' . self::VENUE_ID, self::PLAIN_USER, ['title' => 'Hall']), 403);

        $this->api('POST', '/api/v1/venues', self::PLAIN_USER, ['title' => 'Test Hall', 'lat' => 51.5, 'lng' => -0.12, 'country' => 'United Kingdom']);
        $this->assertReachedDbWrite();
    }
}
