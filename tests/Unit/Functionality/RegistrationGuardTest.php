<?php

declare(strict_types=1);

namespace Lanlist\Tests\Unit\Functionality;

use Lanlist\Api\Csrf;
use Lanlist\Tests\Support\ActionTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/** Anti-bot checks on registration (registration_guard.php, FormRegister) and email verification. */
final class RegistrationGuardTest extends ActionTestCase
{
    private const CLOUDFLARE_IP = '172.69.235.152';

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        $root = dirname(__DIR__, 3) . '/public/includes/';
        foreach (['csrf.php', 'registration_guard.php', 'login_limits.php', 'email_verification.php', 'email.php'] as $file) {
            require_once $root . 'functionality/' . $file;
        }
        require_once $root . 'classes/FormRegister.php';

        if (!defined('ADMIN_GID')) {
            define('ADMIN_GID', 1);
        }
    }

    protected function setUp(): void
    {
        parent::setUp();
        $_POST = [];
        $_SERVER['REMOTE_ADDR'] = '203.0.113.9';
        $_SERVER['REQUEST_METHOD'] = 'POST';
        unset($_SERVER['HTTP_CF_CONNECTING_IP']);
    }

    protected function tearDown(): void
    {
        $_POST = [];
        unset($_SERVER['REMOTE_ADDR'], $_SERVER['REQUEST_METHOD'], $_SERVER['HTTP_CF_CONNECTING_IP']);
        parent::tearDown();
    }

    /** @return iterable<string, array{string, string, bool}> */
    public static function cidrCases(): iterable
    {
        yield 'v4 inside' => ['172.69.235.152', '172.64.0.0/13', true];
        yield 'v4 outside' => ['172.72.0.1', '172.64.0.0/13', false];
        yield 'v4 /32' => ['10.1.2.3', '10.1.2.3/32', true];
        yield 'v4 odd bits' => ['188.114.111.255', '188.114.96.0/20', true];
        yield 'v6 inside' => ['2606:4700:10::ac43:1', '2606:4700::/32', true];
        yield 'v6 outside' => ['2a01:7e01::1', '2606:4700::/32', false];
        yield 'v4 against v6' => ['172.69.235.152', '2606:4700::/32', false];
        yield 'garbage' => ['not-an-ip', '172.64.0.0/13', false];
    }

    #[DataProvider('cidrCases')]
    public function testIpInCidr(string $ip, string $cidr, bool $expected): void
    {
        $this->assertSame($expected, lanlistIpInCidr($ip, $cidr));
    }

    public function testCloudflareHeaderIsOnlyBelievedFromCloudflare(): void
    {
        $this->assertSame('198.51.100.7', lanlistClientIp(['REMOTE_ADDR' => self::CLOUDFLARE_IP, 'HTTP_CF_CONNECTING_IP' => '198.51.100.7']));
        // Someone connecting straight to the origin can't pick their own IP.
        $this->assertSame('203.0.113.9', lanlistClientIp(['REMOTE_ADDR' => '203.0.113.9', 'HTTP_CF_CONNECTING_IP' => '198.51.100.7']));
        $this->assertSame(self::CLOUDFLARE_IP, lanlistClientIp(['REMOTE_ADDR' => self::CLOUDFLARE_IP, 'HTTP_CF_CONNECTING_IP' => 'junk']));
        $this->assertSame('unknown', lanlistClientIp([]));
    }

    public function testTimeTrap(): void
    {
        $now = 1_800_000_000;
        $this->assertSame('no_session', lanlistRegistrationTimingProblem(null, $now));
        $this->assertSame('too_fast', lanlistRegistrationTimingProblem($now - 1, $now));
        $this->assertNull(lanlistRegistrationTimingProblem($now - 3, $now));
        $this->assertNull(lanlistRegistrationTimingProblem($now - 7200, $now));
        $this->assertSame('form_expired', lanlistRegistrationTimingProblem($now - 7201, $now));
    }

    public function testTurnstileVerify(): void
    {
        $reply = static fn (?string $body): \Closure => static fn (string $url, array $fields): ?string => $body;

        $this->assertNull(lanlistTurnstileVerify('tok', '1.2.3.4', $reply('{"success":true,"action":"register"}')));
        $this->assertSame('turnstile', lanlistTurnstileVerify('tok', '1.2.3.4', $reply('{"success":false,"error-codes":["invalid-input-response"]}')));
        $this->assertSame('turnstile', lanlistTurnstileVerify('tok', '1.2.3.4', $reply('{"success":true,"action":"login"}')));
        // The login form's widget (login limits) has its own action, so a token from one form can't be used on the other.
        $this->assertNull(lanlistTurnstileVerify('tok', '1.2.3.4', $reply('{"success":true,"action":"login"}'), LANLIST_LOGIN_TURNSTILE_ACTION));
        $this->assertSame('turnstile', lanlistTurnstileVerify('tok', '1.2.3.4', $reply('{"success":true,"action":"register"}'), LANLIST_LOGIN_TURNSTILE_ACTION));
        $this->assertSame('turnstile', lanlistTurnstileVerify('', '1.2.3.4', $reply('{"success":true}')));
        $this->assertSame('turnstile_unavailable', lanlistTurnstileVerify('tok', '1.2.3.4', $reply(null)));
        $this->assertSame('turnstile_unavailable', lanlistTurnstileVerify('tok', '1.2.3.4', $reply('<html>')));
        $this->assertSame('turnstile_unavailable', lanlistTurnstileVerify('tok', '1.2.3.4', $reply('{"success":false,"error-codes":["invalid-input-secret"]}')));
    }

    public function testTurnstileIsSentTheTokenAndIp(): void
    {
        $seen = [];
        lanlistTurnstileVerify('tok', '1.2.3.4', static function (string $url, array $fields) use (&$seen): string {
            $seen = ['url' => $url] + $fields;

            return '{"success":true}';
        });

        $this->assertSame(LANLIST_TURNSTILE_VERIFY_URL, $seen['url']);
        $this->assertSame('tok', $seen['response']);
        $this->assertSame('1.2.3.4', $seen['remoteip']);
    }

    public function testDisposableDomains(): void
    {
        $this->assertTrue(lanlistEmailIsDisposable('bot@mailinator.com'));
        $this->assertTrue(lanlistEmailIsDisposable('bot@MAILINATOR.com'));
        $this->assertTrue(lanlistEmailIsDisposable('bot@x.mailinator.com'), 'subdomains of a throwaway domain count');
        $this->assertFalse(lanlistEmailIsDisposable('person@gmail.com'));
        $this->assertFalse(lanlistEmailIsDisposable('person@example.co.uk'));
    }

    public function testEmailProblems(): void
    {
        $dnsOk = static fn (string $host, string $type): bool => true;
        $dnsNone = static fn (string $host, string $type): bool => false;

        $this->assertNull(lanlistRegistrationEmailProblem('person@example.com', $dnsOk));
        $this->assertStringContainsString('valid email', (string) lanlistRegistrationEmailProblem('not an email', $dnsOk));
        $this->assertStringContainsString('temporary', (string) lanlistRegistrationEmailProblem('bot@mailinator.com', $dnsOk));
        $this->assertStringContainsString("can't receive", (string) lanlistRegistrationEmailProblem('person@nowhere.example', $dnsNone));
    }

    public function testRateLimits(): void
    {
        $this->db->on('/FROM registration_attempts/', [['total' => 1, 'fromIp' => 1]]);
        $this->assertNull(lanlistRegistrationRateLimitProblem('1.2.3.4'));

        $this->db = new \Lanlist\Tests\Support\FakeDb();
        $GLOBALS['db'] = $this->db;
        $this->db->on('/FROM registration_attempts/', [['total' => 3, 'fromIp' => 3]]);
        $this->assertSame('rate_limited_ip', lanlistRegistrationRateLimitProblem('1.2.3.4'));

        $this->db = new \Lanlist\Tests\Support\FakeDb();
        $GLOBALS['db'] = $this->db;
        $this->db->on('/FROM registration_attempts/', [['total' => 20, 'fromIp' => 0]]);
        $this->assertSame('rate_limited_site', lanlistRegistrationRateLimitProblem('1.2.3.4'));
    }

    public function testResendIsLimited(): void
    {
        $now = 1_800_000_000;
        $this->assertTrue(lanlistCanResendEmailVerification(['emailVerifySent' => null], $now));
        $this->assertFalse(lanlistCanResendEmailVerification(['emailVerifySent' => date('Y-m-d H:i:s', $now - 60)], $now));
        $this->assertTrue(lanlistCanResendEmailVerification(['emailVerifySent' => date('Y-m-d H:i:s', $now - 601)], $now));
    }

    public function testVerifyCodesMustLookRight(): void
    {
        $this->assertNull(lanlistUserByEmailVerifyCode("' OR 1=1 --"));
        $this->assertSame([], $this->db->writes());
        $this->assertMatchesRegularExpression('/^[a-f0-9]{64}$/', lanlistNewEmailVerifyCode());
    }

    public function testSendingTheLinkStoresTheCodeAndEmailsIt(): void
    {
        lanlistSendEmailVerification(['id' => 42, 'username' => 'newbie', 'email' => 'newbie@example.com']);

        $writes = $this->db->writes();
        $this->assertCount(1, array_filter($writes, static fn (array $w): bool => str_contains($w['sql'], 'emailVerifyCode = :code')));
        $mail = $this->sentMail();
        $this->assertCount(1, $mail);
        $this->assertSame('newbie@example.com', $mail[0]['to']);
        $this->assertStringContainsString('email.verifyEmail.tpl', $mail[0]['content']);
        $this->assertStringContainsString('verifyEmail.php?code=', $mail[0]['content']);
    }

    public function testConfirmingSendsTheWelcomeEmail(): void
    {
        $this->db->on('/FROM users u.*group/i', []);
        lanlistConfirmEmail(['id' => 42, 'username' => 'newbie', 'email' => 'newbie@example.com']);

        $this->assertNotEmpty(array_filter($this->db->writes(), static fn (array $w): bool => str_contains($w['sql'], 'emailVerified = NOW()')));
        $welcome = array_values(array_filter($this->sentMail(), static fn (array $m): bool => $m['to'] === 'newbie@example.com'));
        $this->assertCount(1, $welcome);
        $this->assertStringContainsString('email.welcome.tpl', $welcome[0]['content']);
    }

    // FormRegister: the checks run in order, and a bot that fills the honeypot is told nothing.

    /** libAllure refuses to build a form with the same name twice in one process. */
    private static function newForm(): \FormRegister
    {
        (new \ReflectionProperty(\libAllure\Form::class, 'registeredForms'))->setValue(null, []);

        return new \FormRegister();
    }

    /** @param array<string, string> $fields */
    private function submit(array $fields = [], array $extraPost = [], bool $csrf = true, ?int $shownAgo = 10, array $rate = ['total' => 0, 'fromIp' => 0]): \FormRegister
    {
        $form = self::newForm();
        $form->dnsCheck = static fn (string $host, string $type): bool => true;
        $fields += ['username' => 'realperson', 'password1' => 'secret123', 'password2' => 'secret123', 'email' => 'real@example.com'];

        $_POST = $extraPost;
        foreach ($fields as $name => $value) {
            $_POST[$form->getElement($name)->getName()] = $value;
        }
        $_POST[$form->getElement('submit')->getName()] = 'formRegister';

        if ($csrf) {
            $_POST[Csrf::FIELD] = Csrf::token();
        }
        if ($shownAgo !== null) {
            $_SESSION[LANLIST_REGISTER_SESSION_KEY] = time() - $shownAgo;
        }

        $this->db->on('/FROM registration_attempts/', [$rate]);
        $this->lastValid = $form->validate();

        return $form;
    }

    private bool $lastValid = false;

    /** @return list<string> */
    private function attemptOutcomes(): array
    {
        $out = [];
        foreach ($this->db->writes() as $w) {
            if (str_contains($w['sql'], 'INSERT INTO registration_attempts')) {
                $out[] = (string) $w['params'][':outcome'];
            }
        }

        return $out;
    }

    public function testAGoodRegistrationPasses(): void
    {
        $form = $this->submit();

        $this->assertTrue($this->lastValid, (string) $form->getElement('email')->getValidationError());
        $this->assertSame([], $this->attemptOutcomes());
    }

    public function testTheHoneypotPassesQuietlyButIsRecorded(): void
    {
        $form = $this->submit([], [LANLIST_REGISTER_HONEYPOT_FIELD => 'http://spam.example']);

        $this->assertTrue($this->lastValid, 'looks like success to the bot');
        $this->assertSame(['honeypot'], $this->attemptOutcomes());
        $this->assertSame('', (string) $form->getElement('email')->getValidationError());
    }

    /** @return iterable<string, array{array<string, mixed>, string}> */
    public static function blockedCases(): iterable
    {
        yield 'no CSRF token' => [['csrf' => false], 'csrf'];
        yield 'form never shown' => [['shownAgo' => null], 'no_session'];
        yield 'sent too fast' => [['shownAgo' => 1], 'too_fast'];
        yield 'form too old' => [['shownAgo' => 7300], 'form_expired'];
    }

    /** @param array<string, mixed> $how */
    #[DataProvider('blockedCases')]
    public function testBotChecksBlock(array $how, string $outcome): void
    {
        $form = $this->submit([], [], $how['csrf'] ?? true, array_key_exists('shownAgo', $how) ? $how['shownAgo'] : 10);

        $this->assertFalse($this->lastValid);
        $this->assertSame([$outcome], $this->attemptOutcomes());
        $this->assertSame(LANLIST_REGISTER_BLOCK_MESSAGES[$outcome], $form->getElement('email')->getValidationError());
        $this->assertSame('REGISTRATION_BLOCKED', $this->appLog()[0]['eventType'] ?? null);
    }

    public function testShowingTheFormStartsTheTimeTrap(): void
    {
        $_SERVER['REQUEST_METHOD'] = 'GET';
        self::newForm();

        $this->assertIsInt($_SESSION[LANLIST_REGISTER_SESSION_KEY] ?? null);
    }

    public function testRateLimitedRegistrationsAreBlocked(): void
    {
        $this->submit([], [], true, 10, ['total' => 5, 'fromIp' => 3]);

        $this->assertFalse($this->lastValid);
        $this->assertSame(['rate_limited_ip'], $this->attemptOutcomes());
    }

    public function testThrowawayAndDuplicateEmailsAreRefused(): void
    {
        $form = $this->submit(['email' => 'bot@mailinator.com']);
        $this->assertFalse($this->lastValid);
        $this->assertStringContainsString('temporary', (string) $form->getElement('email')->getValidationError());

        $this->setUp();
        $this->db->on('/LOWER\(TRIM\(email\)\)/', [['id' => 9]]);
        $form = $this->submit(['email' => 'Taken@Example.com ']);
        $this->assertFalse($this->lastValid);
        $this->assertStringContainsString('already has an account', (string) $form->getElement('email')->getValidationError());
    }

    public function testTurnstileKeysComeFromTheServerConfigFile(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'lanlist-env');
        file_put_contents($file, "MYSQL_USER=x\n# comment\nTURNSTILE_SITE_KEY=\"0xSITE\"\nexport TURNSTYLE_SECRET_KEY = 0xSECRET\n");
        $env = lanlistServerConfigEnv($file);
        unlink($file);

        $this->assertSame('0xSITE', lanlistTurnstileSetting('SITE_KEY', $env));
        $this->assertSame('0xSECRET', lanlistTurnstileSetting('SECRET_KEY', $env), 'the TURNSTYLE_ spelling works too');
        $this->assertSame('', lanlistTurnstileSetting('SITE_KEY', []));
        $this->assertSame([], lanlistServerConfigEnv(), 'tests never read the real file');
    }

    public function testTheFormHasTheHoneypotAndCsrfButNoTurnstileWithoutKeys(): void
    {
        $html = lanlistRegistrationGuardHtml();

        $this->assertStringContainsString('name="' . LANLIST_REGISTER_HONEYPOT_FIELD . '"', $html);
        $this->assertStringContainsString('name="' . Csrf::FIELD . '"', $html);
        $this->assertStringNotContainsString('cf-turnstile', $html);
        $this->assertFalse(lanlistTurnstileEnabled());
    }
}
