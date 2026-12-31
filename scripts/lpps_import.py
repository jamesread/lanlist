"""
Import LPPS v2 organisation feeds into lanlist (used by lpps-crawl.py).

Version 1 feeds are rejected. See scripts/lan-party-publishing-standard-v2.schema.
"""

from __future__ import annotations

import html
import math
import json
import os
import re
import shutil
import subprocess
import sys
from pathlib import Path
from datetime import date, datetime
from decimal import Decimal
from typing import Any

from lpps_provenance import (
    find_by_source,
    is_own_record,
    record_source,
    write_source,
)
from lpps_v2 import (
    country_name_from_code,
    event_is_cancelled,
    map_age_policy_bitset,
    map_alcohol_bitset,
    map_sleeping_bitset,
    map_smoking_bitset,
    map_tickets,
    parse_lpps_v2_datetime,
    sanitize_publisher_unique_id,
)

ISO4217_RE = re.compile(r"^[A-Z]{3}$")

SHOWERS_ALLOWED = {None, 0, 1, 2}
SLEEPING_ALLOWED = {None, 0, 1, 2, 3, 4, 5, 6}
ALCOHOL_ALLOWED = {None, 0, 1, 2, 3}
SMOKING_ALLOWED = {None, 0, 1}

EVENT_STATUSES = {
    "https://schema.org/EventScheduled",
    "https://schema.org/EventCancelled",
    "https://schema.org/EventPostponed",
    "https://schema.org/EventMovedOnline",
    "https://schema.org/EventRescheduled",
}

LOG_EVENT_TYPE_LPPS = "LPPS_CRAWL"
# One log row per field the sync creates or changes (organizers, events, venues).
LOG_EVENT_TYPE_LPPS_CHANGE = "LPPS_FIELD_CHANGE"

_skip_db_logs = False


def configure_lpps_logging(*, skip_db_logs: bool = False) -> None:
    global _skip_db_logs
    _skip_db_logs = skip_db_logs


def emit_lpps_log(
    cursor,
    conn,
    priority: str,
    organizer_id: int,
    content: str,
    event_type: str = LOG_EVENT_TYPE_LPPS,
) -> None:
    content = (content or "").strip()[:2048]
    if not content:
        return
    if _skip_db_logs:
        stream = sys.stderr if priority == "ERROR" else sys.stdout
        print(f"[{priority}] {content}", file=stream)
        return
    cursor.execute(
        """INSERT INTO logs (priority, content, eventType, relatedOrganizer, timestamp)
           VALUES (%s, %s, %s, %s, NOW())""",
        (priority, content, event_type, int(organizer_id)),
    )
    conn.commit()


def _log_value(value: Any) -> Any:
    """A DB or feed value in a comparable form: None for empty, fixed formats for dates and numbers."""
    if value is None:
        return None
    if isinstance(value, datetime):
        return value.strftime("%Y-%m-%d %H:%M:%S")
    if isinstance(value, date):
        return value.strftime("%Y-%m-%d")
    if isinstance(value, bool):
        return int(value)
    if isinstance(value, (int, float, Decimal)):
        number = float(value)
        return int(number) if number.is_integer() else round(number, 6)
    text = str(value)
    if text.strip() == "":
        return None
    try:
        number = float(text)
    except ValueError:
        return text
    if re.fullmatch(r"-?\d+(\.\d+)?", text.strip()):
        return int(number) if number.is_integer() else round(number, 6)
    return text


def _log_display(value: Any) -> str:
    shown = _log_value(value)
    if shown is None:
        return "(empty)"
    text = repr(shown) if isinstance(shown, str) else str(shown)
    return text if len(text) <= 300 else text[:297] + "..."


def log_field_changes(
    cursor,
    conn,
    organizer_id: int,
    entity: str,
    before: dict[str, Any] | None,
    after: dict[str, Any],
    fields: list[str],
) -> list[str]:
    """Log one LPPS_FIELD_CHANGE row per field whose value differs; before=None means a new record.

    Returns the changed field names.
    """
    changed = []
    for field in fields:
        old = None if before is None else before.get(field)
        new = after.get(field)
        if _log_value(old) == _log_value(new):
            continue
        changed.append(field)
        emit_lpps_log(
            cursor,
            conn,
            "INFO",
            organizer_id,
            f"LPPS sync: {entity}: {field} {_log_display(old)} -> {_log_display(new)}",
            LOG_EVENT_TYPE_LPPS_CHANGE,
        )
    return changed


