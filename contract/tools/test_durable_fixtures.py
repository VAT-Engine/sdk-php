"""Static validation of the shared JS-08 design corpus, without a queue or network."""

import hashlib
import json
import unittest

from jsonschema import Draft202012Validator

from contract import CONTRACT, parse_json, read_spec, reject_nonfinite, resolve, schema_validator, unique_json

GO_SPACE = "\t\n\v\f\r \u0085\u00a0\u1680" + "".join(map(chr, range(0x2000, 0x200B))) + "\u2028\u2029\u202f\u205f\u3000"

REQUIRED_ARGS = {
    "advance_clock": ("milliseconds",), "application_transaction": ("vector", "decision"),
    "begin_dispatch": ("job", "worker", "fault"), "capacity": ("jobs",), "claim": ("job", "worker"),
    "complete_held": ("job", "worker"), "enqueue": ("vector", "asJob"), "enqueue_race": ("vectors", "aliases"),
    "freeze": ("job",), "merchant_outbox": ("vector",), "network": ("available",), "operator_resume": ("job",),
    "profile_change": ("supplierEstablishment", "dispatch"), "record_fault": ("job", "fault"),
    "relay": ("vector", "asJob"), "restart": (), "restore": ("confirmedReconciliation",),
    "retention_scan": ("job",), "storage": ("available",), "upgrade": ("readerVersion", "newSerializer"),
    "worker_turn": ("job",), "compact_payload": ("job",),
    "reconcile_permit": ("job", "worker", "attempt"), "retry_permit": ("job", "worker", "attempt"),
    "send_permit": ("job", "worker", "attempt"),
}

EXTRA_ARGS = {
    "application_transaction": {"asJob"}, "enqueue": {"binding", "fault"}, "enqueue_race": {"firstCommits"},
    "relay": {"fault"}, "upgrade": {"fault"}, "worker_turn": {"fault"}, "begin_dispatch": {"attempt"},
    "reconcile_permit": {"fault"}, "send_permit": {"fault"},
}


class NumberToken(str):
    """A JSON numeric lexeme used only in the fixture digest check."""


def exact_json(value):
    return json.loads(value, object_pairs_hook=unique_json, parse_constant=reject_nonfinite,
                      parse_int=NumberToken, parse_float=NumberToken)


def canonical_json(value):
    if isinstance(value, NumberToken):
        return value
    if isinstance(value, dict):
        return "{" + ",".join(canonical_json(key) + ":" + canonical_json(child)
                              for key, child in sorted(value.items(), key=lambda item: item[0].encode())) + "}"
    if isinstance(value, list):
        return "[" + ",".join(map(canonical_json, value)) + "]"
    return json.dumps(value, ensure_ascii=False, allow_nan=False, separators=(",", ":"))


def fingerprint(domain, value):
    return hashlib.sha256((domain + "\0" + canonical_json(value)).encode("utf-8")).hexdigest()


def decode_reference(vector):
    kind = vector["kind"]
    if kind == "text":
        return vector["text"]
    if kind == "repeat":
        return vector.get("prefix", "") + vector["unit"] * vector["count"] + vector.get("suffix", "")
    if kind == "utf8_hex":
        return bytes.fromhex(vector["hex"]).decode("utf-8", errors="strict")
    if kind == "utf16_units":
        return bytes.fromhex("".join(vector["units"])).decode("utf-16-be", errors="strict")
    return None


def normalize_reference(text, required):
    normalized = text.strip(GO_SPACE) if text is not None else ""
    if "\0" in normalized or len(normalized.encode("utf-8")) > 160 or (required and not normalized):
        raise ValueError("invalid reference")
    return normalized or None


