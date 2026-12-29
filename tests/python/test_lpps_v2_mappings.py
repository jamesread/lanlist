"""scripts/lpps_v2.py: LPPS v2 policy bitsets map to lanlist options without claiming anything the feed did not say."""

import sys
import unittest
from pathlib import Path

sys.path.insert(0, str(Path(__file__).resolve().parents[2] / "scripts"))

from lpps_v2 import (  # noqa: E402
    map_age_policy_bitset,
    map_alcohol_bitset,
    map_sleeping_bitset,
    map_smoking_bitset,
)


class MappingCase(unittest.TestCase):
    def check(self, fn, cases):
        for value, expected in cases.items():
            with self.subTest(value=value):
                self.assertEqual(fn(value), expected)


class SleepingTest(MappingCase):
    def test_mapping(self):
        self.check(map_sleeping_bitset, {
            None: None,
            0: 0,        # not arranged
            1: 1,        # not overnight
            2: 2,        # private rooms
            4: 3,        # shared room -> indoors
            8: None,     # camping only: no lanlist option without indoor sleeping
            6: 3,        # private + shared -> indoors
            10: 2,       # private + camping -> private rooms
            12: 4,       # shared + camping -> indoors and camping
            14: 5,       # all three
            5: None,     # not overnight + shared contradicts itself
            16: None,    # out of range
        })


class AlcoholTest(MappingCase):
    def test_mapping(self):
        self.check(map_alcohol_bitset, {
            None: None,
            0: None,     # no policy set
            1: 0,        # not allowed
            2: 1,        # BYOB
            4: 2,        # sold on premises -> bar
            6: 3,        # BYOB + bar
            8: None,     # designated area only, on its own
            10: 1,       # BYOB in a designated area
            12: 2,       # bar in a designated area
            3: None,     # not allowed + BYOB contradicts itself
        })


class SmokingTest(MappingCase):
    def test_mapping(self):
        self.check(map_smoking_bitset, {
            None: None,
            0: None,     # no policy set
            1: 0,        # not allowed -> outside venue
            2: 0,        # outdoor area -> outside venue
            4: 1,        # indoor area
            6: 1,        # indoor and outdoor areas
            8: None,     # vaping only
            10: 0,       # vaping in an outdoor area
            5: None,     # not allowed + indoor area contradicts itself
        })


class AgeTest(MappingCase):
    def test_mapping(self):
        self.check(map_age_policy_bitset, {
            None: None,
            0: None,
            1: "Under 18s must be accompanied",
            2: None,     # minimum age 12: no lanlist option
            4: None,     # minimum age 16: no lanlist option
            5: "Under 18s must be accompanied",
            8: "Over 18s Only",
            9: "Over 18s Only",
        })


if __name__ == "__main__":
    unittest.main()
