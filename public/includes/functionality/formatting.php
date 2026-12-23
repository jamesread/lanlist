<?php

/*
 * Small formatting helpers for pages and templates.
 * Loaded by misc.php.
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

/**
 * A datetime as "Just now", "5 minutes ago", "3 hours ago", "Yesterday" or "4 days ago" when it is within
 * the last 7 days; older (or future) dates as "2026-11-02 14:05". Empty or zero dates give $never.
 * Smarty: {$user.lastLogin|relative_date:'Never'}.
 */
function lanlistRelativeDate(?string $datetime, string $never = 'Never', ?int $now = null): string
{
    if ($datetime === null || trim($datetime) === '' || str_starts_with($datetime, '0000')) {
        return $never;
    }

    $ts = strtotime($datetime);
    if ($ts === false) {
        return $datetime;
    }

    $now ??= time();
    $seconds = $now - $ts;

    if ($seconds < 0 || $seconds >= 7 * 86400) {
        return date('Y-m-d H:i', $ts);
    }

    if ($seconds < 60) {
        return 'Just now';
    }

    if ($seconds < 3600) {
        $minutes = intdiv($seconds, 60);
        return $minutes . ' minute' . ($minutes === 1 ? '' : 's') . ' ago';
    }

    // Days by calendar date, so 23:00 last night is "Yesterday" even if it is under 24 hours ago.
    $days = (int) (new DateTimeImmutable('@' . $now))->setTimezone(new DateTimeZone(date_default_timezone_get()))->setTime(0, 0)
        ->diff((new DateTimeImmutable('@' . $ts))->setTimezone(new DateTimeZone(date_default_timezone_get()))->setTime(0, 0))->days;

    if ($days === 0) {
        $hours = intdiv($seconds, 3600);
        return $hours . ' hour' . ($hours === 1 ? '' : 's') . ' ago';
    }

    return $days === 1 ? 'Yesterday' : $days . ' days ago';
}
