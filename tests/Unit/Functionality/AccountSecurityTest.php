<?php

declare(strict_types=1);

namespace Lanlist\Tests\Unit\Functionality;

use Lanlist\Tests\Support\ActionTestCase;

/**
 * Account takeover fixes: FormEditUser only ever edits the user it was built for, only admins can
 * make or edit admins, password reset codes are random, single-use and expire, and a missing
 * organizer belongs to nobody.
 */
final class AccountSecurityTest extends ActionTestCase
{
    private const ME = 50;
    private const VICTIM = 7;

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        foreach (['ADMIN_GID' => 1, 'MODERATOR_GID' => 2] as $name => $value) {
            if (!defined($name)) {
                define($name, $value);
            }
        }
        $root = dirname(__DIR__, 3) . '/public/includes/';
        foreach (['email_preferences.php', 'password_reset.php', 'events.php'] as $file) {
            require_once $root . 'functionality/' . $file;
        }
        require_once $root . 'classes/FormEditUser.php';
    }

    protected function setUp(): void
    {
        parent::setUp();
        $_POST = $_REQUEST = $_GET = [];
    }

    protected function tearDown(): void
    {
        $_POST = $_REQUEST = $_GET = [];
        parent::tearDown();
    }

    /** @param array<string, mixed> $overrides */
    private static function userRow(int $id, array $overrides = []): array
    {
        return array_merge([
            'id' => $id,
            'username' => 'user' . $id,
            'email' => 'user' . $id . '@example.com',
            'usernameSteam' => '',
            'discordUser' => '',
            'group' => 3,
            'organization' => 0,
            'moderatorNewsletterFrequency' => 'daily',
            'organizerUpdateEmails' => 'always',
            'eventUpdateEmails' => 'always',
        ], $overrides);
    }

    /** Answers "SELECT u.* FROM users u WHERE id = :id" with the row for whichever id was asked. */
    private function serveUsers(array $rowsById): void
    {
        $db = $this->db;
        $this->db->on('/SELECT u\.\* FROM users u WHERE id/', static function () use ($db, $rowsById): array {
            $last = null;
            foreach ((new \ReflectionProperty($db, 'executed'))->getValue($db) as $e) {
                if (str_contains($e['sql'], 'SELECT u.* FROM users u')) {
                    $last = $e;
                }
            }
            $id = (int) ($last['params'][':id'] ?? 0);

            return isset($rowsById[$id]) ? [$rowsById[$id]] : [];
        });
        $this->db->on('/FROM groups g/', [
            ['id' => 1, 'title' => 'admins'],
            ['id' => 2, 'title' => 'Moderators'],
            ['id' => 3, 'title' => 'Users'],
        ]);
    }

    private static function newEditUserForm(): \FormEditUser
    {
        (new \ReflectionProperty(\libAllure\Form::class, 'registeredForms'))->setValue(null, []);

        return new \FormEditUser();
    }

    private static function hasElement(\FormEditUser $form, string $name): bool
    {
        try {
            $form->getElement($name);

            return true;
        } catch (\Exception) {
            return false;
        }
    }

    private static function targetId(\FormEditUser $form): int
    {
        return (new \ReflectionProperty($form, 'targetId'))->getValue($form);
    }

    public function testAPlainUserAlwaysEditsThemselvesWhateverUidIsPosted(): void
    {
        $this->loginAs('me', [], self::ME);
        $this->serveUsers([self::ME => self::userRow(self::ME), self::VICTIM => self::userRow(self::VICTIM)]);
        $_POST['formEditUser-uid'] = $_REQUEST['formEditUser-uid'] = (string) self::VICTIM;

        $form = self::newEditUserForm();

        $this->assertSame(self::ME, self::targetId($form));
        $this->assertFalse(self::hasElement($form, 'group'));
    }

    public function testAUserEditorEditsTheRequestedUser(): void
    {
        $this->loginAs('mod', ['EDIT_USER'], self::ME);
        $this->serveUsers([self::ME => self::userRow(self::ME), self::VICTIM => self::userRow(self::VICTIM)]);
        $this->db->on('/SELECT 1 FROM users u WHERE u.id = :id AND/', []);
        $_REQUEST['formEditUser-uid'] = (string) self::VICTIM;

        $form = self::newEditUserForm();

        $this->assertSame(self::VICTIM, self::targetId($form));
        $this->assertTrue(self::hasElement($form, 'group'));
        $this->assertArrayNotHasKey(ADMIN_GID, $form->getElement('group')->options, 'only admins can offer the admin group');
    }

    public function testAUserEditorCannotEditAnAdmin(): void
    {
        $this->loginAs('mod', ['EDIT_USER'], self::ME);
        $this->serveUsers([self::VICTIM => self::userRow(self::VICTIM, ['group' => ADMIN_GID])]);
        $this->db->on('/SELECT 1 FROM users u WHERE u.id = :id AND/', [['1' => 1]]);
        $_REQUEST['formEditUser-uid'] = (string) self::VICTIM;

        $this->expectException(\libAllure\exceptions\SimpleFatalError::class);
        self::newEditUserForm();
    }

    public function testAnAdminCanEditAnAdmin(): void
    {
        $this->loginAs('boss', ['EDIT_USER', 'SUPERUSER'], self::ME);
        $this->serveUsers([self::VICTIM => self::userRow(self::VICTIM, ['group' => ADMIN_GID])]);
        $this->db->on('/SELECT 1 FROM users u WHERE u.id = :id AND/', [['1' => 1]]);
        $_REQUEST['formEditUser-uid'] = (string) self::VICTIM;

        $this->assertSame(self::VICTIM, self::targetId(self::newEditUserForm()));
    }

    public function testNobodyChangesTheirOwnGroup(): void
    {
        $this->loginAs('mod', ['EDIT_USER'], self::ME);
        $this->serveUsers([self::ME => self::userRow(self::ME, ['group' => MODERATOR_GID])]);

        $form = self::newEditUserForm();

        $this->assertSame(self::ME, self::targetId($form));
        $this->assertFalse(self::hasElement($form, 'group'));
    }

    public function testAUserEditorCannotPostTheAdminGroup(): void
    {
        $this->loginAs('mod', ['EDIT_USER'], self::ME);
        $this->serveUsers([self::ME => self::userRow(self::ME), self::VICTIM => self::userRow(self::VICTIM)]);
        $this->db->on('/SELECT 1 FROM users u WHERE u.id = :id AND/', []);
        $_REQUEST['formEditUser-uid'] = (string) self::VICTIM;
        $form = self::newEditUserForm();

        $_POST = [
            'formEditUser-submit' => 'formEditUser',
            'formEditUser-uid' => (string) self::VICTIM,
            'formEditUser-email' => 'user7@example.com',
            'formEditUser-usernameSteam' => '',
            'formEditUser-discordUser' => '',
            'formEditUser-group' => (string) ADMIN_GID,
            'formEditUser-organizer' => '0',
            'formEditUser-password' => '',
        ];

        $this->assertFalse($form->validate());
        $this->assertSame('Only admins can make someone an admin.', $form->getElement('group')->getValidationError());
    }

    public function testResetCodesAreRandomAndOnlyTheirHashIsStored(): void
    {
        $a = lanlistNewPasswordResetCode();
        $b = lanlistNewPasswordResetCode();

        $this->assertMatchesRegularExpression('/^[a-f0-9]{32}$/', $a);
        $this->assertNotSame($a, $b);
        $this->assertSame(hash('sha256', $a), lanlistHashPasswordResetCode($a));
    }

    public function testResetCodeLookupChecksExpiryAndHash(): void
    {
        $this->assertNull(lanlistUserIdByPasswordResetCode('5f1d2a3b4c5d6'), 'old uniqid() codes are refused without a query');
        $this->assertNull(lanlistUserIdByPasswordResetCode(''));

        $code = lanlistNewPasswordResetCode();
        $this->db->on('/FROM users WHERE resetCode = :code AND resetCodeExpiry > NOW\(\)/', [['id' => 9]]);

        $this->assertSame(9, lanlistUserIdByPasswordResetCode($code));
    }

    public function testUsingACodeClearsItAndOnlyWorksOnce(): void
    {
        $this->db->on('/^UPDATE users SET password/', [], 1);
        $this->assertTrue(lanlistUsePasswordResetCode(9, 'hash'));

        $write = $this->db->writes()[0];
        $this->assertStringContainsString('resetCode = NULL', $write['sql']);
        $this->assertStringContainsString('resetCodeExpiry > NOW()', $write['sql']);
        $this->assertSame(9, $write['params'][':id']);

        $this->db->on('/^UPDATE users SET password/', [], 0);
        $this->assertFalse(lanlistUsePasswordResetCode(9, 'hash'), 'already used or expired');
    }

    public function testAMissingOrganizerBelongsToNobody(): void
    {
        $this->loginAs('orgless', [], self::ME, 0);
        $this->assertFalse(lanlistUserBelongsToOrganizer(null));
        $this->assertFalse(lanlistUserBelongsToOrganizer(0));
        $this->assertFalse(canEditEvent(null), 'an orgless user no longer owns orgless events');

        $this->loginAs('member', [], self::ME, 322);
        $this->assertTrue(lanlistUserBelongsToOrganizer(322));
        $this->assertTrue(lanlistUserBelongsToOrganizer('322'));
        $this->assertFalse(lanlistUserBelongsToOrganizer(319));
        $this->assertFalse(canEditEvent(null));
        $this->assertTrue(canEditEvent(322));
    }
}
