<?php

declare(strict_types=1);

namespace Lanlist\Tests\Support;

use PHPUnit\Framework\TestCase;

/**
 * Base for tests against the test-mode server.
 *
 * Each test starts with empty mail/app/error logs, and tearDown fails the test if the app
 * reported an error the test did not claim with expectAppErrors().
 */
abstract class AppTestCase extends TestCase
{
    // Real rows in the shared DB, used read-only. Sandbox organizer 319 is the "Test Organizer".
    public const ADMIN = 'James';              // group admins (SUPERUSER), organizer 319
    public const MODERATOR = 'moderator';      // group Moderators, no organizer
    public const ORGANIZER_USER = 'Stool';     // group Users, organizer 322
    public const PLAIN_USER = 'pleb';          // group Users, no organizer

    public const ORGANIZER_ID = 319;
    public const OTHER_ORGANIZER_ID = 322;
    public const EVENT_PUBLISHED = 760;        // organizer 319, venue 357
    public const EVENT_UNPUBLISHED = 587;      // organizer 319
    public const VENUE_ID = 357;
    public const USER_ID = 562;                // pleb
    public const MISSING_ID = 99999999;

    private bool $errorsExpected = false;
    private bool $phpLogExpected = false;

    protected function setUp(): void
    {
        TestServer::baseUrl();

        foreach ([TestServer::mailLog(), TestServer::appLog(), TestServer::errorLog(), TestServer::phpErrorLog()] as $file) {
            file_put_contents($file, '');
        }

        $this->errorsExpected = false;
        $this->phpLogExpected = false;
    }

    protected function assertPostConditions(): void
    {
        if (!$this->errorsExpected) {
            $this->assertSame([], $this->appErrors(), 'The app reported errors during this test.');
        }

        // The error handler also writes handled errors to the PHP log, so only check it when no error was expected.
        if (!$this->errorsExpected && !$this->phpLogExpected) {
            $this->assertSame('', trim((string) file_get_contents(TestServer::phpErrorLog())), 'PHP logged errors during this test.');
        }
    }

    protected function expectAppErrors(): void
    {
        $this->errorsExpected = true;
    }

    /** A SimpleFatalError (permission refused etc.) is logged, but is not an app error. */
    protected function assertSimpleFatalError(string $message): void
    {
        $this->phpLogExpected = true;
        $this->assertAppLogContains('SimpleFatalError; ' . $message);
    }

    protected function get(string $path, ?string $user = null, array $headers = []): Response
    {
        return Http::request('GET', $path, $user, null, $headers);
    }

    /** @param array<string, string>|string $body */
    protected function post(string $path, $body, ?string $user = null, array $headers = []): Response
    {
        return Http::request('POST', $path, $user, $body, $headers);
    }

    /** @return list<array<string, mixed>> */
    protected static function readJsonl(string $file): array
    {
        $out = [];
        foreach (file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
            $out[] = json_decode($line, true);
        }

        return $out;
    }

    /** @return list<array<string, mixed>> */
    protected function appErrors(): array
    {
        return self::readJsonl(TestServer::errorLog());
    }

    /** @return list<array<string, mixed>> */
    protected function appLog(): array
    {
        return self::readJsonl(TestServer::appLog());
    }

    /** @return list<array<string, mixed>> */
    protected function sentMail(): array
    {
        return self::readJsonl(TestServer::mailLog());
    }

    protected function assertAppErrorContains(string $needle): void
    {
        $this->expectAppErrors();
        $messages = array_map(static fn (array $e): string => (string) $e['message'], $this->appErrors());
        $this->assertNotEmpty(array_filter($messages, static fn (string $m): bool => str_contains($m, $needle)), 'No app error containing "' . $needle . '". Got: ' . implode(' | ', $messages));
    }

    protected function assertAppLogContains(string $needle): void
    {
        $contents = array_map(static fn (array $e): string => (string) $e['content'], $this->appLog());
        $this->assertNotEmpty(array_filter($contents, static fn (string $c): bool => str_contains($c, $needle)), 'No app log entry containing "' . $needle . '". Got: ' . implode(' | ', $contents));
    }

    /**
     * A session with a CSRF token: ['Cookie' => ..., 'X-CSRF-Token' => ...] headers to send with
     * a POST. The token is the session's, whichever test user then sends it.
     *
     * @return array{Cookie: string, X-CSRF-Token: string}
     */
    protected function csrfHeaders(): array
    {
        $r = $this->get('/account.php', self::PLAIN_USER); // a page with no friendly URL, so no 301 in either mode

        $this->assertMatchesRegularExpression('/^lanlistUser=[^;]+/', (string) $r->header('set-cookie'), 'the page starts a session');
        $this->assertSame(1, preg_match('#<meta name = "csrf-token" content = "([0-9a-f]{64})" />#', $r->body, $m), 'header.tpl prints the token');

        return [
            'Cookie' => explode(';', (string) $r->header('set-cookie'))[0],
            'X-CSRF-Token' => $m[1],
        ];
    }

    /** The request got as far as a DB write, which the read-only test session refused. */
    protected function assertReachedDbWrite(): void
    {
        $this->assertAppErrorContains('READ ONLY');
    }
}
