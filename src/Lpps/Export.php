<?php

declare(strict_types=1);

namespace Lanlist\Lpps;

/**
 * Builds lanlist's LPPS v2.2 export (docs/lpps-syndication.md) from database rows: one document with
 * lanlist as "publisher", every organizer in "organisations", and "provenance" on each record saying
 * where it really came from.
 *
 * Mapping lanlist's single-choice event fields to LPPS bitsets is the reverse of the import mapping in
 * scripts/lpps_v2.py: a value with no LPPS equivalent is left out (not stated).
 */
final class Export
{
    public const SCHEMA_URL = 'https://raw.githubusercontent.com/jamesread/lan-party-publishing-standard/main/lan-party-publishing-standard-v2.schema';
    public const PUBLISHER_ID = 'lanlist.info';
    public const TERMS_URL = 'https://lanlist.info/contact';
    public const EVENT_CANCELLED = 'https://schema.org/EventCancelled';

    /** LPPS publisherUniqueId / publisher id format. */
    public const ID_PATTERN = '/^[A-Za-z0-9][A-Za-z0-9._:-]{0,63}$/';

    private const EVENT_STATUSES = [
        'https://schema.org/EventScheduled',
        'https://schema.org/EventCancelled',
        'https://schema.org/EventPostponed',
        'https://schema.org/EventMovedOnline',
        'https://schema.org/EventRescheduled',
    ];

    /** dataSleeping() codes → LPPS sleeping bitset (2 private, 4 shared, 8 camping). */
    private const SLEEPING = [0 => 0, 1 => 1, 2 => 2, 3 => 4, 4 => 12, 5 => 14, 6 => 4];

    /** dataAlcohol() codes → LPPS alcoholPolicy (1 not allowed, 2 BYOB, 4 sold on premises). */
    private const ALCOHOL = [0 => 1, 1 => 2, 2 => 4, 3 => 6];

    /** dataSmoking() codes → LPPS smokingPolicy: "Outside venue" = not allowed inside; 4 = indoor area. */
    private const SMOKING = [0 => 1, 1 => 4];

    /** Age restriction options → LPPS agePolicy; "Under 18s require parents consent" has no equivalent. */
    private const AGE = ['Over 18s Only' => 8, 'Under 18s must be accompanied' => 1];

    /** @param \Closure(string, array<string, mixed>): string $absoluteUrl urlAbsolute() */
    public function __construct(private readonly \Closure $absoluteUrl)
    {
    }

    /**
     * @param list<array<string, mixed>> $organizers organizer rows (o.*), in output order
     * @param list<array<string, mixed>> $events event rows with their venue as venue* columns, ordered by venue
     * @return array<string, mixed>
     */
    public function document(array $organizers, array $events, bool $aggregate = true): array
    {
        $eventsByOrganizer = [];
        foreach ($events as $event) {
            $eventsByOrganizer[(int) $event['organizer']][] = $event;
        }

        $organisations = array_map(fn (array $o): array => $this->organisation($o, $eventsByOrganizer[(int) $o['id']] ?? []), $organizers);

        $document = [
            '$schema' => self::SCHEMA_URL,
            'generator' => 'lanlist.info',
            'publisher' => [
                'id' => self::PUBLISHER_ID,
                'name' => 'lanlist.info',
                'url' => 'https://lanlist.info',
                'termsUrl' => self::TERMS_URL,
            ],
        ];

        if ($aggregate) {
            $document['organisations'] = $organisations;
        } else {
            $document['organisation'] = $organisations[0];
        }

        return $document;
    }

    /**
     * @param array<string, mixed> $o
     * @param list<array<string, mixed>> $events
     * @return array<string, mixed>
     */
    private function organisation(array $o, array $events): array
    {
        $venues = [];
        foreach ($events as $event) {
            $venueId = (int) $event['venueId'];
            if (!isset($venues[$venueId])) {
                $venues[$venueId] = $this->venue($event);
            }
            $venues[$venueId]['events'][] = $this->event($event);
        }

        return self::withoutNulls([
            'name' => $o['title'],
            'apiType' => 'Organisation',
            'apiVersion' => 2,
            'publisherUniqueId' => (int) $o['id'],
            'websiteUrl' => self::text($o['websiteUrl'] ?? null),
            'steamGroupUrl' => self::text($o['steamGroupUrl'] ?? null),
            'discordInviteUrl' => self::text($o['discordInviteUrl'] ?? null),
            'description' => self::text($o['blurb'] ?? null),
            'provenance' => $this->provenance($o, 'organizer', (int) $o['id']),
        ]) + ['venues' => array_values($venues)];
    }

