<?php

declare(strict_types=1);

namespace VatEngine\DurableQualification;

use PDO;
use VatEngine\Durable\Continuation;
use VatEngine\Durable\ManualReplay;
use VatEngine\Durable\OperatorAction;
use VatEngine\Durable\SupplyIntent;
use VatEngine\DurablePostgres\PostgresStorage;

$ops = (new PostgresStorage($operationFactory, $database, STORE))->operations($execution);
$action = static fn(): OperatorAction => new OperatorAction(
    PostgresStorage::uuid(),
    '01010101-0000-4000-8000-000000000051',
    PostgresStorage::uuid(),
);
$saleIntent = SupplyIntent::fromJson($vectors['sale']->inputBodyUtf8);

$binding = $enroll('operations-statistics-and-compact');
$empty = $ops->statistics($binding);
check($empty['oldestPendingAgeMs'] === null && $empty['sampled'] === 0 && !$empty['truncated'], 'empty sample age');
$sale = $storage->enqueue($binding, $saleIntent);
$refundIntent = SupplyIntent::fromJson($vectors['refund']->inputBodyUtf8, $sale->jobId);
$refund = $storage->enqueue($binding, $refundIntent);
$pdo->prepare("UPDATE vat_sdk_durable.jobs SET admitted_at=statement_timestamp()-interval '10s' WHERE id=?")
    ->execute([$sale->jobId]);
$sample = $ops->statistics($binding, 1);
check($sample['sampled'] === 1 && $sample['truncated'], 'sample explicitly truncated');
$all = $ops->statistics($binding, 2);
check($all['sampled'] === 2 && !$all['truncated'] && $all['oldestPendingAgeMs'] >= 10_000, 'bounded PostgreSQL age');
$plan($binding, $receipt($vectors['sale']->responses->accepted));
check($worker($binding)->runOnce(), 'sale available for compaction');
$compact = $action();
$ops->compact($binding, $sale->jobId, $compact);
$ops->compact($binding, $sale->jobId, $compact);
$conflictingAction = new OperatorAction($compact->id, $compact->actorId, PostgresStorage::uuid());
rejects('operation_conflict', fn() => $ops->compact($binding, $sale->jobId, $conflictingAction));
$stmt = $pdo->prepare(<<<'SQL'
    SELECT j.body_bytes IS NULL AND j.frozen_bytes IS NULL AND j.compacted_version=1 AND r.proof_version=1
        AND s.dispatch_high_water=j.revision
    FROM vat_sdk_durable.jobs j JOIN vat_sdk_durable.receipts r ON (r.binding_id,r.job_id)=(j.binding_id,j.id)
    JOIN vat_sdk_durable.series s ON (s.binding_id,s.id)=(j.binding_id,j.series_id) WHERE j.id=?
    SQL);
$stmt->execute([$sale->jobId]);
check($stmt->fetchColumn() === true, 'explicit compaction retains verified receipt and revision watermark');
check($storage->enqueue($binding, $saleIntent)->jobId === $sale->jobId, 'compacted duplicate returns same job');
$conflict = SupplyIntent::fromJson($vectors['same-revision-changed']->inputBodyUtf8);
rejects('revision_conflict', fn() => $storage->enqueue($binding, $conflict));
$plan($binding, $receipt($vectors['refund']->responses->accepted));
check(
    $worker($binding)->runOnce() && $ops->inspect($binding, $refund->jobId)['state'] === 'delivered',
    'linked refund',
);
$last = $traffic();
$lastWire = json_decode(end($last)['body'], false, 64, JSON_THROW_ON_ERROR);
check($lastWire->original_supply_event_id === '00000000-0000-4000-8000-000000000021', 'compacted sale UUID verified');
check($ops->statistics($binding)['oldestPendingAgeMs'] === null, 'delivered jobs are excluded from pending age');

$binding = $enroll('operations-pause-terminal');
$pending = $storage->enqueue($binding, $saleIntent);
$ops->pause($binding, $pending->jobId, $action());
$before = count($traffic());
check(!$worker($binding)->runOnce(), 'paused job does not dispatch');
$ops->retry($binding, $pending->jobId, $action());
$plan($binding, $emptyReply(400));
check($worker($binding)->runOnce() && count($traffic()) === $before + 1, 'one manual retry permit');
check($ops->inspect($binding, $pending->jobId)['reason'] === 'remote_rejected', 'terminal rejection observed');
rejects('operation_conflict', fn() => $ops->pause($binding, $pending->jobId, $action()));
rejects('operation_conflict', fn() => $ops->retry($binding, $pending->jobId, $action()));
check($ops->statistics($binding)['permanentFailures'] === 1, 'permanent failure metric');

