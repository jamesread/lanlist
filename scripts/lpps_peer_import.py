"""
Import an LPPS v2.2 document from a peer aggregator (syndication_peers) into lanlist, keeping where each
record came from. Used by lpps-peer-crawl.py; see docs/lpps-syndication.md.

Rules, in order:
- Loops: a record whose provenance names lanlist.info (as origin or in "via") is lanlist's own record
  coming back, and is skipped. A document whose publisher is lanlist.info is refused outright.
- Identity: a record is matched by its origin (provenance originPublisherId + originUniqueId, or the peer
  and its publisherUniqueId when it has no provenance), then organizers by name or website, venues by
  name and position or by the nearest venue within 250 m, and events by organizer, start date (within a
  day) and nearby venue.
- Precedence: the organizer's own feed beats anything lanlist enters by hand, which beats a peer's copy.
  A peer only updates records that came from a peer; an organizer with its own feed (lppsUrl) is left to
  that feed entirely; an event already listed by hand or from a feed is left alone.
- New organizers are created unpublished for a moderator to review; new events are inserted unpublished
  and published through the site's publish checks when their organizer is published, unless they may
  duplicate a listed event (see find_listed_event), when they stay unpublished for a moderator.
"""

from __future__ import annotations

import re
from typing import Any
from urllib.parse import urlparse

from lpps_import import (
    emit_lpps_log,
    event_is_cancelled,
    feed_omitted_fields,
    fetch_row,
    insert_event,
    normalize_name_key,
    parse_event_record,
    record_event_skip,
    resolve_or_create_venue,
    sanitize_http_url,
    sanitize_plain_text,
    sync_organisation_profile,
    update_event,
    write_event_status,
    write_lpps_skip_log,
    LOG_EVENT_TYPE_LPPS_CHANGE,
)
from lpps_provenance import (
    LANLIST_PUBLISHER_ID,
    document_organisations,
    find_by_source,
    is_own_record,
    record_source,
    write_source,
)

LOG_EVENT_TYPE_PEER = "LPPS_PEER_CRAWL"


def peer_api_key_env_name(publisher_id: str) -> str:
    """LANLIST_PEER_KEY_LAN_PARTY for lan.party: the config.env entry holding the key for that peer."""
    return "LANLIST_PEER_KEY_" + re.sub(r"[^A-Z0-9]", "_", publisher_id.upper())


def emit_peer_log(cursor, conn, priority: str, content: str, skip_db: bool = False) -> None:
    content = (content or "").strip()[:2048]
    if not content:
        return
    if skip_db:
        print(f"[{priority}] {content}")
        return
    cursor.execute(
        "INSERT INTO logs (priority, content, eventType, timestamp) VALUES (%s, %s, %s, NOW())",
        (priority, content, LOG_EVENT_TYPE_PEER),
    )
    conn.commit()


def _host(url: Any) -> str | None:
    if not isinstance(url, str) or not url.strip():
        return None
    host = (urlparse(url.strip()).hostname or "").lower()
    return host.removeprefix("www.") or None


def find_organizer(cursor, organisation: dict[str, Any], source: dict[str, Any] | None) -> tuple | None:
    """(id, sourceType, published, lppsUrl) of the lanlist organizer this peer organisation is, or None."""
    columns = "published, lppsUrl"
    if source is not None:
        found = find_by_source(cursor, "organizers", source, columns)
        if found is not None:
            return found

    key = normalize_name_key(sanitize_plain_text(organisation.get("name"), 128))
    if key:
        cursor.execute(
            "SELECT id, sourceType, published, lppsUrl FROM organizers"
            " WHERE LOWER(REGEXP_REPLACE(title, '[^A-Za-z0-9]', '')) = %s ORDER BY id LIMIT 1",
            (key,),
        )
        row = cursor.fetchone()
        if row is not None:
            return row

    host = _host(organisation.get("websiteUrl"))
    if host:
        cursor.execute(
            "SELECT id, sourceType, published, lppsUrl, websiteUrl FROM organizers WHERE websiteUrl LIKE %s ORDER BY id",
            ("%" + host + "%",),
        )
        for row in cursor.fetchall():
            if _host(row[4]) == host:
                return row[:4]
    return None


