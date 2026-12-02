<?php

declare(strict_types=1);

namespace VatEngine\DurableQualification;

use PDO;
use VatEngine\Durable\Binding;
use VatEngine\Durable\Execution;
use VatEngine\Durable\SupplyIntent;
use VatEngine\Durable\Worker;
use VatEngine\DurablePostgres\PostgresStorage;
use VatEngine\Sdk\Client\Environment;
use VatEngine\Sdk\Transport\CurlAdapter;

require $argv[2];
require __DIR__ . '/functions.php';
require __DIR__ . '/PermitFault.php';

$options = json_decode(file_get_contents($argv[1]), true, flags: JSON_THROW_ON_ERROR);
$database = $options['database'];
$binding = new Binding($options['base'], $options['context'], Environment::Operational, $options['reference'], 20);
$storage = new PostgresStorage(
    static fn(): PDO => connect(role: 'vat_php09_runtime', database: $database),
    $database,
    STORE,
);
$saleIntent = SupplyIntent::fromJson($options['sale']);
if ($options['phase'] === 'old-reader') {
    rejects('unqualified_store', static fn() => $storage->enqueue($binding, $saleIntent));
    return;
}
if ($options['phase'] === 'old-rollback-reader') {
    $job = $storage->enqueue($binding, $saleIntent);
    check($job->duplicate && $job->jobId === $options['existingJob'], 'old consumer reopens after DDL rollback');
    return;
}

if ($options['phase'] === 'interrupted-migration') {
    $migrator = new PostgresStorage(
        static function () use ($database, $options): PDO {
            $connection = connect(PermitFault::class, role: 'vat_php09_migrator', database: $database);
            $connection->fault = (object) [
                'mode' => 'migration-interruption', 'used' => true, 'marker' => $options['marker'],
            ];
            return $connection;
        },
        $database,
        STORE,
    );
    $migrator->migrate();
    throw new \RuntimeException('migration fixture must be terminated before COMMIT');
}

$migrator = new PostgresStorage(
    static fn(): PDO => connect(role: 'vat_php09_migrator', database: $database),
    $database,
    STORE,
);
$migrator->migrate();
$observer = connect(database: $database);
$observer->exec('GRANT USAGE ON SCHEMA vat_sdk_durable TO vat_php09_runtime');
$observer->exec('GRANT SELECT ON ALL TABLES IN SCHEMA vat_sdk_durable TO vat_php09_runtime');
$observer->exec(<<<'SQL'
    GRANT INSERT, UPDATE ON vat_sdk_durable.bindings, vat_sdk_durable.sale_families, vat_sdk_durable.series,
        vat_sdk_durable.jobs, vat_sdk_durable.worker_configuration, vat_sdk_durable.dispatch_attempts,
        vat_sdk_durable.receipts TO vat_php09_runtime
    SQL);
$storage->enroll($binding);
$sale = $storage->enqueue($binding, $saleIntent);
$refund = $storage->enqueue($binding, SupplyIntent::fromJson($options['refund'], $sale->jobId));
$worker = new Worker(
    $storage->workerStore(),
    [$binding],
    static fn(): string => 'synthetic-upgrade-key',
    static fn(): bool => true,
    new Execution(...$options['execution']),
    adapter: new CurlAdapter($options['ca']),
);
check($worker->runOnce(), 'exact previous package issued the first protected supply invocation');
file_put_contents($options['marker'], json_encode([
    'sale' => $sale->jobId,
    'refund' => $refund->jobId,
], JSON_THROW_ON_ERROR));
