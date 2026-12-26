# Service accounts and the content API

Service accounts are accounts for programs, mainly LLM agents (and later an MCP server), that use
the JSON API under `/api/v1/` with a token instead of logging in.

## Service accounts

- Each one is a `users` row with `accountType = 'service'`, named `svc-<name>`, owned by the admin
  who made it (`serviceOwner`), with a description of what it is for.
- **Only admins** manage them, at `/service-accounts` (System menu → Service accounts).
- They **can't log in to the website** (no password; `PasswordAuthBackend` refuses them) and have no
  email address. People can't register `svc-` usernames.
- **Permissions** come from the usual places: the primary group (Users or Moderators only) and the
  user privileges page. Start with Users and add only what is needed.
- **They can never act as admins.** A token whose account has admin rights (admin group or
  SUPERUSER) is refused with 403, and a warning is logged.
- Everything they do is logged under their own name, like any user (`... edited by: svc-claude`).
- Deleting one (on the same page) revokes its tokens and anonymises the account, like any account
  deletion.

## Tokens

- Format: `lanlist_svc_` and 43 random base64url characters (32 bytes).
- Shown **once**, when issued. Only a SHA-256 of it is stored (`service_tokens.tokenHash`), with
  its first 20 characters for telling tokens apart.
- Each has a name, an expiry (30 days, 90 days, a year, or never), and records when and from which
  IP it was last used (updated at most once a minute).
- Revoking takes effect on the next request.
- Issuing and revoking are audit-logged (`SERVICE_TOKEN_ISSUE`, `SERVICE_TOKEN_REVOKE`).

Send it as a header:

```
Authorization: Bearer lanlist_svc_...
```

A token request:

