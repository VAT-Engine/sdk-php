<?php

declare(strict_types=1);

namespace VatEngine\DurableQualification;

use PDO;
use VatEngine\Durable\Binding;
use VatEngine\Durable\Claim;
use VatEngine\Durable\Continuation;
use VatEngine\Durable\Delivery;
use VatEngine\Durable\Execution;
use VatEngine\Durable\FrozenSupply;
use VatEngine\Durable\ManualReplay;
use VatEngine\Durable\Outcome;
use VatEngine\Durable\SupplyIntent;
use VatEngine\Durable\Worker;
use VatEngine\DurablePostgres\PostgresStorage;
use VatEngine\Sdk\Client\Environment;

$sourceDb = 'vat_php11_restore_source';
$targetDb = 'vat_php11_restored';
$recoveryExecution = new Execution(permitReconcileMs: 12_000);
$pdo->exec('CREATE DATABASE vat_php11_restore_source');
$sourceObserver = connect(database: $sourceDb);
$sourceObserver->exec('GRANT CREATE ON DATABASE vat_php11_restore_source TO vat_php09_migrator');
(new PostgresStorage(
    static fn(): PDO => connect(role: 'vat_php09_migrator', database: $sourceDb),
    $sourceDb,
    STORE,
))->migrate();
$sourceObserver->exec('GRANT USAGE ON SCHEMA vat_sdk_durable TO vat_php09_runtime');
$sourceObserver->exec('GRANT SELECT ON ALL TABLES IN SCHEMA vat_sdk_durable TO vat_php09_runtime');
$sourceObserver->exec(<<<'SQL'
    GRANT INSERT, UPDATE ON vat_sdk_durable.bindings, vat_sdk_durable.sale_families, vat_sdk_durable.series,
        vat_sdk_durable.jobs, vat_sdk_durable.worker_configuration, vat_sdk_durable.dispatch_attempts,
        vat_sdk_durable.receipts TO vat_php09_runtime
    SQL);
$sourceObserver->exec('GRANT INSERT ON vat_sdk_durable.operator_actions TO vat_php11_operator');
$sourceObserver->exec('GRANT UPDATE ON vat_sdk_durable.store TO vat_php11_operator');
$context = 'ctx_' . hash('sha256', 'backup-restore-merchant');
$enrollment = new Binding($base, $context, Environment::Operational, 'ref:restore-fixture', 20);
$recoveredIntent = SupplyIntent::fromJson($vectors['sale']->inputBodyUtf8);
$source = new PostgresStorage(
    static fn(): PDO => connect(role: 'vat_php09_runtime', database: $sourceDb),
    $sourceDb,
    STORE,
);
$source->enroll($enrollment);
$sourceOperations = (new PostgresStorage(
    static fn(): PDO => connect(role: 'vat_php11_operator', database: $sourceDb),
    $sourceDb,
    STORE,
))->operations($recoveryExecution);
check(
    $sourceObserver->query('SELECT execution_digest FROM vat_sdk_durable.worker_configuration')->fetchColumn() === null,
    'fresh queue has no stored worker configuration',
);
file_put_contents($directory . '/before-admission-backup-request', 'enrollment before any jobs');
check($waitFor(static fn(): bool => is_file($directory . '/before-admission-backup-ready'), 10_000), 'early backup');
$freshInventory = $sourceOperations->captureRecoveryInventory();
$sale = $source->enqueue($enrollment, $recoveredIntent);
$refund = $source->enqueue($enrollment, SupplyIntent::fromJson($vectors['refund']->inputBodyUtf8, $sale->jobId));
$unproved = $source->enqueue($enrollment, namedSale($rawSale, 'remote-absence-unestablished'));
$heldEnrollment = new Binding(
    $base,
    'ctx_' . hash('sha256', 'backup-restore-held-binding'),
    Environment::Operational,
    'ref:restore-held-fixture',
    20,
);
$source->enroll($heldEnrollment);
$heldJob = $source->enqueue($heldEnrollment, $recoveredIntent);
$sourceObserver->prepare("UPDATE vat_sdk_durable.jobs SET body_bytes=decode('7b7d','hex') WHERE id=?")
    ->execute([$heldJob->jobId]);
