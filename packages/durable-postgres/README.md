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

This milestone implements storage and enqueue only. Historical identities remain retained. Network delivery, receipt creation, permit consumption and hosted qualification are separate.
