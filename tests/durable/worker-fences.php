<?php

declare(strict_types=1);

namespace VatEngine\DurableQualification;

use PDO;
use VatEngine\Durable\Delivery;
use VatEngine\Durable\Outcome;
use VatEngine\Durable\SupplyIntent;
use VatEngine\Durable\Worker;
use VatEngine\DurablePostgres\PostgresStorage;

// All signals target a child process owned by this disposable qualification.
foreach (['after-grant', 'before-io', 'after-handoff'] as $phase) {
    $binding = $enroll('paused-' . $phase);
    $job = $storage->enqueue($binding, SupplyIntent::fromJson($vectors['sale']->inputBodyUtf8));
    $plan($binding, $phase === 'after-handoff' ? $emptyReply(-1) : $receipt($vectors['sale']->responses->accepted));
    $marker = "$directory/$phase.ready";
    $config = "$directory/$phase.json";
    file_put_contents($config, json_encode([
        'phase' => $phase,
        'base' => $base,
        'context' => $binding->identity()['contextId'],
        'reference' => $binding->credentialReference(),
        'database' => $database,
        'ca' => $directory . '/local.pem',
        'execution' => get_object_vars($execution),
        'marker' => $marker,
    ], JSON_THROW_ON_ERROR), LOCK_EX);
    $before = count($traffic());
    $process = proc_open([PHP_BINARY, __DIR__ . '/worker-child.php', $config], [1 => STDOUT, 2 => STDERR], $pipes);
    check(is_resource($process), 'spawn a worker process');
    $pid = proc_get_status($process)['pid'];
    $resumed = false;
    try {
        $limit = hrtime(true) + 2_500_000_000;
        do {
            $ready = $phase === 'after-handoff' ? count($traffic()) === $before + 1 : is_file($marker);
            if ($ready) {
                break;
            }
            usleep(2000);
        } while (hrtime(true) < $limit);
        check($ready, 'independent pause barrier ' . $phase);
        if ($phase === 'after-handoff') {
            signalProcess($pid, 'STOP');
            // Let the actual native I/O and lease budgets expire on the continuously running host.
            usleep(($execution->leaseMs + 200) * 1000);
            check($commands->claim([$binding], $execution, null) === null, 'expired uncertain send is held');
        } else {
            // The original elapsed deadline advances while the PHP process is stopped.
            usleep(($execution->invocationMs + 100) * 1000);
        }
        signalProcess($pid, 'CONT');
        $resumed = true;
        check(proc_close($process) === 0, 'isolated worker resumed and exited');
        $expected = $phase === 'after-handoff' ? 1 : 0;
        check(count($traffic()) === $before + $expected, 'expired original deadline prevented additional sends');
        $settled = $state($job->jobId);
        check($settled['permits'] === 1 && $settled['lease_owner'] === null, 'charged permit and released claim');
        if ($phase === 'after-handoff') {
            check($settled['worker_state'] === 'outcome_unknown', 'stalled handed-off request remains uncertain');
        }
    } finally {
        if (!$resumed && is_resource($process)) {
            proc_terminate($process, 9);
            proc_close($process);
        }
    }
}
echo "SIGSTOP before consumption, before native I/O and after handoff preserved original deadlines\n";

$binding = $enroll('renewal-commit-race');
$renewedIntent = namedSale($rawSale, 'renewed-slot');
$storage->enqueue($binding, $renewedIntent);
$storage->enqueue($binding, namedSale($rawSale, 'second-slot'));
$renewed = $commands->claim([$binding], $execution, null);
$other = $commands->claim([$binding], $execution, null);
check($renewed !== null && $other !== null, 'both store slots occupied');
$storage->enqueue($binding, namedSale($rawSale, 'waiting-for-slot'));
$pdo->prepare("UPDATE vat_sdk_durable.jobs SET lease_until=clock_timestamp()+interval '1500ms' WHERE id=?")
    ->execute([$renewed->jobId]);
