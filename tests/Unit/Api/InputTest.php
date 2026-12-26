<?php

declare(strict_types=1);

namespace Lanlist\Tests\Unit\Api;

use Lanlist\Api\ApiException;
use Lanlist\Api\TokenAuth;
use Lanlist\Api\V1\Input;
use PHPUnit\Framework\TestCase;

/** Field checks for the content API, and reading the bearer token. */
final class InputTest extends TestCase
{
    /** @return array<string, string> the per-field errors check() reports */
    private function errors(Input $in): array
    {
        try {
            $in->check();
        } catch (ApiException $e) {
            $this->assertSame(422, $e->status);

            return $e->fields;
        }

        return [];
    }

    public function testValidValues(): void
    {
        $in = new Input(['title' => '  My LAN  ', 'start' => '2027-04-02 18:00', 'day' => '2027-04-02', 'iso' => '2027-04-02T18:00:30', 'n' => 5, 's' => '7', 'f' => '51.5', 'b' => true, 'c' => 1, 'u' => 'https://example.com/a?b=c', 'none' => null]);

        $this->assertSame('My LAN', $in->string('title', 1, 10));
        $this->assertSame('2027-04-02 18:00:00', $in->dateTime('start'));
        $this->assertSame('2027-04-02 00:00:00', $in->dateTime('day'));
        $this->assertSame('2027-04-02 18:00:30', $in->dateTime('iso'));
        $this->assertSame(5, $in->int('n', 0, 10));
        $this->assertSame(7, $in->int('s', 0, 10), 'numeric strings are accepted');
        $this->assertSame(51.5, $in->float('f', -90, 90));
        $this->assertTrue($in->bool('b'));
        $this->assertSame(1, $in->choice('c', ['' => 'Unknown', 0 => 'No', 1 => 'Yes']));
        $this->assertSame('https://example.com/a?b=c', $in->url('u', 100));
        $this->assertNull($in->int('none', 0, 10, 3, true), 'null clears a nullable field');
        $this->assertSame('kept', $in->string('absent', 1, 10, 'kept'), 'absent keeps the default');
        $this->assertSame([], $this->errors($in));
    }

    public function testEveryBadFieldIsReported(): void
    {
        $in = new Input(['title' => 'ab', 'start' => '2027-02-30 10:00', 'n' => 11, 'f' => 'north', 'b' => 'yes', 'c' => 7, 'u' => 'javascript:alert(1)', 'x' => 1, 'arr' => ['a']]);
        $in->rejectUnknown(['title', 'start', 'n', 'f', 'b', 'c', 'u', 'arr', 'missing']);
        $in->string('title', 5, 128);
        $in->dateTime('start');
        $in->int('n', 0, 10);
        $in->float('f', -90, 90);
        $in->bool('b');
        $in->choice('c', ['' => 'Unknown', 0 => 'No', 1 => 'Yes']);
        $in->url('u', 100);
        $in->string('arr', 0, 10);
        $in->string('missing', 1, 10);

        $errors = $this->errors($in);
        $this->assertSame(['x', 'title', 'start', 'n', 'f', 'b', 'c', 'u', 'arr', 'missing'], array_keys($errors));
        $this->assertSame('Must be 5 to 128 characters.', $errors['title']);
        $this->assertStringStartsWith('Unknown field.', $errors['x']);
        $this->assertSame('Must be one of: null (Unknown), 0 (No), 1 (Yes).', $errors['c']);
        $this->assertSame('Required.', $errors['missing']);
    }

    public function testNullIsOnlyForNullableFields(): void
    {
        $in = new Input(['n' => null, 's' => null]);
        $in->int('n', 0, 10, 3);
        $in->string('s', 1, 10, 'x');

        $this->assertSame(['n', 's'], array_keys($this->errors($in)));
    }

    public function testBearerTokenIsReadFromTheAuthorizationHeader(): void
    {
        $this->assertSame('', TokenAuth::bearerFrom([]));
        $this->assertSame('abc', TokenAuth::bearerFrom(['HTTP_AUTHORIZATION' => 'Bearer abc']));
        $this->assertSame('abc', TokenAuth::bearerFrom(['HTTP_AUTHORIZATION' => 'bearer   abc ']));
        $this->assertSame('abc', TokenAuth::bearerFrom(['REDIRECT_HTTP_AUTHORIZATION' => 'Bearer abc']));
        $this->assertNull(TokenAuth::bearerFrom(['HTTP_AUTHORIZATION' => 'Basic dXNlcjpwYXNz']));
        $this->assertNull(TokenAuth::bearerFrom(['HTTP_AUTHORIZATION' => 'Bearer two words']));
    }

    public function testTokensOnlyWorkUnderTheApi(): void
    {
        $this->assertTrue(TokenAuth::isApiPath(['REQUEST_URI' => '/api/v1/me']));
        $this->assertTrue(TokenAuth::isApiPath(['REQUEST_URI' => '/api/v1/events?limit=5']));
        $this->assertFalse(TokenAuth::isApiPath(['REQUEST_URI' => '/formHandler.php?formClazz=FormEditUser']));
        $this->assertFalse(TokenAuth::isApiPath(['REQUEST_URI' => '/api.php?function=events']));
        $this->assertFalse(TokenAuth::isApiPath(['REQUEST_URI' => '/serviceAccounts.php?x=/api/v1/']));
    }
}
