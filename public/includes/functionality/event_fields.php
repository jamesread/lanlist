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
