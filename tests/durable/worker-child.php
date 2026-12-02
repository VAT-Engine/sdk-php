<?php

declare(strict_types=1);

namespace VatEngine\DurableQualification;

use PDO;
use VatEngine\Durable\Binding;
use VatEngine\Durable\Claim;
use VatEngine\Durable\Delivery;
use VatEngine\Durable\Execution;
use VatEngine\Durable\FrozenSupply;
use VatEngine\Durable\OperatorAction;
use VatEngine\Durable\SupplyIntent;
use VatEngine\Durable\Worker;
use VatEngine\DurablePostgres\PostgresStorage;
use VatEngine\Sdk\Client\Environment;
use VatEngine\Sdk\Client\WorkerResolverBudget;
use VatEngine\Sdk\Transport\CurlAdapter;
use VatEngine\Sdk\Transport\Failure;
use VatEngine\Sdk\Transport\Invocation;
use VatEngine\Sdk\Transport\TransportException;

require getenv('PHP09_AUTOLOAD');
require __DIR__ . '/functions.php';
require __DIR__ . '/PermitFault.php';

$options = json_decode(file_get_contents($argv[1]), true, flags: JSON_THROW_ON_ERROR);
$exhaustResolver = static function (): void {
    for ($i = 0; $i < 8; ++$i) {
        try {
            WorkerResolverBudget::dispatch(static fn() => throw new TransportException(Failure::Deadline, true, true));
        } catch (TransportException $error) {
            check($error->failure === Failure::Deadline, 'qualified synthetic Direct resolver-budget failure');
        }
    }
};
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
        'quarantine-pause' => 'quarantine-pause',
        'resolver-exhaustion-send' => 'observe-commit',
        default => 'none',
    },
    'used' => !in_array($options['phase'], [
        'after-grant', 'renew-pause', 'quarantine-pause', 'resolver-exhaustion-send',
    ], true),
    'marker' => $options['marker'],
];
if ($options['phase'] === 'resolver-exhaustion-send') {
    $fault->afterCommit = $exhaustResolver;
} elseif ($options['phase'] === 'resolver-exhaustion-preflight') {
    $exhaustResolver();
}
$factory = static function () use ($fault, $options): PDO {
    $role = $options['phase'] === 'quarantine-pause' ? 'vat_php11_operator' : 'vat_php09_runtime';
    $pdo = connect(PermitFault::class, role: $role, database: $options['database']);
    $pdo->fault = $fault;
    if (in_array($options['phase'], ['claim-probe', 'hold-enqueue'], true)) {
        $marker = $options['marker'];
        file_put_contents($marker . '.tmp', $pdo->query('SELECT pg_backend_pid()')->fetchColumn());
        rename($marker . '.tmp', $marker);
    }
    return $pdo;
};
$store = new PostgresStorage($factory, $options['database'], STORE);
$execution = new Execution(...$options['execution']);
if ($options['phase'] === 'quarantine-pause') {
    $store->operations($execution)->quarantine($binding, $options['jobId'], new OperatorAction(...$options['action']));
    return;
}
if ($options['phase'] === 'hold-enqueue') {
    $intent = SupplyIntent::fromJson($options['intent']);
    rejects('admission_held', static fn() => $store->enqueue($binding, $intent));
    return;
}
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
if ($options['phase'] === 'unqualified-native') {
    check(extension_loaded('curl') && !function_exists('curl_version'), 'isolated unavailable native capability query');
    rejects('worker_transport_unqualified', static fn() => new Worker(
        $store->workerStore(),
        [$binding],
        static fn(): string => throw new \RuntimeException('credential resolution must not run'),
        static fn(): bool => true,
        $execution,
    ));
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
$diagnostics = [];
$report = static function (string $reason, ?string $jobId) use (&$diagnostics): void {
    $diagnostics[] = [$reason, $jobId];
};
$worker = new Worker(
    $store->workerStore(),
    [$binding],
    static fn(): string => 'synthetic-paused-worker',
    $admission,
    $execution,
    adapter: new CurlAdapter($options['ca']),
    diagnostic: $report,
);
if (str_starts_with($options['phase'], 'resolver-exhaustion-')) {
    $worker->start();
    check($worker->drained() && $worker->stopReason() === 'resolver_budget_exhausted', 'retired worker reports why');
    check($diagnostics === [['resolver_budget_exhausted', $options['firstJob']]], 'one sanitized retirement signal');
    $replacementInSameProcess = new Worker(
        $store->workerStore(),
        [$binding],
        static fn(): string => 'synthetic-restarted-worker',
        static fn(): bool => true,
        $execution,
    );
    check(!$replacementInSameProcess->runOnce(), 'another worker object cannot reuse exhausted native process');
    return;
}
$worker->runOnce();
