<?php

declare(strict_types=1);

namespace Lanlist\Tests\Http;

use Lanlist\Tests\Support\AppTestCase;
use Lanlist\Tests\Support\Http;
use Lanlist\Tests\Support\Response;
use Lanlist\Tests\Support\TestServer;

/**
 * What agents importing events asked for: complete events in one request (date precision, tickets,
 * publication), venue time zones, duplicate detection, Idempotency-Key, and verification evidence.
 * Through the router, with the test-mode token stand-in (see ServiceAccountsApiTest). The test
 * database is read-only, so writes stop at it: reaching it shows every check passed.
 */
final class ImportApiTest extends AppTestCase
{
    protected function setUp(): void
    {
        if (!TestServer::usesRouter()) {
            $this->markTestSkipped('/api/v1/ is only served through router.php (make test-router).');
        }

        parent::setUp();
    }

    /** @param array<mixed>|null $json */
    private function api(string $method, string $path, string $tokenUser, ?array $json = null, array $headers = []): Response
    {
        $headers['Authorization'] = 'Bearer lanlist_svc_test_' . $tokenUser; // notsecret: test-mode stand-in
        $headers['Accept'] = 'application/json';
        if ($json !== null) {
            $headers['Content-Type'] = 'application/json';
        }

        return Http::request($method, $path, null, $json === null ? null : json_encode($json, JSON_THROW_ON_ERROR), $headers);
    }

    /** @return array<string, mixed> */
    private function json(Response $r, int $status): array
    {
        $this->assertSame($status, $r->status, $r->body);

        return json_decode($r->body, true, 512, JSON_THROW_ON_ERROR);
    }

    /** @return array<string, mixed> a complete event, as an importer would send it */
    private static function completeEvent(): array
    {
        return [
            'title' => 'Test LAN Printemps 2027',
            'dateStart' => '2027-04-02',
            'dateFinish' => '2027-04-04',
            'datePrecision' => 'date',
            'website' => 'https://example.com/lan',
            'venue' => self::VENUE_ID,
            'numberOfSeats' => 120,
            'showers' => 1,
            'sleeping' => 3,
            'alcohol' => 0,
            'smoking' => 0,
            'ageRestrictions' => 'Over 18s Only',
            'networkMbps' => 1000,
            'internetMbps' => 500,
            'blurb' => 'Bring your own computer.',
            'ticketUrl' => 'https://example.com/lan/tickets',
            'ticketStatus' => 'open',
            'tickets' => [['title' => 'Standard', 'cost' => 25, 'currency' => 'EUR'], ['title' => 'Early bird', 'cost' => 19.5, 'currency' => 'eur']],
            'published' => false,
        ];
    }

    // Complete events

    public function testCreateTakesEveryField(): void
    {
        $this->api('POST', '/api/v1/events', self::MODERATOR, self::completeEvent());

        $this->assertReachedDbWrite();
    }

    public function testCreateChecksTheNewFields(): void
    {
        $event = ['datePrecision' => 'hour', 'ticketStatus' => 'maybe', 'ticketUrl' => 'ftp://example.com', 'tickets' => [['title' => '', 'cost' => -1, 'currency' => 'euro'], 'free']] + self::completeEvent();
        $body = $this->json($this->api('POST', '/api/v1/events', self::MODERATOR, $event), 422);

        $this->assertSame(['datePrecision', 'ticketUrl', 'ticketStatus', 'tickets[0].title', 'tickets[0].cost', 'tickets[0].currency', 'tickets[1]'], array_keys($body['fields']));
        $this->assertStringContainsString('"sold_out"', $body['fields']['ticketStatus']);
    }

    public function testPublishingANewEventNeedsAnOrganizer(): void
    {
        $body = $this->json($this->api('POST', '/api/v1/events', self::PLAIN_USER, ['published' => true] + self::completeEvent()), 422);

        $this->assertSame(['published'], array_keys($body['fields']));
        $this->assertStringContainsString('needs an organizer', $body['fields']['published']);
    }

    public function testEditTakesTheSameFields(): void
    {
        $patch = self::completeEvent();
        unset($patch['published']);
        $this->api('PATCH', '/api/v1/events/' . self::EVENT_UNPUBLISHED, self::MODERATOR, $patch);

        $this->assertReachedDbWrite();
    }