def fetch_row(cursor, table: str, row_id: int, fields: list[str]) -> dict[str, Any] | None:
    cursor.execute(
        f"SELECT {', '.join(fields)} FROM {table} WHERE id = %s LIMIT 1",
        (row_id,),
    )
    row = cursor.fetchone()
    return None if row is None else dict(zip(fields, row))


def normalize_name_key(value: str | None) -> str:
    if not value:
        return ""
    text = str(value).lower().strip()
    return re.sub(r"[^a-z0-9]+", "", text)


def sanitize_plain_text(value: Any, max_len: int) -> str | None:
    if value is None:
        return None
    text = str(value).strip()
    if not text:
        return None
    # Decode entities first, then strip tags: the other way round, "&lt;img onerror=...&gt;" would
    # be decoded into a live tag after the strip. Any < or > left over is dropped too.
    text = html.unescape(text)
    text = re.sub(r"[\x00-\x08\x0b\x0c\x0e-\x1f\x7f]", "", text)
    text = re.sub(r"<[^>]*>", "", text)
    text = text.replace("<", "").replace(">", "")
    text = re.sub(r"\s+", " ", text).strip()
    if not text:
        return None
    if len(text) > max_len:
        text = text[:max_len]
    return text


def sanitize_http_url(value: Any, max_len: int = 1024) -> str | None:
    if value is None:
        return None
    text = str(value).strip()
    if not text or len(text) > max_len:
        return None
    lower = text.lower()
    if not (lower.startswith("http://") or lower.startswith("https://")):
        return None
    # No whitespace, quotes or angle brackets: a URL never needs them, and they break out of href="...".
    if any(ch in text for ch in ("\r", "\n", "\0", " ", "\t", '"', "'", "<", ">", "`")):
        return None
    return text


def sanitize_bounded_int(value: Any, min_v: int, max_v: int) -> int | None:
    if value is None or value == "":
        return None
    try:
        num = int(value)
    except (TypeError, ValueError):
        return None
    if num < min_v or num > max_v:
        return None
    return num


def sanitize_latitude(value: Any) -> float | None:
    if value is None or value == "":
        return None
    try:
        num = float(value)
    except (TypeError, ValueError):
        return None
    if num < -90 or num > 90:
        return None
    return num


def sanitize_longitude(value: Any) -> float | None:
    if value is None or value == "":
        return None
    try:
        num = float(value)
    except (TypeError, ValueError):
        return None
    if num < -180 or num > 180:
        return None
    return num


def map_showers(value: Any) -> int | None:
    if value is None:
        return None
    if isinstance(value, bool):
        return 1 if value else 0
    num = sanitize_bounded_int(value, 0, 2)
    return num if num in SHOWERS_ALLOWED else None


def assert_lpps_v2_typed(obj: dict[str, Any], expected_type: str) -> str | None:
    if obj.get("apiVersion") != 2:
        return f"expected apiVersion 2, got {obj.get('apiVersion')!r}"
    api_type = obj.get("apiType")
    if api_type is None:
        return None
    if str(api_type) != expected_type:
        return f"expected apiType {expected_type!r}, got {api_type!r}"
    return None


def event_feed_label(event: Any) -> str:
    if not isinstance(event, dict):
        return "(invalid event entry)"
    parts: list[str] = []
    pub_id = event.get("publisherUniqueId")
    if pub_id is not None:
        parts.append(f"publisherUniqueId={pub_id!r}")
    name = event.get("name")
    if name is not None:
        label = sanitize_plain_text(name, 48) or str(name)[:48]
        parts.append(f"name={label!r}")
    return " ".join(parts) if parts else "(unidentified event)"


def venue_feed_label(venue: Any) -> str:
    if not isinstance(venue, dict):
        return "(invalid venue entry)"
    parts: list[str] = []
    pub_id = venue.get("publisherUniqueId")
    if pub_id is not None:
        parts.append(f"publisherUniqueId={pub_id!r}")
    name = venue.get("name")
    if name is not None:
        label = sanitize_plain_text(name, 48) or str(name)[:48]
        parts.append(f"name={label!r}")
    return " ".join(parts) if parts else "(unidentified venue)"


def write_lpps_skip_log(
    cursor,
    conn,
    organizer_id: int,
    reason: str,
    *,
    event_label: str | None = None,
) -> None:
    reason = re.sub(r"[\x00-\x08\x0b\x0c\x0e-\x1f\x7f]", "", (reason or "").strip())
    if not reason:
        reason = "unknown reason"
    parts = [f"LPPS import skip organizer id={organizer_id}"]
    if event_label:
        parts.append(event_label)
    parts.append(f"reason: {reason}")
    emit_lpps_log(cursor, conn, "WARN", organizer_id, " ".join(parts)[:2048])


