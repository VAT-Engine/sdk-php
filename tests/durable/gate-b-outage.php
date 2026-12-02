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

require getenv('PHP09_AUTOLOAD');
require __DIR__ . '/functions.php';

[$script, $fixturePath, $directory, $seconds] = $argv;
check(in_array($seconds, ['75', '200', 'receipt'], true), 'supported Gate B fixture');
$duration = (int) $seconds;
$execution = new Execution();
$retryAfterSeconds = 30;
$maxDelayMs = max($execution->backoffCapMs, $retryAfterSeconds * 1000);
$idleSeconds = intdiv($maxDelayMs + $execution->invocationMs, 1000) + 10;
$database = 'vat_php12_outage_' . $seconds;
$fixture = json_decode(file_get_contents($fixturePath), flags: JSON_THROW_ON_ERROR);
$vectors = array_column($fixture->vectors, null, 'id');
$intent = SupplyIntent::fromJson($vectors['sale']->inputBodyUtf8);
$reply = $vectors['sale']->responses->accepted;

$admin = connect(database: $database);
$admin->exec("GRANT CREATE ON DATABASE $database TO vat_php12_migrator");
$migrator = new PostgresStorage(
    static fn(): PDO => connect(role: 'vat_php12_migrator', database: $database),
    $database,
    STORE,
);
$migrator->migrate();
$admin->exec(<<<'SQL'
    CREATE TABLE public.merchant_events (id text PRIMARY KEY, source_bytes bytea NOT NULL);
    GRANT SELECT, INSERT ON public.merchant_events TO vat_php12_writer;
    GRANT SELECT ON public.merchant_events TO vat_php12_observer;
    GRANT USAGE ON SCHEMA vat_sdk_durable TO vat_php12_writer, vat_php12_observer;
    GRANT SELECT ON ALL TABLES IN SCHEMA vat_sdk_durable TO vat_php12_writer, vat_php12_observer;
    GRANT UPDATE ON vat_sdk_durable.bindings, vat_sdk_durable.series, vat_sdk_durable.jobs,
        vat_sdk_durable.sale_families, vat_sdk_durable.worker_configuration,
        vat_sdk_durable.dispatch_attempts TO vat_php12_writer;
    GRANT INSERT ON vat_sdk_durable.bindings, vat_sdk_durable.series, vat_sdk_durable.jobs,
        vat_sdk_durable.sale_families, vat_sdk_durable.dispatch_attempts,
        vat_sdk_durable.receipts TO vat_php12_writer;
    SQL);
$admin = null;
$observer = connect(role: 'vat_php12_observer', database: $database);
$observer->exec('SET default_transaction_read_only = on');
$writer = static fn(): PDO => connect(role: 'vat_php12_writer', database: $database);
$queue = new PostgresStorage($writer, $database, STORE);