$waitFor = static function (callable $condition, int $limitMs): bool {
    $cutoff = hrtime(true) + $limitMs * 1_000_000;
    do {
        if ($condition()) {
            return true;
        }
        usleep(1_000);
    } while (hrtime(true) < $cutoff);
    return false;
};
$concurrent = [];
try {
    foreach (['renew-pause', 'claim-probe'] as $phase) {
        $marker = "$directory/$phase.ready";
        $config = "$directory/$phase.json";
        file_put_contents($config, json_encode([
            'phase' => $phase,
            'base' => $base,
            'context' => $binding->identity()['contextId'],
            'reference' => $binding->credentialReference(),
            'database' => $database,
            'execution' => get_object_vars($execution),
            'marker' => $marker,
            'intent' => $renewedIntent->canonicalBody(),
            'claim' => [
                'id' => $renewed->jobId, 'generation' => $renewed->generation, 'epoch' => $renewed->epoch,
                'owner' => $renewed->owner, 'family' => $renewed->familyId,
            ],
        ], JSON_THROW_ON_ERROR));
        $process = proc_open([PHP_BINARY, __DIR__ . '/worker-child.php', $config], [1 => STDOUT, 2 => STDERR], $pipes);
        check(is_resource($process), 'spawn a renewal race participant');
        $concurrent[$phase] = $process;
        $markerWait = $phase === 'renew-pause' ? 1400 : 1500;
        check($waitFor(static fn(): bool => is_file($marker), $markerWait), 'race participant ready ' . $phase);
        if ($phase === 'renew-pause') {
            $oldLease = $pdo->prepare('SELECT lease_until <= clock_timestamp() FROM vat_sdk_durable.jobs WHERE id=?');
            check($waitFor(static function () use ($oldLease, $renewed): bool {
                $oldLease->execute([$renewed->jobId]);
                return $oldLease->fetchColumn() === true;
            }, 1900), 'old committed lease expired before concurrent claim');
        } else {
            $waiting = $pdo->prepare("SELECT wait_event_type = 'Lock' FROM pg_stat_activity WHERE pid=?");
            $childBackend = (int) file_get_contents($marker);
            check($waitFor(static function () use ($waiting, $childBackend): bool {
                $waiting->execute([$childBackend]);
                return $waiting->fetchColumn() === true;
            }, 450), 'claim is blocked on the shared transaction lock');
        }
    }
    signalProcess(proc_get_status($concurrent['renew-pause'])['pid'], 'CONT');
    foreach ($concurrent as $process) {
        check(proc_close($process) === 0, 'renewal and claim resolved without deadlock');
    }
    $active = $pdo->query('SELECT count(*) FROM vat_sdk_durable.jobs WHERE lease_until > clock_timestamp()');
    check((int) $active->fetchColumn() === 2, 'renewal did not over-admit shared slots');
    $commands->finish($renewed, null, new Outcome('fixture_complete'), $execution, null);
    $commands->finish($other, null, new Outcome('fixture_complete'), $execution, null);
} finally {
    foreach ($concurrent as $process) {
        if (is_resource($process)) {
            proc_terminate($process, 9);
            proc_close($process);
        }
    }
}
echo "delayed renewal COMMIT and independent claim shared the active slot guard\n";

$binding = $enroll('generation-fence');
$storage->enqueue($binding, namedSale($rawSale, 'prior-generation'));
$claim = $commands->claim([$binding], $execution, null);
check($claim !== null, 'claim under original generation');
$pdo->exec('UPDATE vat_sdk_durable.store SET generation=gen_random_uuid() WHERE singleton');
check(!$commands->renew($claim, $execution), 'prior store generation cannot renew');
check(!$commands->finish($claim, null, new Outcome('stale'), $execution, null), 'prior generation cannot complete');
$expired->execute([$claim->jobId]);
$fresh = $commands->claim([$binding], $execution, null);
check($fresh !== null && $fresh->generation !== $claim->generation, 'fresh generation required');
$commands->finish($fresh, null, new Outcome('fixture_complete'), $execution, null);

