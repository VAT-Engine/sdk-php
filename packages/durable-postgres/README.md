# VAT Engine Durable PostgreSQL for PHP

Qualified local version: `vat-engine/durable-postgres@0.1.0-alpha.2`. This is an opt-in package. Install the verified Direct RC1 and both matching optional ZIPs using the [local archive instructions](https://github.com/VAT-Engine/sdk-php/blob/main/MD/GUIDE.md#install-from-local-archives). Packagist publication is pending. [PHP SDK guides](https://github.com/VAT-Engine/sdk-php/blob/main/MD/WORKFLOWS.md)

The application owns the queue database, roles and transaction settings. Use a single application-owned PostgreSQL 18 primary with logged relations, effective `fsync=on`, verified local durability and storage that honors flushes. Connect only to the independently trusted primary. The adapter verifies its expected database name and enrolled store UUID. Operators must distinguish restored copies and route exclusively to the authoritative primary.

Use a separate migration role to bootstrap the fixed `vat_sdk_durable` schema with `migrate()` and a trusted store UUID. Repeat bootstrap verifies the identity and schema version. Run application traffic on a least-privilege role with access to the existing store and no schema or configuration changes. Use nonpersistent `pdo_pgsql` connections with exceptions and native prepares. The provider owns connection establishment and stalled client-I/O bounds. The adapter sets transaction-local lock and statement bounds of 1 and 5 seconds and enforces local WAL flush on commits it owns.

## Atomic merchant outbox

```php
use VatEngine\Durable\SupplyIntent;
use VatEngine\DurablePostgres\PostgresStorage;

// The application supplies a trusted binding, primary connection factory and store identity.
$queue = new PostgresStorage($connectToPrimary, $databaseName, $storeId);
$queue->enroll($binding); // Explicit configuration, outside the business transaction.

$intent = SupplyIntent::capture($transactionTimeSupply);
$pdo = $connectToPrimary();
$pdo->beginTransaction();
try {
    $pdo->exec("SET LOCAL lock_timeout = '900ms'");
    $pdo->exec("SET LOCAL statement_timeout = '3s'");
    $pdo->exec("SET LOCAL synchronous_commit = local");
    $recordMerchantEvent($pdo);
    $pending = $queue->enqueueWithin($pdo, $binding, $intent);
} catch (Throwable $failure) {
    // Surface rollback failure as unknown. Do not reuse the connection in that case.
    if (!$pdo->rollBack()) {
        throw new RuntimeException('Merchant transaction rollback is unconfirmed');
    }
    throw $failure;
}

// The enqueue result is provisional until this qualifying caller-controlled COMMIT.
if (!$pdo->commit()) {
    throw new RuntimeException('Merchant commit outcome is unconfirmed');
}
```

The same active `READ COMMITTED` connection must hold the merchant write and enqueue. The adapter checks effective settings and uses a savepoint. Keep qualifying durability through COMMIT. Use only one binding per merchant transaction, or take binding locks in consistent order across the application. Reserve a short transaction with no network calls. Connection or savepoint uncertainty requires outer rollback or reconciliation and retirement of the handle.

If the commit acknowledgement is lost, the application must reconcile its own merchant event before retrying it. Use a fresh authoritative connection with the same immutable supply intent and binding to recover the queue identity. Repeating `enqueue()` returns the existing job after a qualifying commit or admits it once if the original admission rolled back. An asynchronous caller commit violates the storage contract and requires separate reconciliation. For a separate merchant database, persist the event and intent in its own durable outbox and acknowledge the relay only after confirmed queue admission.

## Supervised CLI worker

Stop existing writers before applying schema migration 3 with the migration role. The adapter verifies its schema version on access. Give the worker role `SELECT` on the existing durable tables and only the write privileges needed for its queue operations. Worker transitions update `worker_configuration`, `jobs`, `series`, `bindings` and `dispatch_attempts` and insert dispatch attempts and receipts. Keep DDL and recovery privileges with a separate operator. Only this PHP adapter may own the schema.

```php
use VatEngine\Durable\Worker;

$worker = new Worker(
    $queue->workerStore(),
    [$binding],
    $resolveCredential,    // fn(string $reference, int $deadlineNs): ?string
    $supervisorAllowsWork // fn(): bool, a nonblocking local admission check
);

// Invoke $worker->stop($drainMilliseconds) from the application's shutdown handler.
$worker->start();
```

The credential provider must enforce the supplied absolute monotonic deadline. It returns an ephemeral key for the exact reference. Use the qualified 64-bit Linux CLI profile and Direct SDK cURL resolver safeguards. Worker construction rejects an unqualified Direct cURL runtime with `worker_transport_unqualified` before any queue work. The supervisor must bound connection and client I/O stalls, keep clocks within the qualified allowance and fence workers before a host suspend, restore or unsupported clock event. Start fresh workers after verified reconciliation. A local lease cannot recall an in-flight HTTP request.

When the worker detects an exhausted Direct resolver budget, `start()` stops claiming and returns. The current job follows the existing retry and fencing rules. `stopReason()` returns `resolver_budget_exhausted`, and the same reason goes to the optional sanitized diagnostic observer. Replace the exhausted CLI process to restore claims.

Each worker holds one claim at a time. Peers on the same store must agree on `Execution`. Defaults include a 24-hour age cap, ten POST permits, twenty preflight starts, 1–300 second jittered backoff and four shared active leases. The original 30-second invocation deadline includes the preflight and permit exchanges. The worker reserves a 5-second preflight budget, 5-second permit confirmation budget and 5-second lease margin. The 60-second lease is checked and renewed before permit issuance. PostgreSQL time, commit acknowledgement latency and the original monotonic deadline constrain each send. `Retry-After` can defer an eligible retry until its stored minimum or stop automatic continuation if that minimum exceeds the job horizon.

An unresolved attempt stays charged. A terminal response or an unverified outcome can require attention without releasing dependent work. The queue retains exact frozen bytes until explicit delivered-payload compaction. The [Gate B record](https://github.com/VAT-Engine/sdk-php/blob/main/MD/PHP_12_GATE_B.md) identifies the exact archives and deployment qualified for the CORE-only pilot.

## Operational recovery and retention

Obtain `PostgresOperations` with `$queue->operations($execution)` on a dedicated operator connection using the same execution bounds as the workers. Give that role access to inspect retained rows and insert audit actions. Restrict store-generation changes, backup and restore to authorized operators. Applications must authenticate their operators and verify independent evidence before calling these commands. `OperatorAction` records unique opaque IDs for the action, actor and private evidence. Repeating an identical committed action is idempotent. Reusing the ID for a different action fails.

`inspect()` reports bounded state, a stable reason, uncertainty, preflight and permit counts, and the next due time in epoch milliseconds when applicable. It verifies retained integrity and puts the binding on hold if corruption is detected. `statistics()` covers a capped sample of at most 10,000 jobs, with `sampled` and `truncated` reporting its coverage. `oldestPendingAgeMs` uses PostgreSQL time and covers sampled jobs that have yet to reach `delivered`, including held and failed jobs. It is `null` when the sample has no pending job. Status and statistics omit credentials, raw context IDs, bodies and server error detail.

Use `pause()` on eligible work with no active lease. `retry()` on known-unsent work schedules an authorized attempt within the original limits. An uncertain outcome requires a `ManualReplay` that binds the independently reviewed policy, original attempt, exact request digest, current `candidateSha256` and explicit cutoff. The candidate digest ties the review to the current generation, state and charged budgets. The operation retains prior uncertainty and any stored Retry-After floor, and bounds the cutoff by the original job-age budget, the approved policy window measured from the first permit and any previously retained continuation cutoff. The authorization is consumed by one committed POST permit. An unresolved replay requires fresh reviewed evidence. This client policy establishes no server replay TTL. A permanent remote rejection remains terminal.

Use `recoveryCandidate()` to identify the exact unresolved attempt and request digest. When independent CORE evidence establishes that this exact request was accepted, `reconcile()` records validated receipt fields against that attempt without sending. The sealed receipt releases dependent corrections only after verification. An unproved or incompatible receipt leaves the job unresolved.

`compact()` works on verified delivered jobs. It replaces the retained payload with versioned integrity-bound projections, preserving the original admission identity, economic facts, correction anchor, digest, revision watermark, accepted receipt and all attempts. Schedule explicit compaction under your retention policy after retaining any raw payload required for your audit. The storage adapter has no automatic identity, receipt or evidence purge. Digests detect inconsistent retained data and do not authenticate arbitrary coordinated database rewrites.

Corrupt or unsupported retained data can be quarantined under the binding lock using `quarantine()`. The persisted hold blocks new admissions and claims for that binding. Other bindings remain eligible. The retained registration verifies the lookup key, event type, correction anchor and sale family before admitting a later revision. `releaseAdmissionHold()` requires a reviewed action and a complete bounded verification of the retained namespace. A caller-owned transaction still controls whether its own observation and hold commit. Explicitly record the hold with the operator workflow if the caller rolls back. Preserve the affected data for reconciliation.

### Upgrade and rollback

Schema 2 belongs to the earlier alpha.1 release candidate. The qualified alpha.2 reference storage uses schema 3. Fence admissions and existing workers, verify the application backup and then run `migrate()` against the authoritative primary. Before committing the backfill, migration verifies historical canonical intents, comparison digests, correction anchors, families, frozen requests and retained receipts. It checks revision watermarks and charged permit counts against retained attempts. Active leases, unverifiable records or exceeding the verification bounds (10,000 bindings, 10,000 jobs, a ten-second verification loop and existing statement timeouts) abort the transaction. Keep the old runtime fenced until the original evidence has been independently reconciled.

Upgrade both opt-in packages together. The alpha.2 PostgreSQL adapter requires Durable alpha.2 or a compatible later version. The upgrade keeps previously frozen requests in wire format 1 with their original bytes and headers. First freezes use format 2, which puts the Source Profile first while preserving exact numeric tokens and nested bytes. New and previous packages reject an incompatible store on ordinary operations. An interrupted migration rolls back to schema 2 with the pre-upgrade bytes. Software rollback requires a verified compatible backup, both generations fenced and evidence covering admissions, permits and effects since the snapshot.

### Backup and restore

Restrict this procedure to one application-owned PostgreSQL 18 primary. Fence all admissions and outbound workers before establishing the final authoritative inventory. Use `captureRecoveryInventory()` against the independently trusted, fenced source, or use independently retained authoritative evidence of the final inventory. Capture verifies or initializes the worker execution identity. Use the same execution configuration on the restored primary. Keep the digest, its provenance, archive checksum, snapshot point and any later admissions, permits and CORE outcomes in authenticated private evidence. An inventory captured only from the restored database cannot establish completeness. The digest covers all enrolled bindings and holds, series identities and watermarks, jobs, charged preflights and permits, and the worker execution identity. The SDK bounds the inventory to 50,000 rows and applies the configured statement timeout.

Restore into an isolated database and apply `beginRecovery()` before any application traffic. It fences the old generation, pauses all claims and admission, and retires outstanding replay authorizations. Reconcile already accepted attempts using independently correlated read-only CORE evidence. For restored jobs without any retained permits, verify that they were unsent before releasing them through `reviewRestoredJob()`. The inventory requires their original due time and retry ordinal, including any persisted Retry-After floor, to match the fenced source. Unproved jobs remain in `outcome_unknown` and can subsequently be reconciled against an independently observed accepted attempt.

Pass the independently verified final inventory digest to `completeRecovery($recoveryId, $action, $fencedInventorySha256)` after every retained review has a disposition. A missing or mismatched inventory keeps the entire store fenced, including across restart. The supported restore must retain every authoritative admission and charged permit even when a receipt was recorded after the snapshot. If the required inventory is unavailable, or a job or permit is missing, keep the store fenced and obtain a more complete authoritative backup. The SDK provides no reconstruction of lost jobs or budgets. Resume with fresh workers only after successful completion. The supported profile is a single writer on a continuously running host. [PostgreSQL 18 backup](https://www.postgresql.org/docs/18/app-pgdump.html) · [PostgreSQL 18 restore](https://www.postgresql.org/docs/18/app-pgrestore.html)
