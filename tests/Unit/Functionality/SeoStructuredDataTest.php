<?php

declare(strict_types=1);

namespace Lanlist\Tests\Unit\Functionality;

use PHPUnit\Framework\TestCase;

/** What search engines get for an event: its name, description, country code and ticket offers. */
final class SeoStructuredDataTest extends TestCase
{
    private const EVENT_URL = 'https://lanlist.info/events/1-x';

    public static function setUpBeforeClass(): void
    {
        $functionality = dirname(__DIR__, 3) . '/public/includes/functionality/';
        require_once $functionality . 'countries.php';
        require_once $functionality . 'seo.php';
    }

    public function testTheOrganizerNameIsNotRepeated(): void
    {
        $this->assertSame('The Basement LAN 2027', seoEventDisplayName(['organizerTitle' => 'The Basement LAN', 'eventTitle' => 'The Basement LAN 2027']));
        $this->assertSame('ShinyLAN — Easter 2027', seoEventDisplayName(['organizerTitle' => 'ShinyLAN', 'eventTitle' => 'Easter 2027']));
        $this->assertSame('epic 44', seoEventDisplayName(['organizerTitle' => 'Epic', 'eventTitle' => 'epic 44']), 'case does not matter');
        $this->assertSame('Event: ShinyLAN - Easter 2027', seoEventPageTitle(['organizerTitle' => 'ShinyLAN', 'eventTitle' => 'Easter 2027']));
        $this->assertSame('Event: LAN party', seoEventPageTitle([]));
    }

    public function testWithoutABlurbTheDescriptionSaysWhereAndWhen(): void
    {
        $event = [
            'organizerTitle' => 'The Basement LAN', 'eventTitle' => 'The Basement LAN 2027', 'venueTitle' => 'Westhoes',
            'venueLocality' => 'Kerkrade', 'country' => 'Netherlands', 'dateStartHuman' => 'Fri 30th Apr 2027',
            'dateFinishHuman' => 'Sun 2nd May 2027', 'numberOfSeats' => 76, 'ageRestrictions' => 'Over 18s Only',
        ];
        $this->assertSame(
            'The Basement LAN 2027: a LAN party at Westhoes, Kerkrade, Netherlands. Fri 30th Apr 2027 – Sun 2nd May 2027. 76 seats. Over 18s Only.',
            seoEventMetaDescription($event)
        );
        $this->assertSame('Some LAN: a LAN party.', seoEventFactsDescription(['eventTitle' => 'Some LAN', 'country' => 'Unknown']));
        $this->assertSame('A blurb.', seoEventMetaDescription($event + ['blurb' => '<p>A blurb.</p>']));
    }

    public function testCountriesGetTheirIsoCode(): void
    {
        $this->assertSame('GB', lanlistCountryIsoCode('United Kingdom'));
        $this->assertSame('CZ', lanlistCountryIsoCode(' Czech Republic '));
        $this->assertNull(lanlistCountryIsoCode('Unknown'));
        $this->assertNull(lanlistCountryIsoCode(null));
    }

    public function testEachPricedTicketIsAnOffer(): void
    {
        $offers = seoEventOffers([
            'ticketStatus' => 'open', 'ticketUrl' => 'https://example.com/tickets',
            'tickets' => [
                ['title' => 'Full event', 'cost' => '55', 'currency' => 'gbp'],
                ['title' => 'Odd currency', 'cost' => '10', 'currency' => 'Kr'],
            ],
        ], self::EVENT_URL);

        $this->assertSame([[
            '@type' => 'Offer', 'url' => 'https://example.com/tickets', 'availability' => 'https://schema.org/InStock',
            'name' => 'Full event', 'price' => '55.00', 'priceCurrency' => 'GBP',
        ]], $offers, 'a price needs a real currency code');
    }

    public function testWithoutPricesTheTicketLinkAndStatusAreTheOffer(): void
    {
        $this->assertSame(
            [['@type' => 'Offer', 'url' => self::EVENT_URL, 'availability' => 'https://schema.org/SoldOut']],
            seoEventOffers(['ticketStatus' => 'sold_out', 'ticketUrl' => 'javascript:alert(1)', 'tickets' => []], self::EVENT_URL),
            'only http(s) ticket links'
        );
        $this->assertSame(
            [['@type' => 'Offer', 'url' => self::EVENT_URL, 'availability' => 'https://schema.org/PreOrder', 'validFrom' => '2027-02-01T00:00:00+01:00']],
            seoEventOffers(['ticketStatus' => 'not_released', 'ticketsNotReleasedUntil' => '2027-02-01 00:00:00', 'venueTimezone' => 'Europe/Paris'], self::EVENT_URL)
        );
        $this->assertSame([], seoEventOffers(['ticketStatus' => '', 'ticketUrl' => '', 'tickets' => []], self::EVENT_URL), 'nothing known, no offer');
    }

    public function testOnlyWebLinksArePublished(): void
    {
        $this->assertSame('https://www.shinylan.co.uk', seoExternalUrl(' https://www.shinylan.co.uk '));
        $this->assertSame('https://discord.gg/epiclan', seoExternalUrl('discord.gg/epiclan'), 'a missing scheme gets https://');
        $this->assertNull(seoExternalUrl('javascript:alert(1)'));
        $this->assertNull(seoExternalUrl('mailto:someone@example.com'));
        $this->assertNull(seoExternalUrl(''));
        $this->assertNull(seoExternalUrl(null));
    }

    public function testAddressesAndPositionsLeaveOutWhatIsUnknown(): void
    {
        $this->assertSame(
            ['@type' => 'PostalAddress', 'addressLocality' => 'Kettering', 'addressCountry' => 'GB'],
            seoPostalAddress('', 'Kettering', null, ' ', 'United Kingdom')
        );
        $this->assertNull(seoPostalAddress(null, null, null, null, 'Unknown'));
        $this->assertSame(['@type' => 'GeoCoordinates', 'latitude' => 52.3879, 'longitude' => -0.736696], seoGeoCoordinates('52.3879', '-0.736696'));
        $this->assertNull(seoGeoCoordinates('', '1'));
    }

    public function testBreadcrumbsAreNumberedFromTheTop(): void
    {
        $this->assertSame([
            '@context' => 'https://schema.org', '@type' => 'BreadcrumbList', 'itemListElement' => [
                ['@type' => 'ListItem', 'position' => 1, 'name' => 'lanlist.info', 'item' => 'https://lanlist.info/'],
                ['@type' => 'ListItem', 'position' => 2, 'name' => 'Venues', 'item' => 'https://lanlist.info/venues'],
            ],
        ], buildBreadcrumbJsonLd([['lanlist.info', 'https://lanlist.info/'], ['Venues', 'https://lanlist.info/venues']]));
    }
}
