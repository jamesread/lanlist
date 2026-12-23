<?php

use libAllure\Session;
use libAllure\DatabaseFactory;
use libAllure\ErrorHandler;
use libAllure\ElementAutoSelect;
use libAllure\Logger;

// Split out of this file, one area per file:
require_once __DIR__ . '/email.php';
require_once __DIR__ . '/email_preferences.php';
require_once __DIR__ . '/logs.php';
require_once __DIR__ . '/organizer_images.php';
require_once __DIR__ . '/countries.php';
require_once __DIR__ . '/events.php';

function getCountJoinRequests()
{
    $sql = 'SELECT count(j.id) as count FROM organization_join_requests j';
    $stmt = DatabaseFactory::getInstance()->prepare($sql);
    $stmt->execute();
    $row = $stmt->fetchRowNotNull();
    $countJoinRequests = $row['count'];

    return $countJoinRequests;
}

function htmlify($input)
{
    if ($input == null) {
        return '';
    }

    return nl2br(htmlentities(stripslashes($input)));
}

/**
 * Adds steamGroupHref / discordInviteHref for templates when platform URLs are set.
 *
 * @param array<string, mixed> $row
 */
function applyOrganizerPlatformInviteHrefs(array &$row): void
{
    $row['steamGroupHref'] = '';
    $row['discordInviteHref'] = '';

    if (!empty($row['steamGroupUrl'])) {
        $href = trim((string) $row['steamGroupUrl']);
        if (strpos($href, 'http://') !== 0 && strpos($href, 'https://') !== 0) {
            $href = 'https://' . $href;
        }
        $row['steamGroupHref'] = htmlspecialchars($href, ENT_QUOTES, 'UTF-8');
    }
    if (!empty($row['discordInviteUrl'])) {
        $href = trim((string) $row['discordInviteUrl']);
        if (strpos($href, 'http://') !== 0 && strpos($href, 'https://') !== 0) {
            $href = 'https://' . $href;
        }
        $row['discordInviteHref'] = htmlspecialchars($href, ENT_QUOTES, 'UTF-8');
    }
}

function floatToMoney($value, $currency = '£')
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
        case 'GBP': return '<span class = "currency">&pound;' . $value . '</span>';
        case 'SEK':
        default:
            return $value . ' ' . $currency;
    }
}

function issetor(&$v, $default = 'Unknown')
{
    return empty($v) ? $default : $v;
}

function tplBoolToString($arguments, $smarty)
{
    if (!isset($arguments['test'])) {
        $smarty->trigger_error('The test argument is required.');
    }

    $onTrue = isset($arguments['onTrue']) ? $arguments['onTrue'] : 'Yes';
    $onFalse = isset($arguments['onFalse']) ? $arguments['onFalse'] : 'No';
    $onNull = isset($arguments['onNull']) ? $arguments['onNull'] : 'Unknown';

    return boolToString($arguments['test'], $onTrue, $onFalse, $onNull);
}

function boolToString($test, $onTrue = 'Yes', $onFalse = 'No', $onNull = 'Unknown')
{
    if ($test == null || strlen($test) == 0) {
        return $onNull;
    }

    if ($test) {
        return $onTrue;
    } else {
        return $onFalse;
    }
}

function requirePriv($ident)
{
    if (!Session::isLoggedIn()) {
        redirect(url('login'), 'You need to login to access this part of the site.');
    }

    if (!Session::getUser()->hasPriv($ident)) {
        throw new \libAllure\exceptions\SimpleFatalError('You dont have the ' . $ident . ' permission.');
    }
}

function startSidebar()
{
    define('SIDEBAROUTPUT', 1);
    echo '</div></main><aside>';
}

function redirect($url, $reason)
{
    define('REDIRECT', $url);
    if (!in_array('includes/widgets/header.php', get_included_files())) {
        require_once 'includes/widgets/header.minimal.php';
    }

    echo '<h1>Redirecting: ' . htmlspecialchars((string)$reason, ENT_QUOTES, 'UTF-8') . '</h1>';
    echo '<p style = "text-align: center">You are being redirected to <a href = "' . htmlspecialchars((string)$url, ENT_QUOTES, 'UTF-8') . '">here</a>.</p>';

    require_once 'includes/widgets/footer.minimal.php';
}

/*
 * Flattening a multi-dimensional array into a
 * single-dimensional one. The resulting keys are a
 * string-separated list of the original keys:
 *
 * a[x][y][z] becomes a[implode(sep, array(x,y,z))]
 */
function array_flatten($array)
{
    $result = array();
    $stack = array();
    array_push($stack, array("", $array));

    while (count($stack) > 0) {
        list($prefix, $array) = array_pop($stack);

        foreach ($array as $key => $value) {
            $new_key = $prefix . strval($key);

            if (is_array($value)) {
                array_push($stack, array($new_key . '.', $value));
            } else {
                $result[$new_key] = $value;
            }
        }
    }

    return $result;
}

function addHistoryLink($url, $title)
{
    if (!Session::isLoggedIn()) {
        return;
    }

    if (!isset($_SESSION['history'])) {
        $_SESSION['history'] = array();
    }

    $_SESSION['history'] = array_slice($_SESSION['history'], -7, 7);

    $_SESSION['history'][] = array(
        "url" => $url,
        "title" => $title
    );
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

function dataAlcohol() {
    return [
        '' => 'Unknown',
        0 => 'Not allowed at the event',
        1 => 'Bring your own alcohol',
        2 => 'Bar at the venue',
        3 => 'Bar at the venue, and bring your own alcohol',
    ];
}

function dataSleeping() {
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

function lookupField($key, $type) {
    // PHP 8.1+ deprecates null array offsets; treat null as the "Unknown" key.
    if ($key === null) {
        $key = '';
    }

    switch ($type) {
    case 'sleeping': return dataSleeping()[$key];
    case 'showers': return dataShowers()[$key];
    case 'alcohol': return dataAlcohol()[$key];
    case 'smoking': return dataSmoking()[$key];
    }

    return 'Unknown field type: ' . $type;
    var_dump($a, $b); exit;
}

function outputJson($v) {
    header('Content-Type: application/json');

    echo json_encode($v);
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

