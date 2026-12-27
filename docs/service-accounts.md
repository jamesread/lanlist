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

**Event dates are local times at the venue**, as the website has always stored them. Send
`"YYYY-MM-DD HH:MM"`; you get back `"YYYY-MM-DD HH:MM:SS"`. Each event also returns the venue's
`timezone` (an IANA name such as `Europe/Paris`, or `null` if not known), and `dateStartUtc` and
`dateFinishUtc` when the time zone and the times are both known.

When the dates are known but the hours are not, send `"datePrecision": "date"` with
`"YYYY-MM-DD"` dates. The site then shows only the dates, iCal makes it an all-day event, and the API
returns `"YYYY-MM-DD"` dates. (They are stored as 00:00 and 23:59, so a one-day event still lasts a
day.)

Other timestamps (`lastChecked`, `checkedAt`, `createdDate`) are UTC.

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

**`POST /api/v1/events`** creates an event. It takes every field `PATCH` takes (below), so send the
complete event in one request: there is no follow-up edit, and so no edit notifications.

`title`, `dateStart` and `dateFinish` are required. `organizer` needs `CREATE_EVENTS`.

Who gets the event depends on the account:

| Account | Organizer | Published, without `published` |
|---|---|---|
| Has `CREATE_EVENTS` | The `organizer` given | Only if an organizer is given |
| Belongs to an organizer | Its own organizer | If that organizer is published |
| Neither | None | No, and the venue is dropped |

`published` chooses explicitly: `false` saves the event unpublished for review. `true` publishes it.
That needs an organizer, and `TOGGLE_EVENT_PUBLISHED` when the table above would not publish it.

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
| `streetAddress`, `locality`, `region`, `postalCode` | Optional: street and number (up to 255 characters), town or city (100), region, county or state (100), postcode (20). `null` or `""` clears one. Responses add `address`, the parts on one line |
| `timezone` | Optional, an IANA time zone such as `Europe/Paris`. Without it, the venue gets its country's when the country keeps one time (France, Germany, the UK), and none otherwise (the United States) |

### Edit

`PATCH` changes only the fields you send. Send `null` to clear a field that can be empty. The
response is the item as saved.

**`PATCH /api/v1/events/{id}`** needs `MODERATE_EVENTS`, or membership of the event's organizer.
The edit is audit-logged with each changed field's old and new value.

| Field | Rules |
|---|---|
| `title` | 5–128 characters |
| `dateStart`, `dateFinish` | Local times at the venue; the finish must not be before the start |
| `datePrecision` | `"datetime"` (default), or `"date"` when the hours are not announced |
| `website` | An http(s) URL |
| `venue` | A venue id |
| `organizer` | `MODERATE_EVENTS` only. A published event must keep an organizer |
| `published` | `TOGGLE_EVENT_PUBLISHED` only. Publishing needs an organizer |
| `showers` | `null`, 0 (not at venue), 1 (at venue), 2 (in private rooms) |
| `sleeping` | `null`, or 0–6 (see the `sleepingText` returned) |
| `alcohol` | `null`, or 0–3 |
| `smoking` | `null`, 0 (outside venue), 1 (smoking area) |
| `ageRestrictions` | `null`, `"Over 18s Only"`, `"Under 18s must be accompanied"`, `"Under 18s require parents consent"` |
| `numberOfSeats`, `networkMbps`, `internetMbps` | Whole numbers |
| `blurb` | Text |
| `ticketUrl` | Where to buy tickets or register, an http(s) URL |
| `ticketStatus` | `null` (not known), `"not_released"`, `"open"`, `"sold_out"`, `"closed"` |
| `tickets` | Up to 20 of `{"title", "cost", "currency"}`, such as `{"title": "Standard", "cost": 25, "currency": "EUR"}`. Replaces all the event's tickets; `[]` removes them |