def record_event_skip(
    cursor,
    conn,
    organizer_id: int,
    stats: dict[str, int],
    reason: str,
    event: Any = None,
) -> None:
    stats["events_skipped"] = int(stats.get("events_skipped", 0)) + 1
    write_lpps_skip_log(
        cursor,
        conn,
        organizer_id,
        reason,
        event_label=event_feed_label(event) if event is not None else None,
    )


def resolve_import_user_id(cursor) -> int:
    env = os.environ.get("LANLIST_LPPS_IMPORT_USER_ID", "").strip()
    if env.isdigit():
        return int(env)
    cursor.execute("SELECT id FROM users ORDER BY id ASC LIMIT 1")
    row = cursor.fetchone()
    if not row:
        raise RuntimeError("No users in database; set LANLIST_LPPS_IMPORT_USER_ID")
    return int(row[0])


def fetch_venue_mapping(cursor, organizer_id: int, publisher_venue_id: str) -> int | None:
    cursor.execute(
        """SELECT venue_id FROM organizer_lpps_venues
           WHERE organizer_id = %s AND lppsVenueSiteUniqueId = %s
           LIMIT 1""",
        (organizer_id, publisher_venue_id),
    )
    row = cursor.fetchone()
    return int(row[0]) if row else None


VENUE_FIELDS = ["title", "lat", "lng", "country"]


def store_venue_mapping(
    cursor, conn, organizer_id: int, publisher_venue_id: str, venue_id: int
) -> None:
    cursor.execute(
        """INSERT INTO organizer_lpps_venues (organizer_id, lppsVenueSiteUniqueId, venue_id)
           VALUES (%s, %s, %s)
           ON DUPLICATE KEY UPDATE venue_id = VALUES(venue_id)""",
        (organizer_id, publisher_venue_id, venue_id),
    )
    conn.commit()


def find_venue_by_coords_title(cursor, title: str, lat: float, lng: float) -> int | None:
    cursor.execute(
        """SELECT id FROM venues
           WHERE title = %s
             AND lat IS NOT NULL AND lng IS NOT NULL
             AND ABS(lat - %s) < 0.0001
             AND ABS(lng - %s) < 0.0001
           LIMIT 1""",
        (title, lat, lng),
    )
    row = cursor.fetchone()
    return int(row[0]) if row else None


def distance_m(lat1: float, lng1: float, lat2: float, lng2: float) -> float:
    """Great-circle distance in metres."""
    p1, p2 = math.radians(lat1), math.radians(lat2)
    dp, dl = p2 - p1, math.radians(lng2 - lng1)
    a = math.sin(dp / 2) ** 2 + math.cos(p1) * math.cos(p2) * math.sin(dl / 2) ** 2
    return 2 * 6371000 * math.asin(min(1.0, math.sqrt(a)))


def find_venues_near(cursor, lat: float, lng: float, radius_m: float) -> list[tuple[int, str, float]]:
    """(id, title, metres away) of venues within radius_m of the point, nearest first."""
    dlat = radius_m / 111000.0
    dlng = radius_m / (111000.0 * max(0.01, math.cos(math.radians(lat))))
    cursor.execute(
        """SELECT id, title, lat, lng FROM venues
           WHERE lat IS NOT NULL AND lng IS NOT NULL
             AND lat BETWEEN %s AND %s AND lng BETWEEN %s AND %s""",
        (lat - dlat, lat + dlat, lng - dlng, lng + dlng),
    )
    near = []
    for venue_id, title, vlat, vlng in cursor.fetchall():
        metres = distance_m(lat, lng, float(vlat), float(vlng))
        if metres <= radius_m:
            near.append((int(venue_id), str(title or ""), metres))
    near.sort(key=lambda v: (v[2], v[0]))
    return near


