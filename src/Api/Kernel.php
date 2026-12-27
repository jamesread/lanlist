<?php

declare(strict_types=1);

namespace Lanlist\Api;

use Lanlist\Routing\Urls;

/**
 * Runs an API action and renders its Result or ApiException, as JSON or as HTML.
 *
 * HTML is what the pages have always shown: the redirect page with a message, the login redirect,
 * the "Something went wrong" page for a refused permission. Each entry point picks the mode:
 * /api/v1/ routes by what the caller sent (see Request::wantsJson()), misc.php always HTML,
 * json/*.php always JSON.
 *
 * Needs the app loaded (includes/common.php): HTML rendering uses its redirect() and error handler.
 */
final class Kernel
{
    public const HTML = 'html';
    public const JSON = 'json';

    /**
     * @param callable(): Result $action
     * @param bool $rootRelative make relative redirect targets (siteChecks.php) start at the site root,
     *                           for actions served under a nested path such as /api/v1/events/1/publish
     */
    public static function run(callable $action, string $mode, bool $checkCsrf, bool $rootRelative = false): void
    {
        try {
            if ($checkCsrf && !Csrf::valid(Csrf::sent())) {
                throw ApiException::csrf();
            }

            $result = $action();
        } catch (ApiException $e) {
            self::renderError($e, $mode);

            return;
        }

        self::render($result, $mode, $rootRelative);
    }

    /**
     * A /api/v1/ route from src/Routing/routes.php: $handler(array $vars, Request $request): Result.
     * GET routes only read; every other method needs the CSRF token, unless a service account token
     * authenticated the request.
     *
     * @param callable(array<string, string>, Request): Result $handler
     * @param array<string, string> $vars
     */
    public static function handleRoute(callable $handler, array $vars): void
    {
        $request = Request::fromGlobals();
        // A token request (TokenAuth) always gets JSON, and needs no CSRF token: it has no cookie.
        $mode = TokenAuth::active() || $request->wantsJson() ? self::JSON : self::HTML;
        $checkCsrf = !TokenAuth::active() && !in_array($request->method(), ['GET', 'HEAD'], true);

        self::run(static fn (): Result => $handler($vars, $request), $mode, $checkCsrf, true);
    }

    private static function render(Result $result, string $mode, bool $rootRelative): void
    {
        if ($result->kind === Result::RAW) {
            foreach ($result->headers as $name => $value) {
                header($name . ': ' . $value);
            }
            echo $result->body;

            return;
        }

        if ($result->kind === Result::JSON || $mode === self::JSON) {
            foreach ($result->headers as $name => $value) {
                header($name . ': ' . $value);
            }
            self::sendJson($result->json ?? [], $result->status);

            return;
        }

        $target = (string) $result->redirect;
        if ($rootRelative && !preg_match('#^(/|[a-z][a-z0-9+.-]*:)#i', $target)) {
            $target = '/' . $target;
        }

        redirect($target, $result->message);
    }

    private static function renderError(ApiException $e, string $mode): void
    {
        if ($mode === self::JSON) {
            self::sendJson(['ok' => false, 'error' => $e->getMessage()] + ($e->fields === [] ? [] : ['fields' => $e->fields]), $e->status);

            return;
        }

        switch ($e->kind) {
            case ApiException::NOT_LOGGED_IN:
                redirect(Urls::to('login'), 'You need to login to access this part of the site.');

                return;
            case ApiException::FORBIDDEN:
                throw new \libAllure\exceptions\SimpleFatalError($e->getMessage());
            case ApiException::CSRF:
                http_response_code(403);
                require_once 'includes/widgets/header.minimal.php';
                echo '<h1>Not done</h1><p><span class = "karmaBad">' . htmlspecialchars($e->getMessage(), ENT_QUOTES, 'UTF-8') . '</span></p>';
                require_once 'includes/widgets/footer.minimal.php';

                return;
            case ApiException::SERVER_ERROR:
                throw $e->getPrevious() ?? $e;
            default:
                http_response_code($e->status);
                throw new \RuntimeException($e->getMessage(), 0, $e);
        }
    }

    /** @param array<mixed> $data */
    private static function sendJson(array $data, int $status): void
    {
        if ($status !== 200) {
            http_response_code($status);
        }
        header('Content-Type: application/json');
        echo json_encode($data);
    }
}