    public function testEventsShowTheNewFields(): void
    {
        $event = $this->json($this->api('GET', '/api/v1/events/' . self::EVENT_PUBLISHED, self::MODERATOR), 200)['event'];

        foreach (['datePrecision', 'timezone', 'dateStartUtc', 'dateFinishUtc', 'ticketUrl', 'ticketStatus', 'tickets', 'lastVerification'] as $field) {
            $this->assertArrayHasKey($field, $event);
        }
        $this->assertContains($event['datePrecision'], ['datetime', 'date']);
        $this->assertIsArray($event['tickets']);
        $this->assertArrayHasKey('timezone', $event['venue']);

        $public = $this->json($this->api('GET', '/api/v1/events?limit=1', self::PLAIN_USER), 200)['items'];
        if ($public !== []) {
            $this->assertArrayNotHasKey('lastVerification', $public[0], 'verifications are for those who maintain the listing');
        }
    }

    public function testVenueTimezonesAreChecked(): void
    {
        $body = $this->json($this->api('POST', '/api/v1/venues', self::PLAIN_USER, ['title' => 'Salle', 'lat' => 48.85, 'lng' => 2.35, 'country' => 'France', 'timezone' => 'Paris']), 422);
        $this->assertSame(['timezone'], array_keys($body['fields']));

        $this->api('POST', '/api/v1/venues', self::PLAIN_USER, ['title' => 'Salle', 'lat' => 48.85, 'lng' => 2.35, 'country' => 'France', 'timezone' => 'Europe/Paris']);
        $this->assertReachedDbWrite();
    }

    public function testVenueAddresses(): void
    {
        $venue = $this->json($this->api('GET', '/api/v1/venues/' . self::VENUE_ID, self::PLAIN_USER), 200)['venue'];
        foreach (['streetAddress', 'locality', 'region', 'postalCode', 'address'] as $field) {
            $this->assertArrayHasKey($field, $venue);
        }
        $event = $this->json($this->api('GET', '/api/v1/events/' . self::EVENT_PUBLISHED, self::MODERATOR), 200)['event'];
        $this->assertArrayHasKey('address', $event['venue']);

        $address = ['streetAddress' => '12 Rue de la Paix', 'locality' => 'Paris', 'region' => 'Île-de-France', 'postalCode' => '75002'];
        $body = $this->json($this->api('POST', '/api/v1/venues', self::PLAIN_USER, ['title' => 'Salle', 'lat' => 48.87, 'lng' => 2.33, 'country' => 'France', 'postalCode' => str_repeat('7', 21), 'street' => 'x']), 422);
        $this->assertSame(['street', 'postalCode'], array_keys($body['fields']));

        $this->api('POST', '/api/v1/venues', self::PLAIN_USER, ['title' => 'Salle', 'lat' => 48.87, 'lng' => 2.33, 'country' => 'France'] + $address);
        $this->assertReachedDbWrite();
    }

    // Duplicates

    public function testFindsDuplicateEvents(): void
    {
        $event = $this->json($this->api('GET', '/api/v1/events/' . self::EVENT_PUBLISHED, self::MODERATOR), 200)['event'];
        $query = http_build_query(['title' => strtoupper($event['title']), 'dateStart' => $event['dateStart'], 'organizer' => self::ORGANIZER_ID]);

        $candidates = $this->json($this->api('GET', '/api/v1/events/duplicates?' . $query, self::MODERATOR), 200)['candidates'];

        $this->assertSame(self::EVENT_PUBLISHED, $candidates[0]['event']['id']);
        $this->assertSame(100, $candidates[0]['score']);
        $this->assertSame(['dates_overlap', 'same_organizer', 'same_title'], $candidates[0]['reasons']);

        // The event isn't public, so a plain user is not told about it.
        $this->assertNotContains(self::EVENT_PUBLISHED, array_column(array_column($this->json($this->api('GET', '/api/v1/events/duplicates?' . $query, self::PLAIN_USER), 200)['candidates'], 'event'), 'id'));

        $this->assertSame(['dateStart', 'title'], array_keys($this->json($this->api('GET', '/api/v1/events/duplicates', self::MODERATOR), 422)['fields']));
    }