- **works only under `/api/v1/`**. Anywhere else it gets 401;
- has no cookie and starts no session;
- needs no CSRF token (a browser can't be tricked into sending the header);
- always gets JSON.

A bad, expired or revoked token gets `401` with `WWW-Authenticate: Bearer`.

## Responses

Success: `{"ok": true, ...}`. Failure: `{"ok": false, "error": "..."}` with the HTTP status:

| Status | Meaning |
|---|---|
| 401 | Not logged in, or a bad token |
| 403 | Logged in, but lacking the permission named in `error` |
| 404 | No such item, or one this account may not see |
| 409 | A conflict, explained in `error` |
| 422 | Invalid fields: `"fields": {"name": "what is wrong"}` lists every one |

Unknown fields in a request body are refused (422), so a misspelt field never silently does nothing.

Dates and times are UTC strings: send `"YYYY-MM-DD HH:MM"` (or `"YYYY-MM-DD"` for midnight); you
get back `"YYYY-MM-DD HH:MM:SS"`.

## Endpoints

All need a login: a token, or a session cookie. A session also needs the CSRF token for writes.

### Who am I

`GET /api/v1/me` returns `id`, `username`, `accountType`, `authenticatedWith` (`token` or `session`),
`permissions` (a list of keys) and `organizer` (the account's own organizer, or `null`).

### Lists

These endpoints return lists:

- `GET /api/v1/events`
- `GET /api/v1/organizers`
- `GET /api/v1/venues`

Each takes `limit` (1–100, default 50) and `offset`. Each returns `items`, `limit`, `offset`, and
`nextOffset`, which is `null` on the last page.

- **events:** `from` (default today; events ending on or after it), `to`, `q` (title contains),
  `organizer`, `venue`, `country`, `includeUnpublished` (moderators only). Ordered by start date.
- **organizers:** `q`, `includeUnpublished` (moderators only).
- **venues:** `q`, `country`.

`GET /api/v1/countries` lists the country names venues use.

**What you can see:** everything published. Moderators also see unpublished items. Members of an
organizer also see that organizer's own unpublished items. Anything else returns 404, as if it
didn't exist.

### Read one

`GET /api/v1/events/{id}`, `GET /api/v1/organizers/{id}`, `GET /api/v1/venues/{id}`: the same fields
as the lists, under `event`, `organizer` or `venue`. Each includes `url`, its page on lanlist.info.

### Create

These follow the same rules as the website's forms (shared in `functionality/content_writes.php`),
and return the new item with status 201.

**`POST /api/v1/events`** creates an event.

| Field | Rules |
|---|---|
| `title` | Required, 5–128 characters |
| `dateStart`, `dateFinish` | Required; the finish must not be before the start |
| `website` | Optional, an http(s) URL |
| `venue` | Optional, a venue id |
| `organizer` | Optional, an organizer id. Only with `CREATE_EVENTS` |

Who gets the event, and whether it is published, depends on the account:

| Account | Organizer | Published |
|---|---|---|
| Has `CREATE_EVENTS` | The `organizer` given | Only if an organizer is given |
| Belongs to an organizer | Its own organizer | If that organizer is published |
| Neither | None | No, and the venue is dropped |

**`POST /api/v1/organizers`** creates an organizer.

| Field | Rules |
|---|---|
| `title` | Required, 1–32 characters, and unique |
| `websiteUrl` | Optional |
| `blurb` | Optional, at most 1024 characters |

With `CREATE_ORGANIZERS` the organizer is published. Without it, the organizer is unpublished and
becomes the account's own organizer. That fails with 409 if the account already has one.

**`POST /api/v1/venues`** creates a venue. Any logged-in account can do this, as on the website.

| Field | Rules |
|---|---|
| `title` | Required, 1–48 characters |
| `lat` | Required, -90 to 90 |
| `lng` | Required, -180 to 180 |
| `country` | Required, a name from `/countries` |

### Edit

`PATCH` changes only the fields you send. Send `null` to clear a field that can be empty. The
response is the item as saved.

**`PATCH /api/v1/events/{id}`** needs `MODERATE_EVENTS`, or membership of the event's organizer.

| Field | Rules |
|---|---|
| `title`, `dateStart`, `dateFinish`, `website`, `venue` | As for create |
| `organizer` | `MODERATE_EVENTS` only. A published event must keep an organizer |
| `showers` | `null`, 0 (not at venue), 1 (at venue), 2 (in private rooms) |
| `sleeping` | `null`, or 0–6 (see the `sleepingText` returned) |
| `alcohol` | `null`, or 0–3 |
| `smoking` | `null`, 0 (outside venue), 1 (smoking area) |
| `ageRestrictions` | `null`, `"Over 18s Only"`, `"Under 18s must be accompanied"`, `"Under 18s require parents consent"` |
| `numberOfSeats`, `networkMbps`, `internetMbps` | Whole numbers |
| `blurb` | Text |

A field given an invalid value gets a 422 that lists the allowed values.

**`PATCH /api/v1/organizers/{id}`** needs `EDIT_ORGANIZER` or `MODERATOR`, or membership of the
organizer.

| Field | Rules |
|---|---|
| `title`, `websiteUrl`, `blurb` | As for create |
| `genericEmail` | An email address |
| `steamGroupUrl`, `discordInviteUrl`, `lppsUrl` | URLs |
| `useFavicon`, `faviconRefetch` | true or false |
| `published` | Needs `PUBLISH_ORGANIZERS` |
| `assumedStale` | Needs `MODERATOR`. A date, or `null` |
| `lppsAdminDisabled` | Needs LPPS admin rights |

As on the website, an edit by an account without `PUBLISH_ORGANIZERS` unpublishes the organizer
until a moderator approves it again. The response then includes a `note` saying so.

**`PATCH /api/v1/venues/{id}`** needs `EDIT_VENUE`, and takes the same fields as create.

### Other actions

The older `/api/v1/` actions also accept tokens, under the same permission checks:

- `POST /events/{id}/publish`
- `POST /events/{id}/clone`
- `DELETE /events/{id}`
- `POST /events/{id}/tickets-not-released`
- `POST /organizers/{id}/last-checked`, `/stale`, `/inactive`, `/active`, `/favicon-fetch`
- `DELETE /organizers/{id}`
- `GET /join-requests`
- the feeds (`/events.json` and the others)

See `src/Api/V1/Routes.php`.

## Example

```sh
TOKEN=lanlist_svc_...
curl -s -H "Authorization: Bearer $TOKEN" 'https://lanlist.info/api/v1/events?country=United%20Kingdom&limit=5'
curl -s -X PATCH -H "Authorization: Bearer $TOKEN" -H 'Content-Type: application/json' \
  -d '{"numberOfSeats": 120, "showers": 1}' https://lanlist.info/api/v1/events/760
```

## Not yet

- **Rate limiting per token.** A runaway agent is stopped by revoking its token.
- **An MCP server.** It would wrap these endpoints, one tool per endpoint, using a service account
  token.

## Code

| What | Where |
|---|---|
| Tokens | `src/Auth/ServiceTokens.php` |
| Request authentication | `functionality/service_accounts.php` (called from `includes/common.php`) and `src/Api/TokenAuth.php` |
| Content API | `src/Api/V1/ContentController.php`, with fields checked by `Input.php` |
| Shared write rules | `functionality/content_writes.php` |
| Admin page | `public/serviceAccounts.php` |
| Database | Migration 28 |
| Tests | `tests/Unit/Auth/ServiceTokensTest.php`, `tests/Unit/Api/InputTest.php`, `tests/Http/ServiceAccountsApiTest.php` |

In test mode the database is read-only, so `lanlist_svc_test_<username>` stands in for a token.
That only works when the process has `LANLIST_TEST_MODE=1`, which only the test server sets.
