<?php

declare(strict_types=1);

namespace Lanlist\Api;

/** The legacy app's globals and function files, for code in src/ that still uses them. */
final class App
{
    /** The DB handle common.php made (a libAllure\Database; a recording fake in unit tests). */
    public static function db(): object
    {
        return $GLOBALS['db'];
    }

    /** Load public/includes/functionality/$file, as the pages do with require_once. */
    public static function load(string $file): void
    {
        require_once dirname(__DIR__, 2) . '/public/includes/functionality/' . $file;
    }
}
