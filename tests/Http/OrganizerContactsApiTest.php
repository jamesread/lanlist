<?php

declare(strict_types=1);

namespace Lanlist\Tests\Http;

use Lanlist\Tests\Support\AppTestCase;
use Lanlist\Tests\Support\Db;
use Lanlist\Tests\Support\Http;
use Lanlist\Tests\Support\Response;
use Lanlist\Tests\Support\TestServer;

/**
 * Organizer contacts through the API: who may see and add them, validation, and moderator review.
 * The database is read-only here, so writes stop at it: reaching it shows every check passed.
 */
final class OrganizerContactsApiTest extends AppTestCase
{
    private const PUBLIC_ORGANIZER = 338; // has an approved contact from migration 32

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

    public function testContactsAreNotForEveryone(): void
    {
        $path = '/api/v1/organizers/' . self::PUBLIC_ORGANIZER . '/contacts';
        $this->json($this->api('GET', $path, self::PLAIN_USER), 403);
        $this->json($this->api('POST', $path, self::PLAIN_USER, ['kind' => 'email', 'value' => 'a@b.lan', 'sourceUrl' => 'https://b.lan']), 403);
        $this->json($this->api('GET', $path, self::ORGANIZER_USER), 403, 'members of another organizer');
        $this->json($this->api('GET', '/api/v1/moderation/contacts', self::PLAIN_USER), 403);
        $this->json($this->api('POST', '/api/v1/moderation/contacts/1/approve', self::ORGANIZER_USER), 403);
        $this->json(Http::request('GET', $path, null, null, ['Accept' => 'application/json']), 401);

        $organizer = $this->json($this->api('GET', '/api/v1/organizers/' . self::PUBLIC_ORGANIZER, self::PLAIN_USER), 200)['organizer'];
        $this->assertArrayNotHasKey('contacts', $organizer);
    }

    public function testModeratorsAndMembersSeeContacts(): void
    {
        $list = $this->json($this->api('GET', '/api/v1/organizers/' . self::PUBLIC_ORGANIZER . '/contacts', self::MODERATOR), 200);
        $this->assertSame(['email', 'phone', 'contact_url'], array_keys($list['kinds']));
        $this->assertNotEmpty($list['items']);
        $this->assertSame(['id', 'kind', 'value', 'label', 'sourceUrl', 'note', 'status', 'suppressed', 'addedAt', 'addedBy', 'reviewedAt', 'reviewedBy', 'lastEmailedAt'], array_keys($list['items'][0]));

        $this->json($this->api('GET', '/api/v1/organizers/' . self::OTHER_ORGANIZER_ID . '/contacts', self::ORGANIZER_USER), 200);
        $this->json($this->api('GET', '/api/v1/organizers/' . self::MISSING_ID . '/contacts', self::MODERATOR), 404);
    }

    public function testAddingIsValidated(): void
    {
        $path = '/api/v1/organizers/' . self::PUBLIC_ORGANIZER . '/contacts';
        $fields = function (array $body) use ($path): array {
            $keys = array_keys($this->json($this->api('POST', $path, self::MODERATOR, $body), 422)['fields']);
            sort($keys);

            return $keys;
        };

        $this->assertSame(['kind', 'value'], $fields([]));
        $this->assertSame(['kind'], $fields(['kind' => 'fax', 'value' => '123']));
        $this->assertSame(['value'], $fields(['kind' => 'email', 'value' => 'not an address']));
        $this->assertSame(['value'], $fields(['kind' => 'contact_url', 'value' => 'javascript:alert(1)']));
        $this->assertSame(['sourceUrl'], $fields(['kind' => 'email', 'value' => 'a@b.lan', 'sourceUrl' => 'javascript:alert(1)']));
        $this->assertSame(['email'], $fields(['kind' => 'email', 'value' => 'a@b.lan', 'email' => 'x']));

        // A moderator needs no source; members of the organizer neither.
        $this->api('POST', $path, self::MODERATOR, ['kind' => 'email', 'value' => 'Bookings@Some.LAN', 'label' => 'Bookings']);
        $this->assertReachedDbWrite();
        $this->api('POST', '/api/v1/organizers/' . self::OTHER_ORGANIZER_ID . '/contacts', self::ORGANIZER_USER, ['kind' => 'phone', 'value' => '+44 1234 567890']);
        $this->assertReachedDbWrite();
    }

    public function testModeratorServiceAccountsCannotApprove(): void
    {
        // A real service account with MODERATOR (such as svc-abathur), if the live data has one.
        $bot = Db::value("SELECT u.username FROM users u WHERE u.accountType = 'service' AND u.deletedAt IS NULL AND EXISTS ("
            . "SELECT 1 FROM permissions p LEFT JOIN privileges_u pu ON pu.permission = p.id AND pu.user = u.id LEFT JOIN privileges_g pg ON pg.permission = p.id AND pg.`group` = u.`group` "
            . "WHERE p.`key` = 'MODERATOR' AND (pu.user IS NOT NULL OR pg.`group` IS NOT NULL)) ORDER BY u.id LIMIT 1");
        if ($bot === null || $bot === false || $bot === '') {
            $this->markTestSkipped('No service account with MODERATOR in the data.');
        }

        $body = $this->json($this->api('POST', '/api/v1/moderation/contacts/1/approve', (string) $bot), 403);
        $this->assertStringContainsString('approved by people', $body['error']);
        $this->api('POST', '/api/v1/moderation/contacts/1/reject', (string) $bot);
        $this->assertReachedDbWrite();

        // A person who is a moderator can.
        $this->api('POST', '/api/v1/moderation/contacts/1/approve', self::MODERATOR);
        $this->assertReachedDbWrite();
    }

    public function testReview(): void
    {
        $queue = $this->json($this->api('GET', '/api/v1/moderation/contacts?status=approved&limit=5', self::MODERATOR), 200);
        $this->assertLessThanOrEqual(5, count($queue['items']));
        $this->assertIsInt($queue['pendingCount']);
        $this->assertSame(['status'], array_keys($this->json($this->api('GET', '/api/v1/moderation/contacts?status=bogus', self::MODERATOR), 422)['fields']));

        $summary = $this->json($this->api('GET', '/api/v1/moderation', self::MODERATOR), 200);
        $this->assertIsInt($summary['counts']['pendingContacts']);

        $this->json($this->api('POST', '/api/v1/moderation/contacts/' . self::MISSING_ID . '/approve', self::MODERATOR), 404);
        $this->assertSame(['block'], array_keys($this->json($this->api('POST', '/api/v1/moderation/contacts/1/approve', self::MODERATOR, ['block' => true]), 422)['fields']));

        $this->api('POST', '/api/v1/moderation/contacts/1/reject', self::MODERATOR, ['block' => true]);
        $this->assertReachedDbWrite();
    }
}
