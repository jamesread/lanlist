"""scripts/lpps_import.py: an event update keeps lanlist's values for properties the feed leaves out or nulls."""

import sys
import unittest
from pathlib import Path

sys.path.insert(0, str(Path(__file__).resolve().parents[2] / "scripts"))

import lpps_import  # noqa: E402
from lpps_import import EVENT_SYNC_FIELDS, feed_omitted_fields, update_event  # noqa: E402


class FakeCursor:
    """Answers the SELECT in update_event with one stored row and records the UPDATE parameters."""

    def __init__(self, stored):
        self.stored = stored
        self.updates = []
        self._result = None

    def execute(self, sql, params=None):
        sql = " ".join(sql.split())
        if sql.startswith("SELECT"):
            self._result = tuple(self.stored.get(f) for f in EVENT_SYNC_FIELDS)
        elif sql.startswith("UPDATE events"):
            self.updates.append(params)

    def fetchone(self):
        return self._result


class FakeConn:
    def commit(self):
        pass


STORED = {
    "title": "LAN 1", "venue": 5, "dateStart": "2027-01-01 10:00:00", "dateFinish": "2027-01-02 10:00:00",
    "website": "https://example.org/lan-1", "blurb": "Set by a moderator", "showers": 1, "sleeping": 3,
    "alcohol": 1, "smoking": 0, "ageRestrictions": "Over 18s Only", "numberOfSeats": 40,
    "networkMbps": 1000, "internetMbps": 500, "priceOnDoor": 20.0, "priceInAdv": 15.0, "currency": "GBP",
    "ticketsNotReleasedUntil": None,
}


def feed_row(**overrides):
    """A parsed row as parse_event_record() makes it from a feed that states only the required fields."""
    row = {f: None for f in EVENT_SYNC_FIELDS}
    row.update({"title": "LAN 1", "venue": 5, "dateStart": "2027-01-01 10:00:00",
                "dateFinish": "2027-01-02 10:00:00", "organizer": 9, "lppsSiteUniqueId": "lan-1"})
    row.update(overrides)
    return row


class FeedOmittedFieldsTest(unittest.TestCase):
    def test_absent_null_and_empty_tickets_are_omitted(self):
        omitted = feed_omitted_fields({"hasShowers": None, "tickets": []})
        self.assertEqual(omitted, set(lpps_import.EVENT_FEED_SOURCES))

    def test_stated_values_are_not_omitted(self):
        omitted = feed_omitted_fields({
            "hasShowers": False, "sleeping": 8, "tickets": [{"name": "x", "availability": "y"}],
        })
        for field in ("showers", "sleeping", "priceOnDoor", "priceInAdv", "currency", "ticketsNotReleasedUntil"):
            self.assertNotIn(field, omitted)
        self.assertIn("blurb", omitted)


class UpdateEventTest(unittest.TestCase):
    def setUp(self):
        lpps_import.configure_lpps_logging(skip_db_logs=True)
        self.addCleanup(lpps_import.configure_lpps_logging, skip_db_logs=False)

    def test_feed_with_only_required_fields_changes_nothing(self):
        cursor = FakeCursor(STORED)
        keep = feed_omitted_fields({"tickets": []})
        self.assertIsNone(update_event(cursor, FakeConn(), 1, feed_row(), keep))
        self.assertEqual(cursor.updates, [])

    def test_stated_value_still_updates_and_others_are_kept(self):
        cursor = FakeCursor(STORED)
        keep = feed_omitted_fields({"hasShowers": False, "sleeping": 8})
        # hasShowers false -> 0; camping-only sleeping is stated but has no lanlist option -> None.
        change = update_event(cursor, FakeConn(), 1, feed_row(showers=0, sleeping=None), keep)

        self.assertIsNotNone(change)
        written = cursor.updates[0]
        self.assertEqual(written["showers"], 0)
        self.assertIsNone(written["sleeping"])
        self.assertEqual(written["blurb"], "Set by a moderator")
        self.assertEqual(written["priceInAdv"], 15.0)
        self.assertEqual(written["numberOfSeats"], 40)


if __name__ == "__main__":
    unittest.main()
