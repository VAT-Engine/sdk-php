"""Verify the reviewed PHP-01 import, module boundaries and compatibility pins."""

import unittest

from contract import CONTRACT, digest, parse_json, verify


class SnapshotChecks(unittest.TestCase):
    @classmethod
    def setUpClass(cls):
        _, cls.operations, cls.manifest, _ = verify(CONTRACT)

    def test_reviewed_source_files_match_their_checksums(self):
        upstream = parse_json((CONTRACT / "upstream.json").read_bytes())
        self.assertEqual(upstream["repository"], "https://github.com/VAT-Engine/sdk-js")
        self.assertEqual(upstream["revision"], "2e7765abd7c7acc9a70d558ba9fc7eeb2796d943")
        self.assertEqual(upstream["bundlePath"], "contract")
        files = upstream["files"]
        self.assertEqual(set(files), set(self.manifest["files"]) | {
            "REQUIREMENTS.md", "durable/v1/cases.json", "durable/v1/schema.json",
            "fixtures/README.md", "manifest.json", "tools/requirements.txt",
            "tools/test_durable_fixtures.py",
        })
        for path, expected in files.items():
            with self.subTest(path=path):
                self.assertEqual(digest((CONTRACT / path).read_bytes()), expected)

    def test_module_inventory_covers_every_core_operation_once(self):
        inventory = parse_json((CONTRACT / "modules.json").read_bytes())
        self.assertEqual(inventory["formatVersion"], 1)
        modules = inventory["modules"]
        self.assertEqual({name: len(members) for name, members in modules.items()}, {
            "auth": 3, "classification": 1, "compliance": 3, "customerVat": 12,
            "information": 3, "registrations": 3, "reports": 11, "sme": 2,
            "sources": 4, "supplies": 3, "system": 2, "taxClasses": 2,
            "transactions": 4, "vat": 2,
        })
        for operations in modules.values():
            self.assertEqual(operations, sorted(operations))
        self.assertCountEqual(
            [operation for operations in modules.values() for operation in operations],
            list(self.operations),
        )
        self.assertEqual(self.manifest["operationSet"], {
            "identity": "HTTP method + path", "operations": 55, "paths": 51,
            "withoutOperationId": 13,
        })

    def test_public_and_durable_pins_are_independently_approved(self):
        corpus = parse_json((CONTRACT / "durable/v1/cases.json").read_bytes())
        public = "d77c47d69b3bc81b1e169265e12b0d3304e8cef40865b2f0f90432242326e127"
        historical = "55486627750498566b07bfb09941ffaea5772fe06657879ce6793c86f8d0502e"
        self.assertEqual(self.manifest["apiVersion"], "1.0.0")
        self.assertEqual(self.manifest["artifact"]["sha256"], public)
        self.assertEqual(corpus["openapiDocumentationSha256"], public)
        self.assertEqual(corpus["contractSha256"], historical)