def resolve_or_create_venue(
    cursor,
    conn,
    organizer_id: int,
    venue: dict[str, Any],
    stats: dict[str, int],
    source: dict[str, Any] | None = None,
    nearby_radius_m: float | None = None,
) -> tuple[int | None, str | None]:
    """source: the venue's source columns (lpps_provenance.record_source()), stored on a venue it creates.

    nearby_radius_m: also reuse the nearest existing venue within this many metres, whatever its name
    (peers name venues differently, e.g. by street address). Off for organizer feeds."""
    err = assert_lpps_v2_typed(venue, "Venue")
    if err:
        return None, err
    if is_own_record(venue):
        return None, "venue is lanlist's own record (provenance names lanlist.info): not imported back"

    publisher_venue_id = sanitize_publisher_unique_id(venue.get("publisherUniqueId"))
    if publisher_venue_id is None:
        return None, "venue missing valid publisherUniqueId"

    cached = fetch_venue_mapping(cursor, organizer_id, publisher_venue_id)
    if cached is not None:
        return cached, None

    title = sanitize_plain_text(venue.get("name"), 48)
    if not title:
        return None, "venue missing name"

    lat = sanitize_latitude(venue.get("gpsLatitude"))
    lng = sanitize_longitude(venue.get("gpsLongitude"))
    if lat is None or lng is None:
        return None, f"venue {publisher_venue_id!r} missing gpsLatitude/gpsLongitude"

    country = country_name_from_code(venue.get("countryCode"))

    existing = find_venue_by_coords_title(cursor, title, lat, lng)
    existing_title = title
    if existing is None and nearby_radius_m:
        near = find_venues_near(cursor, lat, lng, nearby_radius_m)
        if near:
            existing, existing_title, metres = near[0]
            existing_title = f"{existing_title} ({round(metres)} m from feed venue {title!r})"
    if existing is not None:
        store_venue_mapping(cursor, conn, organizer_id, publisher_venue_id, existing)
        emit_lpps_log(
            cursor,
            conn,
            "INFO",
            organizer_id,
            f"LPPS sync: feed venue {publisher_venue_id!r} linked to existing venue {existing_title!r} (#{existing})",
            LOG_EVENT_TYPE_LPPS_CHANGE,
        )
        return existing, None

    cursor.execute(
        "INSERT INTO venues (title, lat, lng, country) VALUES (%s, %s, %s, %s)",
        (title, lat, lng, country),
    )
    conn.commit()
    venue_id = int(cursor.lastrowid)
    if source is not None:
        write_source(cursor, conn, "venues", venue_id, source)
    store_venue_mapping(cursor, conn, organizer_id, publisher_venue_id, venue_id)
    log_field_changes(
        cursor,
        conn,
        organizer_id,
        f"new venue {title!r} (#{venue_id})",
        None,
        {"title": title, "lat": lat, "lng": lng, "country": country},
        VENUE_FIELDS,
    )
    stats["venues_created"] += 1
    return venue_id, None


def resolve_event_published(organizer_published: int, event: dict[str, Any]) -> int:
    if event_is_cancelled(event):
        return 0
    return 1 if int(organizer_published) else 0


def parse_event_record(
    event: dict[str, Any],
    venue_id: int,
    organizer_id: int,
    organizer_published: int,
) -> tuple[dict[str, Any] | None, str | None]:
    err = assert_lpps_v2_typed(event, "Event")
    if err:
        return None, err

    publisher_id = sanitize_publisher_unique_id(event.get("publisherUniqueId"))
    if publisher_id is None:
        return None, "event missing valid publisherUniqueId"

    title = sanitize_plain_text(event.get("name"), 128)
    if not title:
        return None, f"event {publisher_id!r} missing name"

    date_start = parse_lpps_v2_datetime(event.get("startDate"))
    date_end = parse_lpps_v2_datetime(event.get("endDate"))
    if date_start is None or date_end is None:
        return None, f"event {publisher_id!r} missing startDate/endDate"
    if date_end < date_start:
        return None, f"event {publisher_id!r} endDate before startDate"

    price_in_adv, price_on_door, currency, tickets_until = map_tickets(event.get("tickets"))

    row = {
        "lppsSiteUniqueId": publisher_id,
        "title": title,
        "organizer": organizer_id,
        "venue": venue_id,
        "dateStart": date_start.strftime("%Y-%m-%d %H:%M:%S"),
        "dateFinish": date_end.strftime("%Y-%m-%d %H:%M:%S"),
        "website": sanitize_http_url(event.get("url"), 4096),
        "blurb": sanitize_plain_text(event.get("description"), 16000),
        "showers": map_showers(event.get("hasShowers")),
        "sleeping": map_sleeping_bitset(event.get("sleeping")),
        "alcohol": map_alcohol_bitset(event.get("alcoholPolicy")),
        "smoking": map_smoking_bitset(event.get("smokingPolicy")),
        "ageRestrictions": map_age_policy_bitset(event.get("agePolicy")),
        "numberOfSeats": sanitize_bounded_int(event.get("maximumAttendeeCapacity"), 0, 100000),
        "networkMbps": sanitize_bounded_int(event.get("networkConnectionMbps"), 0, 1_000_000),
        "internetMbps": sanitize_bounded_int(event.get("internetConnectionMbps"), 0, 1_000_000),
        "priceOnDoor": price_on_door,
        "priceInAdv": price_in_adv,
        "currency": currency,
        "ticketsNotReleasedUntil": tickets_until,
        "published": resolve_event_published(organizer_published, event),
    }
    sleeping = row["sleeping"]
    if sleeping is not None and sleeping not in SLEEPING_ALLOWED:
        row["sleeping"] = None
    alcohol = row["alcohol"]
    if alcohol is not None and alcohol not in ALCOHOL_ALLOWED:
        row["alcohol"] = None
    smoking = row["smoking"]
    if smoking is not None and smoking not in SMOKING_ALLOWED:
        row["smoking"] = None
    return row, None


