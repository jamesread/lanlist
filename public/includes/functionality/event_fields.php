<?php

/*
 * Event fields with fixed choices (sleeping, showers, ...), currency and prices.
 * Loaded by misc.php.
 */

use libAllure\ElementAutoSelect;

function floatToMoney($value, $currency = 'GBP')
{
    if (empty($value) || $value == 0) {
        return '?';
    } else {
        if ($value % 10 != 0) {
            $value = number_format($value, 2);
        }
    }

    switch ($currency) {
        case '':
        case 'GBP':
            return '<span class = "currency">&pound;' . $value . '</span>';
        case 'SEK':
        default:
            return $value . ' ' . htmlspecialchars((string) $currency, ENT_QUOTES, 'UTF-8');
    }
}

function dataShowers()
{
    return [
        '' => 'Unknown',
        0 => 'Not at venue',
        1 => 'Available at venue',
        2 => 'Included in private rooms',
    ];
}

function dataSmoking()
{
    return [
        '' => 'Unknown',
        0 => 'Outside venue',
        1 => 'Smoking area in venue',
    ];
}

function dataAlcohol()
{
    return [
        '' => 'Unknown',
        0 => 'Not allowed at the event',
        1 => 'Bring your own alcohol',
        2 => 'Bar at the venue',
        3 => 'Bar at the venue, and bring your own alcohol',
    ];
}

function dataSleeping()
{
    return [
        '' => 'Unknown',
        0 => 'Not arranged by organizer',
        1 => 'Not an overnight Event',
        2 => 'Private rooms at venue',
        3 => 'Indoors at venue',
        4 => 'Indoors and camping at venue',
        5 => 'Indoors, camping and private rooms at venue',
        6 => 'Indoors at venue. Camping and hotels nearby',
    ];
}

function lookupField($key, $type)
{
    // PHP 8.1+ deprecates null array offsets; treat null as the "Unknown" key.
    if ($key === null) {
        $key = '';
    }

    switch ($type) {
        case 'sleeping':
            return dataSleeping()[$key];
        case 'showers':
            return dataShowers()[$key];
        case 'alcohol':
            return dataAlcohol()[$key];
        case 'smoking':
            return dataSmoking()[$key];
        case 'datePrecision':
            return dataDatePrecisions()[$key] ?? null;
        case 'ticketStatus':
            return dataTicketStatuses()[$key] ?? null;
    }

    return 'Unknown field type: ' . $type;
}

function getElementCurrency($val)
{
    $el = new ElementAutoSelect('currency', 'Currency', $val, 'GBP, USD, EUR, etc');
    $el->addOption('GBP (&pound; - UK, etc)', 'GBP');
    $el->addOption('USD ($ - America, etc)', 'USD');
    $el->addOption('AUD ($ - Austrialia, etc)', 'AUD');
    $el->addOption('SEK (Sweden)', 'SEK');
    $el->addOption('ISK (Iceland)', 'ISK');
    $el->addOption('EUR (&euro; - Europe, etc)', 'EUR');
    $el->addOption('CHF (Swiss franc)', 'CHF');

    return $el;
}

/** How exact an event's dates are (events.datePrecision): 'date' means the hours are not announced. */
function dataDatePrecisions(): array
{
    return [
        'datetime' => 'Dates and times',
        'date' => 'Dates only (times not announced)',
    ];
}

/** Where ticket sales stand (events.ticketStatus); '' (NULL) is not known. */
function dataTicketStatuses(): array
{
    return [
        '' => 'Unknown',
        'not_released' => 'Not released yet',
        'open' => 'On sale',
        'sold_out' => 'Sold out',
        'closed' => 'Sales closed',
    ];
}

/** Ticket statuses that mean prices no longer matter, so the "No tickets defined" check passes. */
const LANLIST_TICKET_STATUSES_WITHOUT_PRICES = ['sold_out', 'closed'];

/** True when the event's hours are known (events.datePrecision is not 'date'). */
function lanlistEventHasTimes(array $event): bool
{
    return ($event['datePrecision'] ?? 'datetime') !== 'date';
}

/** "Sat 4th Apr 2027 6:00pm", or without the time when the event's hours are not announced. */
function lanlistFormatEventDateTime(string $date, array $event): string
{
    return date_format(date_create($date), lanlistEventHasTimes($event) ? 'D jS M Y g:ia' : 'D jS M Y');
}

/**
 * The IANA time zone for a country as the site names it (FormHelpers::getCountryList()), when the
 * country keeps one time: it has one zone, or all its zones keep the same offsets all year (Germany).
 * Null otherwise (the United States, Australia), or when intl does not know the name.
 */
function lanlistTimezoneForCountry(string $country): ?string
{
    static $byCountry = null;

    if ($byCountry === null) {
        $byCountry = [];
        if (class_exists('Locale')) {
            foreach (DateTimeZone::listIdentifiers() as $id) {
                $code = (new DateTimeZone($id))->getLocation()['country_code'] ?? '??';
                if ($code !== '??') {
                    $byCountry[\Locale::getDisplayRegion('-' . $code, 'en')][] = $id;
                }
            }
        }
    }

    $zones = $byCountry[$country] ?? [];
    if ($zones === []) {
        return null;
    }

    $year = (int) gmdate('Y');
    $offsets = static function (string $zone) use ($year): string {
        $tz = new DateTimeZone($zone);

        return implode(',', array_map(
            static fn (string $day): int => $tz->getOffset(new DateTimeImmutable($year . '-' . $day . ' 12:00', new DateTimeZone('UTC'))),
            ['01-15', '04-15', '07-15', '10-15']
        ));
    };
    $first = $offsets($zones[0]);
    foreach ($zones as $zone) {
        if ($offsets($zone) !== $first) {
            return null;
        }
    }

    return $zones[0];
}
