<?php

declare(strict_types=1);

namespace Lanlist\Tests\Http;

use Lanlist\Tests\Support\AppTestCase;

/**
 * Login limits: the login and password reset forms give the same answer whether or not the
 * account exists. The thresholds themselves are in Unit/Auth/LoginLimiterTest (the test database
 * is read-only, so attempts can't be recorded here).
 */
final class LoginLimitsTest extends AppTestCase
{
    /** @return array<string, string> */
    private function loginFields(string $username, string $password): array
    {
        $session = $this->csrfHeaders();
        $this->cookie = $session['Cookie'];

        return [
            'formLogin-username' => $username,
            'formLogin-password' => $password,
            'formLogin-submit' => 'formLogin',
            'csrfToken' => $session['X-CSRF-Token'],
        ];
    }

    private string $cookie = '';

    public function testWrongPasswordAndUnknownUserGetTheSameMessage(): void
    {
        $wrongPassword = $this->post('/login.php', $this->loginFields(self::PLAIN_USER, 'not-the-password'), null, ['Cookie' => $this->cookie]);
        $unknownUser = $this->post('/login.php', $this->loginFields('no-such-user-' . bin2hex(random_bytes(4)), 'not-the-password'), null, ['Cookie' => $this->cookie]);

        foreach ([$wrongPassword, $unknownUser] as $r) {
            $this->assertSame(200, $r->status);
            $this->assertStringContainsString('Username or password is incorrect.', $r->body);
            $this->assertStringNotContainsString('User not found', $r->body);
            $this->assertStringNotContainsString('Incorrect password', $r->body);
            $this->assertStringNotContainsString('cf-turnstile', $r->body, 'Turnstile is not set up in tests');
        }

        $types = array_map(static fn (array $e): string => (string) ($e['eventType'] ?? ''), $this->appLog());
        $this->assertContains('LOGIN_FAILURE_PASSWORD', $types, 'still audited');
        $this->assertContains('LOGIN_FAILURE_USERNAME', $types);
    }

    public function testResetRequestDoesNotSayWhetherTheAddressIsRegistered(): void
    {
        $session = $this->csrfHeaders();
        $r = $this->post('/formHandler.php', [
            'formClazz' => 'FormRequestPasswordReset',
            'formRequestPasswordReset-email' => 'nobody-' . bin2hex(random_bytes(4)) . '@example.com',
            'formRequestPasswordReset-submit' => 'formRequestPasswordReset',
            'csrfToken' => $session['X-CSRF-Token'],
        ], null, ['Cookie' => $session['Cookie']]);

        $this->assertSame(200, $r->status);
        $this->assertStringContainsString('If an account uses that address, we have emailed it a reset code.', $r->body);
        $this->assertStringNotContainsString('No user found', $r->body);
        $this->assertSame([], $this->sentMail());
    }
}
