<?php

declare(strict_types=1);

namespace Lanlist\Tests\Unit\Functionality;

use PHPUnit\Framework\TestCase;

/** The "password accepted, code next" state between login.php and twoFactor.php. */
final class PendingLoginTest extends TestCase
{
    public static function setUpBeforeClass(): void
    {
        require_once dirname(__DIR__, 3) . '/public/includes/functionality/two_factor.php';
    }

    protected function setUp(): void
    {
        $_SESSION = [];
    }

    public function testNoPendingLogin(): void
    {
        $this->assertNull(lanlistPendingLogin());

        $_SESSION[LANLIST_PENDING_LOGIN_KEY] = ['userId' => 3];
        $this->assertNull(lanlistPendingLogin(), 'incomplete');
    }

    public function testCodeStepExpiresAfterFiveMinutes(): void
    {
        $_SESSION[LANLIST_PENDING_LOGIN_KEY] = ['userId' => 3, 'username' => 'pleb', 'mode' => LANLIST_PENDING_VERIFY, 'at' => 1000];
        $_SESSION[LANLIST_TOTP_SETUP_KEY] = 'ABCD';

        $this->assertSame('pleb', lanlistPendingLogin(1000 + LANLIST_PENDING_LOGIN_SECONDS)['username']);
        $this->assertNull(lanlistPendingLogin(1001 + LANLIST_PENDING_LOGIN_SECONDS));
        $this->assertArrayNotHasKey(LANLIST_PENDING_LOGIN_KEY, $_SESSION, 'cleared');
        $this->assertArrayNotHasKey(LANLIST_TOTP_SETUP_KEY, $_SESSION);
    }

    public function testStaffSetupGetsLonger(): void
    {
        $_SESSION[LANLIST_PENDING_LOGIN_KEY] = ['userId' => 1, 'username' => 'admin', 'mode' => LANLIST_PENDING_SETUP, 'at' => 1000];

        $this->assertNotNull(lanlistPendingLogin(1000 + LANLIST_PENDING_LOGIN_SECONDS + 60));
        $this->assertNull(lanlistPendingLogin(1001 + LANLIST_PENDING_SETUP_SECONDS));
    }
}
