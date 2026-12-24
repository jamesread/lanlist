# Routing

All PHP requests go through one front controller, `public/router.php`, which uses
`Lanlist\Routing\Router` (`src/Routing/`). It handles each request in this order:

1. new routes from `src/Routing/routes.php` (FastRoute);
2. legacy scripts, `public/*.php` and `public/json/*.php`, at the same URLs as before (`/` → `index.php`,
   PATH_INFO kept). Before running the script, the router sets `SCRIPT_NAME`, `SCRIPT_FILENAME` and
   `PHP_SELF` and chdirs, the way php-fpm would, so canonical URLs and relative requires don't change;
3. `/includes/...` → 404 (these files used to be served, templates included);
4. other existing files → served as static files (nginx does this before PHP; `php -S` asks the router);
5. anything else → 404.

## Friendly URLs

| Page | Friendly URL | Old URL (still works: GET → 301) |
| --- | --- | --- |
| map / home | `/` | `/index.php`, `/eventsMap.php` |
| events list | `/events`, `/events?mode=past`, `/events?mode=country&country=France` | `/eventsList.php?...` |
| event | `/events/778-epic50` | `/viewEvent.php?id=778` |
| organizers | `/organizers` | `/listOrganizers.php` |
| organizer | `/organizers/328-the-basement-lan` | `/viewOrganizer.php?id=328` |
| venues | `/venues`, `/venues?country=France` | `/listVenues.php?...` |
| venue | `/venues/277` | `/viewVenue.php?id=277` |
| user | `/users/562` | `/viewUser.php?id=562` |
| login | `/login` | `/login.php` |
| confirm email link | `/verify-email?code=...` | `/verifyEmail.php?code=...` |
| moderator control panel | `/moderation` | `/siteChecks.php` |
| random organizer queue | `/moderation/random` | `/moderation-rando.php?...` |

The routes are in `src/Routing/routes.php`; each one runs the old script, with the id from the
path in `$_GET`. Link to these pages with `url('event', ['id' => $id, 'title' => $title])` in PHP
(`urlAbsolute()` for emails and feeds) or `{url to=event id=$e.id title=$e.title}` in templates,
never by hand: `UrlInventoryTest` fails on a hand-written link.

- **Which form is printed.** Friendly URLs only when the request came through `router.php`, which
  is the only thing that can serve them. Until nginx sends requests to the router, every page
  prints the old URLs and nothing redirects, so the site works the same either way. On the CLI
  (scheduler, newsletter, email jobs) the old URLs are printed unless `config.php` has
  `define('FRIENDLY_URLS', true);`: set it once nginx uses the router.
- **301s.** A successful GET or HEAD of a page whose canonical path is not the one requested (an old
  `.php` URL, a missing or stale slug) gets a 301 to the canonical URL, keeping `utm_*` and other
  tracking params (`lanlistRedirectToCanonical()`, from `header.php` and `login.php`). POSTs, 404s,
  error pages and `redirect()` pages are never redirected, so old form actions keep working.
- **Slugs** come from the event or organizer title (`Urls::slug()`). Only the id matters: a renamed
  event's old slug 301s to the new one.
- **Relative links.** The pages are full of relative links (`formHandler.php?...`, `resources/...`).
  On a nested URL such as `/events/778-x` they would resolve under `/events/`, so there (only)
  both headers print `<base href = "/" />` (`Urls::needsBaseHref()`); a `#anchor` link on such a
  page would then point at the home page, so don't use one there. Scripts that build URLs should resolve against
  `document.baseURI`, not `window.location`.
- **Feeds.** RSS item links are friendly, but each `<guid>` stays the old URL so feed readers don't
  see every item as new. The sitemap, iCal `URL:` lines and JSON-LD use friendly URLs.

## API (`/api/v1/`)

The actions that were `misc.php?action=...`, `json/*.php` and `api.php` are routes under `/api/v1/`
(`src/Api/V1/Routes.php`), each a method on a controller in `src/Api/V1/`. A later `/api/v2/` gets
its own routes and controllers; v1 keeps working.

