<?php

declare(strict_types=1);

namespace Lanlist\Tests\Unit\Functionality;

use PHPUnit\Framework\TestCase;

/** The changed fields written into the EDIT_EVENT audit log (lanlistDescribeEditChanges()). */
final class EditChangesLogTest extends TestCase
{
    public static function setUpBeforeClass(): void
    {
        require_once dirname(__DIR__, 3) . '/public/includes/functionality/edit_notifications.php';
    }

    public function testListsEachChangeWithOldAndNewValues(): void
    {
        $line = lanlistDescribeEditChanges(lanlistCollectEditChanges(
            ['title' => 'Fake LAN', 'numberOfSeats' => 40, 'website' => ''],
            ['title' => 'Fake LAN 2027', 'numberOfSeats' => '40', 'website' => 'https://example.com'],
            [
                ['label' => 'Title', 'key' => 'title'],
                ['label' => 'Number of seats', 'key' => 'numberOfSeats'],
                ['label' => 'Event website', 'key' => 'website'],
            ],
        ));

        $this->assertSame('Changed: Title: "Fake LAN" -> "Fake LAN 2027"; Event website: "(empty)" -> "https://example.com"', $line);
    }

    public function testSaysWhenNothingChanged(): void
    {
        $this->assertSame('No fields changed.', lanlistDescribeEditChanges([]));
    }

    public function testCapsTheLengthWithoutSplittingCharacters(): void
    {
        $changes = array_fill(0, 30, ['label' => 'Blurb', 'old' => str_repeat('é', 117) . '...', 'new' => str_repeat('ü', 117) . '...']);

        $line = lanlistDescribeEditChanges($changes);

        $this->assertSame(1500, mb_strlen($line));
        $this->assertStringEndsWith('...', $line);
        $this->assertTrue(mb_check_encoding($line, 'UTF-8'));
    }

    public function testLongValuesAreShortenedByCharacter(): void
    {
        $value = lanlistEditFormatScalar(str_repeat('é', 200));

        $this->assertSame(120, mb_strlen($value));
        $this->assertTrue(mb_check_encoding($value, 'UTF-8'));
    }
}