mkdir($directory, 0700);
$certificate = proc_open([
    'openssl', 'req', '-x509', '-newkey', 'rsa:2048', '-nodes', '-days', '1',
    '-subj', '/CN=Durable outage test', '-addext', 'subjectAltName=IP:127.0.0.1',
    '-keyout', $directory . '/local.key', '-out', $directory . '/local.pem',
], [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $certificatePipes);
check(is_resource($certificate) && proc_close($certificate) === 0, 'synthetic TLS certificate');
$peer = proc_open(
    [PHP_BINARY, __DIR__ . '/worker-peer.php', $directory, (string) $idleSeconds],
    [1 => ['pipe', 'w'], 2 => STDERR],
    $peerPipes,
);
check(is_resource($peer), 'isolated TLS peer');
try {
    stream_set_timeout($peerPipes[1], 5);
    $address = trim((string) fgets($peerPipes[1]));
    check((bool) preg_match('/\A127\.0\.0\.1:[0-9]+\z/D', $address), 'verified loopback endpoint');
    if ($seconds === 'receipt') {
        require __DIR__ . '/ReceiptAcknowledgementFault.php';
        require __DIR__ . '/gate-b-receipt-fault.php';
        qualifyReceiptFault($queue, $observer, $execution, $address, $directory, $vectors);
        return;
    }
    $context = 'ctx_' . hash('sha256', 'packed-outage-' . $seconds);
    $binding = new Binding("https://$address/core", $context, Environment::Operational, 'ref:outage', 4);
    $queue->enroll($binding);
    $writePlan = static function (array $probe) use ($directory, $reply): void {
        $target = $directory . '/plan.json';
        file_put_contents($target . '.tmp', json_encode([
            'probe' => $probe,
            'post' => ['status' => $reply->status, 'body' => $reply->bodyUtf8, 'effect' => 'recovered-sale'],
        ], JSON_THROW_ON_ERROR));
        check(rename($target . '.tmp', $target), 'publish complete peer response plan');
    };
    $writePlan(['status' => 503, 'body' => '{}', 'retryAfter' => (string) $retryAfterSeconds]);
    $start = hrtime(true);
    $checkout = $writer();
    callerTransaction($checkout);
    $checkout->prepare("INSERT INTO public.merchant_events VALUES ('sale',decode(?,'hex'))")
        ->execute([bin2hex($intent->canonicalBody())]);
    $receipt = $queue->enqueueWithin($checkout, $binding, $intent);
    check($receipt->provisional && $checkout->commit(), 'merchant sale and exact intent committed together');
    $checkout = null;
    check(hrtime(true) - $start < 5_000_000_000, 'checkout completed locally within its SQL window');
    $repeat = $queue->enqueue($binding, $intent);
    check($repeat->duplicate && $repeat->jobId === $receipt->jobId, 'duplicate returns original job');
    verifyPersisted($observer, $receipt->jobId, $binding, $intent);

    $newWorker = static fn(): Worker => new Worker(
        $queue->workerStore(),
        [$binding],
        static fn(): string => 'synthetic-local-outage-key',
        static fn(): bool => true,
        execution: $execution,
        adapter: new CurlAdapter($directory . '/local.pem'),
    );
    $read = $observer->prepare(<<<'SQL'
        SELECT coalesce(worker_state,state) AS state, preflights, permits, retry_ordinal,
            floor(extract(epoch FROM due_at)*1000)::bigint AS due_ms,
            floor(extract(epoch FROM clock_timestamp())*1000)::bigint AS now_ms,
            lease_owner FROM vat_sdk_durable.jobs WHERE id=?
        SQL);
    $observe = static function () use ($read, $receipt): array {
        $read->execute([$receipt->jobId]);
        return $read->fetch(PDO::FETCH_ASSOC);
    };
    $worker = $newWorker();
    $lastFloor = null;
    $failedProbes = 0;
    $deadline = $start + $duration * 1_000_000_000;
    while (hrtime(true) < $deadline) {
        $before = $observe();
        $attempted = $worker->runOnce();
        if ($attempted) {
            $after = $observe();
            ++$failedProbes;
            check($lastFloor === null || $after['now_ms'] >= $lastFloor, 'preflight respected persisted floor');
            check(
                $after['state'] === 'retry_scheduled' && $after['permits'] === 0
                    && $after['preflights'] === $failedProbes && $after['retry_ordinal'] === $failedProbes
                    && $after['due_ms'] - $before['now_ms'] >= $retryAfterSeconds * 1000,
                '503 preserved Retry-After and charged one preflight without a POST permit',
            );
            $lastFloor = $after['due_ms'];
            if ($failedProbes === 1) {
                $worker->stop(0);
                check($worker->drained(), 'worker drained during outage');
                $worker = $newWorker();
            }
        }
        usleep(250_000);
    }
    $elapsedMs = intdiv(hrtime(true) - $start, 1_000_000);
    $boundedProbes = intdiv($duration, $retryAfterSeconds) + 1;
    check($failedProbes >= 2 && $failedProbes <= $boundedProbes, 'bounded probes during the actual outage');
    check(countRows($observer, 'dispatch_attempts') === 0, 'no permit before recovery');
    $pending = $observe();
    check($pending['due_ms'] === $lastFloor, 'recovery retained the observed retry schedule');
    $remainingMs = max(0, $pending['due_ms'] - $pending['now_ms']);
    check($remainingMs <= $maxDelayMs, 'persisted schedule fits configured maximum backoff');
    $recoveryDeadline = hrtime(true) + ($remainingMs + $execution->invocationMs + 2000) * 1_000_000;
    $writePlan(['status' => 200, 'body' => json_encode([
        'context_id' => $context, 'environment' => 'production', 'scopes' => ['full'],
    ], JSON_THROW_ON_ERROR)]);
    while (hrtime(true) < $recoveryDeadline) {
        $worker->runOnce();
        $row = $observe();
        if ($row['state'] === 'delivered') {
            break;
        }
        usleep(250_000);
    }
    $worker->stop(0);
    check(
        $row['state'] === 'delivered' && $row['permits'] === 1 && $row['preflights'] === $failedProbes + 1
            && $row['lease_owner'] === null && $worker->drained() && hrtime(true) <= $recoveryDeadline,
        'execution recovered within the bound, then drained',
    );
    $traffic = array_map(
        static fn(string $line): array => json_decode($line, true, flags: JSON_THROW_ON_ERROR),
        file($directory . '/traffic.jsonl', FILE_IGNORE_NEW_LINES),
    );
    $gets = count(array_filter($traffic, static fn(array $item): bool => str_starts_with($item['request'], 'GET ')));
    $posts = count(array_filter($traffic, static fn(array $item): bool => str_starts_with($item['request'], 'POST ')));
    $effects = json_decode(file_get_contents($directory . '/effects.json'), true, flags: JSON_THROW_ON_ERROR);
    check(
        $gets === $row['preflights'] && $posts === 1 && count($effects) === 1
            && countRows($observer, 'jobs') === 1 && countRows($observer, 'dispatch_attempts') === 1
            && countRows($observer, 'receipts') === 1
            && $observer->query('SELECT count(*) FROM public.merchant_events')->fetchColumn() === 1,
        'one remote effect and one locally retained job, permit and receipt',
    );
    echo json_encode([
        'scenario' => $seconds . '-second-outage', 'outageMs' => $elapsedMs, 'failedProbes' => $failedProbes,
        'remainingScheduledMsAtRecovery' => $remainingMs,
        'gets' => $gets, 'posts' => $posts, 'effects' => count($effects), 'activeLeases' => 0,
    ], JSON_THROW_ON_ERROR) . "\n";
} finally {
    fclose($peerPipes[1]);
    proc_terminate($peer);
    proc_close($peer);
}