def fetch_existing_lpps_event(cursor, organizer_id: int, publisher_id: str) -> int | None:
    cursor.execute(
        """SELECT id FROM events
           WHERE organizer = %s AND lppsSiteUniqueId = %s
           LIMIT 1""",
        (organizer_id, publisher_id),
    )
    row = cursor.fetchone()
    return int(row[0]) if row else None


# The event columns the sync writes (besides organizer and lppsSiteUniqueId, which identify it).
# Not "published": events are inserted unpublished and published through the site's publish path
# (lanlistSetEventPublished(), with its checks) by scripts/send-lpps-notifications.php.
EVENT_SYNC_FIELDS = [
    "title", "venue", "dateStart", "dateFinish", "website", "blurb",
    "showers", "sleeping", "alcohol", "smoking", "ageRestrictions", "numberOfSeats",
    "networkMbps", "internetMbps", "priceOnDoor", "priceInAdv", "currency",
    "ticketsNotReleasedUntil",
]


# The feed properties each optional event column comes from. title, venue, dateStart and dateFinish
# are required by the import, so they are always in the feed.
EVENT_FEED_SOURCES: dict[str, tuple[str, ...]] = {
    "website": ("url",),
    "blurb": ("description",),
    "showers": ("hasShowers",),
    "sleeping": ("sleeping",),
    "alcohol": ("alcoholPolicy",),
    "smoking": ("smokingPolicy",),
    "ageRestrictions": ("agePolicy",),
    "numberOfSeats": ("maximumAttendeeCapacity",),
    "networkMbps": ("networkConnectionMbps",),
    "internetMbps": ("internetConnectionMbps",),
    "priceOnDoor": ("tickets",),
    "priceInAdv": ("tickets",),
    "currency": ("tickets",),
    "ticketsNotReleasedUntil": ("tickets",),
}


def feed_omitted_fields(event: dict[str, Any]) -> set[str]:
    """The event columns whose feed properties are left out or null: an update keeps their current value.

    In LPPS v2 a property that is omitted or null is not stated, so it must not wipe what lanlist
    already has (perhaps set by a moderator). An empty tickets array counts as omitted too: the PHP
    library publishes one when no tickets were added. A property the feed states but lanlist cannot
    represent (e.g. camping-only sleeping) is not omitted, and is stored as unknown.
    """
    omitted = set()
    for column, sources in EVENT_FEED_SOURCES.items():
        values = [event.get(key) for key in sources]
        if all(value is None or value == [] for value in values):
            omitted.add(column)
    return omitted


def feed_event_status(event: dict[str, Any]) -> str | None:
    status = event.get("eventStatus")
    return status if status in EVENT_STATUSES else None


def write_event_status(cursor, conn, event_id: int, organizer_id: int, title: str, event: dict[str, Any]) -> None:
    """Stores the feed's eventStatus; an omitted or null one keeps the current value (not stated)."""
    if event.get("eventStatus") is None:
        return
    status = feed_event_status(event)
    before = fetch_row(cursor, "events", event_id, ["eventStatus"]) or {}
    if not log_field_changes(
        cursor, conn, organizer_id, f"event {title!r} (#{event_id})", before, {"eventStatus": status}, ["eventStatus"]
    ):
        return
    cursor.execute("UPDATE events SET eventStatus = %s WHERE id = %s LIMIT 1", (status, int(event_id)))
    conn.commit()


