<?php

declare(strict_types=1);

namespace Lanlist\Api\V1;

use Lanlist\Api\App;
use Lanlist\Api\Auth;
use Lanlist\Api\Result;
use Lanlist\Routing\Urls;

/**
 * The event feeds and the logs export (were api.php?function=events|logs&format=...).
 * The output is byte-for-byte what api.php sent, so feed readers see no change: the RSS self link
 * and each item's <guid> stay the old URLs.
 */
final class FeedsController
{
    public const EVENT_FORMATS = ['json', 'rss', 'ical', 'csv'];
    public const LOG_FORMATS = ['csv'];

    public function events(string $format, bool $includePast): Result
    {
        $sql = 'SELECT e.id, e.title, e.dateStart, e.dateFinish, o.title AS organizer, e.datePrecision, v.title AS venueTitle, v.streetAddress AS venueStreetAddress, v.locality AS venueLocality, v.region AS venueRegion, v.postalCode AS venuePostalCode, v.country AS venueCountry FROM events e LEFT JOIN organizers o ON e.organizer = o.id LEFT JOIN venues v ON e.venue = v.id WHERE e.published = 1'
            . ($includePast ? '' : ' AND e.dateFinish > now()')
            . lanlistSqlPublicOrganizerVisible('o');

        $events = App::db()->query($sql)->fetchAll();
        $siteOrigin = rtrim(SITE_BASE_URL, '/');

        if ($format !== 'ical') {
            // The JSON, CSV and RSS feeds keep their columns; only iCal uses the precision and venue.
            $events = array_map(static fn (array $event): array => array_intersect_key($event, array_flip(['id', 'title', 'dateStart', 'dateFinish', 'organizer'])), $events);
        }

        switch ($format) {
            case 'json':
                return Result::raw((string) json_encode($events), ['Content-Type' => 'text/plain']);
            case 'rss':
                return Result::raw($this->rss($events, $siteOrigin), ['Content-Type' => 'application/rss+xml']);
            case 'ical':
                return Result::raw($this->ical($events, $siteOrigin), [
                    'Content-Type' => 'text/calendar',
                    'Content-Disposition' => 'inline; filename="lanlist.info.ics"',
                ]);
            case 'csv':
                $body = '';
                foreach ($events as $event) {
                    $body .= implode(', ', $event) . "\n";
                }

                return Result::raw($body, ['Content-Type' => 'text/plain']);
        }

        throw new \Exception('Format not supported: ' . $format);
    }

    public function logs(string $format): Result
    {
        if ($format !== 'csv') {
            throw new \Exception('Format not supported.');
        }

        Auth::requirePriv('VIEW_LOGS');

        $sql = 'SELECT l.id, l.timestamp, l.priority, l.eventType, l.relatedUser, l.relatedOrganizer, l.content FROM logs l ORDER BY id DESC LIMIT 3000';
        $body = '';
        foreach (App::db()->query($sql)->fetchAll() as $log) {
            $line = '';
            foreach ($log as $element) {
                $line .= '"' . $element . '", ';
            }
            $body .= $line . "\n";
        }

        return Result::raw($body, [
            'Content-Type' => 'text/plain',
            'Content-Disposition' => 'inline; filename = "lanlist.info Logs.csv";',
        ]);
    }

