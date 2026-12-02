# VAT Engine Durable PostgreSQL for PHP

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

Stop existing writers before applying schema migration 2 with the migration role. The adapter verifies its schema version on access. Give the worker role `SELECT` on the existing durable tables and only the write privileges needed for its queue operations. Worker transitions update `worker_configuration`, `jobs`, `series` and `dispatch_attempts` and insert dispatch attempts and receipts. Keep DDL and recovery privileges with a separate operator. Only this PHP adapter may own the schema.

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

An unresolved attempt stays charged. A terminal response or an unverified outcome can require attention without releasing dependent work. The queue retains exact frozen bytes, economic identities, accepted receipt proofs and attempt records. Operational reconciliation, compaction, full restore and rollback qualification belong to the subsequent milestone. Hosted qualification remains separate from the local fault suite.
