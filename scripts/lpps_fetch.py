"""
Fetching LPPS JSON documents for the organizer and peer crawlers (lpps-crawl.py, lpps-peer-crawl.py),
through safe_fetch (no requests to the server itself or the LAN) with a size cap.
"""

from __future__ import annotations

import json
from typing import Any
from urllib.parse import urlparse

import requests

import safe_fetch

MAX_RESPONSE_BYTES = 8 * 1024 * 1024
REQUEST_TIMEOUT_SEC = 30
USER_AGENT = "Lanlist-LPPS-Crawl/2.2 (+https://lanlist.info)"


def fetch_lpps_json(
    url: str,
    headers: dict[str, str] | None = None,
    max_bytes: int = MAX_RESPONSE_BYTES,
) -> tuple[bool, Any, str]:
    """Returns (ok, data, detail). headers are added to the request, e.g. {"X-API-Key": key}."""
    parsed = urlparse(url)
    if parsed.scheme not in ("http", "https"):
        return False, None, f"unsupported URL scheme: {parsed.scheme or '(none)'}"

    try:
        res = safe_fetch.get(
            url,
            timeout=REQUEST_TIMEOUT_SEC,
            headers={"User-Agent": USER_AGENT, "Accept": "application/json", **(headers or {})},
            allow_redirects=True,
            stream=True,
        )
    except (requests.RequestException, OSError) as ex:
        return False, None, f"request error: {ex}"

    if res.status_code != 200:
        return False, None, f"HTTP {res.status_code}"

    chunks: list[bytes] = []
    total = 0
    for chunk in res.iter_content(chunk_size=65536):
        if not chunk:
            continue
        total += len(chunk)
        if total > max_bytes:
            return False, None, f"response exceeds {max_bytes} bytes"
        chunks.append(chunk)

    raw = b"".join(chunks)
    content_type = (res.headers.get("Content-Type") or "").split(";")[0].strip().lower()
    if content_type and content_type not in ("application/json", "text/json", "application/ld+json", "text/plain"):
        return False, None, f"unexpected Content-Type {content_type!r}"

    try:
        text = raw.decode(res.encoding or "utf-8", errors="replace")
    except LookupError:
        text = raw.decode("utf-8", errors="replace")

    try:
        data = json.loads(text)
    except json.JSONDecodeError as ex:
        return False, None, f"invalid JSON: {ex}"

    return True, data, "fetched JSON"
