<?php

declare(strict_types=1);

namespace Lanlist\Tests\Unit\Functionality;

use Lanlist\Tests\Support\ActionTestCase;

/** The "History" menu (addHistoryLink() / lanlistHistoryLinks() in page.php) lists each page once. */
final class HistoryLinksTest extends ActionTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        unset($_SESSION['history']);
        $this->loginAs('orgie');
    }

    public function testRevisitingAPageMovesItToTheEndInsteadOfRepeatingIt(): void
    {
        addHistoryLink('/events/1-a', 'View event: A');
        addHistoryLink('/events/2-b', 'View event: B');
        addHistoryLink('/events/1-a', 'View event: A');
        addHistoryLink('/events/1-a', 'View event: A');

        $this->assertSame([
            ['url' => '/events/2-b', 'title' => 'View event: B'],
            ['url' => '/events/1-a', 'title' => 'View event: A'],
        ], lanlistHistoryLinks());
    }

    public function testTheLatestTitleIsKept(): void
    {
        addHistoryLink('/events/1-a', 'View event: A');
        addHistoryLink('/events/1-a', 'View event: A (renamed)');

        $this->assertSame([['url' => '/events/1-a', 'title' => 'View event: A (renamed)']], lanlistHistoryLinks());
    }

    public function testKeepsTheLastEightDistinctPages(): void
    {
        for ($i = 1; $i <= 10; $i++) {
            addHistoryLink('/events/' . $i, 'View event: ' . $i);
        }
        addHistoryLink('/events/10', 'View event: 10');

        $urls = array_column(lanlistHistoryLinks(), 'url');
        $this->assertSame(['/events/3', '/events/4', '/events/5', '/events/6', '/events/7', '/events/8', '/events/9', '/events/10'], $urls);
    }

    public function testSessionsSavedWithRepeatsAreShownWithoutThem(): void
    {
        $_SESSION['history'] = [
            ['url' => '/events/1-a', 'title' => 'View event: A'],
            ['url' => '/venues/5', 'title' => 'View venue: V'],
            ['url' => '/events/1-a', 'title' => 'View event: A'],
            'junk',
        ];

        $this->assertSame([
            ['url' => '/venues/5', 'title' => 'View venue: V'],
            ['url' => '/events/1-a', 'title' => 'View event: A'],
        ], lanlistHistoryLinks());
    }

    public function testGuestsGetNoHistory(): void
    {
        unset($_SESSION['user'], $_SESSION['username']);

        addHistoryLink('/events/1-a', 'View event: A');

        $this->assertSame([], lanlistHistoryLinks());
    }
}
