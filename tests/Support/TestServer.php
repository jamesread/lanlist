<?php

declare(strict_types=1);

namespace Lanlist\Tests\Support;

/**
 * Runs `php -S` over public/ with LANLIST_TEST_MODE=1.
 *
 * Test mode (public/includes/functionality/test_mode.php) makes the DB session read-only,
 * and sends email, app logs and error notifications to files in a per-run temp dir.
 * Before any test runs, a preflight request checks the server really is in test mode.
 */
final class TestServer
{
    private static $process = null;
    private static ?string $baseUrl = null;
    private static ?string $runDir = null;

    public static function baseUrl(): string
    {
        if (self::$baseUrl === null) {
            self::start();
        }

        return self::$baseUrl;
    }

    /** Set LANLIST_TEST_ROUTER=1 to run every request through public/router.php, as nginx will. */
    public static function usesRouter(): bool
    {
        return getenv('LANLIST_TEST_ROUTER') === '1';
    }

    public static function runDir(): string
    {
        self::baseUrl();

        return self::$runDir;
    }

    public static function mailLog(): string
    {
        return self::runDir() . '/mail.jsonl';
    }

    public static function appLog(): string
    {
        return self::runDir() . '/app-log.jsonl';
    }

    public static function errorLog(): string
    {
        return self::runDir() . '/errors.jsonl';
    }

    public static function phpErrorLog(): string
    {
        return self::runDir() . '/php-errors.log';
    }

    private static function start(): void
    {
        $existing = getenv('LANLIST_TEST_BASE_URL');

        if ($existing !== false && $existing !== '') {
            throw new \RuntimeException('LANLIST_TEST_BASE_URL is not supported: tests must use their own test-mode server.');
        }

        $root = dirname(__DIR__, 2);
        self::$runDir = sys_get_temp_dir() . '/lanlist-tests-' . getmypid();
        @mkdir(self::$runDir . '/sessions', 0700, true);
        @mkdir(self::$runDir . '/smarty', 0700, true);

        $port = self::freePort();

        $cmd = [
            PHP_BINARY,
            '-d', 'session.save_path=' . self::$runDir . '/sessions',
            '-d', 'display_errors=0',
            '-d', 'log_errors=1',
            '-d', 'error_log=' . self::$runDir . '/php-errors.log',
            '-S', '127.0.0.1:' . $port,
            '-t', $root . '/public',
        ];

        if (self::usesRouter()) {
            $cmd[] = $root . '/public/router.php';
        }

        $env = getenv();
        $env['LANLIST_TEST_MODE'] = '1';
        $env['LANLIST_TEST_MAIL_LOG'] = self::$runDir . '/mail.jsonl';
        $env['LANLIST_TEST_APP_LOG'] = self::$runDir . '/app-log.jsonl';
        $env['LANLIST_TEST_ERROR_LOG'] = self::$runDir . '/errors.jsonl';
        $env['LANLIST_TEST_SMARTY_DIR'] = self::$runDir . '/smarty';
        $env['PHP_CLI_SERVER_WORKERS'] = '4';

        $spec = [
            0 => ['file', '/dev/null', 'r'],
            1 => ['file', self::$runDir . '/server.log', 'a'],
            2 => ['file', self::$runDir . '/server.log', 'a'],
        ];

        self::$process = proc_open($cmd, $spec, $pipes, $root . '/public', $env);

        if (!is_resource(self::$process)) {
            throw new \RuntimeException('Could not start php -S');
        }

        self::$baseUrl = 'http://127.0.0.1:' . $port;

        $deadline = microtime(true) + 10;
        while (microtime(true) < $deadline) {
            $sock = @fsockopen('127.0.0.1', $port, $errno, $errstr, 0.2);
            if ($sock) {
                fclose($sock);
                break;
            }
            usleep(100000);
        }

        self::preflight();
    }

    private static function preflight(): void
    {
        $response = Http::request('GET', '/contact.php');

        if ($response->header('x-lanlist-test-mode') !== 'read-only') {
            self::stop();
            fwrite(STDERR, "Test server is not in read-only test mode; refusing to run tests.\n");
            exit(1);
        }
    }

    public static function stop(): void
    {
        if (is_resource(self::$process)) {
            $status = proc_get_status(self::$process);
            if ($status['running']) {
                // php -S with workers forks children: kill the whole group.
                posix_kill($status['pid'], SIGTERM);
            }
            proc_close(self::$process);
        }

        self::$process = null;
    }

    private static function freePort(): int
    {
        $sock = stream_socket_server('tcp://127.0.0.1:0');
        $name = stream_socket_get_name($sock, false);
        fclose($sock);

        return (int) substr($name, strrpos($name, ':') + 1);
    }
}
