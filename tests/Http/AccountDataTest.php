<?php

declare(strict_types=1);

namespace Lanlist\Tests\Http;

use Lanlist\Tests\Support\AppTestCase;

/**
 * "Download my data" and "Delete my account" over HTTP. The deletion itself writes, so it is
 * tested in Unit/Account/UserDataTest; here, the checks that stop it.
 */
final class AccountDataTest extends AppTestCase
{
    public function testExportNeedsTheToken(): void
    {
        $this->post('/exportMyData.php', [], self::PLAIN_USER);

        $this->assertSimpleFatalError('That action needs the button on the page');
    }

    public function testExportIsAJsonDownloadWithoutSecrets(): void
    {
        $session = $this->csrfHeaders();
        $r = $this->post('/exportMyData.php', ['csrfToken' => $session['X-CSRF-Token']], self::PLAIN_USER, ['Cookie' => $session['Cookie']]);

        $this->assertSame(200, $r->status);
        $this->assertSame('application/json', $r->contentType());
        $this->assertMatchesRegularExpression('/^attachment; filename="lanlist-data-pleb-\d{4}-\d{2}-\d{2}\.json"$/', (string) $r->header('content-disposition'));
        $this->assertSame('no-store', $r->header('cache-control'));

        $data = json_decode($r->body, true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame(self::PLAIN_USER, $data['account']['username']);
        foreach (['password', 'resetCode', 'emailVerifyCode', 'totpSecret'] as $secret) {
            $this->assertArrayNotHasKey($secret, $data['account']);
        }
        $this->assertArrayHasKey('activityLog', $data);
        $this->assertArrayHasKey('emailsSent', $data);

        $this->assertAppLogContains('Personal data downloaded by pleb.');
    }

    /** @return array<string, string> */
    private function deleteFields(array $session, string $password, string $confirm): array
    {
        return [
            'formDeleteAccount-password' => $password,
            'formDeleteAccount-confirm' => $confirm,
            'formDeleteAccount-submit' => 'formDeleteAccount',
            'csrfToken' => $session['X-CSRF-Token'],
        ];
    }

    public function testDeleteNeedsThePasswordAndTheWord(): void
    {
        $session = $this->csrfHeaders();
        $r = $this->post('/deleteAccount.php', $this->deleteFields($session, 'not-the-password', 'delete'), self::PLAIN_USER, ['Cookie' => $session['Cookie']]);

        $this->assertSame(200, $r->status);
        $this->assertStringContainsString('That is not your password.', $r->body);
        $this->assertStringContainsString('Please type DELETE, in capitals.', $r->body);
        $this->assertSame([], $this->appErrors(), 'nothing was deleted');
    }

    public function testAdminsCannotDeleteTheirAccount(): void
    {
        $session = $this->csrfHeaders();
        $r = $this->post('/deleteAccount.php', $this->deleteFields($session, 'whatever-it-is', 'DELETE'), self::ADMIN, ['Cookie' => $session['Cookie']]);

        $this->assertSame(200, $r->status);
        $this->assertStringContainsString("Admin accounts can't be deleted", $r->body);
        $this->assertStringNotContainsString('That is not your password.', $r->body, 'not even checked');
        $this->assertSame([], $this->appErrors());
    }

    public function testModeratorsUseTheirOwnPageForTheirOwnAccount(): void
    {
        $id = (int) \Lanlist\Tests\Support\Db::value("SELECT id FROM users WHERE username = '" . self::MODERATOR . "'");
        $this->get('/formHandler.php?formClazz=FormDeleteUser&formDeleteUser-uid=' . $id, self::MODERATOR);

        $this->assertSimpleFatalError('To delete your own account, use "Delete my account"');
    }
}
