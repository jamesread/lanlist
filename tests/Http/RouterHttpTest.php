<?php

declare(strict_types=1);

namespace Lanlist\Tests\Http;

use Lanlist\Tests\Support\AppTestCase;
use Lanlist\Tests\Support\TestServer;

/** Behaviour that only the front controller has. Skipped when the suite runs without it. */
final class RouterHttpTest extends AppTestCase
{
    protected function setUp(): void
    {
        if (!TestServer::usesRouter()) {
            $this->markTestSkipped('Runs only with the front controller (make test-router).');
        }

        parent::setUp();
    }

    public function testIncludesAreNotServed(): void
    {
        foreach (['/includes/common.php', '/includes/config.php', '/includes/templates/header.tpl'] as $path) {
            $r = $this->get($path);
            $this->assertSame(404, $r->status, $path);
            $this->assertStringNotContainsString('DB_PASS', $r->body);
            $this->assertStringNotContainsString('{include', $r->body);
        }
    }

    public function testUnknownPathsAre404(): void
    {
        foreach (['/nope.php', '/nope', '/router.php', '/json/'] as $path) {
            $this->assertSame(404, $this->get($path)->status, $path);
        }
    }

    public function testPathInfoStillRunsTheScript(): void
    {
        $r = $this->get('/viewEvent.php/extra?id=' . self::MISSING_ID);

        $this->assertSame(404, $r->status);
        $this->assertStringContainsString('Event not found', $r->body);
    }

    public function testStaticFilesAreServed(): void
    {
        $r = $this->get('/resources/stylesheets/main.css');

        $this->assertSame(200, $r->status);
        $this->assertSame('text/css', $r->contentType());
    }
}
