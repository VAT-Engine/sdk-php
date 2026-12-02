<?php

declare(strict_types=1);

namespace VatEngine\DurableQualification;

use PDO;
use VatEngine\Durable\Binding;
use VatEngine\Durable\Claim;
use VatEngine\Durable\Delivery;
use VatEngine\Durable\Execution;
use VatEngine\Durable\FrozenSupply;
use VatEngine\Durable\SupplyIntent;
use VatEngine\Durable\Worker;
use VatEngine\DurablePostgres\PostgresStorage;
use VatEngine\Sdk\Client\Environment;
use VatEngine\Sdk\Transport\CurlAdapter;
use VatEngine\Sdk\Transport\Invocation;

require getenv('PHP09_AUTOLOAD');
require __DIR__ . '/functions.php';
require __DIR__ . '/PermitFault.php';

$options = json_decode(file_get_contents($argv[1]), true, flags: JSON_THROW_ON_ERROR);
$binding = new Binding(
    $options['base'],
    $options['context'],
    Environment::Operational,
    $options['reference'],
    20,
);
$fault = (object) [
    'mode' => match ($options['phase']) {
        'after-grant' => 'pause',
        'renew-pause' => 'renew-pause',
        default => 'none',
    },
    'used' => !in_array($options['phase'], ['after-grant', 'renew-pause'], true),
    'marker' => $options['marker'],
];
$factory = static function () use ($fault, $options): PDO {
    $pdo = connect(PermitFault::class, role: 'vat_php09_runtime', database: $options['database']);
    $pdo->fault = $fault;
    if ($options['phase'] === 'claim-probe') {
        $marker = $options['marker'];
        file_put_contents($marker . '.tmp', $pdo->query('SELECT pg_backend_pid()')->fetchColumn());
        rename($marker . '.tmp', $marker);
    }
    return $pdo;
};
$store = new PostgresStorage($factory, $options['database'], STORE);
$execution = new Execution(...$options['execution']);
if ($options['phase'] === 'renew-pause') {
    $job = $options['claim'];
    $frozen = new FrozenSupply($binding, SupplyIntent::fromJson($options['intent']));
    $claim = new Claim($job['id'], $job['generation'], $job['epoch'], $job['owner'], $job['family'], 0, $frozen);
    check($store->workerStore()->renew($claim, $execution), 'delayed renewal committed');
    return;
}
if ($options['phase'] === 'claim-probe') {
    check($store->workerStore()->claim([$binding], $execution, null) === null, 'renewed slot remained occupied');
    return;
}
$paused = false;
$admission = static function () use ($options, &$paused): bool {
    if (!$paused && $options['phase'] === 'before-io') {
        $enteringTransport = false;
        $consumedPermit = false;
        foreach (debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS) as $frame) {
            $enteringTransport = $enteringTransport || ($frame['class'] ?? null) === Invocation::class;
            $consumedPermit = $consumedPermit
                || (($frame['class'] ?? null) === Delivery::class && $frame['function'] === 'send');
        }
        if ($enteringTransport && $consumedPermit) {
            $paused = true;
            stopSelf($options['marker']);
        }
    }
    return true;
};
$worker = new Worker(
    $store->workerStore(),
    [$binding],
    static fn(): string => 'synthetic-paused-worker',
    $admission,
    $execution,
    adapter: new CurlAdapter($options['ca']),
);
$worker->runOnce();
