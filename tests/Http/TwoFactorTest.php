<?php

declare(strict_types=1);

namespace Lanlist\Tests\Http;

use Lanlist\Auth\Totp;
use Lanlist\Tests\Support\AppTestCase;
use Lanlist\Tests\Support\TestServer;

/**
 * Setting up two-factor login over HTTP. The database is read-only, so the success path is seen
 * reaching its write; the code checks themselves are in Unit/Auth.
 */
final class TwoFactorTest extends AppTestCase
{
    private static function path(): string
    {
        return TestServer::usesRouter() ? '/two-factor' : '/twoFactor.php';
    }

    /** @return array{cookie: string, token: string, secret: string} */
    private function openSetup(): array
    {
        $session = $this->csrfHeaders();
        $r = $this->get(self::path(), self::PLAIN_USER, ['Cookie' => $session['Cookie']]);

        $this->assertSame(200, $r->status);
        $this->assertSame(1, preg_match('#<code class = "two-factor-secret">([A-Z2-7 ]+)</code>#', $r->body, $m), 'the key is shown for typing in');

        $this->assertStringContainsString('<button type = "button" class = "copy-button" data-copy = "' . str_replace(' ', '', $m[1]) . '">Copy key</button>', $r->body, 'a button copies the key, without spaces');
        $this->assertStringContainsString('copy-button.js', $r->body);
        $this->assertSame(
            1,
            preg_match('#<div class = "two-factor-qr"><svg width="200" height="200" xmlns="[^"]+" [^>]*viewBox="0 0 \d+ \d+"#', $r->body),
            'the QR code has a size of its own, so it stays scannable without main.css (issue #18)'
        );

        return ['cookie' => $session['Cookie'], 'token' => $session['X-CSRF-Token'], 'secret' => Totp::base32Decode($m[1])];
    }

    private function submitCode(array $setup, string $code)
    {
        return $this->post(self::path(), [
            'formTwoFactorSetup-code' => $code,
            'formTwoFactorSetup-submit' => 'formTwoFactorSetup',
            'csrfToken' => $setup['token'],
        ], self::PLAIN_USER, ['Cookie' => $setup['cookie']]);
    }

    public function testTheSameSecretIsShownUntilSetupFinishes(): void
    {
        $first = $this->openSetup();
        $r = $this->get(self::path(), self::PLAIN_USER, ['Cookie' => $first['cookie']]);

        $this->assertStringContainsString(trim(chunk_split(Totp::base32Encode($first['secret']), 4, ' ')), $r->body);
    }

    public function testWrongCodeIsRefusedWithoutWriting(): void
    {
        $setup = $this->openSetup();
        $now = Totp::stepAt(time());
        $valid = [Totp::codeAt($setup['secret'], $now - 1), Totp::codeAt($setup['secret'], $now), Totp::codeAt($setup['secret'], $now + 1)];
        $wrong = in_array('000000', $valid, true) ? '111111' : '000000';

        $r = $this->submitCode($setup, $wrong);

        $this->assertSame(200, $r->status);
        $this->assertStringContainsString('That code is not right.', $r->body);
        $this->assertSame([], $this->appErrors());
    }

    public function testRightCodeTurnsItOn(): void
    {
        $setup = $this->openSetup();
        $this->expectAppErrors();

        $this->submitCode($setup, Totp::codeAt($setup['secret'], Totp::stepAt(time())));

        $this->assertReachedDbWrite();
    }
}
