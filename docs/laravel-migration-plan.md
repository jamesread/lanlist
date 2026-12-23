# Laravel migration plan (strangler, raw SQL, schema-frozen)

> **Superseded (December 2026).** This plan is not being followed. Instead, the existing app is
> being improved in place, without Laravel: a characterization test suite (`make test`), a FastRoute
> front controller with friendly URLs and 301s from the old `.php` URLs, versioned `/api/v1/`
> endpoints with CSRF-protected POSTs replacing `misc.php`'s GET actions, and `misc.php` split into
> per-area files. See [`routing.md`](routing.md). This document is kept for reference only.

Migration plan for moving lanlist from libAllure/page-per-file PHP to Laravel.

**Decisions locked in:**
- **Deployment:** Strangler — Laravel runs alongside legacy; migrate routes in phases with 301 redirects from old `.php` URLs
- **Background jobs:** Keep Python scripts + OliveTin as-is; Laravel replaces the web UI and enqueue endpoints only

**Status tracking:**

- [ ] Phase 0 — Safety net and inventory
- [ ] Phase 1 — Laravel shell + shared infrastructure
- [ ] Phase 2 — Public read-only pages
- [ ] Phase 3 — Syndication API and sitemap
- [ ] Phase 4 — Authenticated user flows
- [ ] Phase 5 — CRUD forms (replace `formHandler.php`)
- [ ] Phase 6 — Moderator and admin surfaces
- [ ] Phase 7 — Email and notifications
- [ ] Phase 8 — Decommission legacy

---

## Constraints (non-negotiable)

| Rule | Implication |
|------|-------------|
| **No DB schema changes** | Do not add Laravel migrations that `ALTER`/`CREATE`/`DROP` tables. Connect Laravel to the live schema as documented in [`schema.sql`](../schema.sql) + [`scripts/*.sql`](../scripts/). Treat [`schema.sql`](../schema.sql) as the source of truth and reconcile known drift (`tickets`, `users.resetCode*`, `organizers.genericEmail`) by **documenting** production reality, not by changing prod during migration. |
| **Existing data must work** | Preserve auth semantics (SHA1 passwords in `users.password`, group + permission tables), audit log shape (`logs`), and all column names/types exactly. |
| **Raw SQL only** | No Eloquent, no Doctrine, no entity mapping. Use `Illuminate\Support\Facades\DB` with bound parameters. Domain logic lives in service/repository classes that return `array`/`stdClass`. |
| **Rollback** | Legacy app in [`public/`](../public/) remains deployable until cutover. Proxy can flip routes back to `.php` endpoints without DB changes. |

## Allowed changes

- Project layout → standard Laravel app (recommended: new app at repo root or `laravel/`, legacy kept in `legacy/public/` during transition)
- URLs → RESTful routes with **301 redirects** from old `.php?id=` URLs and feed aliases
- Views → Blade (replace Smarty)
- CSRF + POST for mutations (fix current GET-linked `misc.php` actions)

## Current architecture (baseline)

```mermaid
flowchart LR
  Browser --> LegacyPHP["public/*.php"]
  LegacyPHP --> Common["includes/common.php"]
  Common --> LibAllure["libAllure: Session, Form, Database, Template"]
  Common --> Func["functionality/*.php + Form*.php"]
  Func --> MySQL[(MySQL)]
  OliveTin --> PythonJobs["scripts/*.py"]
  OliveTin --> PHPJobs["scripts/run-*.php"]
  PythonJobs --> MySQL
  PHPJobs --> LegacyPHP
```

**Coupling hotspots to replace deliberately:**
- Bootstrap: [`public/includes/common.php`](../public/includes/common.php) — global `$db`, libAllure session/auth, Smarty
- Routing: ~40 page scripts + [`formHandler.php`](../public/formHandler.php) + [`misc.php`](../public/misc.php) action switch
- Data: [`public/includes/functionality/dbal.php`](../public/includes/functionality/dbal.php) and ~15 sibling modules
- Auth: `Session::hasPriv()` / `requirePriv()` against `permissions`, `privileges_g`, `group_memberships`
- Views: 57 Smarty templates in [`public/includes/templates/`](../public/includes/templates/)

