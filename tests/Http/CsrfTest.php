<?php

declare(strict_types=1);

namespace Lanlist\Tests\Http;

use Lanlist\Tests\Support\AppTestCase;

/**
 * Step 3 of the security review: a form or action on another site cannot act for a logged-in user.
 * Every libAllure form carries the CSRF token (form.tpl) and is only processed with it
 * (lanlistValidateForm); one-off actions are POST-only with the token.
 */
final class CsrfTest extends AppTestCase
{
    private const FORM_FIELDS = [
        'formClazz' => 'FormChangePassword',
        'formChangePassword-currentPassword' => 'not-the-password',
        'formChangePassword-password1' => 'abcdefgh',
        'formChangePassword-password2' => 'abcdefgh',
        'formChangePassword-submit' => 'formChangePassword',
    ];

    public function testFormsCarryTheToken(): void
    {
        $r = $this->get('/formHandler.php?formClazz=FormChangePassword', self::PLAIN_USER);

        $this->assertSame(200, $r->status);
        $this->assertMatchesRegularExpression('/<form [^>]*id = "formChangePassword"[^>]*>\s*<input type="hidden" name="csrfToken" value="[0-9a-f]{64}" \/>/', $r->body);
        $this->assertStringContainsString('name = "formChangePassword-currentPassword"', $r->body, 'the current password is asked for');
    }

    public function testFormPostWithoutTokenIsNotProcessed(): void
    {
        $r = $this->post('/formHandler.php', self::FORM_FIELDS, self::PLAIN_USER);

        $this->assertSame(200, $r->status);
        $this->assertStringContainsString('This form had expired, so nothing was saved.', $r->body);
        $this->assertSame([], $this->appErrors());
    }

    public function testFormPostWithTokenIsValidated(): void
    {
        $session = $this->csrfHeaders();
        $r = $this->post('/formHandler.php', self::FORM_FIELDS + ['csrfToken' => $session['X-CSRF-Token']], self::PLAIN_USER, ['Cookie' => $session['Cookie']]);

        $this->assertSame(200, $r->status);
        $this->assertStringNotContainsString('This form had expired', $r->body);
        $this->assertStringContainsString('That is not your current password.', $r->body);
        $this->assertSame([], $this->appErrors(), 'stopped before any write');
    }

    public function testLoginWithoutTokenIsRefused(): void
    {
        $r = $this->post('/login.php', [
            'formLogin-username' => self::PLAIN_USER,
            'formLogin-password' => 'anything',
            'formLogin-submit' => 'formLogin',
        ]);

        $this->assertSame(200, $r->status);
        $this->assertStringContainsString('This form had expired, so nothing was saved.', $r->body);
        $this->assertSame([], array_values(array_filter($this->appLog(), static fn (array $e): bool => str_starts_with((string) ($e['eventType'] ?? ''), 'LOGIN'))));
    }

    public function testJoinRequestActionsNeedPostAndToken(): void
    {
        // The old GET link does nothing: the page just lists the requests.
        $r = $this->get('/joinRequests.php?action=approve&id=' . self::MISSING_ID, self::ADMIN);
        $this->assertSame(200, $r->status);
        $this->assertSame([], $this->appErrors());
        $this->assertStringNotContainsString('Request not found.', $r->body);

        // A POST without the token is refused before it looks anything up.
        $r = $this->post('/joinRequests.php', ['action' => 'approve', 'id' => (string) self::MISSING_ID], self::ADMIN);
        $this->assertSimpleFatalError('That action needs the button on the page');

        // With it, the action runs (and finds nothing to approve).
        $session = $this->csrfHeaders();
        $r = $this->post('/joinRequests.php', ['action' => 'approve', 'id' => (string) self::MISSING_ID, 'csrfToken' => $session['X-CSRF-Token']], self::ADMIN, ['Cookie' => $session['Cookie']]);
        $this->assertStringContainsString('Request not found.', $r->body);
    }

    public function testDismissLogsNeedsPostAndToken(): void
    {
        $r = $this->get('/listLogs.php?ack', self::ADMIN);
        $this->assertSame(200, $r->status);
        $this->assertStringNotContainsString('New logs cleared.', $r->body);
        $this->assertStringContainsString('<button type="submit" class="link-button">Dismiss new logs</button>', $r->body);

        $this->post('/listLogs.php', ['ack' => '1'], self::ADMIN);
        $this->assertSimpleFatalError('That action needs the button on the page');
    }

    public function testSessionCookieIsSameSiteLax(): void
    {
        $r = $this->get('/contact.php');

        $this->assertMatchesRegularExpression('/^lanlistUser=[^;]+;.*SameSite=Lax/i', (string) $r->header('set-cookie'));
        $this->assertStringNotContainsStringIgnoringCase('secure', (string) $r->header('set-cookie'), 'the test server is plain http');

        $r = $this->get('/contact.php', null, ['X-Forwarded-Proto' => 'https']);
        $this->assertMatchesRegularExpression('/;\s*secure/i', (string) $r->header('set-cookie'));
    }
}