$binding = $enroll('operations-manual-replay');
$sale = $storage->enqueue($binding, $saleIntent);
$before = count($traffic());
$plan($binding, [...$emptyReply(0), 'effect' => 'manual-sale']);
check($worker($binding)->runOnce() && count($traffic()) === $before + 1, 'commit without receipt acknowledgement');
check($ops->inspect($binding, $sale->jobId)['state'] === 'outcome_unknown', 'automatic continuation off');
rejects('operation_conflict', fn() => $ops->retry($binding, $sale->jobId, $action()));
$candidate = $ops->recoveryCandidate($binding, $sale->jobId);
check(is_array($candidate), 'opaque candidate available for independent review');
$approved = new Continuation('fixture-manual', $binding, 60_000);
$replay = new ManualReplay(
    $approved,
    $candidate['attemptId'],
    $candidate['requestSha256'],
    $candidate['grantedAtEpochMs'] + 50_000,
    $candidate['candidateSha256'],
);
$wrong = new ManualReplay(
    $approved,
    $candidate['attemptId'],
    str_repeat('0', 64),
    $candidate['grantedAtEpochMs'] + 50_000,
    $candidate['candidateSha256'],
);
rejects('operation_conflict', fn() => $ops->retry($binding, $sale->jobId, $action(), $wrong));
$ops->pause($binding, $sale->jobId, $action());
rejects('operation_conflict', fn() => $ops->retry($binding, $sale->jobId, $action(), $replay));
$candidate = $ops->recoveryCandidate($binding, $sale->jobId);
$replay = new ManualReplay(
    $approved,
    $candidate['attemptId'],
    $candidate['requestSha256'],
    $candidate['grantedAtEpochMs'] + 50_000,
    $candidate['candidateSha256'],
);
$retry = $action();
$ops->retry($binding, $sale->jobId, $retry, $replay);
$ops->retry($binding, $sale->jobId, $retry, $replay);
$plan($binding, [...$receipt($vectors['sale']->responses->duplicate), 'duplicateOf' => 'manual-sale']);
usleep(120_000);
check($worker($binding)->runOnce() && count($traffic()) === $before + 2, 'one audited exact manual replay');
check($ops->inspect($binding, $sale->jobId)['state'] === 'delivered', 'proof validates recovered duplicate');

$binding = $enroll('operations-retry-after-held');
$sale = $storage->enqueue($binding, $saleIntent);
$plan($binding, [...$emptyReply(503), 'retryAfter' => '120']);
check($worker($binding)->runOnce(), 'ambiguity with Retry-After');
$candidate = $ops->recoveryCandidate($binding, $sale->jobId);
$approved = new Continuation('fixture-manual', $binding, 60_000);
$replay = new ManualReplay(
    $approved,
    $candidate['attemptId'],
    $candidate['requestSha256'],
    $candidate['grantedAtEpochMs'] + 60_000,
    $candidate['candidateSha256'],
);
rejects('operation_conflict', fn() => $ops->retry($binding, $sale->jobId, $action(), $replay));
check(!$worker($binding)->runOnce(), 'manual policy cannot overtake the retained Retry-After');
echo "bounded statistics, audited pause and retry, receipt-bound compaction and exact manual replay verified\n";

