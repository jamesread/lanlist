<?php

declare(strict_types=1);

namespace Lanlist\Tests\Unit\Functionality;

use Lanlist\Tests\Support\ActionTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/** lanlistRelativeDate() (formatting.php), the relative_date modifier used for "Last Login" on the users list. */
final class RelativeDateTest extends ActionTestCase
{
    /** @return iterable<string, array{?string, string}> */
    public static function dates(): iterable
    {
        // "now" is 2026-12-23 15:30:00 in the configured timezone.
        yield 'never' => [null, 'Never'];
        yield 'zero date' => ['0000-00-00 00:00:00', 'Never'];
        yield 'seconds ago' => ['2026-12-23 15:29:30', 'Just now'];
        yield 'one minute' => ['2026-12-23 15:29:00', '1 minute ago'];
        yield 'minutes' => ['2026-12-23 15:05:00', '25 minutes ago'];
        yield 'one hour' => ['2026-12-23 14:30:00', '1 hour ago'];
        yield 'earlier today' => ['2026-12-23 01:00:00', '14 hours ago'];
        yield 'late yesterday, under 24 hours' => ['2026-12-22 23:00:00', 'Yesterday'];
        yield 'yesterday' => ['2026-12-22 08:00:00', 'Yesterday'];
        yield 'days ago' => ['2026-12-19 12:00:00', '4 days ago'];
        yield 'six days ago' => ['2026-12-17 16:00:00', '6 days ago'];
        yield 'over 7 days' => ['2026-12-16 15:00:00', '2026-12-16 15:00'];
        yield 'future' => ['2027-01-01 10:00:00', '2027-01-01 10:00'];
    }

    #[DataProvider('dates')]
    public function testRelativeDate(?string $datetime, string $expected): void
    {
        $this->assertSame($expected, lanlistRelativeDate($datetime, 'Never', strtotime('2026-12-23 15:30:00')));
    }
}
