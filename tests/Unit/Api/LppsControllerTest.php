<?php

declare(strict_types=1);

namespace Lanlist\Tests\Unit\Api;

use Lanlist\Api\ApiException;
use Lanlist\Api\TokenAuth;
use Lanlist\Api\V1\LppsController;
use Lanlist\Tests\Support\ActionTestCase;

/** GET /api/v1/lpps.json and /api/v1/organizers/{id}/lpps.json: lanlist's LPPS v2.2 export with provenance. */
final class LppsControllerTest extends ActionTestCase
{
    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        require_once dirname(__DIR__, 3) . '/public/includes/functionality/countries.php';
    }

    /** @param array<string, mixed> $overrides */
    private static function eventRow(array $overrides = []): array
    {
        return array_merge([
            'id' => 9102, 'organizer' => 318, 'title' => 'Northern Frag Weekend 12',
            'dateStart' => '2030-09-19 12:00:00', 'dateFinish' => '2030-09-20 16:00:00',
            'website' => null, 'blurb' => 'Bring a PC.', 'showers' => 1, 'sleeping' => 4, 'alcohol' => 3,
            'smoking' => 0, 'ageRestrictions' => 'Over 18s Only', 'numberOfSeats' => 64, 'networkMbps' => 1000,
            'internetMbps' => null, 'priceOnDoor' => '25.00', 'priceInAdv' => '20.00', 'currency' => 'GBP',
            'ticketsNotReleasedUntil' => null, 'eventStatus' => null,
            'sourceType' => 'manual', 'sourcePublisherId' => null, 'sourceUniqueId' => null, 'sourceUrl' => null,
            'sourceTermsUrl' => null, 'sourceVia' => null,
            'venueId' => 1877, 'venueTitle' => 'Leeds Scout Hut', 'venueLat' => '53.8008', 'venueLng' => '-1.5491',
            'venueCountry' => 'United Kingdom', 'venueSourceType' => 'manual', 'venueSourcePublisherId' => null,
            'venueSourceUniqueId' => null, 'venueSourceUrl' => null, 'venueSourceTermsUrl' => null, 'venueSourceVia' => null,
        ], $overrides);
    }

    /** @param array<string, mixed> $overrides */
    private static function organizerRow(array $overrides = []): array
    {
        return array_merge([
            'id' => 318, 'title' => 'Northern Frag Weekend', 'websiteUrl' => 'https://fragweekend.example.net',
            'steamGroupUrl' => null, 'discordInviteUrl' => '', 'blurb' => null,
            'sourceType' => 'manual', 'sourcePublisherId' => null, 'sourceUniqueId' => null, 'sourceUrl' => null,
            'sourceTermsUrl' => null, 'sourceVia' => null,
        ], $overrides);
    }

    /** @return array<string, mixed> */
    private function export(?int $organizerId = null, bool $past = false, bool $cancelled = false): array
    {
        $result = (new LppsController())->export($organizerId, $past, $cancelled);

        $this->assertSame('private, no-store', $result->headers['Cache-Control'] ?? null);

        return json_decode((string) $result->body, true);
    }

    public function testNeedsTheLppsExportPermission(): void
    {
        $this->loginAs('someone', []);

        try {
            (new LppsController())->export(null, false, false);
            $this->fail('expected a refusal');
        } catch (ApiException $e) {
            $this->assertSame(403, $e->status);
        }

        $this->assertSame([], $this->db->executed);
    }

    public function testManualRecordsOriginateAtLanlist(): void
    {
        $this->loginAs('svc-lanparty', ['LPPS_EXPORT']);
        $this->db->on('/FROM events e/', [self::eventRow()]);
        $this->db->on('/FROM organizers o WHERE o.id IN \(318\)/', [self::organizerRow()]);

        $doc = $this->export();

        $this->assertSame(['id' => 'lanlist.info', 'name' => 'lanlist.info', 'url' => 'https://lanlist.info', 'termsUrl' => 'https://lanlist.info/contact'], $doc['publisher']);
        $this->assertArrayNotHasKey('organisation', $doc);
        $org = $doc['organisations'][0];
        $this->assertSame(318, $org['publisherUniqueId']);
        $this->assertArrayNotHasKey('discordInviteUrl', $org, 'empty values are left out');
        $this->assertSame([
            'originPublisherId' => 'lanlist.info',
            'originUniqueId' => 318,
            'originUrl' => 'https://lanlist.example/viewOrganizer.php?id=318',
            'originTermsUrl' => 'https://lanlist.info/contact',
            'via' => [],
        ], $org['provenance']);

        $venue = $org['venues'][0];
        $this->assertSame(['Leeds Scout Hut', 53.8008, -1.5491, 'GB'], [$venue['name'], $venue['gpsLatitude'], $venue['gpsLongitude'], $venue['countryCode']]);

        $event = $venue['events'][0];
        $this->assertSame('2030-09-19T12:00:00', $event['startDate']);
        $this->assertSame('https://lanlist.example/viewEvent.php?id=9102', $event['url'], 'no website: the lanlist page');
        $this->assertSame(12, $event['sleeping'], 'Indoors and camping -> shared room + camping');
        $this->assertTrue($event['hasShowers']);
        $this->assertSame(6, $event['alcoholPolicy'], 'bar and BYO');
        $this->assertSame(1, $event['smokingPolicy'], 'outside venue -> not allowed inside');
        $this->assertSame(8, $event['agePolicy']);
        $this->assertArrayNotHasKey('internetConnectionMbps', $event, 'unknown stays not stated');
        $this->assertArrayNotHasKey('eventStatus', $event);
        $this->assertSame([
            ['name' => 'Advance', 'priceCurrency' => 'GBP', 'price' => 20, 'availability' => 'https://schema.org/InStock'],
            ['name' => 'On the door', 'priceCurrency' => 'GBP', 'price' => 25, 'availability' => 'https://schema.org/InStoreOnly'],
        ], $event['tickets']);
        $this->assertSame('lanlist.info', $event['provenance']['originPublisherId']);

        $log = $this->appLog();
        $this->assertSame('LPPS_EXPORT', $log[0]['eventType']);
        $this->assertSame('LPPS export of all organizers (1 events) read by svc-lanparty', $log[0]['content']);
    }

    public function testFeedAndPeerRecordsKeepTheirOriginAndAddLanlistToVia(): void
    {
        $this->loginAs('svc-lanparty', ['LPPS_EXPORT']);
        $this->db->on('/FROM events e/', [
            self::eventRow([
                'sourceType' => 'organizer_feed', 'sourcePublisherId' => 'pixelpitlan.example.org', 'sourceUniqueId' => 'pp-lan-43',
                'sourceUrl' => 'https://pixelpitlan.example.org/lpps.json',
            ]),
            self::eventRow([
                'id' => 9200, 'sourceType' => 'peer', 'sourcePublisherId' => 'organiser.example', 'sourceUniqueId' => '77',
                'sourceTermsUrl' => 'https://organiser.example/terms', 'sourceVia' => '["lan.party"]',
            ]),
        ]);
        $this->db->on('/FROM organizers o WHERE o.id IN/', [self::organizerRow()]);

        $events = $this->export()['organisations'][0]['venues'][0]['events'];

        $this->assertSame([
            'originPublisherId' => 'pixelpitlan.example.org',
            'originUniqueId' => 'pp-lan-43',
            'originUrl' => 'https://pixelpitlan.example.org/lpps.json',
            'via' => ['lanlist.info'],
        ], $events[0]['provenance']);
        $this->assertSame([
            'originPublisherId' => 'organiser.example',
            'originUniqueId' => 77,
            'originTermsUrl' => 'https://organiser.example/terms',
            'via' => ['lan.party', 'lanlist.info'],
        ], $events[1]['provenance']);
    }

    public function testFiltersUpcomingNotCancelledByDefault(): void
    {
        $this->loginAs('svc-lanparty', ['LPPS_EXPORT']);
        $this->export();

        $sql = $this->db->executed[0]['sql'];
        $this->assertStringContainsString('e.published = 1 AND (e.eventStatus IS NULL OR e.eventStatus <> :cancelled)', $sql);
        $this->assertStringContainsString('AND e.dateFinish > NOW()', $sql);
        $this->assertSame([':cancelled' => 'https://schema.org/EventCancelled'], $this->db->executed[0]['params']);
        $this->assertCount(1, $this->db->executed, 'no events: no organizer query');
    }

    public function testIncludePastAndCancelled(): void
    {
        $this->loginAs('svc-lanparty', ['LPPS_EXPORT']);
        $this->db->on('/FROM events e/', [self::eventRow(['eventStatus' => 'https://schema.org/EventCancelled'])]);
        $this->db->on('/FROM organizers o WHERE o.id IN/', [self::organizerRow()]);

        $doc = $this->export(null, true, true);

        $sql = $this->db->executed[0]['sql'];
        $this->assertStringContainsString('(e.published = 1 OR e.eventStatus = :cancelled)', $sql);
        $this->assertStringNotContainsString('dateFinish > NOW()', $sql);
        $this->assertSame('https://schema.org/EventCancelled', $doc['organisations'][0]['venues'][0]['events'][0]['eventStatus']);
    }

    public function testOneOrganizerUsesOrganisationAndIncludesItWithoutEvents(): void
    {
        $this->loginAs('svc-lanparty', ['LPPS_EXPORT']);
        $this->db->on('/FROM organizers o WHERE o.id = :organizer/', [self::organizerRow()]);

        $doc = $this->export(318);

        $this->assertArrayNotHasKey('organisations', $doc);
        $this->assertSame([], $doc['organisation']['venues']);
        $this->assertSame([':cancelled' => 'https://schema.org/EventCancelled', ':organizer' => 318], $this->db->executed[0]['params']);
    }

    public function testUnknownOrNonPublicOrganizerIs404(): void
    {
        $this->loginAs('svc-lanparty', ['LPPS_EXPORT']);

        try {
            $this->export(999);
            $this->fail('expected 404');
        } catch (ApiException $e) {
            $this->assertSame(404, $e->status);
        }
    }

    public function testPresaleTicketsWhenNotYetReleased(): void
    {
        $this->loginAs('svc-lanparty', ['LPPS_EXPORT']);
        $this->db->on('/FROM events e/', [self::eventRow(['ticketsNotReleasedUntil' => '2099-01-01 09:00:00', 'priceOnDoor' => null, 'currency' => 'eur'])]);
        $this->db->on('/FROM organizers o WHERE o.id IN/', [self::organizerRow()]);

        $tickets = $this->export()['organisations'][0]['venues'][0]['events'][0]['tickets'];

        $this->assertSame([['name' => 'Advance', 'priceCurrency' => 'EUR', 'price' => 20, 'availability' => 'https://schema.org/PreSale', 'availabilityStarts' => '2099-01-01T09:00:00']], $tickets);
    }

    public function testXApiKeyHeaderIsATokenToo(): void
    {
        $this->assertSame('lanlist_svc_abc', TokenAuth::bearerFrom(['HTTP_X_API_KEY' => ' lanlist_svc_abc ']));
        $this->assertSame('bearer-wins', TokenAuth::bearerFrom(['HTTP_AUTHORIZATION' => 'Bearer bearer-wins', 'HTTP_X_API_KEY' => 'other']));
        $this->assertNull(TokenAuth::bearerFrom(['HTTP_X_API_KEY' => 'two words']));
        $this->assertSame('', TokenAuth::bearerFrom([]));
    }
}
