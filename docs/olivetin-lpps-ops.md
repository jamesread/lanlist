# OliveTin: organizer LPPS crawl job

Schedule **`scripts/run-lpps-crawl.py`** daily (or as needed) in OliveTin.

## What it does

For each organizer with a non-empty **`lppsUrl`** and **`lppsAdminDisabled = 0`**, the job:

1. Fetches the LPPS **v2** JSON feed ([Lan Party Publishing Standard](https://github.com/jamesread/lan-party-publishing-standard); v1 is rejected)
2. Validates against `lan-party-publishing-standard-v2.schema` (bundled under `scripts/`)
3. **Imports** venues and events into lanlist (matched by LPPS `publisherUniqueId`)
4. Updates **`lppsLastCrawl`**, **`lppsCrawlSuccess`**, **`lppsCrawlResult`**
5. Writes one row to **`logs`** (`eventType` **`LPPS_CRAWL`**, `relatedOrganizer` set)
6. Writes one row to **`logs`** per field it creates or changes (`eventType` **`LPPS_FIELD_CHANGE`**, `relatedOrganizer` set), e.g. `LPPS sync: event 'SX32' (#812): dateStart '2027-11-05 18:00:00' -> '2027-11-05 17:00:00'`. This covers the organizer's details, new and updated events, new venues, and feed venues linked to existing ones. An event whose fields all match the feed is not updated and logs nothing (counted as `unchanged`).
7. Emails the organizer's users about what changed, exactly as if the change were made on the site (same templates and email preferences, sent as "the LPPS feed sync"): an "Organizer updated" email for organizer details, one "New event" email per new event (saying whether it is published), "Event updated" emails for changed events, and the unpublished email when a cancelled event is unpublished. The crawler passes its changes to `scripts/send-lpps-notifications.php` as JSON; the outcome is added to the `LPPS_CRAWL` summary row (`notifications: ...`).

Organizers **without** an LPPS URL or with **admin crawl disabled** are not selected and produce **no** log lines (silent skip).

Imports from other aggregators (peers), lanlist's own LPPS export and the provenance columns are in [lpps-syndication.md](lpps-syndication.md).

### Import rules

- Feeds must have **`organisation.apiVersion`** = **2** (version 1 is rejected).
- An organizer's feed describes one organisation (`organisation`, not `organisations`). A feed whose `publisher.id` is `lanlist.info`, and records whose `provenance` names lanlist.info, are lanlist's own and are not imported back.
- Each organizer, new venue and event records its source (`sourceType` `organizer_feed`, the feed's publisher id or host, the record's id there); a feed's `eventStatus` is stored too. An event lanlist first got from a peer aggregator is taken over when the organizer's feed lists it with the same origin identity.
- Events require **`publisherUniqueId`**, **`name`**, **`startDate`**, and **`endDate`**; invalid rows are skipped (each skip logged as **`LPPS_CRAWL`** / WARN with the reason).
- Venues require **`publisherUniqueId`**, **`name`**, **`gpsLatitude`**, **`gpsLongitude`**, and optional **`countryCode`** (ISO 3166-1 alpha-2); mapped via **`organizer_lpps_venues`**.
- Organisation **`websiteUrl`**, **`steamGroupUrl`**, **`discordInviteUrl`**, and **`description`** are synced to the lanlist organizer row. A field the feed leaves out or empties keeps its current value.
- Policy fields use v2 bitsets (`sleeping`, `alcoholPolicy`, etc.). Tickets come from **`event.tickets[]`**.
- Text fields are stripped to plain text; only **http/https** URLs are stored.
- New events are inserted unpublished, then published through the site's publish path (`lanlistSetEventPublished()`: the publish checks in `lanlistEventPublishBlockers()`, a `TOGGLE_EVENT_PUBLISHED` audit entry by "the LPPS feed sync") when the organizer is published and the event isn't cancelled. An event the checks block stays unpublished, with an `LPPS_CRAWL` warning saying why.
- Updates never publish or unpublish, so a moderator's choice sticks, except that an event the feed marks **`EventCancelled`** is unpublished (through the same path, with the unpublished email).
- Event properties the feed leaves out or sets to `null` keep their current lanlist value when an event is updated, so a moderator's edits are not wiped. An empty `tickets` array counts as left out (the PHP library publishes one when no tickets are set), so ticket prices are kept. A property the feed states but lanlist has no option for (e.g. camping-only sleeping, minimum age 16) is stored as unknown.
- Events missing from the feed are left unchanged (no auto-delete).
- Optional **`LANLIST_LPPS_IMPORT_USER_ID`** in config sets **`events.createdBy`** (defaults to the lowest user id).

## OliveTin action (add to `30-lanlist-actions.yaml` in the GitOps repo)

```yaml
  # Scheduled: crawl organizers' LPPS feeds and import their venues and events. At 03:00, before
  # the 10:00 nag emails, so organizers whose feed lists upcoming events aren't nagged.
  # Reads MYSQL_* from /etc/lanlist/config.env. Can also be started by hand.
  - title: Crawl lanlist LPPS feeds
    id: lanlist-lpps-crawl
    shell: /var/www/html/lanlist-prod/scripts/run-lpps-crawl.py
    timeout: 900
    maxConcurrent: 1
    execOnCron:
      - "0 3 * * *"
```

There is no dry run: every run imports. `--skip-db-logs` only sends the log lines to the console.

Optional arguments:

- **`--job-id N`** — resume a pre-created `async_jobs` row
- **`--org-id N`** — crawl one organizer only (still requires eligible LPPS fields)
- **`--skip-db-logs`** — print crawl/skip log lines to the console instead of the `logs` table (it still imports)

## Runtime

- Python 3 with **`requests`**, **`mysql-connector-python`**, and **`jsonschema`** (same stack as other scripts).
- **`MYSQL_*`** for the runner (or `/etc/lanlist/config.env`).
- Migrations **`scripts/11_add_organizer_lpps.sql`**, **`12_add_event_lpps_site_unique_id.sql`**, **`13_add_organizer_lpps_venue_map.sql`** applied.

## Admin UI

**System → Jobs** lists batch runs as **`organizer_lpps_crawl`** with metadata: `crawled`, `ok`, `failed`.

Per-organizer crawl status is on the organizer moderation panel and in **Logs** (`LPPS_CRAWL`).

## Manual run

```bash
cd /path/to/lanlist/scripts
./run-lpps-crawl.py
./lpps-crawl.py --org-id 42
```
