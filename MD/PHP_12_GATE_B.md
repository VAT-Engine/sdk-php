# PHP-12 · Gate B qualification

The release candidates cover durable CORE committed supplies and corrections on one application-owned PostgreSQL 18 primary. Gate B requires independent review of local results, a separately authorized DEVELOP pilot and owner acceptance of the exact scope and artifacts. Registry publication has its own approval.

## Candidate identities

The optional packages come from SDK `main` `56c273271b77a1beaa453d8a492d2ef28b94667f`, tree `ced25869f11a046c2419b16290ae1cc046884369`. The current CORE contract is SHA-256 `d77c47d69b3bc81b1e169265e12b0d3304e8cef40865b2f0f90432242326e127`. The neutral durable v1 compatibility digest is `55486627750498566b07bfb09941ffaea5772fe06657879ce6793c86f8d0502e`.

| Candidate | SHA-256 |
| --- | --- |
| `vat-engine/sdk@0.1.0-RC1` | `b415a00a56504052137518706387ba3dcc64a00af0a3fcbcf535cc528e1b9969` |
| `vat-engine/durable@0.1.0-alpha.2` | `88a97a3596c8ae0c30421812c39e7d04fb1f3a8a36d07c07fd6fe7163ad82e28` |
| `vat-engine/durable-postgres@0.1.0-alpha.2` | `f2772598bf9f9ee2f6ef73e3cfdcc7402653f0dd215e3f2d631de40bfa351391` |