def take_over_peer_event(cursor, conn, organizer_id: int, publisher_id: str, source: dict[str, Any] | None) -> int | None:
    """An event lanlist first got from a peer aggregator, now in the organizer's own feed: the feed takes it
    over (the organizer's own feed beats any copy). Returns its id, or None when there is none."""
    if source is None:
        return None
    found = find_by_source(cursor, "events", source)
    if found is None or found[1] != "peer":
        return None
    event_id = int(found[0])
    cursor.execute(
        "UPDATE events SET organizer = %s, lppsSiteUniqueId = %s WHERE id = %s LIMIT 1",
        (int(organizer_id), publisher_id, event_id),
    )
    conn.commit()
    emit_lpps_log(
        cursor, conn, "INFO", organizer_id,
        f"LPPS sync: event #{event_id} from peer {source['sourcePublisherId']!r} taken over by the organizer's own feed",
        LOG_EVENT_TYPE_LPPS_CHANGE,
    )
    return event_id


def insert_event(cursor, conn, row: dict[str, Any], created_by: int) -> int:
    """Inserts the event unpublished; the caller asks the PHP side to publish it if the feed wants that."""
    cursor.execute(
        """INSERT INTO events (
               title, organizer, venue, dateStart, dateFinish, published, website, blurb,
               showers, sleeping, alcohol, smoking, ageRestrictions, numberOfSeats,
               networkMbps, internetMbps, priceOnDoor, priceInAdv, currency,
               ticketsNotReleasedUntil, lppsSiteUniqueId, createdDate, createdBy
           ) VALUES (
               %(title)s, %(organizer)s, %(venue)s, %(dateStart)s, %(dateFinish)s, %(published)s,
               %(website)s, %(blurb)s, %(showers)s, %(sleeping)s, %(alcohol)s, %(smoking)s,
               %(ageRestrictions)s, %(numberOfSeats)s, %(networkMbps)s, %(internetMbps)s,
               %(priceOnDoor)s, %(priceInAdv)s, %(currency)s, %(ticketsNotReleasedUntil)s,
               %(lppsSiteUniqueId)s, NOW(), %(createdBy)s
           )""",
        {**row, "published": 0, "createdBy": created_by},
    )
    conn.commit()
    event_id = int(cursor.lastrowid)
    log_field_changes(
        cursor,
        conn,
        int(row["organizer"]),
        f"new event {row['title']!r} (#{event_id})",
        None,
        row,
        EVENT_SYNC_FIELDS,
    )
    return event_id


def update_event(
    cursor,
    conn,
    event_id: int,
    row: dict[str, Any],
    keep: set[str] | frozenset[str] = frozenset(),
) -> dict[str, Any] | None:
    """Updates the event only if a field changed, logging each change.

    Fields in keep (see feed_omitted_fields()) keep their current value.
    Returns the change for notifications ({eventId, before, after}), or None when nothing changed.
    """
    before = fetch_row(cursor, "events", event_id, EVENT_SYNC_FIELDS)
    if before is not None and keep:
        row = {**row, **{field: before.get(field) for field in keep if field in before}}
    changed = log_field_changes(
        cursor,
        conn,
        int(row["organizer"]),
        f"event {row['title']!r} (#{event_id})",
        before or {},
        row,
        EVENT_SYNC_FIELDS,
    )
    if not changed:
        return None
    cursor.execute(
        """UPDATE events SET
               title = %(title)s,
               venue = %(venue)s,
               dateStart = %(dateStart)s,
               dateFinish = %(dateFinish)s,
               website = %(website)s,
               blurb = %(blurb)s,
               showers = %(showers)s,
               sleeping = %(sleeping)s,
               alcohol = %(alcohol)s,
               smoking = %(smoking)s,
               ageRestrictions = %(ageRestrictions)s,
               numberOfSeats = %(numberOfSeats)s,
               networkMbps = %(networkMbps)s,
               internetMbps = %(internetMbps)s,
               priceOnDoor = %(priceOnDoor)s,
               priceInAdv = %(priceInAdv)s,
               currency = %(currency)s,
               ticketsNotReleasedUntil = %(ticketsNotReleasedUntil)s
           WHERE id = %(event_id)s AND organizer = %(organizer)s
           LIMIT 1""",
        {**row, "event_id": event_id},
    )
    conn.commit()
    return {
        "eventId": event_id,
        "before": {f: _log_value((before or {}).get(f)) for f in EVENT_SYNC_FIELDS},
        "after": {f: _log_value(row.get(f)) for f in EVENT_SYNC_FIELDS},
    }


