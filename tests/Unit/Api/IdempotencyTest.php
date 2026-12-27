<?php

declare(strict_types=1);

namespace Lanlist\Tests\Unit\Api;

use Lanlist\Api\ApiException;
use Lanlist\Api\Idempotency;
use Lanlist\Api\Request;
use Lanlist\Api\Result;
use Lanlist\Tests\Support\ActionTestCase;

/** The Idempotency-Key header on API creates (Lanlist\Api\Idempotency), against FakeDb. */
final class IdempotencyTest extends ActionTestCase
{
    private int $creates = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->loginAs('svc-importer', [], 42);
    }

    private function request(?string $key, array $body = ['title' => 'Some LAN 2027']): Request
    {
        $server = ['REQUEST_METHOD' => 'POST', 'REQUEST_URI' => '/api/v1/events', 'CONTENT_TYPE' => 'application/json'];
        if ($key !== null) {
            $server['HTTP_IDEMPOTENCY_KEY'] = $key;
        }

        return Request::fromValues($server, (string) json_encode($body));
    }

    private function create(): \Closure
    {
        return function (): Result {
            $this->creates++;

            return Result::json(['ok' => true, 'event' => ['id' => 900]], 201);
        };
    }

    private static function hashOf(Request $request): string
    {
        return hash('sha256', 'POST /api/v1/events' . "\n" . json_encode($request->params()));
    }

    public function testWithoutAKeyItJustRuns(): void
    {
        $result = Idempotency::run($this->request(null), $this->create());

        $this->assertSame(201, $result->status);
        $this->assertSame(1, $this->creates);
        $this->assertSame([], $this->db->writes());
    }

    public function testBadKeysAreRefused(): void
    {
        foreach (['', 'has space', str_repeat('k', 256), "caf\u{e9}"] as $key) {
            try {
                Idempotency::run($this->request($key), $this->create());
                $this->fail('accepted ' . $key);
            } catch (ApiException $e) {
                $this->assertSame(400, $e->status);
            }
        }
        $this->assertSame(0, $this->creates);
    }

    public function testTheFirstRequestIsStored(): void
    {
        $this->db->on('/^INSERT IGNORE INTO api_idempotency_keys/', [], 1);

        $result = Idempotency::run($this->request('key-1'), $this->create());

        $this->assertSame(201, $result->status);
        $this->assertSame(1, $this->creates);
        $writes = $this->db->writes();
        $this->assertStringStartsWith('DELETE FROM api_idempotency_keys WHERE createdAt <', $writes[0]['sql']);
        $this->assertSame([':userId' => 42, ':key' => 'key-1', ':hash' => self::hashOf($this->request('key-1'))], $writes[1]['params']);
        $this->assertStringStartsWith('UPDATE api_idempotency_keys SET status', $writes[2]['sql']);
        $this->assertSame(201, $writes[2]['params'][':status']);
        $this->assertSame('{"ok":true,"event":{"id":900}}', $writes[2]['params'][':body']);
    }

    public function testARetryGetsTheFirstResponse(): void
    {
        $request = $this->request('key-1');
        $this->db->on('/^SELECT requestHash/', [['requestHash' => self::hashOf($request), 'status' => 201, 'responseBody' => '{"ok":true,"event":{"id":900}}']]);

        $result = Idempotency::run($request, $this->create());

        $this->assertSame(0, $this->creates, 'nothing created again');
        $this->assertSame(201, $result->status);
        $this->assertSame(['ok' => true, 'event' => ['id' => 900]], $result->json);
        $this->assertSame(['Idempotent-Replayed' => 'true'], $result->headers);
    }

    public function testTheSameKeyForADifferentRequestIsRefused(): void
    {
        $this->db->on('/^SELECT requestHash/', [['requestHash' => self::hashOf($this->request('key-1', ['title' => 'Another LAN'])), 'status' => 201, 'responseBody' => '{}']]);

        try {
            Idempotency::run($this->request('key-1'), $this->create());
            $this->fail('replayed a different request');
        } catch (ApiException $e) {
            $this->assertSame(422, $e->status);
            $this->assertArrayHasKey('Idempotency-Key', $e->fields);
        }
        $this->assertSame(0, $this->creates);
    }

    public function testARetryWhileTheFirstRunsGets409(): void
    {
        $request = $this->request('key-1');
        $this->db->on('/^SELECT requestHash/', [['requestHash' => self::hashOf($request), 'status' => null, 'responseBody' => null]]);

        try {
            Idempotency::run($request, $this->create());
            $this->fail('ran twice');
        } catch (ApiException $e) {
            $this->assertSame(409, $e->status);
        }
    }

    public function testFailuresAreForgotten(): void
    {
        $this->db->on('/^INSERT IGNORE INTO api_idempotency_keys/', [], 1);

        $result = Idempotency::run($this->request('key-1'), static fn (): Result => Result::json(['ok' => false, 'error' => 'Not done'], 409));
        $this->assertSame(409, $result->status);
        $this->assertStringStartsWith('DELETE FROM api_idempotency_keys WHERE userId', $this->db->writes()[2]['sql']);

        $this->expectException(ApiException::class);
        Idempotency::run($this->request('key-2'), static function (): Result {
            throw ApiException::invalid(['title' => 'Required.']);
        });
    }
}
