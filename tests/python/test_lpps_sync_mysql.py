"""LPPS provenance and peer sync against a real, throwaway MySQL/MariaDB with every migration applied.

Skipped unless LANLIST_TEST_MYSQL_HOST is set. It deletes every organizer, venue, event and log row, so
never point it at a database you care about. For example:

  podman run -d --rm --name lanlist-test -e MARIADB_ROOT_PASSWORD=t -e MARIADB_DATABASE=lanlist \\
      -p 127.0.0.1:33067:3306 docker.io/library/mariadb:11
  (cd database && DB_USER=root DB_PASS=t DB_HOST=127.0.0.1:33067 DB_NAME=lanlist sql-migrate up)
  LANLIST_TEST_MYSQL_HOST=127.0.0.1 LANLIST_TEST_MYSQL_PORT=33067 LANLIST_TEST_MYSQL_PASS=t \\
      python3 -I -m unittest discover -s tests/python -p 'test_lpps_sync_mysql.py'
"""

import json
import os
import sys
import unittest
from pathlib import Path

sys.path.insert(0, str(Path(__file__).resolve().parents[2] / "scripts"))

HOST = os.environ.get("LANLIST_TEST_MYSQL_HOST")


def future(days: int) -> str:
    from datetime import datetime, timedelta

    return (datetime.now() + timedelta(days=days)).strftime("%Y-%m-%dT10:00:00")


def event(uid, name, days=30, **extra):
    return {"apiType": "Event", "apiVersion": 2, "publisherUniqueId": uid, "name": name,
            "startDate": future(days), "endDate": future(days + 1), **extra}


def venue(uid, name, lat, lng, events, **extra):
    return {"apiType": "Venue", "apiVersion": 2, "publisherUniqueId": uid, "name": name,
            "gpsLatitude": lat, "gpsLongitude": lng, "countryCode": "GB", "events": events, **extra}


def org(uid, name, venues, **extra):
    return {"apiType": "Organisation", "apiVersion": 2, "publisherUniqueId": uid, "name": name, "venues": venues, **extra}


