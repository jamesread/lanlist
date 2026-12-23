<?php

declare(strict_types=1);

namespace Lanlist\Tests\Inventory;

use PHPUnit\Framework\TestCase;

/**
 * Every tracked text file is UTF-8 without a byte order mark. A file saved in Windows-1252 or Latin-1
 * puts bytes like 0xA3 (pound sign) into pages and emails, which browsers and mail clients then show as garbage.
 */
final class SourceEncodingTest extends TestCase
{
    private const TEXT_FILES = '/\.(php|tpl|js|css|html?|sql|md|txt|xml|json|ya?ml|sh|ini|neon|svg)$|(^|\/)Makefile$/';

    public function testTrackedTextFilesAreUtf8(): void
    {
        $root = dirname(__DIR__, 2);
        exec('git -C ' . escapeshellarg($root) . ' ls-files -z 2>/dev/null', $out, $status);
        if ($status !== 0 || $out === []) {
            $this->markTestSkipped('git ls-files is not available');
        }

        $bad = [];
        foreach (array_filter(explode("\0", implode("\n", $out))) as $file) {
            if (!preg_match(self::TEXT_FILES, $file) || !is_file($root . '/' . $file)) {
                continue;
            }

            $bytes = (string) file_get_contents($root . '/' . $file);
            if (!mb_check_encoding($bytes, 'UTF-8')) {
                $bad[] = $file . ' (not valid UTF-8)';
            } elseif (str_starts_with($bytes, "\xEF\xBB\xBF")) {
                $bad[] = $file . ' (has a byte order mark)';
            }
        }

        $this->assertSame([], $bad, 'Save these files as UTF-8 without a BOM');
    }
}
