# PHP-07 Gate A qualification

Gate A covers the Direct PHP package and the pinned public CORE API. Prepare an independently installable prerelease and tie each acceptance record to the exact source, archive and backend identity. The CORE-only JavaScript qualification supplies the methodology for separate dispatch and persistence observations. PHP has its own package and runtime evidence. [JavaScript Gate A methodology](https://github.com/VAT-Engine/sdk-js/blob/78a0bd91ed059e18820f62f3e0eb4bea3fb3569e/MD/GATE_A_EVIDENCE.md)

## Final acceptance on 1 December 2026

The owner accepted the Direct PHP SDK within the agreed CORE release scope. Independent review covered the exact installed RC1 archive, native runtime and package controls, the LOCAL Playground, the standalone REST interoperability checks and the cumulative authorized DEVELOP qualification. [SDK PR #9](https://github.com/VAT-Engine/sdk-php/pull/9)

| Accepted identity | Value |
| --- | --- |
| RC1 package | `vat-engine/sdk@0.1.0-RC1` |
| Reviewed integration HEAD | `d05c59ff23a54a288f3db55e2af2860d2d9b2a4b` |
| Merged SDK main | `027383f3d7cffaf4218c4c772880fcfcd0d0d895` |
| Reviewed and merged tree | `e749e451906ea0f35445b97d12a59f71be39fbcc` |
| Archive SHA-256 | `b415a00a56504052137518706387ba3dcc64a00af0a3fcbcf535cc528e1b9969` |
| Archive SHA-512 | `868d908ebed7d9155e8e581e676c968bdd8c58d45013f337367449afdaf7c27286578fef7f5b0e8b73108ea34929aeb9e2d2b90da253657de1491d2dfcf6abcd` |
| CORE OpenAPI SHA-256 | `d77c47d69b3bc81b1e169265e12b0d3304e8cef40865b2f0f90432242326e127` |

All 12 Direct SDK CI jobs and the three CodeQL analyses for Actions, C/C++ and Python passed on the merged revision. The original qualification artifacts and the authorization and persistence observations remain in private evidence storage. [Direct SDK CI](https://github.com/VAT-Engine/sdk-php/actions/runs/46758506717) · [CodeQL](https://github.com/VAT-Engine/sdk-php/actions/runs/46758505765)

The hosted controls established trusted-context isolation and rotation, zero SDK-side business dispatch on preflight denial, and zero persisted business effects after server denial. Conditional informational results preserve the source caveats. The positive controls verified one additional calculation and one committed sale revision across their exact REST duplicates. Captured calculation evidence preserved `legacy_recorded_window`, `legacy_unverifiable` and ineligible formal evidence replay. Independent observation preserved the historical calculation and found no extra effect from either duplicate.

The optional hosted locked Union OSS artifact listing and byte-verified download had no approved fixture. Package-level export verification covered the accepted download behavior. Governed rate evidence, formal calculation-evidence replay and Durable Delivery remain outside this acceptance. Packagist publication, release tags and PHP-08 require separate owner authorization.

## Qualification criteria and local RC1 evidence

| Requirement | Local candidate evidence | Independent evidence required for acceptance |
| --- | --- | --- |
| Contract coverage and precision | Offline verifier of 55 operations and all fixture digests, deterministic models and 55 public methods across 14 modules. PHPUnit exercises exact int64, monetary strings, omission/null/false, request bytes and normalized 160-byte UTF-8 references. | Read and verify the backend's public contract again at hosted qualification. |
| Ordinary authentication and environment enforcement | Catalog/fixture positives and precedence cases, typed public methods, zero credentials on anonymous calls and isolated TLS/redirection. | With approved QA keys, exercise documented scopes and environments and both filing rejections. |
| Strict client, rotation and original invocation | Installed web and local fault cases cover wrong tenant, scope/environment, invalid context, rotation, unchanged replay identity and zero business dispatch on failed preflight. | PHP-specific evidence on isolated DEVELOP for strict zero-dispatch controls and same-context rotation. |
| Server assertion | Controlled HTTP rejection retains exact status and structured code. PHP applies the expected context to the original protected request. | Separately observe no persisted mutations, economic jobs or job items after server-side rejection. |
| Error detail, deadlines and unsafe replay | Error envelope limited to 16 KiB, explicit bounded detail, no automatic echo. Controlled HTTPS covers deadlines, cancellation, transient failures, Retry-After, single-dispatch, exact retained request and unknown outcomes. | The bounded `serverDetail()` decision is accepted. Hosted positive CORE replay for unchanged context with persisted effects independently counted. |
| Circuit, isolation, outage and concurrency | Installed Direct consumer with controlled simulation of 120 and 240 seconds of outage, bounded half-open probes and recovery. Controlled local TLS and concurrent reused native web workers cover physical dispatch, deadlines, cancellation and repeated resolver stalls. | Independent review of the outage limits and measured native behavior. |
| Native updates | Exact candidate ZIP probes record mapped binaries and package inventories for installed FPM and Apache. Apache includes the loaded PHP and prefork modules. Mismatched, threaded and missing-curl controls require zero DNS/HTTP. [Patch workflow](NATIVE_RUNTIME_UPDATES.md) | Independent review of identity, qualification and upgrade guidance. |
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

### Authorization matrix for the isolated DEVELOP run

The following limits are proposed for one owner-approved run. Attach the exact observed DEVELOP API origin and build commit, generated CORE digest from that build, canonical public digest, candidate source commit/tree, archive digests, installed PHP runtime, test window and independent observer authorization to the private run record before dispatch. Recheck all deployment and contract identities after the run. The public matrix uses role aliases.

| Trusted binding | Approved synthetic credential aliases |
| --- | --- |
| QA A operational | `A_OP_FULL`, `A_OP_REPLACEMENT` (full), `A_OP_READ_ONLY`, `A_OP_RESOLVE` (classification-resolve). |
| QA A sandbox | `A_SB_FULL`, `A_SB_READ_ONLY`, `A_SB_CALCULATE` (calculate-only). |
| QA B operational | `B_OP_FULL`. Separate account and data tenant. |

Confirm that the two A operational full keys share the independently enrolled A operational binding. The same account's A sandbox data tenant and account B each have distinct bindings. Operational credentials report `production` as their data environment on DEVELOP. The runner must enforce the approved DEVELOP origin before injecting a key. Credential material, account IDs, raw request payloads and private observer outputs belong in the approved evidence store.

| Group | Proposed authorized traffic and identity | Maximum actual API dispatches | Required evidence |
| --- | --- | --- | --- |
| Readiness and provenance | Anonymous `GET /health` and `GET /ready` before and after the run. | 4 GET | 200, healthy/ready, same approved build from health. Separately compare the generated contract blob for that build against the current canonical public artifact and SDK pin. |
| Scope and binding | `GET /v1/auth/context` once for each of the eight aliases. | 8 GET | Success, `Cache-Control: no-store`, scope and environment agreement, match independent binding. |
| Scoped reads | `GET /v1/supplies` using A sandbox read-only, then sandbox calculate-only. For A operational read-only, allow one context read and up to two pages of `GET /v1/supplies`. Allow one locked-period listing and one export download only for an existing approved synthetic artifact. | 7 GET | Exact 403 `operational_key_required`, then 403 `insufficient_scope`. Preserve cursor filters/context. If the artifact is available, pass its exact native int64 ID and verify bytes against its record digest. |
| Informational previews | `POST /v1/information/tax-class/resolve` with `A_OP_RESOLVE` and `POST /v1/information/vat/calculate` with `A_SB_READ_ONLY`. Both use approved synthetic fixtures. | 2 POST | Informational results, exact financial representations and zero business mutations. |
| SDK denial | Against the A operational binding, attempt a committed supply with B full, A sandbox full, A operational read-only and an owner-approved inert rotated credential. Also test a mismatched destination locally before network. Attempt both filing operations with the enrolled A sandbox binding and full key. | 6 context GET, **0 POST** | `context_mismatch` for account/environment mismatch, `context_scope`, `context_unverified`, and `context_destination` for destination mismatch. Sandbox filing stops at `context_environment`. An independent counter sees only the permitted context preflights and zero business sends. |
| Server denial | Use the separate assertion driver for three synthetic `POST /v1/supplies` calls and both sandbox filing POSTs listed below. | 5 POST | Exact HTTP status and JSON `error` field, then independent zero business, filing and economic job/item changes. |
| Positive CORE and replay | `POST /v1/vat/calculate` with `A_OP_FULL`, then one explicit exact duplicate. Switch the supply client to verified `A_OP_REPLACEMENT` under the original A operational binding. Send `POST /v1/supplies` and one exact duplicate under that same verified replacement key. | 4 context GET, 4 POST | First result retained, duplicate returns the same ID, independently one calculation and one supply with exact reference, revision and historical facts. |

The cap is **40 actual API dispatches on DEVELOP** with no parallel traffic and `maxAttempts=1` for every SDK call. This includes at most 29 GETs and 11 POSTs. Authorize the two explicit duplicate invocations in advance, with identical semantic headers and body, stable source facts, and a maximum 30 seconds from the original invocation start. If the first response is ambiguous or a condition changes, stop and retain evidence. The 30-second bound is a client test limit. A missing optional fixture leaves that test unexercised. It creates no authority to provision data. Canonical published artifact checks are anonymous and separate from the DEVELOP budget.

#### Server-side denial requests

| Intentional CORE control | Expected response |
| --- | --- |
| Valid synthetic `POST /v1/supplies` with `B_OP_FULL` and the A operational expected context | 403 `auth_context_mismatch` |
| Valid synthetic `POST /v1/supplies` with a malformed expected context and `A_OP_READ_ONLY` | 400 `invalid_expected_context` before scope enforcement |
| Valid synthetic `POST /v1/supplies` with the correct A operational assertion and `A_OP_READ_ONLY` | 403 `insufficient_scope` |
| Valid `POST /v1/reports/locked-return-periods/union-oss` with `A_SB_FULL` | 403 `sandbox_filing_unavailable` and the documented detail |
| Valid `POST /v1/reports/locked-return-periods/union-oss/filed` with `A_SB_FULL` | 403 `sandbox_filing_unavailable` and the documented detail |

#### Independent observer authorization

The owner separately approves an existing read-only observer and the exact A operational, A sandbox and B operational mappings. Its role and connection are separate from the SDK runner. Record baseline and immediate snapshots for the SDK and server negative groups and their settled observations at least 135 seconds after the final denial. Observe positives only after the negative controls pass. Take a new baseline, then immediate and settled positive snapshots. Use the existing scoped 33-ledger observer where approved, with raw and per-row comparisons of calculation rows, committed supplies and receipts, Customer VAT results/history, filing locks, economic processing jobs and items. Record any `checked_at` housekeeping separately with independent control evidence and retain the original snapshots. Financial outcomes and persisted effects come from this observer and approved CORE reads.

Approve the exact window, aliases, run-specific synthetic references, active Source Profile and its historical facts, observer mappings and every applicable row in the private run record. Verify expected treatment and open reporting period before the positive cases. Stop on any unexpected dispatch, response, persistence delta, change to deployment identity, unexpected authorization or exhausted budget. Approve revocation only for run-exclusive credentials where requested.

The owner accepted the authorized cumulative hosted evidence for the exact RC1 on 1 December 2026. The qualification procedure remains available for future candidate reviews.