## Target architecture

```mermaid
flowchart LR
  Browser --> Proxy["Reverse proxy"]
  Proxy -->|new routes| Laravel["Laravel app"]
  Proxy -->|fallback / rollback| LegacyPHP["legacy public/*.php"]
  Laravel --> Services["app/Services/* raw SQL"]
  Services --> MySQL[(MySQL unchanged)]
  Laravel --> OliveTinSvc["OliveTin client service"]
  OliveTinSvc --> OliveTin
  OliveTin --> PythonJobs["scripts/*.py unchanged"]
  OliveTin --> PHPJobs["scripts/run-*.php unchanged"]
```

### Laravel internal layout (no ORM)

```
app/
  Http/Controllers/       # thin controllers
  Http/Middleware/        # auth + privilege middleware
  Http/Requests/          # replaces libAllure Form validate()
  Services/               # port of functionality/*.php
    Database/             # optional query helpers
    Auth/                 # custom user provider + PrivilegeChecker
    Events/, Organizers/, Moderation/, AsyncJobs/, Mail/, ...
  Support/LegacyRedirects.php
routes/
  web.php                 # friendly URLs
  legacy.php              # optional explicit redirect routes
resources/views/          # Blade (from Smarty)
```

**DB access pattern (mandatory style):**

```php
// app/Services/Events/EventReader.php
public function findById(int $id): ?array
{
    $rows = DB::select(
        'SELECT e.id, e.title, ... FROM events e WHERE e.id = ? LIMIT 1',
        [$id]
    );
    return $rows[0] ?? null;
}
```

Port SQL from [`dbal.php`](../public/includes/functionality/dbal.php) verbatim first; refactor only after parity tests pass.

---

## Phase 0 — Safety net and inventory (before Laravel code)

**Goal:** Know what “correct” means and be able to detect regressions without touching prod schema.

1. **Route/feature inventory** — spreadsheet or [`docs/migration/route-inventory.md`](migration/route-inventory.md) covering all [`public/*.php`](../public/) entry points, `misc.php` actions, `formHandler` forms, [`api.php`](../public/api.php) feeds, auth keys, tables touched, side effects (email, `logs`, `async_jobs`).
2. **Characterization tests against legacy app** — PHPUnit + test DB seeded from `schema.sql` + numbered migrations. Priority scenarios:
   - Public: published event/organizer/venue visible; unpublished hidden
   - Auth: login, failed login, privilege denial
   - Moderator: toggle publish (`TOGGLE_EVENT_PUBLISHED`)
   - Org ownership: user linked via `users.organization` can edit own event
   - Feeds: `api.php?function=events&format=rss` returns valid RSS
   - Logs: `VIEW_LOGS` gate works
3. **Freeze schema policy** — new feature columns only via existing numbered SQL process *after* migration cutover, or never during migration window.

**Exit criteria:** CI runs legacy characterization suite green; inventory signed off.

---

## Phase 1 — Laravel shell + shared infrastructure

**Goal:** Empty Laravel app deployed behind proxy; can authenticate against existing `users` table and run raw SQL.

1. **Create Laravel 11 app** alongside legacy (strangler). Configure `.env` to point at same MySQL database.
2. **No schema migrations in Laravel** — only a README note: apply [`schema.sql`](../schema.sql) + scripts manually for new environments.
3. **Raw SQL DB layer**
   - Use `DB` facade exclusively.
   - Port [`DatabaseFactory`](../public/includes/common.php) usage to Laravel connection config.
   - Add `app/Services/Database/LegacyDatabase.php` only if you need transaction/lock helpers (`GET_LOCK` used in favicon enqueue).
4. **Custom auth (no Eloquent User model)**
   - Implement `Illuminate\Contracts\Auth\UserProvider` reading `users` via raw SQL.
   - Preserve **SHA1** password verification to match libAllure `AuthBackendDatabase` (plan upgrade to bcrypt as a *post-migration* optional phase with dual-hash support — not during schema-frozen window unless strictly necessary).
   - Session cookie name: start with Laravel default; accept one-time re-login when crossing legacy/Laravel boundary during strangler.