class DurableFixtureChecks(unittest.TestCase):
    @classmethod
    def setUpClass(cls):
        bundle = CONTRACT / "durable" / "v1"
        cls.corpus = parse_json((bundle / "cases.json").read_bytes())
        cls.schema = parse_json((bundle / "schema.json").read_bytes())
        cls.openapi, _ = read_spec((CONTRACT / "openapi.yaml").read_bytes())
        cls.supply = cls.openapi["paths"]["/v1/supplies"]["post"]
        cls.vectors = {entry["id"]: entry for entry in cls.corpus["vectors"]}

    def test_schema_and_pinned_identity(self):
        Draft202012Validator.check_schema(self.schema)
        Draft202012Validator(self.schema).validate(self.corpus)
        manifest = parse_json((CONTRACT / "manifest.json").read_bytes())
        self.assertEqual(self.corpus.get("openapiDocumentationSha256", self.corpus["contractSha256"]),
                         manifest["artifact"]["sha256"])
        self.assertEqual(self.corpus["operation"], "POST /v1/supplies")
        scopes = parse_json((CONTRACT / "policy.json").read_bytes())["operations"][self.corpus["operation"]]
        self.assertEqual(scopes["scopes"], ["full"])
        self.assertEqual(scopes["environments"], ["operational"])
        self.assertEqual(scopes["retryClass"], "supply_conditional")
        for group in ("vectors", "referenceCases", "scenarios"):
            ids = [entry["id"] for entry in self.corpus[group]]
            self.assertEqual(len(ids), len(set(ids)), group)

    def test_execution_defaults_are_consistent(self):
        limits = self.corpus["executionDefaults"]
        self.assertEqual((limits["jobAgeMs"], limits["postPermits"], limits["concurrency"]), (86_400_000, 10, 4))
        self.assertEqual((limits["retryFloorMs"], limits["backoffCapMs"]), (1_000, 300_000))
        self.assertEqual((limits["invocationMs"], limits["leaseMs"], limits["renewalMs"]), (30_000, 60_000, 15_000))
        self.assertEqual((limits["preflightStarts"], limits["preflightMs"], limits["permitReconcileMs"],
                          limits["leaseMarginMs"]), (20, 5_000, 5_000, 5_000))
        self.assertLess(limits["renewalMs"] + limits["invocationMs"] + limits["leaseMarginMs"], limits["leaseMs"])
        self.assertLess(limits["preflightMs"] + limits["permitReconcileMs"], limits["invocationMs"])
        self.assertGreaterEqual(limits["preflightStarts"], limits["postPermits"])
        self.assertFalse(limits["automaticAmbiguousReplay"])
        self.assertFalse(limits["automaticIdentityPurge"])

    def test_exact_wire_and_intent_vectors(self):
        components = self.openapi["components"]
        request = resolve(self.openapi, self.supply["requestBody"])["content"]["application/json"]["schema"]
        binding = self.corpus["bindings"]["merchant-a"]
        headers = {"accept": "application/json", "content-type": "application/json",
                   "x-vat-expected-context": binding["contextId"]}
        original = parse_json(self.vectors["sale"]["responses"]["accepted"]["bodyUtf8"])["id"]
        for vector in self.vectors.values():
            with self.subTest(vector=vector["id"]):
                body = exact_json(vector["normalizedBodyUtf8"])
                incoming = exact_json(vector["inputBodyUtf8"])
                for field in ("external_order_id", "external_line_id", "external_event_id"):
                    value = normalize_reference(incoming["event"].get(field), field != "external_event_id")
                    if value is None:
                        incoming["event"].pop(field, None)
                    else:
                        incoming["event"][field] = value
                self.assertEqual(canonical_json(incoming), vector["normalizedBodyUtf8"])
                self.assertEqual(fingerprint("vat-engine.durable.intent.v1", {
                    "operation": self.corpus["operation"], "binding": binding, "semanticHeaders": headers,
                    "dependency": vector["dependency"], "body": body,
                }), vector["intentSha256"])
                expected = parse_json(vector["normalizedBodyUtf8"])
                self.assertNotIn("original_supply_event_id", expected)
                if vector["dependency"]:
                    self.assertNotEqual(expected["event"]["event_type"], "sale")
                    expected["original_supply_event_id"] = original
                else:
                    self.assertEqual(expected["event"]["event_type"], "sale")
                schema_validator(components, request).validate(expected)
                if "frozen" not in vector:
                    continue
                frozen = vector["frozen"]
                payload = frozen["bodyUtf8"].encode("utf-8")
                self.assertEqual(parse_json(payload), expected)
                self.assertEqual(frozen["semanticHeaders"], headers)
                self.assertEqual(frozen["bodyLength"], len(payload))
                self.assertEqual(frozen["bodySha256"], hashlib.sha256(payload).hexdigest())
                self.assertEqual(fingerprint("vat-engine.durable.request.v1", {
                    key: value for key, value in frozen.items() if key not in {"requestSha256", "bodyUtf8"}
                }), frozen["requestSha256"])
                receipts = {}
                for outcome, status, result in (("accepted", 201, "imported"), ("duplicate", 200, "duplicate")):
                    response = vector["responses"][outcome]
                    receipt = parse_json(response["bodyUtf8"])
                    self.assertEqual(response["status"], status)
                    self.assertEqual(receipt.pop("result"), result)
                    self.assertEqual(receipt["source_profile_id"], expected["source_profile_id"])
                    self.assertEqual(receipt["event_version"], str(expected["event"]["event_version"]))
                    self.assertEqual(receipt["event_type"], expected["event"]["event_type"])
                    self.assertEqual(receipt["supply_date"], expected["event"]["supply_date"])
                    offer = resolve(self.openapi, self.supply["responses"][str(status)])["content"]["application/json"]
                    schema_validator(components, offer["schema"]).validate(dict(receipt, result=result))
                    receipts[outcome] = receipt
                self.assertEqual(receipts["accepted"], receipts["duplicate"])
        self.assertEqual(self.vectors["sale"]["intentSha256"], self.vectors["sale-padded"]["intentSha256"])
        self.assertEqual(self.vectors["refund"]["intentSha256"], self.vectors["refund-padded"]["intentSha256"])
        self.assertNotEqual(self.vectors["refund"]["intentSha256"], self.vectors["refund-other-sale"]["intentSha256"])
        self.assertEqual(len({self.vectors[name]["intentSha256"] for name in
                              ("sale", "same-revision-omitted", "same-revision-null", "same-revision-changed")}), 4)

    def test_correction_conflicts_share_one_series(self):
        names = ("refund", "refund-next", "refund-next-changed-type", "refund-next-changed-anchor",
                 "refund-next-changed-sale-revision")
        bodies = [parse_json(self.vectors[name]["normalizedBodyUtf8"]) for name in names]
        identity_fields = ("external_order_id", "external_line_id", "external_event_id")
        identities = {(body["source_profile_id"], *(body["event"][field] for field in identity_fields))
                      for body in bodies}
        self.assertEqual(len(identities), 1)
        self.assertEqual([body["event"]["event_version"] for body in bodies], [1, 2, 2, 2, 2])
        self.assertEqual([body["event"]["event_type"] for body in bodies],
                         ["refund", "refund", "credit_note", "refund", "refund"])
        self.assertEqual([self.vectors[name]["dependency"]["saleJobId"] for name in names],
                         ["sale-job", "sale-job", "sale-job", "other-sale-job", "newer-sale-job"])

    def test_reference_examples(self):
        for vector in self.corpus["referenceCases"]:
            for field in vector["fields"]:
                with self.subTest(vector=vector["id"], field=field):
                    sale_event = vector.get("eventType") == "sale" and field == "external_event_id"
                    expect = vector["expect"]
                    try:
                        value = normalize_reference(decode_reference(vector["input"]), not sale_event)
                        if sale_event and value is not None:
                            raise ValueError("sale event ID")
                    except ValueError:
                        self.assertEqual(expect["outcome"], "invalid")
                    else:
                        if value is None:
                            self.assertEqual(expect["outcome"], "absent")
                        else:
                            self.assertEqual(expect, {"outcome": "value", "normalized": value,
                                                      "utf8Bytes": len(value.encode())})

    def test_scenario_references_and_counters(self):
        for scenario in self.corpus["scenarios"]:
            with self.subTest(scenario=scenario["id"]):
                jobs = set()
                attempts = {}
                counts = {}
                for step in scenario["steps"]:
                    args = step["args"]
                    action = step["action"]
                    expect = step["expect"]
                    required = set(REQUIRED_ARGS[action])
                    self.assertTrue(required <= args.keys() <= required | EXTRA_ARGS.get(action, set()), step)
                    if "job" in args:
                        self.assertIn(args["job"], jobs)
                    jobs.update(args.get("aliases", []))
                    if "asJob" in args:
                        jobs.add(args["asJob"])
                    for key in ("sameJobAs", "familyFrom"):
                        if key in expect:
                            self.assertIn(expect[key], jobs)
                    if "attempt" in args:
                        identity = (args["job"], args["worker"])
                        if action == "begin_dispatch":
                            self.assertNotIn(args["attempt"], attempts)
                            attempts[args["attempt"]] = identity
                        else:
                            self.assertEqual(attempts[args["attempt"]], identity)
                    if expect["result"] == "series_conflict":
                        self.assertEqual(expect["loserGuardTouches"], 0)
                        self.assertEqual(expect["posts"], counts.get("posts", 0))
                    if expect["result"] in {"permit_commit_unknown", "permit_rolled_back", "permit_confirmed",
                                            "permit_expired", "permit_consumed"}:
                        self.assertEqual(expect["posts"], counts.get("posts", 0))
                    for vector in args.get("vectors", []) + [args[key] for key in ("vector",) if key in args]:
                        item = self.vectors[vector]
                        if item["dependency"] and expect["result"] != "intent_conflict":
                            self.assertIn(item["dependency"]["saleJobId"], jobs)
                    if "frozenAs" in expect:
                        self.assertIn("frozen", self.vectors[expect["frozenAs"]])
                    if "retainedVector" in expect:
                        self.assertIn(expect["retainedVector"], self.vectors)
                    for name in ("posts", "preflights", "remoteEffects", "permits"):
                        if name in expect:
                            self.assertGreaterEqual(expect[name], counts.get(name, 0))
                            counts[name] = expect[name]