foreach (['lookup', 'sale-fact', 'format', 'frozen'] as $faultName) {
    $binding = $enroll('operations-corruption-' . $faultName);
    $sale = $storage->enqueue($binding, $saleIntent);
    $refund = $storage->enqueue($binding, SupplyIntent::fromJson($vectors['refund']->inputBodyUtf8, $sale->jobId));
    $plan($binding, $receipt($vectors['sale']->responses->accepted));
    if ($faultName === 'frozen') {
        $claim = $commands->claim([$binding], $execution, null);
        check($claim?->jobId === $sale->jobId, 'exercise an unattempted frozen body');
        $pdo->prepare(<<<'SQL'
            UPDATE vat_sdk_durable.jobs SET frozen_bytes=decode('7b7d','hex'),
                lease_until=clock_timestamp()-interval '1 second' WHERE id=?
            SQL)->execute([$sale->jobId]);
    } else {
        check($worker($binding)->runOnce(), 'accepted before corruption');
        $ops->compact($binding, $sale->jobId, $action());
        $sql = match ($faultName) {
            'lookup' => <<<'SQL'
                UPDATE vat_sdk_durable.series SET order_ref='different-lookup-key'
                WHERE (binding_id,id)=(SELECT binding_id,series_id FROM vat_sdk_durable.jobs WHERE id=?)
                SQL,
            'sale-fact' => "UPDATE vat_sdk_durable.jobs SET currency='USD' WHERE id=?",
            'format' => "UPDATE vat_sdk_durable.jobs SET compacted_version=2 WHERE id=?",
        };
        $pdo->prepare($sql)->execute([$sale->jobId]);
    }
    $before = count($traffic());
    if ($faultName === 'lookup') {
        // This path detects the changed lookup before it can create a competing series.
        rejects('corrupt_record', fn() => $storage->enqueue($binding, $saleIntent));
    }
    $reported = $ops->inspect($binding, $sale->jobId);
    check($reported['state'] === 'quarantined', 'corruption surfaced without exposing body or context');
    check($reported['reason'] === ($faultName === 'format' ? 'unsupported_record' : 'corrupt_record'), 'safe reason');
    $ops->quarantine($binding, $sale->jobId, $action());
    $jobCount = countRows($pdo, 'jobs');
    rejects('admission_held', fn() => $storage->enqueue($binding, $saleIntent));
    check($ops->statistics($binding)['admissionHeld'] && !$worker($binding)->runOnce(), 'persisted integrity hold');
    check(countRows($pdo, 'jobs') === $jobCount && count($traffic()) === $before, 'no competing identities or POSTs');
    check($state($refund->jobId)['permits'] === 0, 'unverified sale blocks linked refund');
    if ($faultName === 'sale-fact') {
        rejects('corrupt_record', fn() => $ops->releaseAdmissionHold($binding, $action()));
        // The isolated operator fixture restores the previously verified original projection.
        $pdo->prepare("UPDATE vat_sdk_durable.jobs SET currency='EUR' WHERE id=?")->execute([$sale->jobId]);
        $ops->releaseAdmissionHold($binding, $action());
        check(!$ops->statistics($binding)['admissionHeld'], 'explicit reviewed release verified all retained records');
        $repeat = $storage->enqueue($binding, $saleIntent);
        check($repeat->jobId === $sale->jobId && $repeat->state === 'quarantined', 'quarantine evidence preserved');
    }
}

$separate = $enroll('operations-unaffected-binding');
$sale = $storage->enqueue($separate, $saleIntent);
$plan($separate, $receipt($vectors['sale']->responses->accepted));
check(
    $worker($separate)->runOnce() && $ops->inspect($separate, $sale->jobId)['state'] === 'delivered',
    'isolated hold',
);
echo "corrupt lookup, original-sale facts, unsupported metadata and altered wire bytes fail closed\n";

$binding = $enroll('quarantine-versus-enqueue');
$sale = $storage->enqueue($binding, $saleIntent);
$plan($binding, $receipt($vectors['sale']->responses->accepted));
check($worker($binding)->runOnce(), 'sale reached retained format before concurrency test');
$ops->compact($binding, $sale->jobId, $action());
$pdo->prepare(<<<'SQL'
    UPDATE vat_sdk_durable.series SET order_ref='corrupted-concurrent-lookup'
    WHERE (binding_id,id)=(SELECT binding_id,series_id FROM vat_sdk_durable.jobs WHERE id=?)
    SQL)->execute([$sale->jobId]);
$before = count($traffic());
$jobCount = countRows($pdo, 'jobs');
$children = [];
try {
    foreach (['quarantine-pause', 'hold-enqueue'] as $phase) {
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
            'jobId' => $sale->jobId,
            'action' => get_object_vars($action()),
            'intent' => $saleIntent->canonicalBody(),
        ], JSON_THROW_ON_ERROR));
        $process = proc_open([PHP_BINARY, __DIR__ . '/worker-child.php', $config], [1 => STDOUT, 2 => STDERR], $pipes);
        check(is_resource($process), 'spawn a concurrent integrity control');
        $children[$phase] = $process;
        check($waitFor(static fn(): bool => is_file($marker), 1600), 'concurrency control reached its barrier');
    }
    $waiting = $pdo->prepare("SELECT wait_event_type='Lock' FROM pg_stat_activity WHERE pid=?");
    $pid = (int) file_get_contents($marker);
    check($waitFor(static function () use ($waiting, $pid): bool {
        $waiting->execute([$pid]);
        return $waiting->fetchColumn() === true;
    }, 500), 'independent admission waits on the quarantined binding lock');
    signalProcess(proc_get_status($children['quarantine-pause'])['pid'], 'CONT');
    foreach ($children as $process) {
        check(proc_close($process) === 0, 'quarantine and admission resolved without deadlock');
    }
} finally {
    foreach ($children as $process) {
        if (is_resource($process)) {
            proc_terminate($process, 9);
            proc_close($process);
        }
    }
}
check($ops->statistics($binding)['admissionHeld'] && countRows($pdo, 'jobs') === $jobCount, 'same binding held');
check(count($traffic()) === $before && $state($sale->jobId)['worker_state'] === 'quarantined', 'no competing send');
echo "quarantine COMMIT serialized concurrent admission before it could create a competing identity\n";