5. **Privilege system → Gates/Middleware**
   - Port `User::hasPriv()` logic from libAllure: primary group + `group_memberships` + `SUPERUSER` bypass.
   - Map each permission key (`MODERATOR`, `VIEW_LOGS`, …) to middleware aliases: `can:MODERATOR`.
   - Port org-ownership helpers: `canEditEvent()`, `lanlistUserCanEditOrganizer()` from [`misc.php`](../public/includes/functionality/misc.php) / [`organizer_visibility.php`](../public/includes/functionality/organizer_visibility.php).
6. **Audit logging**
   - Port `logMessageToDatabase()` from [`misc.php`](../public/includes/functionality/misc.php) to `App\Services\Logging\AuditLogger` (raw `INSERT INTO logs`).
7. **Proxy routing**
   - Nginx/Apache: route `/` (or chosen prefix) to Laravel `public/index.php`; keep legacy docroot available at alternate path or hostname for rollback.
   - Start with health check route only: `GET /health`.

**Exit criteria:** Laravel login works against prod-shaped test DB; sample raw SQL read returns same rows as legacy; privilege middleware blocks/allows correctly.

---

## Phase 2 — Public read-only pages (first traffic slice)

**Goal:** SEO-facing pages on friendly URLs; legacy URLs 301 redirect.

| Legacy | New route (example) | Service source |
|--------|---------------------|----------------|
| `eventsMap.php` | `/` or `/map` | [`misc.php`](../public/includes/functionality/misc.php) map queries |
| `eventsList.php` | `/events`, `/events/country/{country}` | dbal + visibility SQL |
| `viewEvent.php?id=` | `/events/{id}` | [`fetchEvent()`](../public/includes/functionality/dbal.php) |
| `viewOrganizer.php?id=` | `/organizers/{id}` | `fetchOrganizer()` |
| `viewVenue.php?id=` | `/venues/{id}` | `fetchVenue()` |
| `listOrganizers.php` | `/organizers` | list queries |
| `listVenues.php` | `/venues` | list queries |
| Static pages | `/contact`, `/cookies`, … | mostly Blade port |

**Implementation notes:**
- Port Smarty templates to Blade incrementally; start with layout from [`header.tpl`](../public/includes/templates/header.tpl) / [`footer.tpl`](../public/includes/templates/footer.tpl).
- Convert widgets ([`includes/widgets/`](../public/includes/widgets/)) to Blade components.
- Preserve SEO: JSON-LD from [`seo.php`](../public/includes/functionality/seo.php), sitemap generation ([`sitemap.xml.php`](../public/sitemap.xml.php)).
- Add **301 redirect routes** in Laravel for every migrated legacy URL (permanent, cache-friendly).

**Exit criteria:** Characterization tests pass on new URLs; Search Console / feed consumers unaffected; legacy URLs redirect.

---

## Phase 3 — Syndication API and sitemap

**Goal:** Move [`api.php`](../public/api.php) feeds to friendly routes without breaking subscribers.

| Legacy | New route |
|--------|-----------|
| `api.php?function=events&format=rss` | `/feeds/events.rss` |
| `api.php?function=events&format=ical` | `/feeds/events.ics` |
| `api.php?function=events&format=json` | `/feeds/events.json` |
| `api.php?function=events&format=csv` | `/feeds/events.csv` |
| `api.php?function=logs&format=csv` | `/admin/logs/export.csv` (auth: `VIEW_LOGS`) |

- Keep response bodies byte-compatible where practical (same field order in CSV, same RSS item links — update item links to new `/events/{id}` URLs).
- 301 from old `api.php?...` query combinations.

**Exit criteria:** RSS autodiscovery link in layout points to new URL; external aggregators still validate.

---

## Phase 4 — Authenticated user flows

**Goal:** Account, registration, password reset, org-scoped editing.

| Area | Legacy | Laravel |
|------|--------|---------|
| Login/register | [`login.php`](../public/login.php), [`register.php`](../public/register.php), `FormLogin`, `FormRegister` | Auth controllers + Form Requests |
| Account | [`account.php`](../public/account.php) | `/account` |
| Password reset | `FormRequestPasswordReset`, `FormResetPassword` | `/password/reset` |
| Join organizer | `FormJoinOrganizer`, [`joinRequests.php`](../public/joinRequests.php) (staff) | `/join-organizer`, `/admin/join-requests` |

