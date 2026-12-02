# ADR 0001 · PHP durable delivery

**Status** · Independently accepted for PHP-08, including both P2 amendments. The approved tree `820899daa59e151f3aae1b8d1d1a4f3a640678dc` was integrated at `32a56bba1ebd81d2ee6b29449db4019b33a32ca2` and passed merged-main CI and CodeQL. [SDK #12](https://github.com/VAT-Engine/sdk-php/pull/12)

## Baseline and scope

Adopt the storage and delivery invariants in the accepted [JavaScript storage ADR][js-storage], [supply ADR][js-supply] and [Gate B evidence][js-gate-b]. The [neutral durable v1 corpus][neutral] is the contract for shared conformance. The [PHP execution profile][profile] adds observations where the PHP runtime and its database driver affect those invariants.

Initial durable work covers committed sales and supported corrections through `POST /v1/supplies` in the operational environment with `full` scope. Trusted context, CORE business rules, exact financial values and replay eligibility remain authoritative. Calculations, filing, authority-backed workflows and external commerce integrations are outside this delivery scope. JavaScript qualification establishes the reference requirements. PHP earns its own adapter, worker, upgrade and hosted evidence before claiming Gate B.

## Store and Composer boundaries

| Candidate | Decision |
| --- | --- |
| Application-owned PostgreSQL 18.x | First reference adapter. Unique constraints and transactions support atomic intent registration, a shared merchant transaction, fenced leases and independently observed recovery. Use logged tables, `fsync=on`, synchronous local commit and one authoritative writable primary. Require backup, restore drills and reconciliation before worker restart on restored state. [WAL settings][pg-wal] |
| SQLite WAL | Viable for a qualified single-host topology. Its single writer, same-host WAL requirement and atomicity boundary across databases require a separate claim, contention and restore design. Defer. [SQLite WAL documentation][sqlite] |
| Redis | A separate store would need an application outbox, a reviewed AOF/fsync and no-eviction policy, recovery of uncertain writes and independently verified fencing and retention. Persistence and atomic commands in Redis cannot commit a merchant SQL transaction. Defer. [Redis persistence documentation][redis] |

The consuming application owns the store, roles, migrations, backup and I/O budgets. Never use the VAT Engine service database for queue state. The reference topology has no automatic HA failover. A restore stops and externally fences old workers, then requires reconciliation of post-restore-point effects on the authoritative primary before reopening claims. An in-memory implementation can serve controlled tests only.

| Composer package | Responsibility |
| --- | --- |
| `vat-engine/sdk` | Root Direct package. Preserve the accepted RC1 and its dependency and distribution boundaries. |
| `vat-engine/durable` | Opt-in datastore-independent intent, queue and worker interfaces. Reuse an explicitly supported version of Direct for exact wire validation and protected, operation-restricted execution. |
| `vat-engine/durable-postgres` | PostgreSQL mappings and migrations, with `ext-pdo` and `ext-pdo_pgsql` here. Take an application-provided connection factory or an existing transaction on the same connection. No connection discovery. |

The SDK repository stays authoritative. Independently versioned read-only distribution mirrors remain a release-preparation decision. PHP-09 must verify independent Direct, Durable and adapter installation boundaries. Keep the optional adapter and its extensions out of Direct source/dist exports. Composer platform requirements describe installed extensions. They do not qualify the actual runtime or driver behavior. [Composer platform packages][composer-platform] · [Composer source and dist][composer-dist]

## Atomic enrollment, enqueue and outbox

An enrolled binding fixes the normalized HTTPS origin and base path, independently trusted account context, environment and an opaque credential reference. Enqueue uses that enrollment offline, with no credential fetch or HTTP. Verify the same binding and operation scope before every attempt. Resolve the reference once per invocation, perform a fresh trusted-context check with that credential, and send the context assertion using the same key. A rotated key can proceed after matching the same enrollment. A candidate credential cannot establish a trusted binding, and retries cannot change account, environment or deployment. Separately observe zero POSTs on failed client preflight and zero business effects or jobs after rejected server assertions.

At intake apply the backend's Go whitespace trim to the three supply references before the 160-byte limit and identity comparison. Reject invalid UTF-8 and embedded NUL. Keep the original internal case, whitespace and Unicode code points. Use an explicit absence discriminator for a sale's optional event reference. The series key combines the binding, exact decimal Source Profile ID, order, line and event discriminator. The dedupe key adds the positive signed int64 revision. Equality also compares the canonical intent, including omitted, null and false values. A matching repeat returns the same committed job even at capacity.

Atomically register the series event type and original-sale anchor before selecting a family. A correction anchors to the exact original sale job/revision under the same binding and Source Profile, with compatible currency, supply kind and chronology. Derive the family guard from the stable sale series with no revision or remote UUID. Reject competing series types and anchors, including later revisions, before the contender takes a different family guard. Persist the admitted order and dispatch high-water mark. Unseen lower revisions cannot pass an already authorized higher one. Unresolved predecessors block dependent work, while independent families can progress.

Capture dates, currency, scale, amounts, evidence and explicit supplier establishment/dispatch facts at the merchant event. Verify effective presence after backend-compatible normalization, including whitespace-only country values. An unavailable historical fact that the backend would obtain from mutable profile defaults holds the job for review. A current profile read cannot reconstruct a fact or make the first POST conditional on that profile version.

The adapter must expose atomic transitions, rather than a generic CRUD interface. Use `READ COMMITTED`, unique insertion and a fresh authoritative read of the winning row when an insert loses the conflict. Keep the shared order of binding/capacity, series registration and invariant comparison, family, ordering, then job and attempt. Worker transitions acquire the common worker configuration guard first when they change active slot ownership. The claim scan may skip locked candidates. Recheck ordering, slot and family ownership in the transaction before granting a lease. [PostgreSQL transaction visibility][pg-isolation] · [PostgreSQL locking clauses][pg-select]

### PostgreSQL commit durability

Qualify the application-provided endpoint as the enrolled, authoritative PostgreSQL 18 primary with storage that honors flushes. Require a writable transaction on a server out of recovery and use logged persistent relations for authoritative queue state. Validate relation persistence during schema qualification and after layout changes. A shared merchant transaction must also use logged relations for the business facts and intent it commits together. Confirm effective `fsync=on` on the actual primary used for writes. The operator must keep it enabled throughout qualified operation and fence writers and workers before changes to the store or its durability settings. Read-only and recovery checks help reject unsuitable connections. Authority also requires matching the independently configured primary and store identity. If the required identity, persistence or setting cannot be verified, stop before authoritative writes or dispatch. The guarantee is local WAL durability on that primary. [WAL settings][pg-wal] · [PostgreSQL recovery status][pg-recovery]

PostgreSQL applies the effective `synchronous_commit` setting at commit time. A server default or a pre-transaction observation cannot establish it because a transaction can override it with `SET LOCAL`. Require a mode that waits for local WAL flush. PostgreSQL 18's `local`, `on`, `remote_write` and `remote_apply` modes meet that requirement. Reject `off` and any unrecognized or unreadable setting. [Asynchronous commit][pg-async-commit] · [SET and SET LOCAL][pg-set]

- **Adapter-owned transaction.** Use a fresh usable, nonpersistent PDO handle for the verified primary, with exceptions and native prepared statements. Apply transaction-local lock and statement bounds. Set `SET LOCAL synchronous_commit = local` in the same transaction for enqueue, claim and lease changes, dispatch permits, receipts and every other authoritative state write. This overrides an asynchronous connection default without changing the session default. Verify the effective setting before authoritative writes and before issuing COMMIT, including after any savepoint rollback. Return a committed result only after a confirmed commit or authoritative reconciliation under the durability contract. A permit or receipt cannot authorize a send or release a dependency until that boundary is satisfied.
- **Caller-owned transaction.** Use the caller's active PDO connection against the same primary and database as the merchant write. Read the actual transaction's isolation, lock and statement timeouts and effective `synchronous_commit` before admission. Require a positive lock timeout smaller than the statement timeout, both within adapter bounds. Reject a nonqualifying setting, including a transaction-local override to `off`, before writing any enqueue state. The adapter leaves caller settings and the outer transaction intact. It returns a provisional enqueue result, even if it successfully releases its savepoint. The caller owns the actual COMMIT or ROLLBACK and must preserve a qualifying durability setting through COMMIT, including across caller-issued changes and savepoint rollbacks. The SDK cannot guarantee this future commit or infer it from `inTransaction()`, savepoint release or visibility alone. If a violation is discovered, stop treating the affected work as confirmed durable and require reconciliation. A row made visible by asynchronous commit does not establish a local WAL flush.
- **Separate merchant store.** Commit a merchant row and its immutable intent in one local durable outbox transaction. The relay marks the outbox complete only after authoritative observation of the matching durably committed queue job. A lost relay acknowledgement is recovered by the same admission identity. There is no distributed transaction.

A caller savepoint may isolate a definite enqueue failure only after successful rollback to and release of that savepoint. If savepoint recovery cannot be confirmed, fail closed, require the caller to roll back the outer transaction and discard the uncertain connection. Never proceed as if the failed enqueue were rolled back. For an adapter-owned failure, verify rollback before reporting a definite failure. If rollback or COMMIT is uncertain, report an unknown transaction outcome, discard the handle and stop advancement. Reconcile from a fresh authoritative connection with the exact original admission or attempt identity after the original transaction resolves under the corresponding locks and uniqueness rules. No result or dispatch is authorized by an unlocked read or an assumed rollback.

Lock and statement timeouts bound their respective PostgreSQL waits. Bound connection establishment and stalled client I/O independently with the qualified connection profile and process supervision. An expired or unverifiable database operation never grants new dispatch. PDO timeout flags and PHP execution-time limits alone do not prove an end-to-end deadline. [PDO transactions][pdo-transaction] · [PostgreSQL client timeouts][pg-timeouts]

## Exact v1 data and compatibility

Use the shared domain prefixes and canonical metadata for the intent and request digests. The envelope keeps the historical durable contract SHA-256 `55486627750498566b07bfb09941ffaea5772fe06657879ce6793c86f8d0502e`. The current CORE description-only pin is `d77c47d69b3bc81b1e169265e12b0d3304e8cef40865b2f0f90432242326e127`. Only these qualified digests can share v1. A later pin must undergo a separate compatibility review.

Preserve canonical UTF-8 key order and exact numeric tokens, absence, null and false. Persist the immutable intent and its version before claiming work. Store the frozen method, destination, base path, path, empty query, semantic headers and original request bytes with length and digests before dispatch. The correction's wire UUID materializes only from an integrity-verified successful receipt of the anchored sale. Preserve the receipt revision's wire string, exact decimal ID projections and signed int64 values through PHP, PDO and PostgreSQL. No float conversion or JSON re-encoding of a stored HTTP body.

For the first adapter, use `bytea` with bounded hex parameters and reads via `decode(..., 'hex')` and `encode(..., 'hex')`. This yields a deterministic text boundary even when PDO returns raw bytea as a stream. Bound the text projection to twice the byte bound before decoding and verify the decoded byte length and digest. Keep indexed revisions in PostgreSQL `bigint` with canonical decimal text at the driver boundary. The neutral corpus and PHP profile test the representation, including values above JavaScript's safe integer range. [PDO PostgreSQL driver][pdo-pgsql] · [PostgreSQL binary functions][pg-binary]

Envelope, normalization, intent, wire, receipt proof and adapter layout each keep their own compatibility identity. Shared golden bytes and semantics do not qualify sharing tables, locks, row layouts, migrations or live worker ownership between PHP and JavaScript. Isolate PHP's adapter namespace. Upgrades and rollback require a version-specific reader/writer matrix before mixed-version claims open. For an incompatible layout, stop admission and claims, drain or classify sends, verify a backup and run a fenced, transactional or resumable migration. Roll back software only while it can still read the authoritative store. Unknown or invalid records enter quarantine without dispatch or silent repair. [Shared corpus][neutral]

## Worker, permits and retry ownership

Use one operation at a time in each supervised 64-bit Linux CLI worker process, with bounded drain. Web requests can enqueue, including within a qualified caller transaction. Reuse the Direct SDK's accepted transport admission, TLS, redirect rejection, cancellation, strict context and native resolver limits. In PHP-10, qualify a narrow bridge for exactly one frozen supply request with nested retries disabled. The bridge cannot expose unrestricted raw sends or make blocking storage calls from a cURL callback. Gate A's Direct artifact is not a worker qualification.

Claim, renewal and lease-slot decisions share the same transactional guard so a renewal committed late cannot race a claim above the active lease limit. Charge a slot from claim through completion. Every transition checks ownership, generation and epoch against authoritative PostgreSQL time sampled after required locks. Release the database transaction and locks before credential lookups or HTTP. [PostgreSQL clock functions][pg-time]

### Lease clock and supported execution profile

Evaluate the 15-second renewal schedule at worker-controlled checkpoints. Before granting a permit, require an authoritative lease covering the remaining invocation plus the 5-second margin. The bounded in-flight call can pass a renewal checkpoint while blocked. PHP-10 must establish the bounds with stalled PDO and native transport operations. If they cannot be established, the synchronous profile remains unqualified.

Use a 64-bit Linux CLI build whose PHP monotonic clock uses `CLOCK_MONOTONIC`. Qualify bounded relative clock drift and continuously running worker and primary hosts. The supported profile excludes host or VM suspend/resume, snapshot rewind and clock discontinuities that can invalidate elapsed-time bounds. Process `SIGSTOP` on a running host exercises process scheduling stalls only. It does not qualify host suspension, whose duration Linux excludes from `CLOCK_MONOTONIC`. [PHP monotonic timing][php-time] · [PHP POSIX clock source][php-clock-source] · [Linux clock semantics][linux-clock]

For planned suspension or clock maintenance, stop claims, fence dispatch and drain or stop the affected workers before the event. An unsupported or unverified clock event requires supervised fencing. Keep outbound dispatch blocked, terminate affected processes without relying on resumed worker code, and verify that the old processes and their ownership are fenced. Reconcile unresolved permits and sends on the authoritative primary and establish a fresh ownership fence before starting fresh workers on a verified clock. Never resume pre-event invocations. Deploy only where the supervisor can enforce this stop-and-restart boundary. An uncontrolled event outside that profile can leave remote effects uncertain.

### Single-use permit and deadline

Reserve at most one permit by the exact binding, job, store generation and lease epoch. The permit also records its lease owner, attempt identity and frozen request digest. Persist a fixed send deadline constrained by the invocation, lease, job-age cap and any replay horizon. A lost COMMIT acknowledgement requires reconciliation under the same family and job locks on a fresh primary connection. Only the original live invocation holding the verified credential may consume the reconciled matching permit, once. Authoritative absence after obtaining both locks establishes rollback and allows reissue of the same identity within the existing budgets. An unlocked or replica read, lock timeout, conflicting attempt or stale owner cannot authorize dispatch. Charge committed permits even if unused.

Convert the server bounds to a conservative local deadline. Record local monotonic time `t0` before the database exchange that will establish the permit or confirm its committed identity. Under the required locks obtain PostgreSQL `clock_timestamp()` as `S` and the earliest applicable server cutoff as `D`. Include the fixed permit deadline, lease expiry less its safety margin, job-age cap and any replay horizon. Project the cutoff as `t0 + floor(D - S) - clockAllowance` in consistent units, rounding down to local resolution and reserving a qualified allowance for relative clock drift and measurement uncertainty. Anchoring at `t0` charges the entire database exchange, including lock waits, query transit and any COMMIT acknowledgement latency. At acknowledgement and again at handoff, subtract the current monotonic time from the earliest of this cutoff, all prior established invocation bounds and the original local invocation deadline. A nonpositive or unverifiable remainder gives no send authority, even after a successful COMMIT. An observation after reconciliation can only further restrict that invocation. Renewal, reissuing a rolled-back permit, nested transport and the queue's retry loop cannot reset the original invocation or extend an issued permit. A later policy-authorized queue attempt has its own permit within the original job and replay budgets.

Prepare the transport and immutable arguments first. The last authoritative ownership proof comes from the committed permit, reconciliation or a fresh under-lock revalidation, with the projected cutoff still in effect. In the last synchronous worker-controlled step before calling the one-shot adapter, verify the confirmed permit, still-valid ownership and generation, same credential and request digest, cancellation, clock continuity and positive remaining deadline. Unverifiable ownership or time fails closed before consumption. Mark the live invocation's token spent immediately before handoff, with no blocking work between those steps. The transport checks cancellation and the same absolute deadline at entry and before initiating I/O, using only the remaining time. It cannot reset a timeout, mint another token or retry. A spent permit stays spent even if the handoff is interrupted.

If execution stalls after consumption or handoff without affirmative evidence that transport could not dispatch, retain possible remote persistence and leave the attempt unresolved. On completion, recheck current ownership, generation and epoch against PostgreSQL before a state transition. A stale completion cannot persist a receipt or release a dependency. A local fence cannot recall a handed-off request or rule out remote overlap after ownership expires.

On `201/imported` or `200/duplicate`, verify the full matching receipt and persist it atomically with the accepted attempt and a versioned integrity proof. The proof binds binding, job, attempt, request digest and receipt fields. Verify it on reads, repeat admission and dependent freeze. A lost, malformed or mismatched response can leave the outcome unknown. A syntactically valid substituted UUID must never release a correction.

The queue owns scheduling. Persist charged permits, context preflight starts, the retry ordinal, the selected retry time and unresolved uncertainty. Use the shared defaults, with reviewed overrides that preserve their consistency.

| Budget | Default |
| --- | --- |
| Job age and committed POST permits | 24 hours from enqueue and 10 permits |
| Preflight allowance | 20 persisted starts, at most 5 seconds each for resolution and one verification |
| Invocation | 30 seconds total including preflight, up to 5 seconds for permit reconciliation, and the remaining time for transport |
| Claim | 60-second lease, 15-second renewal checkpoint, 5-second safety margin, 4 active claims across workers |
| Scheduling | Exponential jitter between 1 second and `min(300 seconds, 2^retryOrdinal seconds)`. Honor a valid Retry-After as a later lower bound within the original horizon. |

The renewal checkpoint plus invocation and margin is 50 seconds, below the 60-second lease. Preflight and reconciliation together can take at most 10 of the 30 seconds. Persist schedules across worker restarts. Classify possible prior persistence separately from permission to retry. Definite eligible transient failures may retry. Redirects, undocumented or permanent outcomes, and contradictory context cannot automatically continue. Prior possible persistence stays recorded even when the last response is a definite rejection.

Automatic ambiguous replay is disabled. A deployment-specific continuation policy or audited manual reconciliation must independently establish retained acceptance or exact replay safety within its reviewed bound. There is no guaranteed server replay TTL. No new identity, dependency, bytes or budget can be substituted for an ambiguous prior send. Treat the fixture continuation policy as synthetic evidence only.

## Recovery, observability and qualification

Retain stable identity mappings, intent comparison digests, high-water marks, original sale facts, receipts and attempt history. Disable automatic identity and receipt purge. Compaction requires independently verifiable versioned retained metadata before a compacted job can participate in admission or dependencies. Quarantine detected corruption and hold new admission in the affected binding if uniqueness cannot be established. Resume only after reviewed and audited reconciliation. Retain unaffected bindings. Digests detect inconsistent retained data within the tested model. They do not attest authenticity against arbitrary database rewrites.

Expose bounded queue observations including oldest pending age, unresolved and permanent failures and actionable recovery reasons. Default diagnostics include only sanitized codes and bounded fields, with observers isolated from durable transitions. Never store raw credentials, construct logs from payloads, or expose private evidence through package files. App operators own access, backup protection, retention and trace redaction.

The first pilot uses an independent merchant consumer with its own PostgreSQL 18 primary. Capture a synthetic sale and linked refund through the app's outbox. First qualify local lost acknowledgement, outage, restore and upgraded-reader scenarios using a controlled HTTPS peer. The later authorized CORE pilot observes accepted sale, exact duplicate receipt and linked refund with three positive POSTs and two effects, unchanged bytes and one UUID for the sale. Independent observation distinguishes client denials, server denial effects and valid downstream processing. Hosted approval must name the deployment, criteria, evidence and request bounds. No hosted pilot is authorized here.

PHP-09 covers durable admission and transactions, PHP-10 execution and replay, PHP-11 operations and migration/restore, and PHP-12 deployment and independent acceptance. The PHP-08 approval covers the PDO boundary, synchronous lease profile and compatibility limit. Each subsequent implementation milestone requires its own runtime evidence.

[js-storage]: https://github.com/VAT-Engine/sdk-js/blob/2e7765abd7c7acc9a70d558ba9fc7eeb2796d943/MD/decisions/0003-durable-delivery-storage.md
[js-supply]: https://github.com/VAT-Engine/sdk-js/blob/2e7765abd7c7acc9a70d558ba9fc7eeb2796d943/MD/decisions/0004-durable-supply-intent-and-dispatch.md
[js-gate-b]: https://github.com/VAT-Engine/sdk-js/blob/2e7765abd7c7acc9a70d558ba9fc7eeb2796d943/MD/GATE_B_QUALIFICATION.md
[neutral]: ../../contract/durable/v1/README.md
[profile]: ../../contract/durable/php/v1/README.md
[pg-wal]: https://www.postgresql.org/docs/18/runtime-config-wal.html
[pg-recovery]: https://www.postgresql.org/docs/18/functions-admin.html#FUNCTIONS-RECOVERY-CONTROL
[pg-async-commit]: https://www.postgresql.org/docs/18/wal-async-commit.html
[pg-set]: https://www.postgresql.org/docs/18/sql-set.html
[sqlite]: https://www.sqlite.org/wal.html
[redis]: https://redis.io/docs/latest/operate/oss_and_stack/management/persistence/
[composer-platform]: https://getcomposer.org/doc/articles/composer-platform-dependencies.md
[composer-dist]: https://getcomposer.org/doc/05-repositories.md
[pg-isolation]: https://www.postgresql.org/docs/18/transaction-iso.html
[pg-select]: https://www.postgresql.org/docs/18/sql-select.html
[pdo-transaction]: https://www.php.net/manual/en/pdo.transactions.php
[pg-timeouts]: https://www.postgresql.org/docs/18/runtime-config-client.html
[pdo-pgsql]: https://www.php.net/manual/en/ref.pdo-pgsql.php
[pg-binary]: https://www.postgresql.org/docs/18/functions-binarystring.html
[pg-time]: https://www.postgresql.org/docs/18/functions-datetime.html
[php-time]: https://www.php.net/manual/en/function.hrtime.php
[php-clock-source]: https://github.com/php/php-src/blob/PHP-8.5/Zend/zend_hrtime.h
[linux-clock]: https://man7.org/linux/man-pages/man3/clock_gettime.3.html
