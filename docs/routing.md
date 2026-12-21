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

- `https://dev.lanlist.info/viewEvent.php?id=778` looks the same as before;
- `https://dev.lanlist.info/includes/config.php` is 404 with the body `Not found.` (before, php-fpm ran it);
- `https://dev.lanlist.info/nope` is 404 `Not found.`

## Tests

`make test` runs the suite twice: `test-direct` (each `.php` runs itself, like nginx today) and
`test-router` (everything through `router.php`). Both must pass. See `tests/README.md`.
