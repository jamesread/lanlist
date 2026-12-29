# LPPS syndication: export, peers and provenance

lanlist re-publishes its listings in the [LAN Party Publishing Standard](https://github.com/jamesread/lan-party-publishing-standard)
(LPPS) v2.2, and imports from other aggregators ("peers") such as [LAN.party](https://lan.party). Every
organizer, venue and event records where it really came from, so it is credited on its page and in the
export, and is never mistaken for the organizer's own source. Records never loop between sites.

Organizers' own feeds are covered in [olivetin-lpps-ops.md](olivetin-lpps-ops.md).

## Provenance

Migration `35.lpps_provenance.sql` adds these columns to `organizers`, `venues` and `events`:

| Column | Meaning |
|---|---|
| `sourceType` | `manual` (entered on lanlist), `organizer_feed` (the organizer's own LPPS feed) or `peer` (another aggregator) |
| `sourcePublisherId` | LPPS `originPublisherId`: the origin's domain name. `NULL` for manual rows |
| `sourceUniqueId` | the record's `publisherUniqueId` at the origin |
| `sourceUrl` | the origin's feed or page |
| `sourceTermsUrl` | the origin's terms and how to credit it |
| `sourceVia` | JSON array: the aggregators the record passed through before reaching lanlist |

`events.eventStatus` keeps a feed's schema.org status (cancelled, postponed, ...).

A document without a `publisher` object is identified by the host name of its URL, so an organizer's
own feed at `https://pixelpit.example.org/lpps.json` is origin `pixelpit.example.org`. lanlist's own
publisher id is `lanlist.info`.

Event and organizer pages show a "Source:" line from these columns (`lpps_provenance.php`,
`sourceAttribution.tpl`).

## Export: `/api/v1/lpps.json`

- `GET /api/v1/lpps.json`: every public organizer with matching events, in `organisations`.
- `GET /api/v1/organizers/{id}/lpps.json`: one public organizer, in `organisation` (even with no events).
- Published events only. By default, events that have not finished and are not cancelled.
  - `includePast=1` also lists finished events.
  - `includeCancelled=1` also lists cancelled events, including events an organizer's feed cancelled,
    which the import unpublishes.
- `publisher` is `{"id": "lanlist.info", "name": "lanlist.info", "url": "https://lanlist.info", "termsUrl": "https://lanlist.info/contact"}`.
- Each record carries `provenance`:
  - entered on lanlist: origin `lanlist.info`, `originUniqueId` its lanlist id, `via: []`;
  - from an organizer's feed or a peer: the stored origin, with `lanlist.info` appended to `via`.
- lanlist's single-choice event fields are mapped back to LPPS bitsets (`src/Lpps/Export.php`); a value
  with no LPPS equivalent is left out.

### Access

It needs the **LPPS_EXPORT** permission. For a peer:

1. At **System → Service accounts**, create a service account for the peer (e.g. `svc-lanparty`,
   group Users) and give it LPPS_EXPORT on its user privileges page.
2. Issue it a token and send it to the peer.
3. The peer sends it as `X-API-Key: lanlist_svc_...` (or `Authorization: Bearer ...`).

Every read is logged (`LPPS_EXPORT`, with the account's name). Responses are `Cache-Control: private,
no-store` and never go through the public page cache.

## Peers: importing from other aggregators

Peers are listed at **System → LPPS peers** (`/lpps-peers`, admins only), in `syndication_peers`. The
migration adds LAN.party (`lan.party`, `https://lan.party/api/lpps.php`), disabled.

Each peer's API key belongs to a user on the peer's site, so it is never stored in the database, logs or
crawl results. Put it in `/etc/lanlist/config.env`:

```
LANLIST_PEER_KEY_LAN_PARTY=...
```

(the publisher id upper-cased, with anything but letters and digits as `_`). Then enable the peer.

### OliveTin action (add to `30-lanlist-actions.yaml` in the GitOps repo)

```yaml
  # Scheduled: import from peer aggregators' LPPS feeds (System -> LPPS peers). After the organizer
  # feed crawl at 03:00, so organizers' own feeds are imported first and win.
  - title: Crawl lanlist LPPS peers
    id: lanlist-lpps-peer-crawl
    shell: /var/www/html/lanlist-prod/scripts/lpps-peer-crawl.py
    timeout: 900
    maxConcurrent: 1
    execOnCron:
      - "30 3 * * *"
```

`--peer lan.party` crawls one peer, even if disabled. `--skip-db-logs` prints the log lines instead of
writing them (it still imports).

### Import rules (`scripts/lpps_peer_import.py`)

- **Loops.** A record whose `provenance` names `lanlist.info`, as origin or in `via`, is lanlist's own
  record coming back and is skipped. A document whose `publisher.id` is `lanlist.info` is refused. The
  organizer feed import applies the same rule.
- **Identity.** A record is matched by its origin (`originPublisherId` + `originUniqueId`, or the peer and
  its `publisherUniqueId` when it has no provenance). Failing that, organizers are matched by name or
  website, venues by name and position, and events by organizer, venue and start date.
- **Precedence.** The organizer's own feed beats anything entered on lanlist, which beats a peer's copy:
  - an organizer with an LPPS feed URL is left to that feed entirely;
  - a peer only updates records that came from a peer;
  - an event already listed by hand or from a feed is left alone;
  - when an organizer's feed later lists an event lanlist got from a peer (same origin identity), the feed
    takes it over.
- **New records.** Unknown organizers are created unpublished, for a moderator to review. New events are
  inserted unpublished and published through the site's publish checks when their organizer is
  published. Emails to the organizer's users name the peer ("the LAN.party sync").
- **Omitted fields.** As for organizer feeds, a property the peer leaves out or nulls keeps lanlist's value.
- Events missing from the peer's feed are left unchanged.

Each crawl updates the peer's `lastCrawl`, `crawlSuccess` and `crawlResult`, and writes one
`LPPS_PEER_CRAWL` log row; per-record changes are logged as `LPPS_FIELD_CHANGE` against the organizer.

## Tests

- `tests/Unit/Api/LppsControllerTest.php`: the export's permission, filters, provenance and mappings.
- `tests/Unit/Functionality/SourceAttributionTest.php`: the "Source:" line.
- `tests/python/test_lpps_sync_mysql.py`: the organizer feed and peer imports against a throwaway,
  migrated MariaDB (skipped unless `LANLIST_TEST_MYSQL_HOST` is set; see the file for how to run it).