    /** @param list<array<string, mixed>> $events */
    private function rss(array $events, string $siteOrigin): string
    {
        $doc = new \DOMDocument('1.0');
        $doc->formatOutput = true;
        $elRss = $doc->appendChild($doc->createElement('rss'));
        $elRss->setAttribute('version', '2.0');
        $elRss->setAttribute('xmlns:atom', 'http://www.w3.org/2005/Atom');
        $elChannel = $elRss->appendChild($doc->createElement('channel'));
        $elAtomSelf = $doc->createElement('atom:link');
        $elAtomSelf->setAttribute('rel', 'self');
        $elAtomSelf->setAttribute('href', $siteOrigin . '/api.php?function=events&format=rss');
        $elAtomSelf->setAttribute('type', 'application/rss+xml');
        $elChannel->appendChild($elAtomSelf);
        $elChannel->appendChild($doc->createElement('title'))->textContent = SITE_TITLE . ' - A list of LAN parties';
        $elChannel->appendChild($doc->createElement('description'))->textContent = 'A list of LAN parties.';
        $elChannel->appendChild($doc->createElement('link'))->textContent = $siteOrigin . '/';
        $elChannel->appendChild($doc->createElement('lastBuildDate'))->textContent = date(DATE_RSS);
        $elChannel->appendChild($doc->createElement('pubDate'))->textContent = date(DATE_RSS);

        foreach ($events as $event) {
            $elItem = $elChannel->appendChild($doc->createElement('item'));

            $elItem->appendChild($doc->createElement('title'))->textContent = $event['title'];
            $elItem->appendChild($doc->createElement('link'))->textContent = Urls::absolute($siteOrigin, 'event', ['id' => $event['id'], 'title' => $event['title']]);
            // The guid stays the old URL: feed readers use it to tell items apart.
            $elItem->appendChild($doc->createElement('guid'))->textContent = $siteOrigin . '/viewEvent.php?id=' . $event['id'];
            $elItem->appendChild($doc->createElement('pubDate'))->textContent = date(DATE_RSS, strtotime($event['dateStart']));
        }

        return (string) $doc->saveXML();
    }

    /** @param list<array<string, mixed>> $events */
    private function ical(array $events, string $siteOrigin): string
    {
        $siteHost = (string) parse_url($siteOrigin, PHP_URL_HOST);
        if ($siteHost === '') {
            $siteHost = 'lanlist.info';
        }
        $dateFormat = 'Ymd\THi00'; // 24-hour: 'h' gave 4am for a 4pm start

        $s = "BEGIN:VCALENDAR\r\nVERSION:2.0\r\n";
        $s .= "PRODID:-//lanlist/hacks//NO\r\n";
        $s .= 'SUMMARY:' . SITE_TITLE . " - A list of LAN Parties\r\n";
        $s .= 'X-WR-CALNAME;VALUE=TEXT:' . SITE_TITLE . "\r\n";
        $s .= "METHOD:PUBLISH\r\n";
        $s .= "CALSCALE:GREGORIAN\r\n";

        foreach ($events as $event) {
            $url = Urls::absolute($siteOrigin, 'event', ['id' => $event['id'], 'title' => $event['title']]);

            $s .= "BEGIN:VEVENT\r\n";
            $s .= 'DTSTAMP:' . date($dateFormat, strtotime($event['dateStart'])) . "\r\n";
            if (($event['datePrecision'] ?? 'datetime') === 'date') {
                // Hours not announced: an all-day event; DTEND is the day after the last day.
                $s .= 'DTSTART;VALUE=DATE:' . date('Ymd', strtotime($event['dateStart'])) . "\r\n";
                $s .= 'DTEND;VALUE=DATE:' . date('Ymd', strtotime(substr($event['dateFinish'], 0, 10) . ' +1 day')) . "\r\n";
            } else {
                $s .= 'DTSTART:' . date($dateFormat, strtotime($event['dateStart'])) . "\r\n";
                $s .= 'DTEND:' . date($dateFormat, strtotime($event['dateFinish'])) . "\r\n";
            }
            $s .= 'DESCRIPTION: Title: ' . $event['title'] . ', Organizer: ' . $event['organizer'] . ' URL: ' . $url . " \r\n";
            $s .= 'URL: ' . $url . "\r\n";
            $location = implode(', ', array_filter([(string) $event['venueTitle'], lanlistVenueAddressLine($event, 'venue'), (string) $event['venueCountry']], static fn (string $p): bool => trim($p) !== ''));
            if ($location !== '') {
                $s .= 'LOCATION:' . self::icalText($location) . "\r\n";
            }
            $s .= 'SUMMARY:' . $event['organizer'] . ' - ' . $event['title'] . "\r\n";
            $s .= 'UUID:event' . $event['id'] . '@' . $siteHost . "\r\n";
            $s .= "STATUS: CONFIRMED\r\n";
            $s .= "END:VEVENT\r\n";
        }

        return $s . "END:VCALENDAR\r\n";
    }

    /** Escapes text for an iCalendar value (RFC 5545 3.3.11). */
    private static function icalText(string $text): string
    {
        return str_replace(['\\', ';', ',', "\r\n", "\n", "\r"], ['\\\\', '\\;', '\\,', '\\n', '\\n', ''], $text);
    }
}