The event page shows the ticket status and link. `sold_out` and `closed` clear the moderators'
"No tickets defined" issue. `not_released` does not: moderators still use "Mark tickets not yet
released", which reminds them again at each milestone.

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

**`PATCH /api/v1/venues/{id}`** needs `EDIT_VENUE`, and takes the same fields as create. A venue
without a time zone gets its country's when it is saved.

### Importing safely

**Is it already listed?** Before creating, ask:

| Endpoint | Takes |
|---|---|
| `GET /api/v1/events/duplicates` | `dateStart` (required), `dateFinish`, and at least one of `title`, `organizer`, `website`; also `venue` |
| `GET /api/v1/organizers/duplicates` | `title` and/or `websiteUrl` |
| `GET /api/v1/venues/duplicates` | `title`, `streetAddress`, and/or `lat` with `lng`; also `postalCode`; `country` narrows a search without coordinates |

Each returns up to 10 `candidates`, best first, with a `score` and the `reasons` it matched:

| Score | Meaning |
|---|---|
| 70–100 | Very likely the same item: update it instead |
| 40–69 | Worth a look |

The reasons are `dates_overlap`, `dates_within_14_days`, `same_organizer`, `same_venue`,
`same_website`, `same_title`, `similar_title`, `within_300m`, `within_2km`, `same_street_address` and
`same_postal_code`. Names are compared
ignoring case, accents and punctuation. Only items the account may see are returned.

**Retries.** Send an `Idempotency-Key` header (a UUID, one per item) with each create:
`POST /events`, `/organizers`, `/venues`, and the verifications below.

- A retry with the same key and body, within a day, gets the first response again, with
  `Idempotent-Replayed: true`, and creates nothing.
- The same key with a different body is refused (422).
- A retry while the first request is still running gets 409.
- Failed requests are not remembered, so fix the request and retry with the same key.

### Organizer contacts

Contact details for organizers, including those with no site users: email addresses, phone numbers and
contact pages, each with the page it was found on. Never public. See
[organizer-contacts.md](organizer-contacts.md) for approval and the "claim your listing" invitation.

| Endpoint | What |
|---|---|
| `GET /api/v1/organizers/{id}/contacts` | The organizer's contacts, with status (`pending`, `approved`, `rejected`), source, and whether the address unsubscribed (`suppressed`) |
| `POST /api/v1/organizers/{id}/contacts` | Add one: `{"kind": "email" \| "phone" \| "contact_url", "value": "...", "label": "...", "sourceUrl": "https://...", "note": "..."}`. 201 when added; 200 with `created: false` when the organizer already has it. Takes `Idempotency-Key` |
| `GET /api/v1/moderation/contacts` | `MODERATOR`: the review queue (`status=pending` by default), with `pendingCount` |
| `POST /api/v1/moderation/contacts/{id}/approve` | `MODERATOR` |
| `POST /api/v1/moderation/contacts/{id}/reject` | `MODERATOR`; `{"block": true}` also stops the address ever being emailed |

- The contact endpoints need `ADD_ORGANIZER_CONTACTS` (give a crawler only this), `MODERATOR`, or the right to edit the organizer.
- `sourceUrl` is required, except from moderators and the organizer's members: the email to the address says where it was found.
- Contacts from human moderators and members are approved straight away; others wait for a moderator. Contacts from service accounts always wait, and service accounts get 403 on approve (reject is allowed). Only email addresses a person approved get email.
- Email addresses are stored in lower case. Phone numbers take digits, spaces, `( ) . -` and a leading `+`. Contact pages must be http(s) URLs.
- `GET /moderation` includes `counts.pendingContacts`.

### Moderator comments

Moderators and admins can leave comments on events and organizers: a feed only they see, never
organizers or visitors. Each comment has its text, author and posting time (UTC). The site records who
has read which comment, and each moderator has an inbox of the ones they have not read (the website's
"Moderator inbox", under System). All need `MODERATOR`; service accounts can't be admins, so give one
`MODERATOR` to use these.

