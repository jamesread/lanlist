# Tests

`make test` runs the suite. These tests describe how the site behaves today, so the routing migration
(front controller, friendly URLs, `/api/v1`) can show it changes nothing.

## How it runs

The suite starts its own `php -S` server over `public/`, with `LANLIST_TEST_MODE=1` in its environment.
In test mode (`public/includes/functionality/test_mode.php`):

- the DB session is `READ ONLY`, so any write raises an error. The tests read the shared production DB
  and must never change it;
- email, app log rows and Apprise error notifications go to files in a temp dir for each run, so tests
  can check them;
- OliveTin calls are refused;
- the `X-Lanlist-Test-User` header sets the logged-in user (no password, no login write);
- compiled templates go to a temp dir, never to the apache-owned Smarty cache.

php-fpm clears the environment, so real web requests never enter test mode. The suite stops before any
test if the server does not answer with `X-Lanlist-Test-Mode: read-only`.

## What is covered

- `tests/fixtures/legacy_urls.php`: every legacy URL, with what it does now for a guest, a plain user,
  an organizer user, a moderator and an admin (real rows: see `tests/Support/AppTestCase.php`).
- `Http/MiscActionsTest`: every `misc.php` action on the paths that stop before writing, the
  `LEGACY_MISC_ACTION` log line, and the CSRF token on POST.
- `Http/ApiV1Test` (router mode only): every `/api/v1/` route's refusals as JSON and as HTML forms,
  the CSRF token, 405 for GET on write routes, and byte-identical output with the old feed URLs.
- `Unit/Api/*`: the write paths (clone, delete, publish, retry, abandon, ...) of the controllers in
  `src/Api/V1/`, run in-process against `Support/FakeDb`, which records SQL and never connects.
  `Support/ActionTestCase` loads the app's function files but not `config.php`.
- `Http/JsonEndpointsTest`: the `json/*.php` POST endpoints' CSRF, login, permission and input checks.
- `Http/ApiTest`: the `api.php` event feeds (json, rss, ical, csv) and how they agree.
- `Inventory/UrlInventoryTest`: scans `public/` for entry scripts and `script.php?param=` links, and
  fails on any that has no test case. A new page or link needs a case in `legacy_urls.php`.

Success paths that write (cloning or deleting an event, etc.) are not run over HTTP: see `Unit/Api`.
