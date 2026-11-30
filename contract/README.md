# Pinned public API contract

This bundle is the offline input for SDK contract work. The [manifest](manifest.json) records the exact OpenAPI SHA-256 and generated CORE bundle digests. The [upstream record](upstream.json) binds the unchanged imported files to the reviewed SDK-JS source revision. The OpenAPI digest identifies the public snapshot because different snapshots can share one API version. [Approved source bundle](https://github.com/VAT-Engine/sdk-js/tree/2e7765abd7c7acc9a70d558ba9fc7eeb2796d943/contract)

| File | Role |
| --- | --- |
| [OpenAPI](openapi.yaml) and [allowlist](allowlist.txt) | Public wire contract and sorted HTTP method/path identities |
| [Policy](policy.json) | Reviewed access, data environments, business effects and replay conditions by operation |
| [Operation catalog](operations.json) | Generated request and response metadata, pagination, context assertions and fixture links |
| [Logical modules](modules.json) | 14 reviewed operation groups derived from the accepted upstream module boundaries. PHP method names are decided separately. |
| [Conformance corpus](fixtures/README.md) | Language-neutral synthetic exchanges and exact response bytes |

## Offline verification

Use Python 3.11+ for the standalone tooling. Install the [pinned tool dependencies](tools/requirements.txt) in a local environment or use the same versions from an existing environment. The commands consume only the public checkout after dependency installation.

```sh
python3 -m venv .venv
. .venv/bin/activate
python -m pip install -r contract/tools/requirements.txt
python -B contract/tools/contract.py verify
python -B -m unittest discover -s contract/tools -v
```

Verification recomputes the manifest and catalog, resolves local OpenAPI references, checks method/path parity and validates synthetic exchanges and exact payload bytes. The regression suite also checks the 55-operation set, including 13 operations without operation IDs, its 14-module inventory, the source file digests and durable v1 compatibility. The fixture validator handles OpenAPI 3.0.3 nullable values and signed int64 bounds, and checks `date` and `uuid` formats. Compatibility reviews still examine business and behavior changes. [OpenAPI 3.0.3](https://spec.openapis.org/oas/v3.0.3) · [jsonschema 4.19.2](https://python-jsonschema.readthedocs.io/en/v4.19.2/validate/)

## Synchronizing a reviewed upstream change

1. Obtain the approved public projection, independently recorded OpenAPI SHA-256 and verified date. Prepare a local input directory with `openapi.yaml`, the sorted `allowlist.txt`, reviewed `policy.json`, and the `fixtures/` corpus and referenced payloads. Review those inputs for disclosure. Use only synthetic fixtures.
2. Assemble into a fresh child directory. Copy the approved digest and date into the command. This uses the pinned files locally and emits a new candidate.

   ```sh
   staging=$(mktemp -d)
   python -B contract/tools/contract.py assemble "$INPUT_DIR" "$staging/core" \
     --sha256 "$APPROVED_SHA256" --verified-on "$VERIFIED_ON"
   python -B contract/tools/contract.py verify "$staging/core"
   python -B contract/tools/contract.py compare contract "$staging/core"
   ```

3. Review operation and schema drift, including permissions, statuses, shape/nullability, media, errors and replay. The comparison reports changed identities and artifact digests. Review compatibility and business meaning before accepting the candidate.
4. Copy the reviewed neutral bundle into the SDK, removing obsolete bundle files as part of the reviewed diff. Update the logical module inventory, upstream record and applicable pin checks as part of review. Run both offline verification commands. Each SDK adopts and releases the bundle through its own PR. Keep private source and provenance in the upstream review record.

For exact reproduction of the current bundle, set `INPUT_DIR=contract`, `APPROVED_SHA256=d77c47d69b3bc81b1e169265e12b0d3304e8cef40865b2f0f90432242326e127` and `VERIFIED_ON=2026-11-30`. The output contains the eight generated or preserved files verified by `compare`. The separate module inventory, provenance and durable corpus are checked by the regression suite. The commands require Python and the pinned tooling dependencies. They work without a JavaScript checkout, PHP packages or network access.

## Durable delivery reference

The [shared durable v1 fixture corpus](durable/v1/README.md) is versioned separately. Static intent, freeze and fault checks preserve historical evidence. PHP durable runtime and mixed-language storage interoperability require separate qualification.