Use the historical accepted Direct RC1 for the Direct dependency. Packages share the wire contract and fixtures. The queue database layout belongs to one PHP adapter. [Direct acceptance](GATE_A_EVIDENCE.md) · [Merged qualification](https://github.com/VAT-Engine/sdk-php/actions/runs/46983124908)

## Requirements and evidence

| Shared requirement | Applicable evidence | Remaining hosted observation |
| --- | --- | --- |
| Gate A and §9 Direct SDK | The canonical RC1 and the pinned contract are identical to the accepted artifact. Direct CI and independent installation checks apply. | Verify the actual installed RC1 digest in the merchant application. |
| §4 and §9 strict context and assertion | Packed workers covered account, environment and scope denials with zero POSTs and same-context rotation. Accepted Direct qualification independently observed server denial effects. | Independently establish each enrolled binding, repeat worker preflight denials and separately verify server-side denials and settled zero effects on the approved DEVELOP build. |
| §7 and §9 persistence, duplicate enqueue and outbox | PHP-09 verified transactional admission, normalized identity, concurrency, restart and uncertain COMMIT. The standalone outage consumer commits merchant facts and enqueue together and checks the same immutable job on repeat. | Demonstrate one locally committed sale/outbox entry and one admitted job after withholding the caller acknowledgement. |
| §7 and §9 lifecycle, leases, budgets and recovery | Packed PHP-10 checks covered renewal, fencing, single-use permits, outcome classifications, independent-family progress and a clean drain. The wall-clock scenarios check bounded Retry-After recovery. | Correlate actual sent requests with persisted preflights, permits and drain. |
| §7 and §9 lost remote acknowledgement, replay and refund | The packed PHP-10 and PHP-11 suites verified a lost TLS response, exact duplicate receipt, original UUID and linked refund using a controlled peer. | Independently prove one retained sale before any continuation and audit one exact replay under the approved policy. Verify one linked refund and two remote effects total. |
| §7 and §9 upgrade, rollback, restore and quarantine | PHP-11 covered a real archive restore, v2-to-v3 interrupted and successful migration, corrupted identities, missing permits and stale Retry-After state. | Reconfirm exclusive application ownership and operational controls for the pilot store. |
| §8 observable failure and retention | Bounded statistics, oldest pending age, sanitized diagnostics, retained receipts, capability checks and operator actions passed on the same packages. | Correlate private evidence without credential or payload disclosure. |
| §9 conformance and extended outages | The offline neutral corpus and merged packed suite apply. The standalone merchant consumer runs 75- and 200-second HTTPS outages with a persisted 30-second Retry-After. | The outage test uses an isolated peer and makes no live dependency unavailable. |
| §10 distribution and consumer interoperability | Clean Composer dist installation uses fixed hashes, isolated vendor trees, no source checkout dependency, no scripts and no plugins. Mismatched optional versions are rejected by dependency resolution. | Obtain independent review of the exact archive identities and application use. |
| §11 financial and reporting effects | The local peer checks exact signed minor-unit bytes and receipt identity. | Read scoped CORE and SQL to verify exact amounts, retained revisions, Customer VAT processing and the expected filing-prep outcome or blocker. |

[PHP-11 operational evidence](PHP_11_EVIDENCE.md) · [Execution profile](../contract/durable/php/v1/README.md) · [Architecture and limits](decisions/0001-durable-delivery.md)

## Install and reproduce

In a checkout containing the accepted source revision, use Composer 2.11.3, a qualified Linux CLI PHP runtime, Docker, Python and OpenSSL. Run `tests/durable/run.sh --gate-b --direct-archive /path/to/vat-engine-sdk-0.1.0-RC1.zip` for the two real-time outages and a separate receipt-acknowledgement fault. Each case uses its own database, installed archives, independent read-only SQL connection and controlled HTTPS peer. The runner compares installed package files with the archive members.

On PHP 8.5.13 and PostgreSQL 18.7, both consumers committed the merchant event and the immutable enqueue together during the outage. A new worker instance in the same PHP process resumed against the persisted schedule. The earlier process-restart qualification remains separately applicable. The outage fixture keeps the default randomized backoff. When the peer is restored, the qualifying recovery interval uses the persisted due time plus one bounded invocation and a polling margin. The peer and outer runner remain available through the configured maximum backoff. The counters distinguish failed preflights during the outage from physical GETs across the whole run.

| Initial observed outage | Failed preflights | Total GETs | POSTs after recovery | Effects | Active leases after drain |
| --- | ---: | ---: | ---: | ---: | ---: |
| 75.284 s | 3 | 4 | 1 | 1 | 0 |
| 200.139 s | 7 | 8 | 1 | 1 | 0 |

Both runs retained exactly one merchant row, queue job, dispatch permit and receipt. The two optional archives reproduced the accepted SHA-256 and SHA-512 identities. The contract, package files and Direct RC1 did not change.

The receipt fault uses an application-owned storage decorator around the approved store. It checks the binding, job and frozen request digest, and queries the sole committed pending permit through a separate read-only connection to verify its attempt, generation, lease epoch and owner. It then disarms, retains the actual validated HTTP 201 receipt in private evidence, and saves only the conservative unknown result. The controlled peer independently correlates one response and one remote effect to those bytes. The local scenario requires one POST and one permit, zero retained successful receipts, zero automatic continuation POSTs, a blocked refund, and zero active leases after drain. A same-revision conflict is rejected locally before dispatch.

Supply the separately verified ZIPs through a private Composer package repository or local package definitions using `dist.type=zip`. Require `vat-engine/durable-postgres:0.1.0-alpha.2`, allow the two exact optional candidates and RC1, and install with `composer install --prefer-dist --no-plugins --no-scripts`. Verify SHA-256 and SHA-512 before resolving the packages. The [PostgreSQL adapter guide](../packages/durable-postgres/README.md) includes the transaction, enrollment, worker and operator examples.

Immediately stop or drain workers on unverified ownership, an incompatible store, monitored clock discontinuity or an unverified deployment. Recover using trusted backups, fresh generation fencing and independent reconciliation. Keep ambiguous automatic replay disabled. A client cutoff cannot establish a server replay TTL. The test topology excludes automatic HA failover and host suspension. Record downstream processing and filing readiness separately from the supply receipt.

## DEVELOP pilot proposal

### Entry conditions

Owner approval must bind the run window in UTC and Europe/Berlin, exact SDK packages and deployed backend revision, canonical CORE digest, fixture identities, scoped credentials, observers and dispatch limits. Proceed only after an independent operator confirms the application-owned PostgreSQL 18 primary and the trusted contexts. Keep credential material, trusted context IDs, operational tenant maps and raw evidence in approved private storage. Scope public results to opaque aliases and verified outcomes.

- Use the existing isolated operational A, sandbox A and operational B contexts. Verify the two distinct A operational full credentials, A operational read-only and the independently trusted full credentials for sandbox A and operational B. Provisioning needs its own approval.
- Confirm the existing active synthetic Source Profile, explicit historical country facts, transaction date, open reporting period and expected treatment or exclusion. Reserve unique references and verify absence before writes. The proposed synthetic amounts in EUR minor units are 10000 taxable, 550 source VAT and 10550 gross for the sale, and -2000, -110 and -2110 for the refund, at scale 2. Source figures do not establish statutory filing authority.
- Before writes, compare the anonymous health and readiness responses, exact deployed revision and the generated OpenAPI blob for that revision against the canonical artifact and pin. The reverse proxy may serve health without exposing its build or schema. Verify those identities through the approved observer channel.

### Bounded operations

Use one sequential worker and one independent observer. Propose a maximum of 40 physical API dispatches, including up to 34 GET and exactly six authorized POST opportunities. Count all physical dispatches independently. Assign four GETs to opening and closing health/readiness, up to 12 to credentials and worker preflights, and up to 18 to scoped CORE evidence reads. Unused calls confer no authority to add cases. Run with automatic ambiguous continuation disabled and one transport attempt per invocation.

1. Capture the scoped baseline using the existing read-only observer. Include the 11 ledger classes across the three approved contexts, using the established 33-projection procedure. Record negative reference absence and the expected downstream and filing-prep outcomes before dispatch.
2. Verify three SDK denials using B full, A sandbox full and A operational read-only under the trusted A operational binding. Require zero POST permits and zero POST dispatches. Use an independent dispatch witness.
3. Use three separately bounded native REST POST controls to exercise server enforcement. B full with the A operational assertion and A sandbox full with the A operational assertion must each return 403 with JSON `error: auth_context_mismatch`. A sandbox full with its own assertion must return 403 with `error: operational_key_required`. Verify all denials before positives. Compare immediate and settled ledgers for zero unauthorized persistence, processing input and economic job/item changes.
4. Commit one synthetic sale through the app’s merchant/outbox transaction and withhold the local acknowledgement once. Recover the exact same job from an independent connection. Enqueue one dependent refund bound to the original sale job. Begin the protected sale attempt with A's original full key.
5. Use the locally tested `WorkerStorage` decorator with the qualified native cURL adapter for the single authorized DEVELOP fault. This covers loss of durable receipt acknowledgement after a real validated response. The earlier packed local suite provides separate evidence for actual TLS response loss. The independent DEVELOP observer must establish backend acceptance from the retained revision before any continuation. Keep TLS verification and the destination fixed.
6. Preserve the exact request, attempt and committed permit. Stop automatic progress with `outcome_unknown` and the dependent refund blocked. Independently confirm the accepted revision, original UUID, normalized economic identity, frozen bytes and control evidence. Proceed only with one explicit audited replay authorization using A's verified replacement full key. Use the earliest of ten minutes from the original committed permit, authorized window end and original job age. Respect charged budgets, current context and persisted Retry-After. The duplicate must return the original UUID before the linked refund can run. Permit three positive POSTs and two remote effects.
7. Compare immediate and settled read-only observations, including financial values, Customer VAT processing, filing-prep projection or explicit exclusion, and unchanged fields for denied and duplicate requests. Stop and drain the worker. Verify build continuity and close the evidence manifest. Keep receipts, scopes, snapshots and authority records in the approved private store.

Stop on an unverified binding, drift, extra dispatch, unexpected persistence or exhausted approval window. The owner must approve the chosen hosted fault mechanism and the specific continuation policy separately from the local candidate review.