def create_organizer(cursor, conn, organisation: dict[str, Any], source: dict[str, Any], peer_name: str) -> int | None:
    title = sanitize_plain_text(organisation.get("name"), 128)
    if not title:
        return None
    cursor.execute(
        """INSERT INTO organizers (title, websiteUrl, steamGroupUrl, discordInviteUrl, blurb, published, created)
           VALUES (%s, %s, %s, %s, %s, 0, NOW())""",
        (
            title,
            sanitize_http_url(organisation.get("websiteUrl"), 256),
            sanitize_http_url(organisation.get("steamGroupUrl"), 256),
            sanitize_http_url(organisation.get("discordInviteUrl"), 256),
            sanitize_plain_text(organisation.get("description"), 1024),
        ),
    )
    conn.commit()
    organizer_id = int(cursor.lastrowid)
    write_source(cursor, conn, "organizers", organizer_id, source)
    emit_lpps_log(
        cursor, conn, "INFO", organizer_id,
        f"LPPS peer sync: new organizer {title!r} (#{organizer_id}) from {peer_name}, unpublished for review",
        LOG_EVENT_TYPE_LPPS_CHANGE,
    )
    return organizer_id


# A peer names venues its own way (often by street address), so a peer venue reuses the nearest existing
# venue within this distance, and an event is matched to a listed one by nearby position, not venue id.
VENUE_MATCH_RADIUS_M = 250
# Same organizer, start within a day, venue within this distance: the same event (sites disagree about
# venues by kilometres at times, e.g. a hotel vs the road it is on).
SAME_EVENT_RADIUS_M = 25000
# A different organizer at (almost) the same place within a day of it: probably the same event under
# another organizer name. Imported unpublished for a moderator to check.
OTHER_ORGANIZER_RADIUS_M = 1000
# Same organizer within this many days, anywhere: possibly the same event with a wrong date or venue.
POSSIBLE_DUPLICATE_DAYS = 7


def find_listed_event(cursor, organizer_id: int, venue_id: int, date_start: str) -> tuple[int | None, str | None]:
    """(event id, why) for an event already on lanlist that this peer event duplicates, else (None, None).

    A definite duplicate gives (id, None) and is skipped. A possible one gives (id, reason): it is imported
    unpublished, for a moderator to compare."""
    from lpps_import import distance_m

    cursor.execute("SELECT lat, lng FROM venues WHERE id = %s", (venue_id,))
    here = cursor.fetchone()
    lat, lng = (float(here[0]), float(here[1])) if here and here[0] is not None and here[1] is not None else (None, None)

    cursor.execute(
        """SELECT e.id, e.organizer, e.venue, v.lat, v.lng, ABS(DATEDIFF(e.dateStart, %s)) AS days
           FROM events e LEFT JOIN venues v ON v.id = e.venue
           WHERE ABS(DATEDIFF(e.dateStart, %s)) <= %s
           ORDER BY days, e.id""",
        (date_start, date_start, POSSIBLE_DUPLICATE_DAYS),
    )
    possible: tuple[int, str] | None = None
    for event_id, organizer, venue, vlat, vlng, days in cursor.fetchall():
        event_id, same_org, days = int(event_id), int(organizer or 0) == int(organizer_id), int(days)
        if venue is not None and int(venue) == int(venue_id):
            metres: float | None = 0.0
        elif lat is not None and vlat is not None and vlng is not None:
            metres = distance_m(lat, lng, float(vlat), float(vlng))
        else:
            metres = None
        if same_org and days <= 1 and metres is not None and metres <= SAME_EVENT_RADIUS_M:
            return event_id, None
        if possible is not None:
            continue
        if not same_org and days <= 1 and metres is not None and metres <= OTHER_ORGANIZER_RADIUS_M:
            possible = (event_id, f"another organizer's event #{event_id} is {round(metres)} m away within a day")
        elif same_org:
            where = f"{round(metres / 1000)} km away" if metres is not None else "at an unknown venue"
            possible = (event_id, f"this organizer's event #{event_id} starts {days} days apart, {where}")
    return possible if possible is not None else (None, None)


