<?php

declare(strict_types=1);

namespace Lanlist\Tests\Support;

use Lanlist\Routing\Urls;
use libAllure\Logger;
use libAllure\User;
use PHPUnit\Framework\TestCase;

/**
 * Runs API actions (src/Api/V1) in this process against FakeDb, so their write paths can be
 * tested without touching the shared DB: the app's function files are loaded, config.php is not,
 * and the DB handle is the fake. Test mode sends mail and app log entries to files.
 */
abstract class ActionTestCase extends TestCase
{
    protected FakeDb $db;
    private static string $dir = '';

    public static function setUpBeforeClass(): void
    {
        if (self::$dir === '') {
            self::$dir = sys_get_temp_dir() . '/lanlist-unit-' . getmypid();
            @mkdir(self::$dir, 0700, true);

            foreach (
                [
                'SITE_TITLE' => 'lanlist.info',
                'SITE_BASE_URL' => 'https://lanlist.example',
                'EMAIL_ADDRESS' => 'notifications@lanlist.example',
                'SEND_EMAIL' => false,
                'UPLOAD_TEMP_DIR' => sys_get_temp_dir(),
                ] as $name => $value
            ) {
                if (!defined($name)) {
                    define($name, $value);
                }
            }

            $functionality = dirname(__DIR__, 2) . '/public/includes/functionality/';
            foreach (['test_mode.php', 'misc.php', 'dbal.php', 'urls.php', 'organizer_visibility.php'] as $file) {
                require_once $functionality . $file;
            }

            Logger::addListener('logMessageToDatabase');
        }

        putenv('LANLIST_TEST_MODE=1');
        putenv('LANLIST_TEST_MAIL_LOG=' . self::$dir . '/mail.jsonl');
        putenv('LANLIST_TEST_APP_LOG=' . self::$dir . '/app-log.jsonl');
    }

    public static function tearDownAfterClass(): void
    {
        putenv('LANLIST_TEST_MODE');
        putenv('LANLIST_TEST_MAIL_LOG');
        putenv('LANLIST_TEST_APP_LOG');
    }

    protected function setUp(): void
    {
        file_put_contents(self::$dir . '/mail.jsonl', '');
        file_put_contents(self::$dir . '/app-log.jsonl', '');

        $this->db = new FakeDb();
        $GLOBALS['db'] = $this->db;
        $GLOBALS['tpl'] = new FakeTemplate();
        $_SESSION = [];
        Urls::force(false);
    }

    protected function tearDown(): void
    {
        unset($GLOBALS['db'], $GLOBALS['tpl']);
        $_SESSION = [];
        Urls::force(null);
    }

    /**
     * Log in as a user with these privileges (no DB: the user object is built directly).
     *
     * @param list<string> $privs
     */
    protected function loginAs(string $username, array $privs = [], int $id = 1, int $organization = 0): void
    {
        $ref = new \ReflectionClass(User::class);
        $user = $ref->newInstanceWithoutConstructor();

        foreach (
            [
            'username' => $username,
            'privs' => array_fill_keys($privs, true),
            'data' => ['id' => $id, 'username' => $username, 'organization' => $organization],
            ] as $prop => $value
        ) {
            $p = $ref->getProperty($prop);
            $p->setValue($user, $value);
        }

        $_SESSION['user'] = $user;
        $_SESSION['username'] = $username;
    }

    /**
     * A row as fetchEvent() reads it (before normalizeEvent()).
     *
     * @param array<string, mixed> $overrides
     */
    protected function scriptEvent(int $id, array $overrides = []): void
    {
        $this->db->on('/FROM\s+events e\s+LEFT JOIN \(users u\)/', [array_merge([
            'id' => $id,
            'published' => 0,
            'eventTitle' => 'Test LAN',
            'organizerId' => 319,
            'organizerTitle' => 'Test Organizer',
            'dateStart' => '2030-06-01 10:00:00',
            'dateFinish' => '2030-06-02 18:00:00',
        ], $overrides)]);
    }

    /** @return list<array<string, mixed>> */
    protected function appLog(): array
    {
        return self::jsonl(self::$dir . '/app-log.jsonl');
    }

    /** @return list<array<string, mixed>> */
    protected function sentMail(): array
    {
        return self::jsonl(self::$dir . '/mail.jsonl');
    }

    /** @return list<array<string, mixed>> */
    private static function jsonl(string $file): array
    {
        return array_map(static fn (string $l): array => json_decode($l, true), file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: []);
    }
}
