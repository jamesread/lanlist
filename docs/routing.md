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