def sync_organisation_profile(
    cursor, conn, organizer_id: int, organisation: dict[str, Any]
) -> dict[str, Any] | None:
    """Apply v2 organisation fields to the lanlist organizer row.

    A field the feed leaves out (or empties) keeps its current value: feeds often omit the
    description or social links, and that shouldn't wipe what is already on lanlist.
    """
    website = sanitize_http_url(organisation.get("websiteUrl"), 256)
    steam = sanitize_http_url(organisation.get("steamGroupUrl"), 256)
    discord = sanitize_http_url(organisation.get("discordInviteUrl"), 256)
    blurb = sanitize_plain_text(organisation.get("description"), 1024)

    fields = ["websiteUrl", "steamGroupUrl", "discordInviteUrl", "blurb"]
    before = fetch_row(cursor, "organizers", organizer_id, fields) or {}
    feed = {"websiteUrl": website, "steamGroupUrl": steam, "discordInviteUrl": discord, "blurb": blurb}
    after = {f: feed[f] if feed[f] is not None else before.get(f) for f in fields}
    if not log_field_changes(cursor, conn, organizer_id, "organizer", before, after, fields):
        return None

    cursor.execute(
        """UPDATE organizers SET
               websiteUrl = COALESCE(%s, websiteUrl),
               steamGroupUrl = COALESCE(%s, steamGroupUrl),
               discordInviteUrl = COALESCE(%s, discordInviteUrl),
               blurb = COALESCE(%s, blurb)
           WHERE id = %s
           LIMIT 1""",
        (website, steam, discord, blurb, organizer_id),
    )
    conn.commit()
    return {
        "organizerId": organizer_id,
        "before": {f: _log_value(before.get(f)) for f in fields},
        "after": {f: _log_value(after.get(f)) for f in fields},
    }


