<?php

declare(strict_types=1);

namespace Lanlist\Tests\Support;

/** Read-only access to the shared DB, for looking up text a page should show. */
final class Db
{
    private static ?\PDO $pdo = null;

    public static function value(string $sql): string
    {
        if (self::$pdo === null) {
            $config = (string) file_get_contents(dirname(__DIR__, 2) . '/public/includes/config.php');
            $get = static function (string $name) use ($config): string {
                if (!preg_match('/define\(\s*\'' . $name . '\'\s*,\s*([\'"])(.*?)\1\s*\)/', $config, $m)) {
                    throw new \RuntimeException('Not in config.php: ' . $name);
                }

                return $m[2];
            };

            self::$pdo = new \PDO($get('DB_DSN'), $get('DB_USER'), $get('DB_PASS'), [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
            self::$pdo->exec('SET SESSION TRANSACTION READ ONLY');
        }

        $value = self::$pdo->query($sql)->fetchColumn();

        if ($value === false) {
            throw new \RuntimeException('No row for: ' . $sql);
        }

        return (string) $value;
    }
}
