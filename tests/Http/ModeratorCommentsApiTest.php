<?php

declare(strict_types=1);

namespace Lanlist\Tests\Http;

use Lanlist\Tests\Support\AppTestCase;
use Lanlist\Tests\Support\Http;
use Lanlist\Tests\Support\Response;
use Lanlist\Tests\Support\TestServer;

/**
 * Moderator comments and the moderator inbox, through the API: moderators only, validated, and
 * written to the database (which is read-only here, so writes stop at it).
 */
final class ModeratorCommentsApiTest extends AppTestCase
{
    protected function setUp(): void
    {
        if (!TestServer::usesRouter()) {
            $this->markTestSkipped('/api/v1/ is only served through router.php (make test-router).');
        }

        parent::setUp();
    }

    /** @param array<mixed>|null $json */
    private function api(string $method, string $path, string $tokenUser, ?array $json = null): Response
    {
        $headers = ['Authorization' => 'Bearer lanlist_svc_test_' . $tokenUser, 'Accept' => 'application/json']; // notsecret: test-mode stand-in
        if ($json !== null) {
            $headers['Content-Type'] = 'application/json';
        }

        return Http::request($method, $path, null, $json === null ? null : json_encode($json, JSON_THROW_ON_ERROR), $headers);
    }

    /** @return array<string, mixed> */
    private function json(Response $r, int $status): array
    {
        $this->assertSame($status, $r->status, $r->body);

        return json_decode($r->body, true, 512, JSON_THROW_ON_ERROR);
    }

    public function testOnlyModeratorsSeeOrPostComments(): void
    {
        foreach ([self::PLAIN_USER, self::ORGANIZER_USER] as $user) {
            $this->json($this->api('GET', '/api/v1/events/' . self::EVENT_PUBLISHED . '/comments', $user), 403);
            $this->json($this->api('GET', '/api/v1/organizers/' . self::ORGANIZER_ID . '/comments', $user), 403);
            $this->json($this->api('POST', '/api/v1/events/' . self::EVENT_PUBLISHED . '/comments', $user, ['body' => 'Hello']), 403);
            $this->json($this->api('GET', '/api/v1/moderation/inbox', $user), 403);
            $this->json($this->api('POST', '/api/v1/moderation/inbox/read', $user, ['all' => true]), 403);
        }
        $this->json(Http::request('GET', '/api/v1/moderation/inbox', null, null, ['Accept' => 'application/json']), 401);
    }

    public function testFeedsAndInbox(): void
    {
        $feed = $this->json($this->api('GET', '/api/v1/events/' . self::EVENT_PUBLISHED . '/comments?markRead=false', self::MODERATOR), 200);
        $this->assertIsArray($feed['items']);
        $this->assertSame(0, $feed['markedRead']);
        $this->assertIsInt($feed['unreadCount']);
        $this->json($this->api('GET', '/api/v1/organizers/' . self::ORGANIZER_ID . '/comments?markRead=false', self::MODERATOR), 200);
        $this->json($this->api('GET', '/api/v1/events/' . self::MISSING_ID . '/comments', self::MODERATOR), 404);
        $this->json($this->api('GET', '/api/v1/organizers/' . self::MISSING_ID . '/comments', self::MODERATOR), 404);

        $inbox = $this->json($this->api('GET', '/api/v1/moderation/inbox?unread=false&limit=5', self::MODERATOR), 200);
        $this->assertIsArray($inbox['items']);
        $this->assertLessThanOrEqual(5, count($inbox['items']));
        $this->assertArrayHasKey('nextBefore', $inbox);
        foreach ($inbox['items'] as $item) {
            $this->assertSame(['id', 'body', 'postedAt', 'author', 'isRead', 'about'], array_keys($item));
        }
        $this->assertSame(['x', 'limit'], array_keys($this->json($this->api('GET', '/api/v1/moderation/inbox?limit=0&x=1', self::MODERATOR), 422)['fields']));

        $summary = $this->json($this->api('GET', '/api/v1/moderation', self::MODERATOR), 200);
        $this->assertIsInt($summary['counts']['unreadComments']);
        $this->assertSame('/api/v1/moderation/inbox', $summary['lists']['inbox']);
    }

    public function testPostingIsValidated(): void
    {
        $path = '/api/v1/events/' . self::EVENT_PUBLISHED . '/comments';
        $this->assertSame(['body'], array_keys($this->json($this->api('POST', $path, self::MODERATOR, []), 422)['fields']));
        $this->assertSame(['body'], array_keys($this->json($this->api('POST', $path, self::MODERATOR, ['body' => '   ']), 422)['fields']));
        $this->assertSame(['body'], array_keys($this->json($this->api('POST', $path, self::MODERATOR, ['body' => str_repeat('x', 4001)]), 422)['fields']));
        $this->assertSame(['author'], array_keys($this->json($this->api('POST', $path, self::MODERATOR, ['body' => 'Hi', 'author' => 1]), 422)['fields']));
        $this->json($this->api('POST', '/api/v1/organizers/' . self::MISSING_ID . '/comments', self::MODERATOR, ['body' => 'Hi']), 404);

        $this->api('POST', $path, self::MODERATOR, ['body' => "Dates look wrong.\nThe website says May."]);
        $this->assertReachedDbWrite();
        $this->api('POST', '/api/v1/organizers/' . self::ORGANIZER_ID . '/comments', self::MODERATOR, ['body' => 'Checked their Discord.']);
        $this->assertReachedDbWrite();
    }

    public function testMarkingRead(): void
    {
        $path = '/api/v1/moderation/inbox/read';
        $this->assertSame(['ids'], array_keys($this->json($this->api('POST', $path, self::MODERATOR, []), 422)['fields']));
        $this->assertSame(['ids'], array_keys($this->json($this->api('POST', $path, self::MODERATOR, ['ids' => ['1']]), 422)['fields']));
        $this->assertSame(['ids'], array_keys($this->json($this->api('POST', $path, self::MODERATOR, ['ids' => [0]]), 422)['fields']));

        $this->api('POST', $path, self::MODERATOR, ['ids' => [1, 2]]);
        $this->assertReachedDbWrite();
        $this->api('POST', $path, self::MODERATOR, ['all' => true]);
        $this->assertReachedDbWrite();
    }
}