| Route | Was |
| --- | --- |
| `POST /api/v1/events/{id}/publish` (`published` = 0/1; none toggles) | `misc.php?action=toggleEvent`, `json/setEventPublished.php` |
| `POST /api/v1/events/{id}/clone` | `misc.php?action=cloneEvent` |
| `DELETE /api/v1/events/{id}` | `misc.php?action=deleteEvent` |
| `POST /api/v1/events/{id}/tickets-not-released` (`return=event`) | `misc.php?action=markTicketsNotReleased`, `json/markTicketsNotReleased.php` |
| `DELETE /api/v1/organizers/{id}` | `misc.php?action=deleteOrganizer` |
| `POST /api/v1/organizers/{id}/last-checked` (`return=organizer\|random`; JSON also gives `lastChecked`) | `misc.php?action=updateOrganizerLastChecked` |
| `POST /api/v1/organizers/{id}/stale` (`return=organizer`; default: the next organizer in the random queue) | `misc.php?action=markOrganizerStale` |
| `POST /api/v1/organizers/{id}/inactive` (the organizer's own users; refused with upcoming events) | `misc.php?action=markOrganizerInactive` |
| `POST /api/v1/organizers/{id}/active` | `misc.php?action=markOrganizerActive` |
| `POST /api/v1/organizers/{id}/banner` (multipart, file field `banner`; JSON gives `logoUrl`) | `misc.php?action=uploadOrganizerBanner` |
| `POST /api/v1/organizers/{id}/favicon-fetch` | `misc.php?action=enqueueOrganizerFaviconFetch` |
| `POST /api/v1/async-jobs/{id}/abandon` | `misc.php?action=abandonAsyncJob` |
| `POST /api/v1/email-outbox/{id}/retry` | `misc.php?action=retryEmailOutbox` |
| `POST /api/v1/inline-edit` | `json/inlineEdit.php` |
| `GET /api/v1/join-requests` | `json/joinRequests.php` |
| `GET /api/v1/events.{json,rss,ical,csv}` (`includePast=1`) | `api.php?function=events&format=...` |
| `GET /api/v1/logs.csv` | `api.php?function=logs&format=csv` |

- **Responses.** A caller that sends a JSON body or `Accept: application/json` gets JSON:
  `{"ok": true, ...}` or `{"ok": false, "error": "..."}` with 400/401/403/404/409. Others (HTML forms)
  get the pages `misc.php` always showed: the redirect page with a message, the login redirect, or
  "Something went wrong" for a refused permission (`Lanlist\Api\Kernel`).
- **CSRF.** Every route that changes data needs the session's token: the `csrfToken` form field
  (`{csrf}` in a template) or the `X-CSRF-Token` header (scripts read `<meta name="csrf-token">`).
  Without it: 403, and nothing runs. An HTML form can't send DELETE, so it POSTs with `_method=DELETE`.
- **Links.** `url('api.event.clone', ['id' => $id])`, or in templates
  `{action_button to="api.event.clone" id=$e.id label=Clone}` (a one-button POST form with the token).
  Like the pages, these print the old URL until nginx sends requests to the router.
- **The old URLs** are thin shims calling the same controller method. `misc.php` still accepts GET, so
  bookmarks and email links (the newsletter's "Mark tickets not yet released") keep working, and logs
  each use as `LEGACY_MISC_ACTION`: remove it once the logs show no traffic. A POST to it needs the
  token. `json/*.php` need the token. `api.php` serves the same bytes as `/api/v1/` and is not
  redirected, so feed readers see no change (the RSS self link and `<guid>`s stay the old URLs).
- `json/eventsChecker.php` is disabled (it only prints a message), so it has no `/api/v1/` route.

## nginx

The nginx config is in the GitOps repo, so apply this change there. lanlist needs its own server
blocks (dev.lanlist.info and lanlist.info), because `default.d/php.conf` runs any `.php` file directly
for every site. Inside the lanlist server:

```nginx
root /var/www/html/lanlist-prod/public;   # lanlist-dev for dev.lanlist.info

# Static files as before; everything else goes to the front controller.
location / {
    try_files $uri /router.php$is_args$args;
}

# Every .php URL, legacy ones included, runs router.php. This must be the first regex location
# matching .php in the server, so put it before php.conf's (or leave php.conf out of this server).
location ~ \.php(/|$) {
    include        fastcgi_params;
    fastcgi_param  SCRIPT_FILENAME  $document_root/router.php;
    fastcgi_param  SCRIPT_NAME      /router.php;
    fastcgi_intercept_errors off;   # pages send their own 404s
    fastcgi_pass   php-fpm;
    fastcgi_read_timeout 300;
}
```

Keep php.conf's deny rules (dotfiles, `.sql`, `.env`, etc.).

How to check after the change, on dev first:

- `https://dev.lanlist.info/contact.php` looks the same as before;
- `https://dev.lanlist.info/includes/config.php` is 404 with the body `Not found.` (before, php-fpm ran it);
- `https://dev.lanlist.info/nope` is 404 `Not found.`
- `https://dev.lanlist.info/viewEvent.php?id=778` 301s to `/events/778-...`, which shows the event;
  links on the page point at `/events/...`, `/organizers/...`.

Then add `define('FRIENDLY_URLS', true);` to that site's `config.php`, so emails sent by the
scheduler link to the friendly URLs too.

## Tests

`make test` runs the suite twice: `test-direct` (each `.php` runs itself, like nginx today) and
`test-router` (everything through `router.php`). Both must pass. See `tests/README.md`.
