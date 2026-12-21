<?php

declare(strict_types=1);

namespace Lanlist\Tests\Http;

use Lanlist\Tests\Support\AppTestCase;
use Lanlist\Tests\Support\TestServer;

/**
 * api.php?function=events in each format. The rows are live data, so this checks
 * the shape of each format and that the formats agree, not exact bytes.
 */
final class ApiTest extends AppTestCase
{
    private const EVENTS = '/api.php?function=events&format=';

    /** @return list<array<string, mixed>> */
    private function eventsJson(string $extra = ''): array
    {
        $r = $this->get(self::EVENTS . 'json' . $extra);

        $this->assertSame(200, $r->status);
        $this->assertSame('text/plain', $r->contentType());

        $events = json_decode($r->body, true, flags: JSON_THROW_ON_ERROR);
        $this->assertIsList($events);

        return $events;
    }

    public function testJsonFeed(): void
    {
        $events = $this->eventsJson();
        $this->assertNotEmpty($events, 'There are upcoming published events in the DB.');

        foreach ($events as $event) {
            $this->assertSame(['id', 'title', 'dateStart', 'dateFinish', 'organizer'], array_keys($event));
            $this->assertGreaterThan(time() - 86400, strtotime($event['dateFinish']), 'upcoming only');
        }

        $ids = array_column($events, 'id');
        $this->assertNotContains((string) self::EVENT_UNPUBLISHED, $ids, 'unpublished events are not listed');
        $this->assertNotContains((string) self::EVENT_PUBLISHED, $ids, 'sandbox organizer events are not listed');
    }

    public function testIncludePastListsMore(): void
    {
        $this->assertGreaterThan(count($this->eventsJson()), count($this->eventsJson('&includePast=1')));
    }

    public function testRssFeed(): void
    {
        $r = $this->get(self::EVENTS . 'rss');

        $this->assertSame(200, $r->status);
        $this->assertSame('application/rss+xml', $r->contentType());

        $xml = new \SimpleXMLElement($r->body);
        $this->assertSame('2.0', (string) $xml['version']);
        $this->assertSame('lanlist.info - A list of LAN parties', (string) $xml->channel->title);
        $this->assertSame('https://lanlist.info/', (string) $xml->channel->link);

        $guids = [];
        foreach ($xml->channel->item as $item) {
            // The guid keeps the old URL, so feed readers don't see every item as new; the link is friendly via the router.
            $this->assertMatchesRegularExpression('#^https://lanlist\.info/viewEvent\.php\?id=(\d+)$#', (string) $item->guid);
            $id = substr((string) $item->guid, strlen('https://lanlist.info/viewEvent.php?id='));
            $link = TestServer::usesRouter()
                ? '#^https://lanlist\.info/events/' . $id . '(-[a-z0-9-]+)?$#'
                : '#^' . preg_quote((string) $item->guid, '#') . '$#';
            $this->assertMatchesRegularExpression($link, (string) $item->link);
            $guids[] = (string) $item->guid;
        }

        $expected = array_map(static fn (array $e): string => 'https://lanlist.info/viewEvent.php?id=' . $e['id'], $this->eventsJson());
        $this->assertSame($expected, $guids);
    }

    public function testIcalFeed(): void
    {
        $r = $this->get(self::EVENTS . 'ical');

        $this->assertSame(200, $r->status);
        $this->assertSame('text/calendar', $r->contentType());
        $this->assertSame('inline; filename="lanlist.info.ics"', $r->header('content-disposition'));
        $this->assertStringStartsWith("BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//lanlist/hacks//NO\r\n", $r->body);
        $this->assertStringEndsWith("END:VCALENDAR\r\n", $r->body);

        $events = $this->eventsJson();
        $this->assertSame(count($events), substr_count($r->body, "BEGIN:VEVENT\r\n"));
        foreach ($events as $event) {
            $this->assertStringContainsString('UUID:event' . $event['id'] . "@lanlist.info\r\n", $r->body);
        }
    }

    public function testCsvFeed(): void
    {
        $r = $this->get(self::EVENTS . 'csv');

        $this->assertSame(200, $r->status);
        $this->assertSame('text/plain', $r->contentType());

        $expected = '';
        foreach ($this->eventsJson() as $event) {
            $expected .= implode(', ', $event) . "\n";
        }

        $this->assertSame($expected, $r->body);
    }

    public function testLogsCsvForAdmin(): void
    {
        $r = $this->get('/api.php?function=logs&format=csv', self::ADMIN);

        $this->assertSame(200, $r->status);
        $this->assertSame('text/plain', $r->contentType());
        $this->assertNotSame('', $r->body);
    }
}