$sourceOperations->quarantine($heldEnrollment, $heldJob->jobId, $action());
file_put_contents($directory . '/before-permit-backup-request', 'original admission before first permit');
check($waitFor(static fn(): bool => is_file($directory . '/before-permit-backup-ready'), 10_000), 'job-only backup');
$stale = null;
$oldAttempt = null;
$fault = (object) [
    'mode' => 'observe-commit',
    'used' => false,
    'afterCommit' => static function () use (
        $sourceObserver,
        $sale,
        $enrollment,
        $recoveredIntent,
        $waitFor,
        $directory,
        &$stale,
        &$oldAttempt,
    ): void {
        $statement = $sourceObserver->prepare(<<<'SQL'
            SELECT g.generation, j.id, j.lease_owner, j.lease_epoch::text, s.family_id,
                a.id AS attempt, a.request_sha256
            FROM vat_sdk_durable.jobs j JOIN vat_sdk_durable.series s ON (s.binding_id,s.id)=(j.binding_id,j.series_id)
            JOIN vat_sdk_durable.dispatch_attempts a ON (a.binding_id,a.job_id)=(j.binding_id,j.id)
            CROSS JOIN vat_sdk_durable.store g WHERE j.id=? AND a.outcome='pending'
            SQL);
        $statement->execute([$sale->jobId]);
        $row = $statement->fetch(PDO::FETCH_ASSOC);
        check(is_array($row), 'independent observer sees the original committed permit');
        $frozen = new FrozenSupply($enrollment, $recoveredIntent);
        check($row['request_sha256'] === $frozen->digest, 'snapshot binds exact pending attempt');
        $stale = new Claim(
            $row['id'],
            $row['generation'],
            $row['lease_epoch'],
            $row['lease_owner'],
            $row['family_id'],
            0,
            $frozen
        );
        $oldAttempt = $row['attempt'];
        file_put_contents($directory . '/backup-request', 'one retained pending permit');
        check(
            $waitFor(static fn(): bool => is_file($directory . '/backup-ready'), 10_000),
            'application-owned PostgreSQL backup completed before any HTTP handoff',
        );
    },
];
$sampled = new PostgresStorage(static function () use ($sourceDb, $fault): PDO {
    $connection = connect(PermitFault::class, role: 'vat_php09_runtime', database: $sourceDb);
    $connection->fault = $fault;
    return $connection;
}, $sourceDb, STORE);
$original = new Worker(
    $sampled->workerStore(),
    [$enrollment],
    static fn(): string => 'synthetic-restore-original-key',
    static fn(): bool => true,
    $recoveryExecution,
    adapter: $adapter,
);
$before = count($traffic());
$plan($enrollment, [
    ...$emptyReply(0), 'effect' => 'restore-sale', 'retainedReceipt' => $receipt($vectors['sale']->responses->accepted),
]);
check(
    $original->runOnce() && $fault->used && $original->drained(),
    'worker ceased after the post-backup remote effect',
);
check($stale instanceof Claim && is_string($oldAttempt) && count($traffic()) === $before + 1, 'one original dispatch');
$original->stop(0);
$fencedInventory = $sourceOperations->captureRecoveryInventory();
file_put_contents($directory . '/restore-request', 'source worker drained and fenced');
check($waitFor(static fn(): bool => is_file($directory . '/restore-ready'), 18_000), 'restored isolated PostgreSQL');

$destination = new PostgresStorage(
    static fn(): PDO => connect(role: 'vat_php09_runtime', database: $targetDb),
    $targetDb,
    STORE,
);
$targetObserver = connect(database: $targetDb);
$operations = (new PostgresStorage(
    static fn(): PDO => connect(role: 'vat_php11_operator', database: $targetDb),
    $targetDb,
    STORE,
))->operations($recoveryExecution);
$priorGeneration = $targetObserver->query('SELECT generation FROM vat_sdk_durable.store')->fetchColumn();
check($priorGeneration === $stale->generation, 'restored backup initially retains old generation');
$recovery = $action();
$operations->beginRecovery($recovery);
$currentGeneration = $targetObserver->query('SELECT generation FROM vat_sdk_durable.store')->fetchColumn();
check($currentGeneration !== $priorGeneration, 'recovery set a fresh generation');
$targetCommands = $destination->workerStore();
check(!$targetCommands->renew($stale, $recoveryExecution), 'stale owner cannot renew');
check(
    !$targetCommands->finish($stale, $oldAttempt, new Outcome('stale'), $recoveryExecution, null),
    'stale completion',
);
check($targetCommands->reconcileDispatch($stale, $oldAttempt, $recoveryExecution, 1000) === null, 'stale permit');
check($targetCommands->claim([$enrollment], $recoveryExecution, null) === null, 'recovery prevents new claims');
rejects('admission_held', fn() => $destination->enqueue($enrollment, $recoveredIntent));
rejects('operation_conflict', fn() => $operations->completeRecovery($recovery->id, $action(), $fencedInventory));