$binding = $enroll('supervised-lifecycle');
$storage->enqueue($binding, SupplyIntent::fromJson($vectors['sale']->inputBodyUtf8));
$storage->enqueue($binding, namedSale($rawSale, 'must-remain-queued-after-stop'));
$plan($binding, $receipt($vectors['sale']->responses->accepted));
$before = count($traffic());
$running = new Worker(
    $commands,
    [$binding],
    static fn(): string => 'synthetic-key-one',
    static fn(): bool => true,
    $execution,
    adapter: $adapter,
    diagnostic: static function () use (&$running): void {
        $running->stop(50);
    },
);
$running->start();
check(
    $running->drained() && !$running->runOnce() && count($traffic()) === $before + 1,
    'stop drains and prevents claims',
);
echo "store-generation fencing and supervised worker start, stop and drain verified\n";

$binding = $enroll('drain-before-preflight');
$queued = $storage->enqueue($binding, namedSale($rawSale, 'stopped-before-preflight'));
$polls = 0;
$controlled = new Worker(
    $commands,
    [$binding],
    static fn(): string => 'synthetic-key-one',
    static function () use (&$controlled, &$polls): bool {
        if (++$polls === 2) {
            $controlled->stop();
        }
        return true;
    },
    $execution,
    adapter: $adapter,
);
$before = count($traffic(false));
check($controlled->runOnce() && $controlled->drained(), 'cooperative stop while holding a fresh claim');
$deferred = $state($queued->jobId);
check(
    $deferred['worker_state'] === 'retry_scheduled' && $deferred['preflights'] === 0 && $deferred['permits'] === 0
    && $deferred['lease_owner'] === null && count($traffic(false)) === $before,
    'cooperative drain before preflight releases an unsent job without a charge or dispatch',
);
usleep(120_000);
$plan($binding, $receipt($vectors['sale']->responses->accepted));
check($worker($binding)->runOnce() && $state($queued->jobId)['worker_state'] === 'delivered', 'stopped job recovers');

$binding = $enroll('drain-before-permit-consumption');
$queued = $storage->enqueue($binding, namedSale($rawSale, 'stopped-before-send'));
$controlled = new Worker(
    $commands,
    [$binding],
    static fn(): string => 'synthetic-key-one',
    static function () use (&$controlled): bool {
        foreach (debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 6) as $frame) {
            if (($frame['class'] ?? null) === Delivery::class && $frame['function'] === 'send') {
                $controlled->stop();
            }
        }
        return true;
    },
    $execution,
    adapter: $adapter,
);
$plan($binding, $receipt($vectors['sale']->responses->accepted));
$before = count($traffic());
check($controlled->runOnce() && $controlled->drained(), 'cooperative stop while holding a committed permit');
$deferred = $state($queued->jobId);
check(
    $deferred['worker_state'] === 'retry_scheduled' && $deferred['permits'] === 1
    && $deferred['lease_owner'] === null && count($traffic()) === $before,
    'cooperative drain before consumption preserves the charged permit and avoids POST',
);
usleep(120_000);
check($worker($binding)->runOnce() && $state($queued->jobId)['worker_state'] === 'delivered', 'unsent job recovers');
echo "graceful drain before preflight or permit consumption left unsent work recoverable\n";

$binding = $enroll('drain-at-commit-acknowledgement');
$queued = $storage->enqueue($binding, namedSale($rawSale, 'stopped-at-permit-acknowledgement'));
$fault = (object) [
    'mode' => 'observe-commit', 'used' => false,
    'afterCommit' => static function () use (&$controlled): void {
        $controlled->stop();
    },
];
$stopAfterCommit = new PostgresStorage(static function () use ($database, $fault): PDO {
    $pdo = connect(PermitFault::class, role: 'vat_php09_runtime', database: $database);
    $pdo->fault = $fault;
    return $pdo;
}, $database, STORE);
$controlled = new Worker(
    $stopAfterCommit->workerStore(),
    [$binding],
    static fn(): string => 'synthetic-key-one',
    static fn(): bool => true,
    $execution,
    adapter: $adapter,
);
$plan($binding, $receipt($vectors['sale']->responses->accepted));
$before = count($traffic());
check($controlled->runOnce() && $fault->used && $controlled->drained(), 'stop at actual permit COMMIT acknowledgement');
$deferred = $state($queued->jobId);
check(
    $deferred['worker_state'] === 'retry_scheduled' && $deferred['permits'] === 1 && !$deferred['uncertain']
    && $deferred['lease_owner'] === null && count($traffic()) === $before,
    'confirmed unconsumed permit stayed charged, cleanly released ownership and made no POST',
);
usleep(120_000);
check($worker($binding)->runOnce() && $state($queued->jobId)['worker_state'] === 'delivered', 'fresh worker recovers');
check($state($queued->jobId)['permits'] === 2 && count($traffic()) === $before + 1, 'fresh permit sends exactly once');
echo "cooperative stop at confirmed permit COMMIT retained the unsent job without uncertainty\n";