    /**
     * @param array<string, mixed> $e an event row; its venue's columns are prefixed "venue"
     * @return array<string, mixed>
     */
    private function venue(array $e): array
    {
        $source = [];
        foreach (['sourceType', 'sourcePublisherId', 'sourceUniqueId', 'sourceUrl', 'sourceTermsUrl', 'sourceVia'] as $column) {
            $source[$column] = $e['venue' . ucfirst($column)] ?? null;
        }

        $country = lanlistCountryIsoCode(isset($e['venueCountry']) ? (string) $e['venueCountry'] : null);

        return self::withoutNulls([
            'name' => $e['venueTitle'],
            'apiType' => 'Venue',
            'apiVersion' => 2,
            'publisherUniqueId' => (int) $e['venueId'],
            'gpsLatitude' => isset($e['venueLat']) ? (float) $e['venueLat'] : null,
            'gpsLongitude' => isset($e['venueLng']) ? (float) $e['venueLng'] : null,
            'countryCode' => $country,
            'provenance' => $this->provenance($source, 'venue', (int) $e['venueId']),
        ]) + ['events' => []];
    }

    /**
     * @param array<string, mixed> $e
     * @return array<string, mixed>
     */
    private function event(array $e): array
    {
        $status = in_array($e['eventStatus'] ?? null, self::EVENT_STATUSES, true) ? $e['eventStatus'] : null;

        return self::withoutNulls([
            'name' => $e['title'],
            'apiType' => 'Event',
            'apiVersion' => 2,
            'publisherUniqueId' => (int) $e['id'],
            'url' => self::text($e['website'] ?? null) ?? ($this->absoluteUrl)('event', ['id' => (int) $e['id'], 'title' => (string) $e['title']]),
            'eventStatus' => $status,
            'startDate' => self::dateTime($e['dateStart'] ?? null),
            'endDate' => self::dateTime($e['dateFinish'] ?? null),
            'maximumAttendeeCapacity' => self::int($e['numberOfSeats'] ?? null),
            'tickets' => $this->tickets($e),
            'sleeping' => self::lookup(self::SLEEPING, $e['sleeping'] ?? null),
            'hasShowers' => self::showers($e['showers'] ?? null),
            'alcoholPolicy' => self::lookup(self::ALCOHOL, $e['alcohol'] ?? null),
            'smokingPolicy' => self::lookup(self::SMOKING, $e['smoking'] ?? null),
            'agePolicy' => self::AGE[(string) ($e['ageRestrictions'] ?? '')] ?? null,
            'networkConnectionMbps' => self::int($e['networkMbps'] ?? null),
            'internetConnectionMbps' => self::int($e['internetMbps'] ?? null),
            'description' => self::text($e['blurb'] ?? null),
            'provenance' => $this->provenance($e, 'event', (int) $e['id']),
        ]);
    }

    /**
     * lanlist keeps an advance and an on-the-door price: each becomes a ticket type. Advance tickets
     * not on sale yet (ticketsNotReleasedUntil in the future) are PreSale.
     *
     * @param array<string, mixed> $e
     * @return list<array<string, mixed>>|null
     */
    private function tickets(array $e): ?array
    {
        $currency = preg_match('/^[A-Z]{3}$/', strtoupper(trim((string) ($e['currency'] ?? '')))) ? strtoupper(trim((string) $e['currency'])) : null;
        $releasedAt = self::dateTime($e['ticketsNotReleasedUntil'] ?? null);
        $presale = $releasedAt !== null && $releasedAt > date('Y-m-d\TH:i:s');
        $tickets = [];

        if (isset($e['priceInAdv']) && $e['priceInAdv'] !== '') {
            $tickets[] = self::withoutNulls([
                'name' => 'Advance',
                'priceCurrency' => $currency,
                'price' => (float) $e['priceInAdv'],
                'availability' => $presale ? 'https://schema.org/PreSale' : 'https://schema.org/InStock',
                'availabilityStarts' => $presale ? $releasedAt : null,
            ]);
        }

        if (isset($e['priceOnDoor']) && $e['priceOnDoor'] !== '') {
            $tickets[] = self::withoutNulls([
                'name' => 'On the door',
                'priceCurrency' => $currency,
                'price' => (float) $e['priceOnDoor'],
                'availability' => 'https://schema.org/InStoreOnly',
            ]);
        }

        return $tickets === [] ? null : $tickets;
    }

