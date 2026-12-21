<?php

declare(strict_types=1);

namespace Lanlist\Tests\Http;

use Lanlist\Tests\Support\AppTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/** POSTs to json/*.php that stop before any write: login, permission and input checks. */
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
        $r = $this->post($path, $body, $user, ['Content-Type' => 'application/json']);

        $this->assertSame($status, $r->status);
        $this->assertSame('application/json', $r->contentType());
        $this->assertSame(['ok' => false, 'error' => $error], json_decode($r->body, true));
        $this->assertSame([], $this->sentMail());
    }
}