$binding = $enroll('unqualified-native-admission');
$intent = namedSale($rawSale, 'not-claimed-on-unsupported-native-runtime');
$queued = $storage->enqueue($binding, $intent);
$config = "$directory/unqualified-native.json";
file_put_contents($config, json_encode([
    'phase' => 'unqualified-native',
    'base' => $base,
    'context' => $binding->identity()['contextId'],
    'reference' => $binding->credentialReference(),
    'database' => $database,
    'execution' => get_object_vars($execution),
    'marker' => "$directory/unqualified-native.ready",
], JSON_THROW_ON_ERROR));
$before = count($traffic(false));
$untouched = $state($queued->jobId);
$process = proc_open(
    [PHP_BINARY, '-d', 'disable_functions=curl_version', __DIR__ . '/worker-child.php', $config],
    [1 => STDOUT, 2 => STDERR],
    $pipes,
);
check(is_resource($process) && proc_close($process) === 0, 'unqualified runtime throws a sanitized worker reason');
check(
    $untouched['lease_epoch'] === '0' && $untouched['preflights'] === 0 && $untouched['permits'] === 0
    && $state($queued->jobId) === $untouched && count($traffic(false)) === $before,
    'unqualified native runtime created no claim, preflight charge, permit or dispatch',
);
check($storage->enqueue($binding, $intent)->jobId === $queued->jobId, 'unqualified profile preserved queued job');
$plan($binding, $receipt($vectors['sale']->responses->accepted));
check(
    $worker($binding)->runOnce() && $state($queued->jobId)['worker_state'] === 'delivered',
    'qualified profile works',
);
echo "unsupported Direct native capability failed before queue admission with zero claims or dispatches\n";

foreach (['preflight' => 0, 'send' => 1] as $position => $permits) {
    $phase = 'resolver-exhaustion-' . $position;
    $binding = $enroll($phase);
    $first = $storage->enqueue($binding, namedSale($rawSale, 'first-resolver-job'));
    $next = $storage->enqueue($binding, namedSale($rawSale, 'untouched-resolver-job'));
    $config = "$directory/$phase.json";
    file_put_contents($config, json_encode([
        'phase' => $phase,
        'base' => $base,
        'context' => $binding->identity()['contextId'],
        'reference' => $binding->credentialReference(),
        'database' => $database,
        'execution' => get_object_vars($execution),
        'marker' => "$directory/$phase.ready",
        'ca' => $directory . '/local.pem',
        'firstJob' => $first->jobId,
    ], JSON_THROW_ON_ERROR));
    $plan($binding, $receipt($vectors['sale']->responses->accepted));
    $before = count($traffic());
    $process = proc_open([PHP_BINARY, __DIR__ . '/worker-child.php', $config], [1 => STDOUT, 2 => STDERR], $pipes);
    check(is_resource($process) && proc_close($process) === 0, 'exhaustion retired the isolated CLI worker');
    $firstState = $state($first->jobId);
    $nextState = $state($next->jobId);
    check(
        count($traffic()) === $before && $firstState['permits'] === $permits
        && $firstState['worker_state'] === 'retry_scheduled' && $firstState['preflights'] === 1
        && $nextState['preflights'] === 0 && $nextState['worker_state'] === null,
        'exhaustion preserved charged permits and never claimed the next job',
    );
    usleep(120_000);
    check($worker($binding)->runOnce() && $worker($binding)->runOnce(), 'fresh process delivered both jobs');
    check(
        count($traffic()) === $before + 2 && $state($first->jobId)['worker_state'] === 'delivered'
        && $state($next->jobId)['worker_state'] === 'delivered',
        'retired process left work recoverable',
    );
}
echo "Direct resolver-budget retirement stopped claims and preserved work for process replacement\n";