    public function testFindsDuplicateOrganizersAndVenues(): void
    {
        $organizer = $this->json($this->api('GET', '/api/v1/organizers/' . self::ORGANIZER_ID, self::MODERATOR), 200)['organizer'];
        $candidates = $this->json($this->api('GET', '/api/v1/organizers/duplicates?' . http_build_query(['title' => $organizer['title']]), self::MODERATOR), 200)['candidates'];
        $this->assertContains(self::ORGANIZER_ID, array_column(array_column($candidates, 'organizer'), 'id'));

        $venue = $this->json($this->api('GET', '/api/v1/venues/' . self::VENUE_ID, self::PLAIN_USER), 200)['venue'];
        $candidates = $this->json($this->api('GET', '/api/v1/venues/duplicates?' . http_build_query(['lat' => $venue['lat'], 'lng' => $venue['lng']]), self::PLAIN_USER), 200)['candidates'];
        $this->assertContains(self::VENUE_ID, array_column(array_column($candidates, 'venue'), 'id'));
        $match = $candidates[array_search(self::VENUE_ID, array_column(array_column($candidates, 'venue'), 'id'), true)];
        $this->assertContains('within_300m', $match['reasons']);

        $this->assertSame(['title'], array_keys($this->json($this->api('GET', '/api/v1/venues/duplicates?postalCode=75002', self::PLAIN_USER), 422)['fields']));
        $this->assertIsArray($this->json($this->api('GET', '/api/v1/venues/duplicates?' . http_build_query(['streetAddress' => '12 Rue de la Paix', 'postalCode' => '75002']), self::PLAIN_USER), 200)['candidates']);
        $this->assertSame(0.0, (float) $match['distanceKm']);
    }

    // Idempotency-Key

    public function testIdempotencyKeys(): void
    {
        $body = $this->json($this->api('POST', '/api/v1/venues', self::PLAIN_USER, ['title' => 'Hall'], ['Idempotency-Key' => 'not valid']), 400);
        $this->assertStringContainsString('Idempotency-Key', $body['error']);

        $this->api('POST', '/api/v1/venues', self::PLAIN_USER, ['title' => 'Test Hall', 'lat' => 51.5, 'lng' => -0.12, 'country' => 'United Kingdom'], ['Idempotency-Key' => 'e3b0c442-98fc-1c14-9afb-f4c8996fb924']); // notsecret: an example Idempotency-Key, not a credential
        $this->assertReachedDbWrite();
    }

    // Verifications

    public function testVerifications(): void
    {
        $path = '/api/v1/organizers/' . self::ORGANIZER_ID . '/verifications';
        $list = $this->json($this->api('GET', $path, self::MODERATOR), 200);
        $this->assertIsArray($list['items']);
        $this->assertArrayHasKey('no_upcoming_events', $list['outcomes']);

        $this->assertStringContainsString('MODERATOR', $this->json($this->api('GET', $path, self::PLAIN_USER), 403)['error']);
        $this->json($this->api('GET', '/api/v1/organizers/' . self::MISSING_ID . '/verifications', self::MODERATOR), 404);

        $body = $this->json($this->api('POST', $path, self::MODERATOR, ['outcome' => 'cancelled', 'checkedAt' => '2099-01-01', 'sourceUrl' => 'example.com']), 422);
        $this->assertSame(['outcome', 'sourceUrl', 'checkedAt'], array_keys($body['fields']));
        $this->assertStringContainsString('"no_upcoming_events"', $body['fields']['outcome']);

        $this->api('POST', $path, self::MODERATOR, ['outcome' => 'no_upcoming_events', 'sourceUrl' => 'https://example.com/events', 'note' => 'Last event was 2024.']);
        $this->assertReachedDbWrite();
    }

    public function testEventVerifications(): void
    {
        $path = '/api/v1/events/' . self::EVENT_PUBLISHED . '/verifications';
        $this->assertArrayHasKey('cancelled', $this->json($this->api('GET', $path, self::MODERATOR), 200)['outcomes']);
        $this->json($this->api('POST', $path, self::PLAIN_USER, ['outcome' => 'cancelled']), 403);
    }
}