| Endpoint | What |
|---|---|
| `GET /api/v1/events/{id}/comments` | The event's comments, oldest first, each with `isRead`. Reading them marks them read; add `?markRead=false` to look without marking |
| `POST /api/v1/events/{id}/comments` | Post one: `{"body": "..."}`, plain text up to 4000 characters. Takes `Idempotency-Key` |
| `GET`, `POST /api/v1/organizers/{id}/comments` | The same for an organizer |
| `GET /api/v1/moderation/inbox` | Comments on everything, newest first: only unread ones unless `unread=false`. Each has `about` (type, id, title, url). `limit` (1–200, default 50); page with `before=nextBefore`. Listing does not mark them read |
| `POST /api/v1/moderation/inbox/read` | Mark read: `{"ids": [1, 2]}` or `{"all": true}` |

Your own comments are read by you. `GET /api/v1/moderation` includes `counts.unreadComments`. The text
is not written to the site log (the log only says a comment was posted, by whom, on what).

### Verification evidence

Record what a check found, so the next check knows what the last one saw.

| Endpoint | What |
|---|---|
| `GET /api/v1/events/{id}/verifications` | The event's checks, newest first, and the `outcomes` allowed |
| `POST /api/v1/events/{id}/verifications` | Record one |
| `GET /api/v1/organizers/{id}/verifications` | The organizer's checks, and the `outcomes` allowed |
| `POST /api/v1/organizers/{id}/verifications` | Record one |

A check is `outcome` (required), `sourceUrl` (the page checked), `note`, and `checkedAt` (UTC,
default now; not in the future).

| For | Outcomes |
|---|---|
| Events | `details_confirmed`, `details_changed`, `postponed`, `cancelled`, `source_unreachable` |
| Organizers | `upcoming_events_listed`, `no_upcoming_events`, `details_confirmed`, `website_unreachable`, `organizer_inactive` |

- For an organizer, `upcoming_events_listed`, `no_upcoming_events` and `details_confirmed` count as a
  completed check. They move `lastChecked` to `checkedAt`, which takes the organizer out of the
  moderation queue for 45 days.
- Other outcomes only record. Act on them separately: edit the event, or mark the organizer stale.
- Each is logged (`EVENT_VERIFIED`, `ORGANIZER_VERIFIED`) and counts in the moderators' impact panel.
- They need `MODERATOR`, or the right to edit the event or organizer. Events and organizers include
  their `lastVerification` for those accounts.

### Moderation

The moderator control panel, the random organizer queue and join requests, as JSON. They need
`MODERATOR` (join requests need `JOIN_REQUESTS`), the same as the pages. Give a service account
these by putting it in the Moderators group.

| Endpoint | What |
|---|---|
| `GET /moderation` | Counts for each list, the site health trend, whether the moderator newsletter will send, and where each list is |
| `GET /moderation/events-with-issues` | Upcoming events failing a check, with their `issues`, and `canPublish` when the only issue is being unpublished |
| `GET /moderation/silenced-ticket-warnings` | Events whose "no tickets" warning is silenced, and until when |
| `GET /moderation/unpublished-organizers` | Organizers waiting for approval |
| `GET /moderation/organizers-without-events` | Published organizers with no upcoming events, not checked for 60 days |
| `GET /moderation/queue/next` | A random organizer due a check, with its members, events, and the requests that clear it. `organizer` is `null` when none is due |
| `GET /moderation/impact` | The moderation team's activity over 30 days, and the caller's own |
| `GET /moderation/join-requests` | Join requests |
| `POST /moderation/join-requests/{id}/approve`, `/deny` | Decide one. Approving makes the user a member of the organizer, which lets them edit its events |

The panel's buttons are the existing actions below: publish an event, silence its ticket warning,
mark an organizer checked or stale, queue a favicon fetch. Approve an organizer with
`PATCH /organizers/{id}` `{"published": true}` (needs `PUBLISH_ORGANIZERS`).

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