Port form validation rules from libAllure `Element*` validators into Laravel validation rules.

**Exit criteria:** User can register, login, reset password, request org join; staff can approve/deny; all via POST+CSRF.

---

## Phase 5 — CRUD forms (replace `formHandler.php`)

**Goal:** Eliminate magic `formHandler.php?formClazz=FormX` routing.

Strategy: one named route per form, grouped by domain.

| Domain | Example new routes | Legacy forms |
|--------|-------------------|--------------|
| Events | `POST /events`, `GET/PUT /events/{id}/edit` | `FormNewEvent`, `FormEditEvent`, tickets forms |
| Organizers | `/organizers/create`, `/organizers/{id}/edit` | `FormNewOrganizer`, `FormEditOrganizer` |
| Venues | `/venues/create`, `/venues/{id}/edit` | `FormNewVenue`, `FormEditVenue`, `FormDeleteVenue` |
| Users (admin) | `/admin/users/{id}/edit` | `FormEditUser`, `FormDeleteUser`, `FormSendEmailToUser` |
| Links | `/admin/useful-related-sites/...` | useful related site forms |
| Permissions (superuser) | `/admin/permissions/...` | `FormCreatePermission`, group permission forms |

**Fix auth gaps while porting** (documented in legacy audit): add server-side checks on venue/ticket forms that currently lack them.

Port [`FormHelpers.php`](../public/includes/classes/FormHelpers.php) country/venue selects to shared Blade form components + raw SQL option loaders.

**Exit criteria:** All 26 functional forms reachable via named routes; old `formHandler.php` URLs 301 or show deprecation notice.

---

## Phase 6 — Moderator and admin surfaces

**Goal:** Staff tooling off legacy pages.

| Legacy | New route | Privilege |
|--------|-----------|-----------|
| [`siteChecks.php`](../public/siteChecks.php) | `/moderation` | `MODERATOR` |
| [`moderation-rando.php`](../public/moderation-rando.php) | `/moderation/organizers/random` | `MODERATOR` |
| [`listLogs.php`](../public/listLogs.php) | `/admin/logs` | `VIEW_LOGS` |
| [`listUsers.php`](../public/listUsers.php) | `/admin/users` | `USERLIST` |
| [`listSchedulerTasks.php`](../public/listSchedulerTasks.php) | `/admin/jobs` | `SCHEDULER_LIST` |
| [`misc.php`](../public/misc.php) actions | POST endpoints | per-action priv |

**`misc.php` action mapping (GET → POST):**

| Action | Route |
|--------|-------|
| `toggleEvent` | `POST /admin/events/{id}/toggle-publish` |
| `cloneEvent` | `POST /events/{id}/clone` |
| `deleteEvent` | `DELETE /events/{id}` |
| `deleteOrganizer` | `DELETE /admin/organizers/{id}` |
| `enqueueOrganizerFaviconFetch` | `POST /admin/organizers/{id}/favicon-fetch` |
| `abandonAsyncJob` | `POST /admin/jobs/{id}/abandon` |

**OliveTin integration:** Port [`olivetin.php`](../public/includes/functionality/olivetin.php) + enqueue logic from [`misc.php`](../public/misc.php) to `App\Services\AsyncJobs\FaviconEnqueueService` (raw SQL + existing Composer package `jwread/olivetin-bindings-php`).

**Inline edit:** Port [`json/inlineEdit.php`](../public/json/inlineEdit.php) to `POST /api/inline-edit` (JSON), same field allowlist.

**Exit criteria:** Moderator daily workflow completable entirely in Laravel; Python/OliveTin jobs still fire and update `async_jobs` unchanged.

---

## Phase 7 — Email and notifications

**Goal:** Replace PEAR Mail in [`sendEmail()`](../public/includes/functionality/misc.php) with Laravel Mail; keep `email_log` inserts via raw SQL.

