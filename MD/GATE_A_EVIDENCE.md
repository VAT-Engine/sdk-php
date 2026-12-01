# PHP-07 Gate A qualification

Gate A covers the Direct PHP package and the pinned public CORE API. Prepare an independently installable prerelease and tie each acceptance record to the exact source, archive and backend identity. The CORE-only JavaScript qualification supplies the methodology for separate dispatch and persistence observations. PHP has its own package and runtime evidence. [JavaScript Gate A methodology](https://github.com/VAT-Engine/sdk-js/blob/78a0bd91ed059e18820f62f3e0eb4bea3fb3569e/MD/GATE_A_EVIDENCE.md)

## Requirement and evidence matrix

| Requirement | Local candidate evidence | Remaining acceptance |
| --- | --- | --- |
| Contract coverage and precision | Offline verifier of 55 operations and all fixture digests, deterministic models and 55 public methods across 14 modules. PHPUnit exercises exact int64, monetary strings, omission/null/false, request bytes and normalized 160-byte UTF-8 references. | Read and verify the backend's public contract again at hosted qualification. |
| Ordinary authentication and environment enforcement | Catalog/fixture positives and precedence cases, typed public methods, zero credentials on anonymous calls and isolated TLS/redirection. | With approved QA keys, exercise documented scopes and environments and both filing rejections. |
| Strict client, rotation and original invocation | Installed web and local fault cases cover wrong tenant, scope/environment, invalid context, rotation, unchanged replay identity and zero business dispatch on failed preflight. | PHP-specific evidence on isolated DEVELOP for strict zero-dispatch controls and same-context rotation. |
| Server assertion | Controlled HTTP rejection retains exact status and structured code. PHP applies the expected context to the original protected request. | Separately observe no persisted mutations, economic jobs or job items after server-side rejection. |
| Error detail, deadlines and unsafe replay | Error envelope limited to 16 KiB, explicit bounded detail, no automatic echo. Controlled HTTPS covers deadlines, cancellation, transient failures, Retry-After, single-dispatch, exact retained request and unknown outcomes. | Independent decision review for `serverDetail()`. Hosted positive CORE replay for unchanged context with persisted effects independently counted. |
| Circuit, isolation, outage and concurrency | Installed Direct consumer with controlled simulation of 120 and 240 seconds of outage, bounded half-open probes and recovery. Controlled local TLS and concurrent reused native web workers cover physical dispatch, deadlines, cancellation and repeated resolver stalls. | Independent review of the outage limits and measured native behavior. |
| Native updates | Exact mapped binaries and package inventories from installed FPM and Apache probes. Mismatch and threaded controls require zero DNS/HTTP. [Patch workflow](NATIVE_RUNTIME_UPDATES.md) | Independent review of identity, qualification and upgrade guidance. |
| Pagination, downloads and diagnostics | PHP-06 lifecycle and context fixtures, prolonged memory qualification and byte-integrity tests. Offline candidate consumer exercises cursor traversal and immutable export verification. | Independent application install against the exact final archive. |
| Security and distribution | Exact allowlist, excluded private artifacts, Composer lock and dependency audit, 64-bit platform rejection, locked tools, offline standalone packages, read-only CI and exact-head automated review. | Review checksums, security report and candidate documentation. Approve Gate A separately. |

The approved CORE digest is `d77c47d69b3bc81b1e169265e12b0d3304e8cef40865b2f0f90432242326e127`. Historical durable v1 compatibility is `55486627750498566b07bfb09941ffaea5772fe06657879ce6793c86f8d0502e`. Durable Delivery is planned.

## Reproduce the local candidate

From a clean source revision with Git, Python 3.12+, pinned Composer 2.11.3 and qualified 64-bit PHP, run:

```sh
umask 022
python3 -B scripts/build_candidate.py --revision HEAD --output dist/gate-a
(cd dist/gate-a && sha256sum --check SHA256SUMS)
```

The builder extracts the same tracked Git tree into two clean directories and runs Composer separately in each. It verifies paths and payloads, then normalizes the ZIP container to sorted entries, the fixed ZIP epoch, 0644 regular file modes and stored bytes. Composer supplies the original file contents. The normalized bytes depend on packaged files, with exact source provenance recorded separately in the manifest. The normalized archives must match byte for byte before the builder installs one exact archive in a standalone app with Packagist, Composer scripts and plugins disabled. Record the builder OS and tooling when reproducing across machines. The local package version label is `0.1.0-RC1`. Source commit, tree, package digest, file count and tool versions are recorded in `candidate.json`. Preserve the manifest and ZIP together. [Composer archive command](https://getcomposer.org/doc/03-cli.md#archive)

For an independent review, check the candidate manifest and archive digest before installation. Use a fresh project with a single local Composer `package` repository and `vat-engine/sdk:0.1.0-RC1`, using the archive's package manifest requirements and autoload rules. Verify the locked reference, no runtime dependency packages, PHP platform requirements, API usability and typed DTOs. Run the synthetic [consumer smoke](../tests/consumer/smoke.php), [HTTPS test](../tests/consumer/reference-https.php) and [outage test](../tests/consumer/outage.php) from that project. Verify precision above the JavaScript safe integer range, null/false presence, authentication, cancellation, failure redaction, locked export integrity and unchanged archive bytes after testing.

## Hosted CORE qualification procedure

Execute after the owner separately approves the exact backend deployment, time window, accounts, credentials, negative and positive requests, and an independent read-only observer. Use an existing suitable isolated DEVELOP QA setup where approved. The SDK runner and observer must use separate credentials and produce independent evidence. Keep credentials, account IDs, raw payloads, snapshots and logs in the approved private evidence store.

1. **Preflight inventory.** Record SDK commit/tree, candidate SHA-256/SHA-512, PHP and native identities, exact DEVELOP build and contract digest. Confirm readiness and a stable deployment. Establish trusted bindings from independently verified facts for QA A operational, QA A sandbox and QA B operational. Use full and replacement full keys for QA A operational, read-only and classification-resolve keys, QA B operational full, and QA A sandbox full, read-only and calculate-only. Verify role, tenant, origin, environment and scope before dispatch. Agree on synthetic references and explicitly captured transaction-time facts.
2. **Read and preview controls.** Run anonymous health, scope/context reads and authorized sandbox classification/calculation or read scenarios. Check the no-store and environment metadata, all four scopes, operation-specific permissions and documented precedence. Exercise exact native integers, decimal strings, locked artifact digest/length where an approved fixture exists, and pagination within one context.
3. **SDK zero-dispatch controls.** Try a valid wrong-account key, wrong-environment key, insufficient scope, unverifiable rotated key and mismatched destination. Verify zero mutation dispatch through an independently observed dispatch counter. Include the two sandbox filing restrictions. A same-context verified replacement resumes the approved path. Exercise negative controls after a new client or process where applicable.
4. **Server zero-persistence controls.** Send the separately authorized negative requests that intentionally reach CORE with mismatched or malformed assertions, insufficient scope or sandbox filing restrictions. Verify exact expected HTTP status and `error` field, bounded sanitized request correlation and timestamps. Compare fresh scoped baseline, immediate and settled snapshots for business ledgers and economic processing jobs/items with the read-only observer. Reconcile any housekeeping changes using independent control observations and retain the original snapshots. Zero dispatched requests and zero persisted effects are separate claims.
5. **Positive CORE writes and safe replay.** Use synthetic persisted calculation and committed supply controls with stable explicit facts and approved identities. Confirm that exact documented replays recover the original record and produce one business effect. Preserve the binding, original request, API semantics and safe replay boundaries. Control requests and effects with a bounded test budget. Use existing CORE sources and ordinary reporting evidence. Governed job creation and unfinished integrations are outside this scope.
6. **Evidence and cleanup.** Correlate each request, exact revisions and package identity with execution and observer receipts. Revalidate contract and deployment identity at completion. Preserve test records and private audit history. Revoke only explicitly approved run-exclusive temporary credentials. Record gaps and stop after unexpected success, business changes or contract drift.

### Hosted negative observations

| Intentional CORE control | Expected response | Observer claim |
| --- | --- | --- |
| Valid synthetic `POST /v1/supplies` with QA B operational full key and QA A expected context | 403 `auth_context_mismatch` | Zero new business records or economic jobs/items. |
| Valid synthetic `POST /v1/supplies` with malformed expected context and an otherwise insufficient scope | 400 `invalid_expected_context` | Assertion validation precedes scope enforcement. Zero new records or jobs/items. |
| `GET /v1/supplies` under QA A sandbox read-only, then sandbox calculate-only | 403 `operational_key_required`, then 403 `insufficient_scope` | Scope-before-environment precedence for this read. |
| Lock and mark-filed endpoints under QA A sandbox full, with valid request shapes | 403 `sandbox_filing_unavailable` and documented detail for each | Zero changes to filing state, business effects and jobs/items. |

Use the pinned fixture request shapes. The intentional server assertion controls use a separate direct CORE driver because the PHP SDK manages its own assertion header. Approve the exact matrix and dispatch budgets privately before execution.

Hosted acceptance and final Gate A approval remain pending. The candidate preparation and independent acceptance of its evidence are separate from publication.