$saved = json_decode(file_get_contents($directory . '/restore-sale.receipt'), true, flags: JSON_THROW_ON_ERROR);
$data = json_decode($saved['body'], false, 64, JSON_THROW_ON_ERROR);
$confirmed = (object) [
    'id' => $data->id, 'httpStatus' => $saved['status'], 'result' => $data->result,
    'sourceProfileId' => $data->source_profile_id, 'sourceId' => $data->source_id, 'revision' => $data->event_version,
    'eventType' => $data->event_type, 'supplyDate' => $data->supply_date, 'provenance' => $data->provenance,
];
$review = $operations->recoveryCandidate($enrollment, $sale->jobId);
check(
    $review['attemptId'] === $oldAttempt && $review['requestSha256'] === $stale->frozen->digest,
    'retained reference',
);
$accept = $action();
$operations->reconcile($enrollment, $sale->jobId, $oldAttempt, $review['requestSha256'], $confirmed, $accept);
$operations->reconcile($enrollment, $sale->jobId, $oldAttempt, $review['requestSha256'], $confirmed, $accept);
check($operations->inspect($enrollment, $sale->jobId)['state'] === 'delivered', 'receipt bound after restore');
check(count($traffic()) === $before + 1, 'reconciling independently observed acceptance never sent again');
rejects('operation_conflict', fn() => $operations->reviewRestoredJob($enrollment, $refund->jobId, 'false', $action()));
$operations->reviewRestoredJob($enrollment, $refund->jobId, true, $action());
$operations->reviewRestoredJob($enrollment, $unproved->jobId, false, $action());
$operations->reviewRestoredJob($heldEnrollment, $heldJob->jobId, false, $action());
rejects('recovery_inventory_required', fn() => $operations->completeRecovery($recovery->id, $action()));
$operations->completeRecovery($recovery->id, $action(), $fencedInventory);
check($operations->statistics($heldEnrollment)['admissionHeld'], 'binding integrity hold survives real restore');
rejects('admission_held', fn() => $destination->enqueue($heldEnrollment, $recoveredIntent));
$healthy = new Worker(
    $destination->workerStore(),
    [$enrollment],
    static fn(): string => 'synthetic-restore-replacement-key',
    static fn(): bool => true,
    $recoveryExecution,
    adapter: $adapter,
);
$plan($enrollment, [...$receipt($vectors['refund']->responses->accepted), 'effect' => 'restore-refund']);
check($healthy->runOnce(), 'verified refund released after recovery');
check(!$healthy->runOnce(), 'unproved job remains held');
$history = array_slice($traffic(), $before);
check(count($history) === 2, 'one sale and one correction from restore qualification');
$data = json_decode($history[1]['body'], false, 64, JSON_THROW_ON_ERROR);
check($data->original_supply_event_id === $confirmed->id, 'restored dependency uses independently observed UUID');
$unresolved = $operations->inspect($enrollment, $unproved->jobId);
check(
    $unresolved['uncertain'] && $unresolved['reason'] === 'recovery_unresolved',
    'unproved job retains uncertainty and can only be reconciled with independently observed acceptance',
);
echo "actual backup and restore fenced stale attempts and reconciled a post-snapshot sale before linked refund\n";
echo 'restored request SHA-256 ' . $review['requestSha256'] . "\n";

$freshOps = (new PostgresStorage(
    static fn(): PDO => connect(role: 'vat_php11_operator', database: 'vat_php11_fresh_restore'),
    'vat_php11_fresh_restore',
    STORE,
))->operations($recoveryExecution);
$freshRecovery = $action();
$freshOps->beginRecovery($freshRecovery);
$freshOps->completeRecovery($freshRecovery->id, $action(), $freshInventory);
check(
    !$freshOps->statistics($enrollment)['dispatchPaused'],
    'complete backup without prior worker configuration can resume',
);

