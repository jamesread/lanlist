<?php

declare(strict_types=1);

namespace Lanlist\Tests\Http;

use Lanlist\Tests\Support\AppTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * POSTs to json/*.php (shims for /api/v1/, see ApiV1Test) that stop before any write:
 * CSRF token, login, permission and input checks.
 */
final class JsonEndpointsTest extends AppTestCase
{
    /** @return iterable<string, array{string, ?string, string, int, string}> */
    public static function cases(): iterable
    {
        $guest = null;
        $plain = self::PLAIN_USER;

        $rows = [
            ['/json/inlineEdit.php', $guest, '{}', 401, 'You are not logged in.'],
            ['/json/setEventPublished.php', $guest, '{}', 401, 'You are not logged in.'],
            ['/json/markTicketsNotReleased.php', $guest, '{}', 401, 'You are not logged in.'],
            ['/json/setEventPublished.php', $plain, '{"id":' . self::EVENT_UNPUBLISHED . '}', 403, 'You dont have the TOGGLE_EVENT_PUBLISHED permission.'],
            ['/json/markTicketsNotReleased.php', $plain, '{"id":' . self::EVENT_PUBLISHED . '}', 403, 'You dont have the MODERATOR permission.'],
            ['/json/inlineEdit.php', $plain, '', 400, 'Request body required.'],
            ['/json/inlineEdit.php', $plain, 'not json', 400, 'Invalid JSON.'],
            ['/json/inlineEdit.php', $plain, '{}', 400, 'entity, id, and field are required.'],
        ];

        foreach ($rows as $row) {
            yield 'POST ' . $row[0] . ' as ' . ($row[1] ?? 'guest') . ' body ' . ($row[2] === '' ? '(empty)' : $row[2]) => $row;
        }
    }

    #[DataProvider('cases')]
    public function testRefusedBeforeWriting(string $path, ?string $user, string $body, int $status, string $error): void
    {
        $r = $this->post($path, $body, $user, ['Content-Type' => 'application/json'] + $this->csrfHeaders());

        $this->assertSame($status, $r->status);
        $this->assertSame('application/json', $r->contentType());
        $this->assertSame(['ok' => false, 'error' => $error], json_decode($r->body, true));
        $this->assertSame([], $this->sentMail());
    }

    /** @return iterable<string, array{string}> */
    public static function postEndpoints(): iterable
    {
        foreach (['/json/inlineEdit.php', '/json/setEventPublished.php', '/json/markTicketsNotReleased.php'] as $path) {
            yield $path => [$path];
        }
    }

    /** Without the session's token, nothing runs, not even the login check. */
    #[DataProvider('postEndpoints')]
    public function testRefusedWithoutCsrfToken(string $path): void
    {
        $body = '{"id":' . self::EVENT_UNPUBLISHED . ',"published":1}';
        $session = $this->csrfHeaders();
        $csrfError = 'Your form or page is out of date (missing or invalid security token). Reload the page and try again.';

        foreach ([
            'no token, no session' => [],
            'no token' => ['Cookie' => $session['Cookie']],
            'wrong token' => ['Cookie' => $session['Cookie'], 'X-CSRF-Token' => str_repeat('0', 64)],
            'token of another session' => ['X-CSRF-Token' => $session['X-CSRF-Token']],
        ] as $case => $headers) {
            $r = $this->post($path, $body, self::ADMIN, ['Content-Type' => 'application/json'] + $headers);

            $this->assertSame(403, $r->status, $case);
            $this->assertSame(['ok' => false, 'error' => $csrfError], json_decode($r->body, true), $case);
        }

        $this->assertSame([], $this->appLog());
        $this->assertSame([], $this->sentMail());
    }
}
