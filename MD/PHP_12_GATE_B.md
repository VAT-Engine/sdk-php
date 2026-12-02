# PHP-12 · Gate B qualification

Gate B received independent acceptance on 3 December 2026 after local qualification and the authorized DEVELOP pilot. Acceptance covers durable CORE committed supplies and corrections on one application-owned PostgreSQL 18 primary. Registry publication requires separate owner approval. [PHP-12 review](https://github.com/VAT-Engine/sdk-php/pull/16)

## Candidate identities

The Direct archive comes from SDK `027383f3d7cffaf4218c4c772880fcfcd0d0d895`, tree `e749e451906ea0f35445b97d12a59f71be39fbcc`. The optional archives come from SDK `56c273271b77a1beaa453d8a492d2ef28b94667f`, tree `ced25869f11a046c2419b16290ae1cc046884369`. Hosted qualification used the exact installed archives at SDK candidate `cae1c5063b107e0855ab5b957744cf1540cc4115`, tree `bf18c5fe4151d3226acbb902c8fafccf9f175a20`. The current CORE contract is SHA-256 `d77c47d69b3bc81b1e169265e12b0d3304e8cef40865b2f0f90432242326e127`. The neutral durable v1 compatibility digest is `55486627750498566b07bfb09941ffaea5772fe06657879ce6793c86f8d0502e`.

| Candidate | SHA-256 |
| --- | --- |
| `vat-engine/sdk@0.1.0-RC1` | `b415a00a56504052137518706387ba3dcc64a00af0a3fcbcf535cc528e1b9969` |
| `vat-engine/durable@0.1.0-alpha.2` | `88a97a3596c8ae0c30421812c39e7d04fb1f3a8a36d07c07fd6fe7163ad82e28` |
| `vat-engine/durable-postgres@0.1.0-alpha.2` | `f2772598bf9f9ee2f6ef73e3cfdcc7402653f0dd215e3f2d631de40bfa351391` |

Use the historical accepted Direct RC1 for the Direct dependency. Packages share the wire contract and fixtures. The queue database layout belongs to one PHP adapter. [Direct acceptance](GATE_A_EVIDENCE.md) · [Merged qualification](https://github.com/VAT-Engine/sdk-php/actions/runs/46983124908)

The installed consumer matched all 413 archive members. Both SHA-256 and SHA-512 manifests passed after the pilot. The accepted ZIP identities refer to the canonical Composer archives. Registry VCS downloads require their own archive and member comparison when publication is authorized.

## Requirements and evidence

| Shared requirement | Applicable local evidence | Accepted DEVELOP evidence |
| --- | --- | --- |
| Gate A and §9 Direct SDK | The pinned contract and canonical RC1 retained their accepted identity. | The installed merchant consumer matched all three qualified archives. |
| §4 and §9 strict context and assertion | Packed workers covered wrong account, wrong environment, insufficient scope and same-context rotation. | Five trusted credential roles verified. Three SDK denials produced zero POSTs or permits. Three server denials returned the expected errors with zero business effects. An independent cross-account read returned 404. |
| §7 and §9 persistence, duplicate enqueue and outbox | PHP-09 verified transactional admission, normalized identity, concurrency, restart and uncertain COMMIT. | One merchant write and enqueue committed together. After a withheld acknowledgement, repeat admission returned the same job. A conflicting same-revision intent was rejected before dispatch. |
| §7 and §9 lifecycle, leases, budgets and recovery | Packed PHP-10 checks covered renewal, fencing, single-use permits, outcome classifications and independent-family progress. The wall-clock scenarios check bounded Retry-After recovery. | The physical dispatch audit matched the charged preflights and permits. Both positive jobs delivered and the worker drained with zero active leases. |
| §7 and §9 lost remote acknowledgement, replay and refund | The packed PHP-10 and PHP-11 suites verified actual TLS response loss, receipt recovery and a dependent refund against a controlled peer. The packed PHP-12 fault fixture verified loss of durable receipt acknowledgement. | A controlled loss of the local success transition followed a real validated HTTPS response. An independent observer confirmed the retained sale before the audited one-shot replay. Its duplicate response preserved the original UUID and released the linked refund. |
| §7 and §9 upgrade, rollback, restore and quarantine | PHP-11 covered a real archive restore, interrupted and successful v2-to-v3 migration, corrupted identities, missing permits and stale Retry-After state. | The merchant used an application-owned PostgreSQL 18.7 primary with durable commits and retained an application backup. |
| §8 observable failure and retention | Bounded statistics, oldest pending age, sanitized diagnostics, retained receipts and operator actions passed on the same packages. | Separate SQL and ingress evidence correlated the stopped attempts, duplicate receipt, governed job counts and worker drain. |
| §9 conformance and extended outages | Offline neutral conformance and real 75- and 200-second HTTPS outages used an isolated peer and a persisted 30-second Retry-After floor. | Local outage and hosted recovery evidence cover complementary failure boundaries. |
| §10 distribution and consumer interoperability | Isolated Composer dist installations used fixed hashes and excluded lifecycle scripts and plugins. The resolver rejected mismatched optional versions. | The independent review accepted the exact archived packages and standalone merchant use. |
| §11 financial and reporting effects | The local peer checks exact signed minor-unit bytes and receipt identity. | Scoped CORE reads and independent SQL agreed on two retained effects and unchanged results for the duplicate. Both operations entered Customer VAT review, were excluded from OSS and left filing blockers intact. |

[PHP-11 operational evidence](PHP_11_EVIDENCE.md) · [Execution profile](../contract/durable/php/v1/README.md) · [Architecture and limits](decisions/0001-durable-delivery.md)

## Install and reproduce

In a checkout containing the accepted source revision, use Composer 2.11.3, a qualified Linux CLI PHP runtime, Docker, Python and OpenSSL. Run `tests/durable/run.sh --gate-b --direct-archive /path/to/vat-engine-sdk-0.1.0-RC1.zip` for the two real-time outages and a separate receipt-acknowledgement fault. Each case uses its own database, installed archives, independent read-only SQL connection and controlled HTTPS peer. The runner compares installed package files with the archive members.

On PHP 8.5.13 and PostgreSQL 18.7, both consumers committed the merchant event and the immutable enqueue together during the outage. A new worker instance in the same PHP process resumed against the persisted schedule. The earlier process-restart qualification remains separately applicable. The outage fixture keeps the default randomized backoff. When the peer is restored, the qualifying recovery interval uses the persisted due time plus one bounded invocation and a polling margin. The peer and outer runner remain available through the configured maximum backoff. The counters distinguish failed preflights during the outage from physical GETs across the whole run.

| Initial observed outage | Failed preflights | Total GETs | POSTs after recovery | Effects | Active leases after drain |
| --- | ---: | ---: | ---: | ---: | ---: |
| 75.284 s | 3 | 4 | 1 | 1 | 0 |
| 200.139 s | 7 | 8 | 1 | 1 | 0 |

The corrected exact-candidate rerun measured 75.102 s with three failed preflights and 200.099 s with seven. It observed four and eight total GETs respectively. Each initial and corrected case retained exactly one merchant row, job, dispatch permit and receipt, with one remote effect and zero active leases after drain. The revised recovery allowance handles the default backoff beyond the initial fixed deadline. The two optional archives reproduced both accepted checksum identities.

The receipt fault uses an application-owned storage decorator around the approved store. It checks the binding, job and frozen request digest, and queries the sole committed pending permit through a separate read-only connection to verify its attempt, generation, lease epoch and owner. It then disarms, retains the actual validated HTTP 201 receipt in private evidence, and saves only the conservative unknown result. The controlled peer independently correlates one response and one remote effect to those bytes. The local scenario requires one POST and one permit, zero retained successful receipts, zero automatic continuation POSTs, a blocked refund, and zero active leases after drain. A same-revision conflict is rejected locally before dispatch.

Supply the separately verified ZIPs through a private Composer package repository or local package definitions using `dist.type=zip`. Require `vat-engine/durable-postgres:0.1.0-alpha.2`, allow the two exact optional candidates and RC1, and install with `composer install --prefer-dist --no-plugins --no-scripts`. Verify SHA-256 and SHA-512 before resolving the packages. The [PostgreSQL adapter guide](../packages/durable-postgres/README.md) includes the transaction, enrollment, worker and operator examples.

Immediately stop or drain workers on unverified ownership, an incompatible store, monitored clock discontinuity or an unverified deployment. Recover using trusted backups, fresh generation fencing and independent reconciliation. Keep ambiguous automatic replay disabled. A client cutoff cannot establish a server replay TTL. The test topology excludes automatic HA failover and host suspension. Record downstream processing and filing readiness separately from the supply receipt.

## Accepted DEVELOP pilot

The approved isolated contexts used build `71784cd846833503fd8ed5e3d22ced5d97794898` throughout the run. Opening and closing health and readiness returned HTTP 200. The generated public contract at the observed build matched the canonical artifact and SDK pin. The app used a supervised Linux CLI worker, qualified native cURL and one disposable application-owned PostgreSQL 18.7 primary with fsync and synchronous commits.

The original admission used a stale full-scope key and returned HTTP 401 `invalid_api_key`. The run stopped before business dispatch. Independent review approved reuse of a previously verified key in the same role and a stronger targeted SQL check in place of one operational list read. The correction preserved the prior three GETs in the budget. The corrected credential and the four other trusted roles verified live. No new keys were issued.

- Three SDK-side rejections produced zero POSTs and zero committed permits. The three server-side controls returned HTTP 403 with `auth_context_mismatch`, `auth_context_mismatch` and `operational_key_required`. Independent baseline, immediate and settled observations each covered 33 scoped ledger projections and 21 exact reference counts. They showed zero rejected business, governed economic job or job-item changes. Existing Customer VAT timestamp refreshes were reconciled row by row.
- The merchant transaction committed one sale intent alongside its application row. After the local acknowledgement was withheld, re-admission returned the same job. The approved hosted receipt fault intercepted the durable success transition after a real validated HTTP 201 sale response. The original permit remained charged with `outcome_unknown` and the dependent refund remained blocked. The observer separately verified the exact retained revision and the cross-account read denial.
- The independent reviewer approved one exact frozen-byte replay after verifying the original committed permit, request identity, retained UUID and unchanged binding. The worker used the separately verified replacement credential within the ten-minute cutoff, original job age and approved test window. The HTTP 200 duplicate returned the same UUID and revision. Independent snapshots showed zero additional economic effects or processing input before the linked HTTP 201 refund.
- The settled observations found exactly one sale and one linked partial refund. Taxable, source VAT and gross values were 10000, 550 and 10550 EUR minor units for the sale and -2000, -110 and -2110 for the refund, at scale 2. Both entered Customer VAT review and were excluded from OSS. Included totals remained unchanged. Registration blockers and the informational report's filing restrictions remained in force.
- The physical audit recorded 34 GET and six POST dispatches. Independent ingress matched all six POSTs and 32 GETs. The collector filters two successful health probes, which were separately recorded with the verified build and service status. The app retained two successful receipts and one audited retry, with zero active worker leases. The disposable primary was stopped after its private backup was verified.

The original admission failure, recovery approval, pre-replay decision and 223-file final capture remain in private evidence storage. Only the sanitized acceptance scope appears here. [Independent verification and integration record](https://github.com/VAT-Engine/sdk-php/pull/16)

## Supported operation and recovery

The reference profile is an application-owned PostgreSQL 18 single primary with logged relations, verified local durability and supervised Linux CLI workers. The application owns backups, fencing, disaster reconciliation and credential resolution. Keep automatic ambiguous continuation disabled. Establish remote acceptance independently and bind any manual replay to the exact retained request, trusted binding, attempt, current candidate and persisted retry limits. Recover supported backup and upgrade paths through the qualified operator workflow. [PostgreSQL adapter operations](../packages/durable-postgres/README.md#operational-recovery-and-retention)

The one-shot pilot cutoff is a client policy. Gate B carries no guaranteed backend replay TTL or automatic HA failover qualification. Committed supply receipts establish persistence. Informational Customer VAT and OSS projections preserve backend conditions and restrictions, with statutory filing authority outside the accepted scope.