def import_peer_document(
    cursor,
    conn,
    *,
    peer_id: str,
    peer_name: str,
    feed_url: str,
    peer_terms_url: str | None,
    data: dict[str, Any],
    created_by: int,
) -> tuple[dict[str, Any], str | None]:
    """Returns (stats, error). stats["notifications"] is the payload for send_lpps_notifications()."""
    stats: dict[str, Any] = {
        "organizations": 0, "organizers_created": 0, "events_inserted": 0, "events_updated": 0,
        "events_unchanged": 0, "events_skipped": 0, "venues_created": 0, "loops_skipped": 0,
        "events_possible_duplicates": 0,
    }
    notifications: dict[str, list[Any]] = {
        "organizers": [], "eventsCreated": [], "eventsUpdated": [], "publishRequests": [],
    }
    stats["notifications"] = notifications

    publisher = data.get("publisher") if isinstance(data.get("publisher"), dict) else {}
    if str(publisher.get("id") or "").strip().lower() == LANLIST_PUBLISHER_ID:
        return stats, "the document's publisher is lanlist.info: lanlist does not import its own export"
    terms_url = sanitize_http_url(publisher.get("termsUrl"), 1024) or peer_terms_url

    def source_of(obj: dict[str, Any]) -> dict[str, Any] | None:
        return record_source(obj, source_type="peer", doc_publisher_id=peer_id, feed_url=feed_url, doc_terms_url=terms_url)

    for organisation in document_organisations(data):
        if not isinstance(organisation, dict):
            continue
        if is_own_record(organisation):
            stats["loops_skipped"] += 1
            continue
        stats["organizations"] += 1

        org_source = source_of(organisation)
        if org_source is None:
            continue
        found = find_organizer(cursor, organisation, org_source)
        if found is None:
            organizer_id = create_organizer(cursor, conn, organisation, org_source, peer_name)
            if organizer_id is None:
                continue
            stats["organizers_created"] += 1
            org_type, org_published, org_feed = "peer", 0, None
        else:
            organizer_id, org_type, org_published, org_feed = int(found[0]), found[1], int(found[2] or 0), found[3]
            if org_type == "peer":
                sync_organisation_profile(cursor, conn, organizer_id, organisation)
                write_source(cursor, conn, "organizers", organizer_id, org_source)

        if org_feed and str(org_feed).strip():
            # The organizer's own feed is crawled directly, and beats this copy.
            continue

        for venue in organisation.get("venues") or []:
            if not isinstance(venue, dict):
                continue
            if is_own_record(venue):
                stats["loops_skipped"] += 1
                continue
            venue_source = source_of(venue)
            found_venue = find_by_source(cursor, "venues", venue_source) if venue_source else None
            if found_venue is not None:
                venue_id = int(found_venue[0])
            else:
                venue_stats = {"venues_created": 0}
                venue_id, venue_err = resolve_or_create_venue(
                    cursor, conn, organizer_id, venue, venue_stats, venue_source, nearby_radius_m=VENUE_MATCH_RADIUS_M,
                )
                stats["venues_created"] += venue_stats["venues_created"]
                if venue_id is None:
                    for event in venue.get("events") or []:
                        record_event_skip(cursor, conn, organizer_id, stats, f"venue skipped: {venue_err}", event)
                    continue

            for event in venue.get("events") or []:
                if not isinstance(event, dict):
                    continue
                if is_own_record(event):
                    stats["loops_skipped"] += 1
                    continue
                import_peer_event(
                    cursor, conn, stats, notifications, event, source_of(event),
                    organizer_id=organizer_id, organizer_published=org_published, venue_id=venue_id, created_by=created_by,
                )

    stats["summary_suffix"] = (
        f"organisations={stats['organizations']} organizers_created={stats['organizers_created']} "
        f"inserted={stats['events_inserted']} updated={stats['events_updated']} "
        f"unchanged={stats['events_unchanged']} skipped={stats['events_skipped']} "
        f"possible_duplicates={stats['events_possible_duplicates']} "
        f"venues_created={stats['venues_created']} loops_skipped={stats['loops_skipped']}"
    )
    return stats, None