$unresolvedOps = (new PostgresStorage(
    static fn(): PDO => connect(role: 'vat_php11_operator', database: 'vat_php11_unresolved_restore'),
    'vat_php11_unresolved_restore',
    STORE,
))->operations($recoveryExecution);
$unresolvedAction = $action();
$unresolvedOps->beginRecovery($unresolvedAction);
foreach ([$sale, $refund, $unproved] as $pending) {
    $unresolvedOps->reviewRestoredJob($enrollment, $pending->jobId, false, $action());
}
$unresolvedOps->reviewRestoredJob($heldEnrollment, $heldJob->jobId, false, $action());
$unresolvedOps->completeRecovery($unresolvedAction->id, $action(), $fencedInventory);
rejects('operation_conflict', fn() => $unresolvedOps->pause($enrollment, $sale->jobId, $action()));
$unresolvedCandidate = $unresolvedOps->recoveryCandidate($enrollment, $sale->jobId);
$unresolvedReplay = new ManualReplay(
    new Continuation('fixture-restore-deny', $enrollment, 60_000),
    $unresolvedCandidate['attemptId'],
    $unresolvedCandidate['requestSha256'],
    $unresolvedCandidate['grantedAtEpochMs'] + 60_000,
    $unresolvedCandidate['candidateSha256'],
);
rejects('operation_conflict', fn() => $unresolvedOps->retry($enrollment, $sale->jobId, $action(), $unresolvedReplay));
check(
    $unresolvedOps->inspect($enrollment, $sale->jobId)['reason'] === 'recovery_unresolved'
        && count($traffic()) === $before + 2,
    'pause and manual retry left the unproved attempt reconciliation-only with zero additional POSTs',
);

$fencedRestores = [];
foreach (['vat_php11_missing_job' => false, 'vat_php11_missing_permit' => true] as $partialDb => $keptAdmission) {
    $partial = new PostgresStorage(
        static fn(): PDO => connect(role: 'vat_php09_runtime', database: $partialDb),
        $partialDb,
        STORE,
    );
    $partialOps = (new PostgresStorage(
        static fn(): PDO => connect(role: 'vat_php11_operator', database: $partialDb),
        $partialDb,
        STORE,
    ))->operations($recoveryExecution);
    $observer = connect(database: $partialDb);
    $partialRecovery = $action();
    $partialOps->beginRecovery($partialRecovery);
    if ($keptAdmission) {
        check(
            $partialOps->inspect($enrollment, $sale->jobId)['postPermits'] === 0,
            'older snapshot really lacks charged permit',
        );
        $partialOps->reviewRestoredJob($enrollment, $sale->jobId, false, $action());
        $partialOps->reviewRestoredJob($enrollment, $refund->jobId, false, $action());
        $partialOps->reviewRestoredJob($enrollment, $unproved->jobId, false, $action());
        $partialOps->reviewRestoredJob($heldEnrollment, $heldJob->jobId, false, $action());
    } else {
        check($partialOps->inspect($enrollment, $sale->jobId) === null, 'older snapshot really lacks the sale');
    }
    check(
        !$observer->query('SELECT EXISTS(SELECT FROM vat_sdk_durable.jobs WHERE restore_review)')->fetchColumn(),
        'no surviving jobs remain unreviewed',
    );
    rejects('recovery_inventory_mismatch', fn() => $partialOps->completeRecovery(
        $partialRecovery->id,
        $action(),
        $fencedInventory,
    ));
    rejects('admission_held', fn() => $partial->enqueue($enrollment, $recoveredIntent));
    check($partial->workerStore()->claim([$enrollment], $recoveryExecution, null) === null, 'worker remains fenced');
    check(
        $observer->query('SELECT count(*) FROM vat_sdk_durable.jobs')->fetchColumn() === ($keptAdmission ? 4 : 0)
            && $observer->query('SELECT count(*) FROM vat_sdk_durable.dispatch_attempts')->fetchColumn() === 0
            && $observer->query('SELECT recovery_id FROM vat_sdk_durable.store')->fetchColumn() === $partialRecovery->id
            && count($traffic()) === $before + 2,
        'restoration did not admit another job, create a permit, or allow another POST',
    );
    $fencedRestores[$partialDb] = $partialRecovery->id;
}
echo "actual backup restores missing the admission or charged permit remained fenced with zero additional POSTs\n";