@unittest.skipUnless(HOST, "set LANLIST_TEST_MYSQL_HOST to a throwaway, migrated database")
class LppsSyncMysqlTest(unittest.TestCase):
    @classmethod
    def setUpClass(cls):
        import mysql.connector

        import lpps_import

        lpps_import.configure_lpps_logging(skip_db_logs=False)
        cls.conn = mysql.connector.connect(
            host=HOST, port=int(os.environ.get("LANLIST_TEST_MYSQL_PORT", "3306")),
            user=os.environ.get("LANLIST_TEST_MYSQL_USER", "root"),
            password=os.environ.get("LANLIST_TEST_MYSQL_PASS", ""),
            database=os.environ.get("LANLIST_TEST_MYSQL_DATABASE", "lanlist"),
        )

    @classmethod
    def tearDownClass(cls):
        cls.conn.close()

    def setUp(self):
        self.cur = self.conn.cursor()
        for table in ("events", "venues", "organizers", "organizer_lpps_venues", "logs"):
            self.cur.execute(f"DELETE FROM {table}")
        self.cur.execute("INSERT IGNORE INTO users (id, username) VALUES (1, 'importer')")
        self.conn.commit()

    def tearDown(self):
        self.cur.close()

    def q(self, sql, params=()):
        self.cur.execute(sql, params)
        return self.cur.fetchall()

    def feed_import(self, organizer_id, organisation, publisher=None, url="https://pixelpit.example.org/lpps.json"):
        from lpps_import import import_organisation_feed
        from lpps_provenance import document_publisher

        doc = {"organisation": organisation, **({"publisher": publisher} if publisher else {})}
        pid, terms = document_publisher(doc, url)
        return import_organisation_feed(
            self.cur, self.conn, organizer_id=organizer_id, organizer_title=organisation["name"],
            organizer_published=1, organisation=organisation, created_by=1,
            doc_publisher_id=pid, feed_url=url, doc_terms_url=terms,
        )

    def peer_import(self, organisations, publisher=None):
        from lpps_peer_import import import_peer_document

        doc = {"organisations": organisations}
        if publisher is not None:
            doc["publisher"] = publisher
        return import_peer_document(
            self.cur, self.conn, peer_id="lan.party", peer_name="LAN.party",
            feed_url="https://lan.party/api/lpps.php", peer_terms_url=None, data=doc, created_by=1,
        )

    def make_feed_organizer(self):
        self.cur.execute(
            "INSERT INTO organizers (id, title, published, created, lppsUrl) VALUES (5, 'Pixel Pit LAN', 1, NOW(), 'https://pixelpit.example.org/lpps.json')"
        )
        self.conn.commit()

    def test_organizer_feed_records_its_origin_and_skips_lanlist_records(self):
        self.make_feed_organizer()
        organisation = org("pixel-pit", "Pixel Pit LAN", [venue("beeston", "Beeston Hall", 52.9, -1.2, [
            event("pp-43", "PP 43", eventStatus="https://schema.org/EventPostponed"),
            event("came-back", "Our own", provenance={"originPublisherId": "lanlist.info", "originUniqueId": 1}),
        ])])

        stats, err = self.feed_import(5, organisation)

        self.assertIsNone(err)
        self.assertEqual(stats["events_inserted"], 1)
        self.assertEqual(stats["events_skipped"], 1)
        self.assertEqual(
            self.q("SELECT sourceType, sourcePublisherId, sourceUniqueId, sourceUrl, sourceVia, eventStatus, lppsSiteUniqueId FROM events"),
            [("organizer_feed", "pixelpit.example.org", "pp-43", "https://pixelpit.example.org/lpps.json", "[]",
              "https://schema.org/EventPostponed", "pp-43")],
        )
        self.assertEqual(self.q("SELECT sourceType, sourceUniqueId FROM organizers WHERE id = 5"), [("organizer_feed", "pixel-pit")])
        self.assertEqual(self.q("SELECT sourceType, sourcePublisherId FROM venues"), [("organizer_feed", "pixelpit.example.org")])

    def test_peer_import_creates_unpublished_organizers_and_keeps_provenance(self):
        organisations = [org("lp-org-9", "Rheinland LAN", [venue("lp-v-3", "Stadthalle", 50.9, 6.9, [
            event("lp-e-1", "Rheinland 1"),
            event("lp-e-2", "Rheinland 2", days=60, provenance={
                "originPublisherId": "rheinland.example.de", "originUniqueId": "rl-2",
                "originTermsUrl": "https://rheinland.example.de/terms", "via": [],
            }),
            event("lp-e-3", "Loop", provenance={"originPublisherId": "x.example", "originUniqueId": 3, "via": ["lanlist.info"]}),
        ])])]

        stats, err = self.peer_import(organisations, {"id": "lan.party", "termsUrl": "https://lan.party/terms"})

        self.assertIsNone(err)
        self.assertEqual((stats["organizers_created"], stats["events_inserted"], stats["loops_skipped"]), (1, 2, 1))
        self.assertEqual(self.q("SELECT title, published, sourceType, sourcePublisherId, sourceUniqueId FROM organizers"),
                         [("Rheinland LAN", 0, "peer", "lan.party", "lp-org-9")])
        rows = self.q("SELECT title, published, sourceType, sourcePublisherId, sourceUniqueId, sourceTermsUrl, sourceVia, lppsSiteUniqueId FROM events ORDER BY title")
        self.assertEqual(rows, [
            ("Rheinland 1", 0, "peer", "lan.party", "lp-e-1", "https://lan.party/terms", "[]", None),
            ("Rheinland 2", 0, "peer", "rheinland.example.de", "rl-2", "https://rheinland.example.de/terms", '["lan.party"]', None),
        ])
        self.assertEqual(stats["notifications"]["eventsCreated"][0]["publish"], False, "organizer not published yet")

        again, _ = self.peer_import(organisations, {"id": "lan.party", "termsUrl": "https://lan.party/terms"})
        self.assertEqual((again["organizers_created"], again["events_inserted"], again["events_unchanged"]), (0, 0, 2))
        self.assertEqual(self.q("SELECT COUNT(*) FROM events"), [(2,)])

    def test_peer_never_overrides_the_organizers_own_feed_or_manual_listings(self):
        self.make_feed_organizer()
        self.feed_import(5, org("pixel-pit", "Pixel Pit LAN", [venue("beeston", "Beeston Hall", 52.9, -1.2, [event("pp-43", "PP 43")])]))
        self.cur.execute("INSERT INTO organizers (id, title, published, created) VALUES (6, 'Manual Org', 1, NOW())")
        self.cur.execute("INSERT INTO venues (id, title, lat, lng, country) VALUES (60, 'Manual Hall', 51.5, -0.1, 'United Kingdom')")
        self.cur.execute(
            "INSERT INTO events (title, organizer, venue, dateStart, dateFinish, published, createdDate, createdBy) VALUES ('Manual LAN', 6, 60, %s, %s, 1, NOW(), 1)",
            (future(30).replace("T", " "), future(31).replace("T", " ")),
        )
        self.conn.commit()

        stats, err = self.peer_import([
            # The organizer with its own feed: left to that feed.
            org("lp-pp", "Pixel Pit LAN", [venue("lp-b", "Beeston Hall", 52.9, -1.2, [event("lp-pp-43", "PP 43 copy")])]),
            # Same origin identity as the feed's event, under another name: never updated.
            org("lp-other", "Other Name", [venue("lp-b2", "Beeston Hall", 52.9, -1.2, [
                event("x", "Renamed by peer", provenance={"originPublisherId": "pixelpit.example.org", "originUniqueId": "pp-43", "via": []}),
            ])]),
            # A manual listing on the same day at the same venue: not duplicated.
            org("lp-man", "Manual Org", [venue("lp-mh", "Manual Hall", 51.5, -0.1, [event("lp-m-1", "Manual LAN (peer)")])]),
        ])

        self.assertIsNone(err)
        self.assertEqual(stats["events_inserted"], 0)
        self.assertEqual(self.q("SELECT title FROM events ORDER BY title"), [("Manual LAN",), ("PP 43",)])

    def test_peer_reuses_nearby_venues_and_skips_or_holds_back_duplicates(self):
        self.cur.execute("INSERT INTO organizers (id, title, published, created) VALUES (7, 'Heimat LAN', 1, NOW())")
        self.cur.execute("INSERT INTO organizers (id, title, published, created) VALUES (8, 'Other Crew', 1, NOW())")
        self.cur.execute("INSERT INTO venues (id, title, lat, lng, country) VALUES (70, 'Heimatbund Halle', 50.0, 9.0, 'Germany')")
        self.cur.execute("INSERT INTO venues (id, title, lat, lng, country) VALUES (71, 'Far Hall', 50.08, 9.0, 'Germany')")
        for title, venue_id, days in (("Heimat 1", 70, 30), ("Heimat 2", 71, 60), ("Heimat 3", 70, 90)):
            self.cur.execute(
                "INSERT INTO events (title, organizer, venue, dateStart, dateFinish, published, createdDate, createdBy) VALUES (%s, 7, %s, %s, %s, 1, NOW(), 1)",
                (title, venue_id, future(days).replace("T", " "), future(days + 1).replace("T", " ")),
            )
        self.conn.commit()

        stats, err = self.peer_import([
            org("lp-h", "Heimat LAN", [venue("lp-addr", "Am Eichwald 7, 63500 Seligenstadt", 50.00002, 9.00001, [
                event("lp-h1", "Heimat 1 (peer)", days=31),   # a day later, same place: listed
                event("lp-h2", "Heimat 2 (peer)", days=60),   # same day, ~9 km from our venue: listed
                event("lp-h3", "Heimat 3 (peer)", days=95),   # 5 days off: imported, held back
                event("lp-h4", "Heimat 4", days=150),          # new: imported and published
            ])]),
            org("lp-o", "Other Crew", [venue("lp-o-v", "Hall by address", 50.001, 9.0, [
                event("lp-o1", "Heimat 1 under another name", days=30),  # another organizer, same place and day
            ])]),
        ])

        self.assertIsNone(err)
        self.assertEqual((stats["venues_created"], stats["events_skipped"], stats["events_inserted"],
                          stats["events_possible_duplicates"]), (0, 2, 3, 2))
        self.assertEqual(self.q("SELECT COUNT(*) FROM venues"), [(2,)])
        self.assertEqual(self.q("SELECT title, venue FROM events WHERE sourceType = 'peer' ORDER BY title"), [
            ("Heimat 1 under another name", 70), ("Heimat 3 (peer)", 70), ("Heimat 4", 70),
        ])
        publish = {c["eventId"]: c["publish"] for c in stats["notifications"]["eventsCreated"]}
        titles = dict(self.q("SELECT id, title FROM events"))
        self.assertEqual({titles[i]: p for i, p in publish.items()}, {
            "Heimat 1 under another name": False, "Heimat 3 (peer)": False, "Heimat 4": True,
        })
        self.assertEqual(len(self.q("SELECT id FROM logs WHERE content LIKE '%%possible duplicate%%'")), 2)

    def test_organizers_feed_takes_over_a_peer_copy(self):
        self.peer_import([org("lp-pp", "Pixel Pit LAN", [venue("lp-b", "Beeston Hall", 52.9, -1.2, [
            event("lp-pp-43", "PP 43 via peer", provenance={"originPublisherId": "pixelpit.example.org", "originUniqueId": "pp-43", "via": []}),
        ])])])
        peer_event = self.q("SELECT id FROM events")[0][0]
        self.make_feed_organizer()

        stats, err = self.feed_import(5, org("pixel-pit", "Pixel Pit LAN", [venue("beeston", "Beeston Hall", 52.9, -1.2, [event("pp-43", "PP 43")])]))

        self.assertIsNone(err)
        self.assertEqual(stats["events_inserted"], 0)
        self.assertEqual(self.q("SELECT id, title, organizer, sourceType, lppsSiteUniqueId FROM events"),
                         [(peer_event, "PP 43", 5, "organizer_feed", "pp-43")])

    def test_lanlist_documents_are_refused(self):
        _, err = self.peer_import([org("a", "A", [])], {"id": "lanlist.info"})
        self.assertIn("lanlist.info", err)
        self.assertEqual(self.q("SELECT COUNT(*) FROM organizers"), [(0,)])


if __name__ == "__main__":
    unittest.main()
