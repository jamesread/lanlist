"""
LPPS v2.2 provenance for lanlist's importers (docs/lpps-syndication.md): who a document and each record
in it came from, and the loop rule that keeps lanlist from importing its own records back.
"""

from __future__ import annotations

import json
import re
from typing import Any
from urllib.parse import urlparse

from lpps_v2 import sanitize_publisher_unique_id

# lanlist's own LPPS publisher id: the origin of records entered on lanlist (src/Lpps/Export.php).
LANLIST_PUBLISHER_ID = "lanlist.info"

PUBLISHER_ID_RE = re.compile(r"^[A-Za-z0-9][A-Za-z0-9._:-]{0,63}$")

# The source columns on organizers, venues and events (database/mysql/35.lpps_provenance.sql).
SOURCE_COLUMNS = ["sourceType", "sourcePublisherId", "sourceUniqueId", "sourceUrl", "sourceTermsUrl", "sourceVia"]


def sanitize_publisher_id(value: Any) -> str | None:
    if not isinstance(value, str):
        return None
    text = value.strip().lower()
    return text if PUBLISHER_ID_RE.fullmatch(text) else None


def host_publisher_id(url: str | None) -> str | None:
    """A document without a "publisher" is identified by the host name it was fetched from."""
    if not url:
        return None
    host = (urlparse(str(url).strip()).hostname or "").lower()
    return sanitize_publisher_id(host)


def _http_url(value: Any) -> str | None:
    if not isinstance(value, str):
        return None
    text = value.strip()
    if len(text) > 1024 or not re.match(r"^https?://", text, re.I) or re.search(r"[\s\"'<>`]", text):
        return None
    return text


def document_publisher(data: dict[str, Any], fetched_url: str) -> tuple[str | None, str | None]:
    """(publisher id, terms URL) for a document: its "publisher" object, else the fetched URL's host."""
    publisher = data.get("publisher")
    if isinstance(publisher, dict):
        pid = sanitize_publisher_id(publisher.get("id"))
        if pid:
            return pid, _http_url(publisher.get("termsUrl"))
    return host_publisher_id(fetched_url), None


def _provenance(obj: dict[str, Any]) -> dict[str, Any] | None:
    prov = obj.get("provenance")
    return prov if isinstance(prov, dict) else None


def is_own_record(obj: dict[str, Any], own_id: str = LANLIST_PUBLISHER_ID) -> bool:
    """The loop rule: a record whose origin is lanlist, or that already passed through lanlist."""
    prov = _provenance(obj)
    if prov is None:
        return False
    if sanitize_publisher_id(prov.get("originPublisherId")) == own_id:
        return True
    via = prov.get("via")
    return isinstance(via, list) and any(sanitize_publisher_id(v) == own_id for v in via)


def record_source(
    obj: dict[str, Any],
    *,
    source_type: str,
    doc_publisher_id: str,
    feed_url: str,
    doc_terms_url: str | None,
) -> dict[str, Any] | None:
    """The source column values for a record, or None when it has no usable identity.

    With "provenance", the record keeps its origin, and the document's publisher (who handed it to
    lanlist) is added to the end of "via" when it isn't the origin and isn't listed yet. Without it, the
    document's publisher is the origin and the record's publisherUniqueId its id there.
    """
    prov = _provenance(obj)
    if prov is not None:
        origin = sanitize_publisher_id(prov.get("originPublisherId"))
        origin_uid = sanitize_publisher_unique_id(prov.get("originUniqueId"))
        if origin and origin_uid:
            via: list[str] = []
            for v in prov.get("via") if isinstance(prov.get("via"), list) else []:
                pid = sanitize_publisher_id(v)
                if pid and pid != origin and pid not in via:
                    via.append(pid)
            if doc_publisher_id != origin and doc_publisher_id not in via:
                via.append(doc_publisher_id)
            return {
                "sourceType": source_type,
                "sourcePublisherId": origin,
                "sourceUniqueId": origin_uid,
                "sourceUrl": _http_url(prov.get("originUrl")),
                "sourceTermsUrl": _http_url(prov.get("originTermsUrl")),
                "sourceVia": json.dumps(via),
            }

    uid = sanitize_publisher_unique_id(obj.get("publisherUniqueId"))
    if uid is None:
        return None
    return {
        "sourceType": source_type,
        "sourcePublisherId": doc_publisher_id,
        "sourceUniqueId": uid,
        "sourceUrl": _http_url(feed_url),
        "sourceTermsUrl": doc_terms_url,
        "sourceVia": json.dumps([]),
    }


def document_organisations(data: dict[str, Any]) -> list[Any]:
    """The organisations in a v2 document, whether it uses "organisation" or "organisations"."""
    if isinstance(data.get("organisations"), list):
        return list(data["organisations"])
    if isinstance(data.get("organisation"), dict):
        return [data["organisation"]]
    return []


def find_by_source(cursor, table: str, source: dict[str, Any], extra_columns: str = "") -> tuple | None:
    """The row of table (organizers, venues or events) with this origin identity: (id, sourceType[, extra...])."""
    assert table in ("organizers", "venues", "events")
    columns = "id, sourceType" + (", " + extra_columns if extra_columns else "")
    cursor.execute(
        f"SELECT {columns} FROM {table} WHERE sourcePublisherId = %s AND sourceUniqueId = %s ORDER BY id LIMIT 1",
        (source["sourcePublisherId"], source["sourceUniqueId"]),
    )
    return cursor.fetchone()


def write_source(cursor, conn, table: str, row_id: int, source: dict[str, Any]) -> None:
    assert table in ("organizers", "venues", "events")
    cursor.execute(
        f"""UPDATE {table} SET sourceType = %s, sourcePublisherId = %s, sourceUniqueId = %s,
               sourceUrl = %s, sourceTermsUrl = %s, sourceVia = %s
           WHERE id = %s LIMIT 1""",
        tuple(source[c] for c in SOURCE_COLUMNS) + (int(row_id),),
    )
    conn.commit()
