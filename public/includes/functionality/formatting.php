<?php

/*
 * Small formatting helpers for pages and templates.
 * Loaded for every page by misc.php.
 */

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
