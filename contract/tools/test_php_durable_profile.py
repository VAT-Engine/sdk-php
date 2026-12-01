"""Validate the PHP execution profile without a driver, datastore or network."""

import hashlib
import re
import unittest

from contract import CONTRACT, parse_json


class PhpDurableProfileChecks(unittest.TestCase):
    @classmethod
    def setUpClass(cls):
        neutral = CONTRACT / "durable" / "v1"
        cls.cases_bytes = (neutral / "cases.json").read_bytes()
        cls.schema_bytes = (neutral / "schema.json").read_bytes()
        cls.cases = parse_json(cls.cases_bytes)
        profile = CONTRACT / "durable" / "php" / "v1" / "execution-profiles.json"
        cls.document = parse_json(profile.read_bytes())

    def test_profile_binds_unchanged_neutral_inputs(self):
        self.assertEqual(self.document["profileVersion"], 1)
        self.assertEqual(self.document["upstreamSource"], "2e7765abd7c7acc9a70d558ba9fc7eeb2796d943")
        self.assertEqual(self.document["neutralCasesSha256"], hashlib.sha256(self.cases_bytes).hexdigest())
        self.assertEqual(self.document["neutralSchemaSha256"], hashlib.sha256(self.schema_bytes).hexdigest())

    def test_profiles_define_ordered_checkpoints_and_typed_observations(self):
        profiles = self.document["profiles"]
        identifiers = [profile["id"] for profile in profiles]
        self.assertEqual(len(identifiers), len(set(identifiers)))
        self.assertEqual({profile["milestone"] for profile in profiles}, {"PHP-09", "PHP-10", "PHP-11", "PHP-12"})
        for profile in profiles:
            with self.subTest(profile=profile["id"]):
                self.assertEqual(set(profile), {"id", "milestone", "scenarios", "schedule", "observe"})
                self.assertRegex(profile["id"], r"^[a-z0-9]+(?:-[a-z0-9]+)+$")
                self.assertIsInstance(profile["schedule"], list)
                self.assertTrue(profile["schedule"])
                for step in profile["schedule"]:
                    self.assertIsInstance(step, str)
                    self.assertTrue(step.strip())
                self.assertTrue(profile["observe"])
                for name, value in profile["observe"].items():
                    self.assertTrue(re.fullmatch(r"[a-z][A-Za-z0-9]+", name), name)
                    self.assertIn(type(value), {bool, int})
                    self.assertGreaterEqual(value, 0)

    def test_profiles_reference_every_neutral_scenario(self):
        linked = set()
        for profile in self.document["profiles"]:
            scenarios = profile["scenarios"]
            self.assertTrue(scenarios, profile["id"])
            self.assertEqual(len(scenarios), len(set(scenarios)), profile["id"])
            linked.update(scenarios)
        self.assertEqual(linked, {scenario["id"] for scenario in self.cases["scenarios"]})
