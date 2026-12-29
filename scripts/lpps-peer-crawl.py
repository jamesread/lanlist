#!/usr/bin/env python3
"""
Crawl the LPPS v2.2 feeds of peer aggregators (syndication_peers, enabled = 1) and import their
organizers, venues and events, keeping where each came from. See docs/lpps-syndication.md.

Each peer's API key is read from LANLIST_PEER_KEY_<PUBLISHER ID> (e.g. LANLIST_PEER_KEY_LAN_PARTY for
lan.party) in the environment or /etc/lanlist/config.env, and sent as X-API-Key. It is never logged.

Requires MYSQL_USER / MYSQL_PASS; optional MYSQL_HOST (default localhost), MYSQL_DATABASE (default lanlist).

Example:
  ./lpps-peer-crawl.py
  ./lpps-peer-crawl.py --peer lan.party
  ./lpps-peer-crawl.py --skip-db-logs
"""

from __future__ import annotations

import argparse
import importlib.util
import os
import sys
from pathlib import Path

SCRIPT_DIR = Path(__file__).resolve().parent
sys.path.insert(0, str(SCRIPT_DIR))

_spec = importlib.util.spec_from_file_location("lpps_crawl", SCRIPT_DIR / "lpps-crawl.py")
lpps_crawl = importlib.util.module_from_spec(_spec)
_spec.loader.exec_module(lpps_crawl)  # config.env loading and the DB connection


def record_peer_result(cursor, conn, peer_row_id: int, success: bool, result: str) -> None:
    cursor.execute(
        "UPDATE syndication_peers SET lastCrawl = NOW(), crawlSuccess = %s, crawlResult = %s WHERE id = %s LIMIT 1",
        (1 if success else 0, lpps_crawl.truncate_result(result), int(peer_row_id)),
    )
    conn.commit()


def crawl_peer(cursor, conn, peer: tuple, created_by: int, skip_db_logs: bool) -> bool:
    from lpps_fetch import fetch_lpps_json
    from lpps_import import send_lpps_notifications
    from lpps_peer_import import emit_peer_log, import_peer_document, peer_api_key_env_name
    from lpps_v2 import validate_lpps_v2_document

    row_id, publisher_id, name, feed_url, terms_url = peer
    label = f"LPPS peer {publisher_id!r} feed={feed_url}"

    def fail(detail: str) -> bool:
        record_peer_result(cursor, conn, row_id, False, detail)
        emit_peer_log(cursor, conn, "WARN", f"{label}: failed: {detail}", skip_db_logs)
        return False

    key_name = peer_api_key_env_name(publisher_id)
    key = os.environ.get(key_name, "").strip()
    if not key:
        return fail(f"no API key: set {key_name} in /etc/lanlist/config.env")

    print(f"Crawling peer {publisher_id} {feed_url}")
    ok, data, detail = fetch_lpps_json(feed_url, headers={"X-API-Key": key})
    if not ok:
        return fail(detail)

    ok, detail = validate_lpps_v2_document(data)
    if not ok:
        return fail(detail)

    try:
        stats, err = import_peer_document(
            cursor, conn,
            peer_id=publisher_id, peer_name=name, feed_url=feed_url, peer_terms_url=terms_url,
            data=data, created_by=created_by,
        )
    except Exception as ex:
        return fail(f"exception: {ex}")
    if err:
        return fail(err)

    notify = send_lpps_notifications(stats.get("notifications"), editor_name=f"the {name} sync")
    summary = f"ok ({stats['summary_suffix']}; {notify})"
    record_peer_result(cursor, conn, row_id, True, summary)
    emit_peer_log(cursor, conn, "INFO", f"{label}: {summary}", skip_db_logs)
    print(f"\t{summary}")
    return True


def main() -> int:
    parser = argparse.ArgumentParser(description="Crawl peer aggregators' LPPS feeds.")
    parser.add_argument("--peer", help="Crawl one peer only, by publisher id (e.g. lan.party), even if disabled.")
    parser.add_argument("--skip-db-logs", action="store_true", help="Print log lines instead of writing them to the logs table (still imports).")
    args = parser.parse_args()

    lpps_crawl.load_lanlist_config_env()

    from lpps_import import configure_lpps_logging, resolve_import_user_id

    configure_lpps_logging(skip_db_logs=args.skip_db_logs)

    try:
        conn = lpps_crawl.mysql_connect()
    except RuntimeError as exc:
        print(f"ERROR: {exc}", file=sys.stderr)
        return 1

    cursor = conn.cursor()
    try:
        created_by = resolve_import_user_id(cursor)
        sql = "SELECT id, publisherId, name, feedUrl, termsUrl FROM syndication_peers"
        params: list = []
        if args.peer:
            sql += " WHERE publisherId = %s"
            params.append(args.peer.strip().lower())
        else:
            sql += " WHERE enabled = 1"
        cursor.execute(sql + " ORDER BY id", params)
        peers = cursor.fetchall()

        ok = sum(1 for peer in peers if crawl_peer(cursor, conn, peer, created_by, args.skip_db_logs))
        print(f"SUMMARY peers={len(peers)} ok={ok} failed={len(peers) - ok}")
        return 0
    finally:
        cursor.close()
        conn.close()


if __name__ == "__main__":
    sys.exit(main())