- Port Smarty email templates (`email.*.tpl`) to Blade Mailables.
- Port [`edit_notifications.php`](../public/includes/functionality/edit_notifications.php), [`post_event_reminders.php`](../public/includes/functionality/post_event_reminders.php) logic into services (CLI scripts can call these services later, but **keep** [`scripts/run-post-event-reminders.php`](../scripts/run-post-event-reminders.php) and [`scripts/run-newsletter.php`](../scripts/run-newsletter.php) as external runners).

**Exit criteria:** `SEND_EMAIL` audit logs still written; `email_log` rows unchanged in shape.

---

## Phase 8 — Decommission legacy

**Goal:** Single Laravel deployment; legacy code archived.

1. Proxy sends all traffic to Laravel; legacy docroot removed from production path (kept in git tag/branch for rollback).
2. Remove Composer deps: `jwread/lib-allure`, `smarty/smarty`, PEAR mail packages (once Laravel Mail live).
3. Delete [`public/includes/common.php`](../public/includes/common.php) bootstrap path after final parity test run.
4. Document rollback: redeploy previous release + flip proxy to legacy docroot (no DB rollback needed).

---

## URL redirect policy

During strangler, **every migrated legacy URL gets a 301** to the new canonical route. Suggested priority:

1. **Must preserve aliases long-term:** feed URLs, sitemap paths, `/events/{id}` equivalents of `viewEvent.php?id=`
2. **Can redirect permanently:** all `formHandler.php` and `misc.php` URLs
3. **Optional slug upgrade (post-cutover):** `/events/{id}-{slug}` with id-only canonical — requires no DB change (slug derived from title at render time)

Implement via Laravel route definitions + `LegacyRedirectMiddleware` or explicit redirect map generated from Phase 0 inventory.

---

## Rollback strategy

```mermaid
flowchart TD
  Issue["Production issue in Laravel slice"] --> ProxyFlip["Flip proxy to legacy .php routes"]
  ProxyFlip --> LegacyLive["Legacy app serves traffic"]
  LegacyLive --> SameDB["Same MySQL schema + data"]
  SameDB --> NoMigration["No DB rollback required"]
```

- Because schema is frozen, rollback is **deploy/proxy only**.
- During strangler, unmigrated routes continue on legacy automatically if proxy sends unknown paths to legacy.

---

## Risk register

| Risk | Mitigation |
|------|------------|
| Session split between legacy and Laravel | Accept re-login during transition; migrate auth-heavy flows in one phase batch |
| SHA1 password legacy | Keep verification identical; document post-migration hash upgrade as separate project |
| Schema drift (`tickets` missing from `schema.sql`) | Document prod DDL snapshot before Phase 1; do not ALTER prod |
| GET mutations in legacy | Fix to POST in Laravel; do not mirror unsafe GET in new routes |
| Feed/link breakage | 301 + characterization tests on RSS/iCal/CSV |
| libAllure Form parity | Port validation rules explicitly; test each form |

---

## Recommended timeline (indicative)

| Phase | Duration | Cumulative |
|-------|----------|------------|
| 0 — Tests + inventory | 2–3 weeks | 3 weeks |
| 1 — Laravel shell + auth/SQL | 2–3 weeks | 6 weeks |
| 2 — Public read-only | 3–4 weeks | 10 weeks |
| 3 — Feeds/sitemap | 1 week | 11 weeks |
| 4 — Auth/account | 2 weeks | 13 weeks |
| 5 — CRUD forms | 6–8 weeks | 21 weeks |
| 6 — Moderator/admin | 4–5 weeks | 26 weeks |
| 7 — Email | 2 weeks | 28 weeks |
| 8 — Decommission | 1 week | 29 weeks |

Parallel work possible: Blade layout (Phase 2) while finishing auth (Phase 1); form porting by domain owner.

---

## First concrete deliverables (sprint 1)

1. [`docs/migration/route-inventory.md`](migration/route-inventory.md) from Phase 0
2. PHPUnit characterization suite against legacy (5–10 critical tests)
3. Laravel app with custom UserProvider + `PrivilegeChecker` + one read-only route (`GET /events/{id}`) proven against test DB
4. Nginx/proxy config sketch for strangler routing + 301 template

No production schema changes at any point in this plan.
