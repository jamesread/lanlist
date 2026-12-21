<?php

declare(strict_types=1);

namespace Lanlist\Tests\Inventory;

use PHPUnit\Framework\TestCase;

/**
 * Keeps tests/fixtures/legacy_urls.php complete: every entry script in public/, and every
 * `script.php?param=` link written in the templates, PHP and JS, must have a test case.
 * A new page or link with no test fails here, so the routing migration cannot miss it.
 */
final class UrlInventoryTest extends TestCase
{
    /**
     * Links found in the source that are deliberately not requested by the HTTP tests.
     * Each one changes data on a GET, so it is only ever requested in a no-write form (see MiscActionsTest).
     */
    private const NOT_REQUESTED = [
        'listLogs.php?ack' => 'acknowledges logs (writes)',
        'moderation-rando.php?stale' => 'marks an organizer stale (writes)',
        'moderation-rando.php?updateLastChecked' => 'updates lastChecked (writes)',
        'joinRequests.php?action=approve' => 'approves a join request (writes)',
        'joinRequests.php?action=deny' => 'denies a join request (writes)',
        'joinRequests.php?id' => 'approves/denies join requests (writes)',
        'listLogs.php?test' => 'writes a test log entry',
    ];

    private static function root(): string
    {
        return dirname(__DIR__, 2);
    }

    /** @return list<string> paths of every legacy URL the HTTP tests request */
    private static function testedPaths(): array
    {
        $paths = array_column(require self::root() . '/tests/fixtures/legacy_urls.php', 'path');

        foreach (\Lanlist\Tests\Http\MiscActionsTest::cases() as [$query]) {
            $paths[] = '/misc.php?action=' . $query;
        }
        foreach (\Lanlist\Tests\Http\JsonEndpointsTest::cases() as [$path]) {
            $paths[] = $path;
        }
        foreach (['json', 'rss', 'ical', 'csv'] as $format) {
            $paths[] = '/api.php?function=events&format=' . $format . '&includePast=1';
        }

        return $paths;
    }

    /** @return array<string, true> "script.php?param" and "script.php?param=value" keys for the tested paths */
    private static function testedKeys(): array
    {
        $keys = [];
        foreach (self::testedPaths() as $path) {
            $url = parse_url($path);
            $script = ltrim($url['path'] ?? '/', '/');
            $script = $script === '' ? 'index.php' : $script;
            $keys[$script] = true;

            parse_str($url['query'] ?? '', $params);
            foreach ($params as $name => $value) {
                $keys[$script . '?' . $name] = true;
                if (is_string($value)) {
                    $keys[$script . '?' . $name . '=' . $value] = true;
                }
            }
        }

        return $keys;
    }

    /** @return array<string, list<string>> key => files it was found in */
    public static function linksInSource(): array
    {
        $found = [];
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(self::root() . '/public', \FilesystemIterator::SKIP_DOTS));

        foreach ($it as $file) {
            if (!preg_match('/\.(php|tpl|js)$/', $file->getFilename())) {
                continue;
            }

            $src = (string) file_get_contents($file->getPathname());
            $rel = substr($file->getPathname(), strlen(self::root()) + 1);

            // script.php?first=  and later  &name=  params in the same link.
            preg_match_all('#([a-zA-Z][a-zA-Z0-9_.-]*\.php)\?([^"\'\s<>{}]*)#', $src, $m, PREG_SET_ORDER);
            foreach ($m as [, $script, $query]) {
                if (!is_file(self::root() . '/public/' . $script) && !is_file(self::root() . '/public/json/' . $script)) {
                    continue;
                }
                $query = str_replace('&amp;', '&', $query);
                foreach (explode('&', $query) as $pair) {
                    if (!preg_match('/^([a-zA-Z][a-zA-Z0-9_-]*)(?:=([a-zA-Z]*))?/', $pair, $p)) {
                        continue;
                    }
                    $key = $script . '?' . $p[1];
                    // These params select code, so each value is its own URL.
                    if (in_array($p[1], ['action', 'formClazz', 'function', 'format', 'mode'], true) && ($p[2] ?? '') !== '') {
                        $key .= '=' . $p[2];
                    }
                    $found[$key][] = $rel;
                }
            }
        }

        return $found;
    }

    public function testEveryEntryScriptIsTested(): void
    {
        $tested = self::testedKeys();
        $scripts = array_merge(
            array_map('basename', glob(self::root() . '/public/*.php')),
            array_map(static fn (string $f): string => 'json/' . basename($f), glob(self::root() . '/public/json/*.php'))
        );

        // router.php is the front controller, not a page.
        $missing = array_values(array_filter($scripts, static fn (string $s): bool => $s !== 'router.php' && !isset($tested[$s])));

        $this->assertSame([], $missing, 'Entry scripts with no case in tests/fixtures/legacy_urls.php');
    }

    public function testEveryLinkedUrlIsTested(): void
    {
        $tested = self::testedKeys();
        $missing = [];

        foreach (self::linksInSource() as $key => $files) {
            $script = explode('?', $key)[0];
            $jsonKey = 'json/' . $key;
            if (isset($tested[$key]) || isset($tested[$jsonKey]) || isset(self::NOT_REQUESTED[$key])) {
                continue;
            }
            $missing[] = $key . '  (' . implode(', ', array_unique($files)) . ')';
        }

        sort($missing);
        $this->assertSame([], $missing, 'Linked URLs with no test case');
    }
}
