<?php

declare(strict_types=1);

namespace Lanlist\Tests\Unit\Api;

use Lanlist\Api\V1\FeedsController;
use Lanlist\Tests\Support\ActionTestCase;

/** Feed output from titles that need escaping (an "&" in an event title once made the RSS feed fatal). */
final class FeedsControllerTest extends ActionTestCase
{
    public function testRssEscapesTitles(): void
    {
        $rss = new \ReflectionMethod(FeedsController::class, 'rss');
        $xml = $rss->invoke(new FeedsController(), [
            ['id' => 858, 'title' => 'Tabletop Weekender & LAN <2027> &amp;', 'dateStart' => '2027-03-05 18:00:00', 'dateFinish' => '2027-03-07 12:00:00', 'organizer' => 'EPIC.LAN'],
        ], 'https://lanlist.info');

        $doc = new \DOMDocument();
        $this->assertTrue($doc->loadXML($xml), 'well-formed XML');
        $this->assertSame('Tabletop Weekender & LAN <2027> &amp;', $doc->getElementsByTagName('item')->item(0)->getElementsByTagName('title')->item(0)->textContent);
    }
}