def import_peer_event(
    cursor,
    conn,
    stats: dict[str, Any],
    notifications: dict[str, list[Any]],
    event: dict[str, Any],
    source: dict[str, Any] | None,
    *,
    organizer_id: int,
    organizer_published: int,
    venue_id: int,
    created_by: int,
) -> None:
    if source is None:
        record_event_skip(cursor, conn, organizer_id, stats, "event has no valid publisherUniqueId or provenance", event)
        return

    row, err = parse_event_record(event, venue_id, organizer_id, organizer_published)
    if row is None:
        record_event_skip(cursor, conn, organizer_id, stats, err or "event validation failed", event)
        return
    # lppsSiteUniqueId is the organizer's own feed's id for the event; a peer's id is kept in sourceUniqueId.
    row["lppsSiteUniqueId"] = None

    found = find_by_source(cursor, "events", source, "organizer")
    if found is not None and found[1] != "peer":
        stats["events_unchanged"] += 1  # listed by hand or from the organizer's feed, which win
        return

    try:
        if found is not None:
            event_id = int(found[0])
            row["organizer"] = int(found[2])  # where a moderator may have moved it
            change = update_event(cursor, conn, event_id, row, feed_omitted_fields(event))
            write_source(cursor, conn, "events", event_id, source)
            write_event_status(cursor, conn, event_id, row["organizer"], row["title"], event)
            if change is not None:
                notifications["eventsUpdated"].append(change)
                stats["events_updated"] += 1
            else:
                stats["events_unchanged"] += 1
            if event_is_cancelled(event):
                current = fetch_row(cursor, "events", event_id, ["published"]) or {}
                if int(current.get("published") or 0) == 1:
                    notifications["publishRequests"].append({"eventId": event_id, "publish": False})
            return

        label = f"peer event {source['sourcePublisherId']}/{source['sourceUniqueId']}"
        listed, doubt = find_listed_event(cursor, organizer_id, venue_id, row["dateStart"])
        if listed is not None and doubt is None:
            write_lpps_skip_log(
                cursor, conn, organizer_id,
                f"already listed as event #{listed} (same organizer, start within a day, nearby venue)",
                event_label=label,
            )
            stats["events_skipped"] += 1
            return
        if doubt is not None:
            row["published"] = 0  # never auto-publish what may be a duplicate

        event_id = insert_event(cursor, conn, row, created_by)
        if doubt is not None:
            emit_lpps_log(
                cursor, conn, "WARN", organizer_id,
                f"LPPS peer sync: {label} imported unpublished as event #{event_id}, possible duplicate: {doubt}",
                LOG_EVENT_TYPE_LPPS_CHANGE,
            )
            stats["events_possible_duplicates"] += 1
        write_source(cursor, conn, "events", event_id, source)
        write_event_status(cursor, conn, event_id, organizer_id, row["title"], event)
        notifications["eventsCreated"].append({"eventId": event_id, "publish": bool(row["published"])})
        stats["events_inserted"] += 1
    except Exception as ex:  # one bad event must not stop the rest
        record_event_skip(cursor, conn, organizer_id, stats, f"database error: {ex}", event)