def import_organisation_feed(
    cursor,
    conn,
    *,
    organizer_id: int,
    organizer_title: str,
    organizer_published: int,
    organisation: dict[str, Any],
    created_by: int,
    doc_publisher_id: str | None = None,
    feed_url: str = "",
    doc_terms_url: str | None = None,
) -> tuple[dict[str, int], str | None]:
    """doc_publisher_id: the feed's LPPS publisher id (lpps_provenance.document_publisher()); with it, the
    organizer, new venues and events record where they came from (source* columns)."""
    stats = {
        "events_inserted": 0,
        "events_updated": 0,
        "events_unchanged": 0,
        "events_skipped": 0,
        "venues_created": 0,
    }
    # What changed, for scripts/send-lpps-notifications.php (see lpps_notifications.php for the shape).
    notifications: dict[str, list[Any]] = {
        "organizers": [], "eventsCreated": [], "eventsUpdated": [], "publishRequests": [],
    }
    stats["notifications"] = notifications  # type: ignore[assignment]

    err = assert_lpps_v2_typed(organisation, "Organisation")
    if err:
        return stats, err
    if is_own_record(organisation):
        return stats, "the feed's organisation is lanlist's own record (provenance names lanlist.info): not imported back"

    def source_of(obj: dict[str, Any]) -> dict[str, Any] | None:
        if not doc_publisher_id:
            return None
        return record_source(
            obj, source_type="organizer_feed", doc_publisher_id=doc_publisher_id,
            feed_url=feed_url, doc_terms_url=doc_terms_url,
        )

    org_source = source_of(organisation)
    if org_source is not None:
        write_source(cursor, conn, "organizers", organizer_id, org_source)

    organizer_change = sync_organisation_profile(cursor, conn, organizer_id, organisation)
    if organizer_change is not None:
        notifications["organizers"].append(organizer_change)

    org_name = sanitize_plain_text(organisation.get("name"), 128)
    name_warn = ""
    if org_name and normalize_name_key(org_name) != normalize_name_key(organizer_title):
        name_warn = (
            f"; feed organisation name {org_name!r} differs from lanlist {organizer_title!r}"
        )

    venues = organisation.get("venues")
    if venues is None:
        return stats, None
    if not isinstance(venues, list):
        return stats, "organisation.venues must be an array"

    for venue in venues:
        if not isinstance(venue, dict):
            record_event_skip(
                cursor, conn, organizer_id, stats, "venue entry is not an object"
            )
            continue

        venue_id, venue_err = resolve_or_create_venue(
            cursor, conn, organizer_id, venue, stats, source_of(venue)
        )
        if venue_id is None:
            venue_reason = venue_err or "venue could not be resolved"
            ev_list = venue.get("events")
            if isinstance(ev_list, list):
                for event in ev_list:
                    record_event_skip(
                        cursor,
                        conn,
                        organizer_id,
                        stats,
                        f"venue skipped: {venue_reason}",
                        event,
                    )
            else:
                write_lpps_skip_log(
                    cursor,
                    conn,
                    organizer_id,
                    f"venue skipped: {venue_reason}",
                    event_label=venue_feed_label(venue),
                )
            continue

        events = venue.get("events")
        if events is None:
            continue
        if not isinstance(events, list):
            write_lpps_skip_log(
                cursor,
                conn,
                organizer_id,
                "venue.events must be an array",
                event_label=venue_feed_label(venue),
            )
            continue

        for event in events:
            if not isinstance(event, dict):
                record_event_skip(
                    cursor, conn, organizer_id, stats, "event entry is not an object"
                )
                continue

            if is_own_record(event):
                record_event_skip(
                    cursor, conn, organizer_id, stats,
                    "event is lanlist's own record (provenance names lanlist.info): not imported back", event,
                )
                continue

            row, parse_err = parse_event_record(
                event, venue_id, organizer_id, organizer_published
            )
            if row is None:
                record_event_skip(
                    cursor,
                    conn,
                    organizer_id,
                    stats,
                    parse_err or "event validation failed",
                    event,
                )
                continue

            publisher_id = row["lppsSiteUniqueId"]
            event_source = source_of(event)
            existing_id = fetch_existing_lpps_event(cursor, organizer_id, publisher_id)
            try:
                if existing_id is None:
                    existing_id = take_over_peer_event(cursor, conn, organizer_id, publisher_id, event_source)
                if existing_id is None:
                    new_id = insert_event(cursor, conn, row, created_by)
                    if event_source is not None:
                        write_source(cursor, conn, "events", new_id, event_source)
                    write_event_status(cursor, conn, new_id, organizer_id, row["title"], event)
                    notifications["eventsCreated"].append(
                        {"eventId": new_id, "publish": bool(row["published"])}
                    )
                    stats["events_inserted"] += 1
                else:
                    event_change = update_event(
                        cursor, conn, existing_id, row, feed_omitted_fields(event)
                    )
                    if event_source is not None:
                        write_source(cursor, conn, "events", existing_id, event_source)
                    write_event_status(cursor, conn, existing_id, organizer_id, row["title"], event)
                    if event_change is not None:
                        notifications["eventsUpdated"].append(event_change)
                        stats["events_updated"] += 1
                    else:
                        stats["events_unchanged"] += 1
                    # Updates never publish (a moderator may have unpublished it on purpose); a feed
                    # that marks the event cancelled unpublishes it.
                    if event_is_cancelled(event):
                        current = fetch_row(cursor, "events", existing_id, ["published"]) or {}
                        if int(current.get("published") or 0) == 1:
                            notifications["publishRequests"].append(
                                {"eventId": existing_id, "publish": False}
                            )
            except Exception as ex:
                record_event_skip(
                    cursor,
                    conn,
                    organizer_id,
                    stats,
                    f"database error: {ex}",
                    event,
                )

    stats["summary_suffix"] = (
        f"imported inserted={stats['events_inserted']} updated={stats['events_updated']} "
        f"unchanged={stats['events_unchanged']} "
        f"skipped={stats['events_skipped']} venues_created={stats['venues_created']}"
        f"{name_warn}"
    )
    return stats, None


def send_lpps_notifications(notifications: dict[str, Any] | None, editor_name: str | None = None) -> str:
    """Emails the organizer's users about what the sync changed, through the web app's own senders
    (scripts/send-lpps-notifications.php). Returns a short result for the crawl log."""
    if not notifications or not any(notifications.get(k) for k in ("organizers", "eventsCreated", "eventsUpdated", "publishRequests")):
        return "notifications: none"
    php = os.environ.get("LANLIST_PHP_BINARY") or shutil.which("php") or "php"
    script = Path(__file__).resolve().parent / "send-lpps-notifications.php"
    try:
        result = subprocess.run(
            [php, str(script)],
            input=json.dumps({**notifications, **({"editorName": editor_name} if editor_name else {})}),
            capture_output=True,
            text=True,
            timeout=300,
        )
    except Exception as ex:
        return f"notifications failed: {ex}"
    if result.returncode != 0:
        detail = (result.stderr or result.stdout).strip().splitlines()
        return "notifications failed: " + (detail[-1] if detail else f"exit {result.returncode}")
    lines = result.stdout.strip().splitlines()
    return "notifications: " + (lines[-1].removeprefix("OK lpps-notifications ") if lines else "sent")