## OpenAPI document

Every endpoint, with its parameters, request bodies and responses, is described as OpenAPI 3.1 at
`GET /api/v1/openapi.json` (public), with a copy in [`docs/openapi.json`](openapi.json). An
operation's `x-lanlist-permission` names the permission it needs, as `GET /me` lists them.

It is built by `src/Api/V1/OpenApi.php`. After changing a route, update that file and run
`make openapi`. `OpenApiSpecTest` fails if a route is missing from the document or the copy is out
of date.

## Example

```sh
TOKEN=lanlist_svc_...
curl -s -H "Authorization: Bearer $TOKEN" 'https://lanlist.info/api/v1/events?country=United%20Kingdom&limit=5'
curl -s -H "Authorization: Bearer $TOKEN" 'https://lanlist.info/api/v1/events/duplicates?title=Gamers%20Assembly&dateStart=2027-04-02'
curl -s -X POST -H "Authorization: Bearer $TOKEN" -H 'Content-Type: application/json' \
  -H "Idempotency-Key: $(uuidgen)" -d '{
    "title": "Gamers Assembly 2027", "dateStart": "2027-04-02", "dateFinish": "2027-04-05",
    "datePrecision": "date", "venue": 123, "numberOfSeats": 1800, "published": false,
    "ticketStatus": "open", "ticketUrl": "https://example.com/billetterie",
    "tickets": [{"title": "Joueur", "cost": 45, "currency": "EUR"}]
  }' https://lanlist.info/api/v1/events
```

## Not yet

- **Rate limiting per token.** A runaway agent is stopped by revoking its token.
- **An MCP server.** It would wrap these endpoints, one tool per endpoint, using a service account
  token. The OpenAPI document gives it each tool's inputs and required permission.

## Code

| What | Where |
|---|---|
| Tokens | `src/Auth/ServiceTokens.php` |
| Request authentication | `functionality/service_accounts.php` (called from `includes/common.php`) and `src/Api/TokenAuth.php` |
| Content API | `src/Api/V1/ContentController.php`, with fields checked by `Input.php` |
| Organizer contacts | `src/Api/V1/OrganizerContactsController.php`, `functionality/organizer_contacts.php`, `moderatorContacts.php`, `claimListing.php`, `unsubscribe.php`, `scripts/run-contact-invites.php` |
| Moderator comments | `src/Api/V1/ModeratorCommentsController.php`, `functionality/moderator_comments.php`, `moderatorInbox.php` |
| Duplicates, verifications | `src/Api/V1/DuplicatesController.php`, `src/Api/V1/VerificationsController.php`, `functionality/verifications.php` |
| Idempotency-Key | `src/Api/Idempotency.php` |
| Moderation API | `src/Api/V1/ModeratorController.php`; join requests in `functionality/join_requests.php` |
| OpenAPI document | `src/Api/V1/OpenApi.php`, copied to `docs/openapi.json` by `make openapi` |
| Shared write rules | `functionality/content_writes.php` |
| Admin page | `public/serviceAccounts.php` |
| Database | Migrations 28, 29, 31 and 32 |
| Tests | `tests/Unit/Auth/ServiceTokensTest.php`, `tests/Unit/Api/InputTest.php`, `tests/Http/ServiceAccountsApiTest.php`, `tests/Http/ModeratorApiTest.php`, `tests/Http/ImportApiTest.php`, `tests/Http/ModeratorCommentsApiTest.php`, `tests/Http/OrganizerContactsApiTest.php`, `tests/Unit/Api/IdempotencyTest.php`, `tests/Unit/Api/OpenApiSpecTest.php` |

In test mode the database is read-only, so `lanlist_svc_test_<username>` stands in for a token.
That only works when the process has `LANLIST_TEST_MODE=1`, which only the test server sets.