    /**
     * The record's provenance: rows entered on lanlist originate here; rows from an organizer's feed or
     * a peer keep their origin, with lanlist appended to "via".
     *
     * @param array<string, mixed> $row with source* columns
     * @param string|null $route url() route for a lanlist page about the record, if it has one
     * @return array<string, mixed>
     */
    public function provenance(array $row, ?string $route, int $lanlistId): array
    {
        $type = (string) ($row['sourceType'] ?? 'manual');
        $originId = self::text($row['sourcePublisherId'] ?? null);
        $originUniqueId = self::text($row['sourceUniqueId'] ?? null);

        // A source the standard can't express (the import only stores valid ids, so this is old or
        // hand-edited data) is exported as lanlist's own record rather than as an invalid document.
        $valid = static fn (?string $id): bool => $id !== null && preg_match(self::ID_PATTERN, $id) === 1;

        if ($type === 'manual' || !$valid($originId) || !$valid($originUniqueId) || $originId === self::PUBLISHER_ID) {
            return self::withoutNulls([
                'originPublisherId' => self::PUBLISHER_ID,
                'originUniqueId' => $lanlistId,
                'originUrl' => $route === null ? null : ($this->absoluteUrl)($route, ['id' => $lanlistId]),
                'originTermsUrl' => self::TERMS_URL,
            ]) + ['via' => []];
        }

        $via = json_decode((string) ($row['sourceVia'] ?? ''), true);
        $via = is_array($via) ? array_values(array_filter($via, static fn ($v): bool => is_string($v) && $valid($v) && $v !== self::PUBLISHER_ID && $v !== $originId)) : [];
        $via[] = self::PUBLISHER_ID;

        return self::withoutNulls([
            'originPublisherId' => $originId,
            'originUniqueId' => ctype_digit($originUniqueId) && strlen($originUniqueId) < 19 ? (int) $originUniqueId : $originUniqueId,
            'originUrl' => self::text($row['sourceUrl'] ?? null),
            'originTermsUrl' => self::text($row['sourceTermsUrl'] ?? null),
        ]) + ['via' => array_values(array_unique($via))];
    }

    /** @param array<int, int> $map */
    private static function lookup(array $map, mixed $value): ?int
    {
        if ($value === null || $value === '' || !is_numeric($value)) {
            return null;
        }

        return $map[(int) $value] ?? null;
    }

    private static function showers(mixed $value): ?bool
    {
        if ($value === null || $value === '' || !is_numeric($value)) {
            return null;
        }

        return (int) $value > 0;
    }

    private static function int(mixed $value): ?int
    {
        return $value === null || $value === '' || !is_numeric($value) ? null : (int) $value;
    }

    private static function text(mixed $value): ?string
    {
        $text = trim((string) ($value ?? ''));

        return $text === '' ? null : $text;
    }

    private static function dateTime(mixed $value): ?string
    {
        $text = trim((string) ($value ?? ''));
        if (!preg_match('/^(\d{4}-\d{2}-\d{2})[ T](\d{2}:\d{2}:\d{2})/', $text, $m) || str_starts_with($text, '0000')) {
            return null;
        }

        return $m[1] . 'T' . $m[2];
    }

    /**
     * @param array<string, mixed> $values
     * @return array<string, mixed>
     */
    private static function withoutNulls(array $values): array
    {
        return array_filter($values, static fn ($v): bool => $v !== null);
    }
}