$scheduleBinding = new Binding(
    $base,
    'ctx_' . hash('sha256', 'retry-floor-restore'),
    Environment::Operational,
    'ref:retry-floor-restore',
    20,
);
$source->enroll($scheduleBinding);
$scheduled = $source->enqueue($scheduleBinding, $recoveredIntent);
$sourceQueue = $source->workerStore();
$scheduleClaim = $sourceQueue->claim([$scheduleBinding], $recoveryExecution, null);
check($scheduleClaim instanceof Claim, 'claim for Retry-After fixture');
check($sourceQueue->startPreflight($scheduleClaim, $recoveryExecution), 'charge preflight before stale snapshot');
$observeSchedule = static function (PDO $conn) use ($scheduled): array {
    $statement = $conn->prepare(<<<'SQL'
        SELECT preflights, permits, retry_ordinal, due_at, due_at > clock_timestamp() AS scheduled
        FROM vat_sdk_durable.jobs WHERE id=?
        SQL);
    $statement->execute([$scheduled->jobId]);
    return $statement->fetch(PDO::FETCH_ASSOC);
};
$awaitScheduleBackup = static function (string $which) use ($directory, $waitFor): void {
    file_put_contents("$directory/$which-schedule-backup-request", 'ready for scheduling snapshot');
    check(
        $waitFor(static fn(): bool => is_file("$directory/$which-schedule-backup-ready"), 10_000),
        'actual scheduling backup and restore completed',
    );
};
$beforeSchedule = $observeSchedule($sourceObserver);
check($beforeSchedule['preflights'] === 1 && $beforeSchedule['permits'] === 0, 'independent preflight baseline');
$awaitScheduleBackup('stale');
file_put_contents($directory . '/plan.json', json_encode([
    'probe' => ['status' => 429, 'body' => '{}', 'retryAfter' => '120'],
    'post' => $emptyReply(409),
], JSON_THROW_ON_ERROR));
$requestsBefore = count($traffic(false));
$sourceDelivery = new Delivery($scheduleClaim, 'synthetic-retry-floor-key', $adapter, $recoveryExecution);
$outcome = $sourceDelivery->verify(hrtime(true) + $recoveryExecution->preflightMs * 1_000_000, static fn() => false);
check($outcome?->retryDelayMs === 120_000 && !$outcome->uncertain, 'actual HTTPS preflight returned Retry-After');
check($sourceQueue->finish($scheduleClaim, null, $outcome, $recoveryExecution, null), 'persist authoritative retry');
$authoritativeSchedule = $observeSchedule($sourceObserver);
check(
    $authoritativeSchedule['preflights'] === 1 && $authoritativeSchedule['permits'] === 0
        && $authoritativeSchedule['retry_ordinal'] === 1 && $authoritativeSchedule['scheduled']
        && $authoritativeSchedule['due_at'] > $beforeSchedule['due_at'],
    'the only missing execution history is scheduling, not a preflight charge or POST permit',
);
$scheduleInventory = $sourceOperations->captureRecoveryInventory();
$awaitScheduleBackup('current');

foreach (['stale' => $beforeSchedule, 'current' => $authoritativeSchedule] as $schedule => $expected) {
    $database = 'vat_php11_schedule_' . $schedule;
    $restoreQueue = new PostgresStorage(
        static fn(): PDO => connect(role: 'vat_php09_runtime', database: $database),
        $database,
        STORE,
    );
    $restoreOps = (new PostgresStorage(
        static fn(): PDO => connect(role: 'vat_php11_operator', database: $database),
        $database,
        STORE,
    ))->operations($recoveryExecution);
    $recoveryAction = $action();
    $restoreOps->beginRecovery($recoveryAction);
    foreach ([$sale, $refund, $unproved] as $pending) {
        $restoreOps->reviewRestoredJob($enrollment, $pending->jobId, false, $action());
    }
    $restoreOps->reviewRestoredJob($heldEnrollment, $heldJob->jobId, false, $action());
    $restoreOps->reviewRestoredJob($scheduleBinding, $scheduled->jobId, true, $action());
    if ($schedule === 'stale') {
        rejects('recovery_inventory_mismatch', fn() => $restoreOps->completeRecovery(
            $recoveryAction->id,
            $action(),
            $scheduleInventory,
        ));
        $fencedRestores[$database] = $recoveryAction->id;
    } else {
        $restoreOps->completeRecovery($recoveryAction->id, $action(), $scheduleInventory);
    }
    $restoreWorker = new Worker(
        $restoreQueue->workerStore(),
        [$scheduleBinding],
        static fn(): string => 'synthetic-restored-retry-floor-key',
        static fn(): bool => true,
        $recoveryExecution,
        adapter: $adapter,
    );
    check(!$restoreWorker->runOnce(), 'restored worker cannot run before authoritative Retry-After');
    check(
        $observeSchedule(connect(database: $database)) === $expected
            && count($traffic(false)) === $requestsBefore + 1 && count($traffic()) === $before + 2,
        'only the authoritative source preflight reached the peer; no early permits or POSTs',
    );
}
file_put_contents($directory . '/fenced-restores.json', json_encode($fencedRestores, JSON_THROW_ON_ERROR));
echo "actual backup before Retry-After stayed fenced; matching retry floor reopened without premature dispatch\n";
