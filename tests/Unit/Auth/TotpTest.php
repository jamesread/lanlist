<?php

declare(strict_types=1);

namespace Lanlist\Tests\Unit\Auth;

use Lanlist\Auth\SecretBox;
use Lanlist\Auth\Totp;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class TotpTest extends TestCase
{
    /** RFC 6238 appendix B (8 digits). */
    public static function rfcVectors(): iterable
    {
        $sha1 = '12345678901234567890';
        $sha256 = '12345678901234567890123456789012';
        $sha512 = '1234567890123456789012345678901234567890123456789012345678901234';

        foreach ([
            [59, '94287082', '46119246', '90693936'],
            [1111111109, '07081804', '68084774', '25091201'],
            [1111111111, '14050471', '67062674', '99943326'],
            [1234567890, '89005924', '91819424', '93441116'],
            [2000000000, '69279037', '90698825', '38618901'],
            [20000000000, '65353130', '77737706', '47863826'],
        ] as [$time, $code1, $code256, $code512]) {
            yield "sha1 $time" => [$sha1, $time, 'sha1', $code1];
            yield "sha256 $time" => [$sha256, $time, 'sha256', $code256];
            yield "sha512 $time" => [$sha512, $time, 'sha512', $code512];
        }
    }

    #[DataProvider('rfcVectors')]
    public function testRfcVectors(string $secret, int $time, string $algo, string $expected): void
    {
        $this->assertSame($expected, Totp::codeAt($secret, Totp::stepAt($time), 8, $algo));
    }

    public function testBase32RoundTripAndRfc4648Example(): void
    {
        $this->assertSame('MZXW6YTBOI', Totp::base32Encode('foobar'));
        $this->assertSame('foobar', Totp::base32Decode('mzxw 6ytb oi======'));

        $secret = Totp::newSecret();
        $this->assertSame(20, strlen($secret));
        $this->assertSame($secret, Totp::base32Decode(Totp::base32Encode($secret)));
    }

    public function testBase32RejectsOtherCharacters(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        Totp::base32Decode('ABC1');
    }

    public function testMatchingStepAllowsOneStepOfDrift(): void
    {
        $secret = '12345678901234567890';
        $now = 1_800_000_015;
        $step = Totp::stepAt($now);

        $this->assertSame($step, Totp::matchingStep($secret, Totp::codeAt($secret, $step), $now));
        $this->assertSame($step - 1, Totp::matchingStep($secret, Totp::codeAt($secret, $step - 1), $now));
        $this->assertSame($step + 1, Totp::matchingStep($secret, ' ' . Totp::codeAt($secret, $step + 1) . ' ', $now));
        $this->assertNull(Totp::matchingStep($secret, Totp::codeAt($secret, $step - 2), $now));
        $this->assertNull(Totp::matchingStep($secret, Totp::codeAt($secret, $step + 2), $now));
        $this->assertNull(Totp::matchingStep($secret, '12345', $now));
        $this->assertNull(Totp::matchingStep($secret, 'abcdef', $now));
    }

    public function testUsedStepsAreRefused(): void
    {
        $secret = '12345678901234567890';
        $now = 1_800_000_015;
        $step = Totp::stepAt($now);

        $this->assertNull(Totp::matchingStep($secret, Totp::codeAt($secret, $step), $now, $step));
        $this->assertNull(Totp::matchingStep($secret, Totp::codeAt($secret, $step - 1), $now, $step - 1));
        $this->assertSame($step, Totp::matchingStep($secret, Totp::codeAt($secret, $step), $now, $step - 1));
    }

    public function testProvisioningUri(): void
    {
        $uri = Totp::provisioningUri('foobar', 'Some User', 'lanlist.info');

        $this->assertSame('otpauth://totp/lanlist.info:Some%20User?secret=MZXW6YTBOI&issuer=lanlist.info&algorithm=SHA1&digits=6&period=30', $uri);
    }

    public function testSecretBoxRoundTripAndTamper(): void
    {
        $box = new SecretBox(str_repeat('ab', 32));
        $stored = $box->encrypt('the-secret');

        $this->assertStringStartsWith('v1:', $stored);
        $this->assertStringNotContainsString('the-secret', $stored);
        $this->assertNotSame($stored, $box->encrypt('the-secret'), 'random nonce');
        $this->assertSame('the-secret', $box->decrypt($stored));

        $other = new SecretBox(str_repeat('cd', 32));
        $this->expectException(\RuntimeException::class);
        $other->decrypt($stored);
    }

    public function testSecretBoxNeedsAProperKey(): void
    {
        $this->expectException(\RuntimeException::class);
        new SecretBox('short');
    }
}
