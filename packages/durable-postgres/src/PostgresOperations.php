<?php

declare(strict_types=1);

namespace VatEngine\DurablePostgres;

use PDO;
use SensitiveParameter;
use stdClass;
use VatEngine\Durable\Binding;
use VatEngine\Durable\CanonicalJson;
use VatEngine\Durable\DurableException;
use VatEngine\Durable\Execution;
use VatEngine\Durable\ManualReplay;
use VatEngine\Durable\OperatorAction;
use VatEngine\Durable\ReceiptProof;
use VatEngine\Durable\SupplyIntent;

/** Application-authorized operational commands for the authoritative primary. */
final readonly class PostgresOperations
{
    private const MAX_SCAN = 10_000;
    private const MAX_RECOVERY_ROWS = 50_000;

    /** @internal */
    public function __construct(private Transactions $transactions, private Execution $execution)
    {
    }

    /** @return ?array<string, bool|int|string|null> */
    public function inspect(#[SensitiveParameter] Binding $binding, string $jobId): ?array
    {
        self::assertId($jobId);
        return $this->transactions->owned(static function (PDO $pdo) use ($binding, $jobId): ?array {
            PostgresStorage::binding($pdo, $binding);
            $job = PostgresStorage::job($pdo, $binding, [$jobId]);
            if ($job === false) {
                return null;
            }
            $status = self::status($job);
            try {
                PostgresStorage::verifyRetained($pdo, $binding, $job);
            } catch (DurableException $error) {
                PostgresWorkerStore::hold($pdo, $binding);
                $status['state'] = 'quarantined';
                $status['reason'] = self::integrityReason($error);
                $status['nextDueAtEpochMs'] = null;
            }
            return $status;
        });
    }

    /** Counts and age cover only the bounded sample. A sample with no pending job has null age. */
    public function statistics(#[SensitiveParameter] Binding $binding, int $scanLimit = self::MAX_SCAN): array
    {
        if ($scanLimit < 1 || $scanLimit > self::MAX_SCAN) {
            self::conflict();
        }
        return $this->transactions->owned(static function (PDO $pdo) use ($binding, $scanLimit): array {
            PostgresStorage::binding($pdo, $binding);
            $rows = PostgresStorage::sql($pdo, <<<'SQL'
                WITH batch AS (
                    SELECT coalesce(worker_state,state) AS state, uncertain, restore_review, worker_reason,
                        lease_until, admitted_at, id
                    FROM vat_sdk_durable.jobs WHERE binding_id=? ORDER BY id LIMIT ?::int+1
                ), sample AS (
                    SELECT * FROM batch ORDER BY id LIMIT ?::int
                )
                SELECT state, count(*)::int AS total, (SELECT count(*) FROM batch)>?::int AS truncated,
                    count(*) FILTER (WHERE state='leased' AND lease_until>statement_timestamp())::int AS active,
                    count(*) FILTER (
                        WHERE worker_reason='remote_rejected' AND state='needs_attention'
                    )::int AS terminal,
                    count(*) FILTER (WHERE uncertain OR restore_review OR state='quarantined')::int AS unresolved,
                    CASE WHEN state<>'delivered' THEN floor(greatest(0,
                        extract(epoch FROM statement_timestamp()-min(admitted_at))*1000))::bigint END AS age
                FROM sample GROUP BY state
                SQL, [$binding->id, $scanLimit, $scanLimit, $scanLimit])->fetchAll(PDO::FETCH_ASSOC);
            $held = PostgresStorage::sql($pdo, <<<'SQL'
                SELECT admission_held FROM vat_sdk_durable.bindings WHERE id=?
                SQL, [$binding->id])->fetchColumn();
            $stats = [
                'sampled' => 0, 'states' => [], 'activeLeases' => 0, 'permanentFailures' => 0,
                'requiresReconciliation' => 0, 'oldestPendingAgeMs' => null,
                'truncated' => $rows[0]['truncated'] ?? false,
                'admissionHeld' => $held, 'dispatchPaused' => PostgresStorage::recovery($pdo) !== null,
            ];
            foreach ($rows as $row) {
                $stats['sampled'] += $row['total'];
                $stats['states'][$row['state']] = $row['total'];
                $stats['activeLeases'] += $row['active'];
                $stats['permanentFailures'] += $row['terminal'];
                $stats['requiresReconciliation'] += $row['unresolved'];
                if ($row['age'] !== null) {
                    $stats['oldestPendingAgeMs'] = max($stats['oldestPendingAgeMs'] ?? 0, (int) $row['age']);
                }
            }
            return $stats;
        });
    }

    /** A reference for separately observed remote acceptance or an explicitly approved one-shot replay. */
    public function recoveryCandidate(#[SensitiveParameter] Binding $binding, string $jobId): ?array
    {
        return $this->transactions->owned(function (PDO $pdo) use ($binding, $jobId): ?array {
            $job = $this->target($pdo, $binding, $jobId);
            if ((!$job['uncertain'] && !$job['restore_review']) || $job['effective_state'] === 'delivered') {
                return null;
            }
            PostgresStorage::verifyRetained($pdo, $binding, $job);
            $attempt = self::attempt($pdo, $binding, $job, null);
            return $attempt === false ? null : [
                ...$attempt, 'candidateSha256' => self::replayCandidateDigest($pdo, $binding, $job, $attempt),
            ];
        });
    }

    public function pause(
        #[SensitiveParameter] Binding $binding,
        string $jobId,
        #[SensitiveParameter] OperatorAction $action,
    ): void {
        $this->transactions->owned(function (PDO $pdo) use ($binding, $jobId, $action): void {
            $job = $this->target($pdo, $binding, $jobId);
            if (!self::audit($pdo, $action, 'pause', $binding, $jobId)) {
                return;
            }
            self::requireNoRecovery($pdo);
            self::mutable($pdo, $job);
            if (in_array($job['worker_reason'], ['remote_rejected', 'recovery_unresolved'], true)) {
                self::conflict();
            }
            PostgresStorage::verifyRetained($pdo, $binding, $job);
            $uncertain = self::suspendAttempts($pdo, $binding, $job) || $job['uncertain'];
            self::suspendJob(
                $pdo,
                $binding,
                $jobId,
                $uncertain ? 'outcome_unknown' : 'needs_attention',
                'paused_by_operator',
                $uncertain,
            );
        });
    }

    public function retry(
        #[SensitiveParameter] Binding $binding,
        string $jobId,
        #[SensitiveParameter] OperatorAction $action,
        #[SensitiveParameter] ?ManualReplay $replay = null,
    ): void {
        $this->transactions->owned(function (PDO $pdo) use ($binding, $jobId, $action, $replay): void {
            $job = $this->target($pdo, $binding, $jobId);
            $review = $replay === null ? [] : [
                'attempt' => $replay->attemptId, 'requestDigest' => $replay->requestSha256,
                'policy' => $replay->policy->digest, 'cutoffMs' => $replay->cutoffEpochMs,
                'candidate' => $replay->candidateSha256,
            ];
            if (!self::audit($pdo, $action, 'retry', $binding, $jobId, $review)) {
                return;
            }
            self::requireNoRecovery($pdo);
            PostgresStorage::binding($pdo, $binding, admit: true);
            self::mutable($pdo, $job);
            if (
                !in_array($job['effective_state'], ['needs_attention', 'outcome_unknown'], true)
                || in_array($job['worker_reason'], ['remote_rejected', 'recovery_unresolved'], true)
                || $job['restore_review']
                || $job['state'] === 'needs_attention' || $job['uncertain'] !== ($replay !== null)
                || (int) $job['permits'] >= $this->execution->postPermits
                || (int) $job['preflights'] >= $this->execution->preflightStarts
            ) {
                self::conflict();
            }
            $frozen = PostgresWorkerStore::frozen($pdo, $binding, $job);
            $until = (int) $job['admitted_ms'] + $this->execution->jobAgeMs;
            if ($replay !== null) {
                $attempt = self::attempt($pdo, $binding, $job, null);
                if (
                    $replay->policy->binding->id !== $binding->id || $replay->requestSha256 !== $frozen->digest
                    || $attempt === false || $attempt['attemptId'] !== $replay->attemptId
                    || !hash_equals(
                        $replay->candidateSha256,
                        self::replayCandidateDigest($pdo, $binding, $job, $attempt),
                    )
                    || $job['first_permit_ms'] === null
                ) {
                    self::conflict();
                }
                $until = min(
                    $until,
                    $replay->cutoffEpochMs,
                    (int) $job['first_permit_ms'] + $replay->policy->windowMs,
                    $job['continuation_ms'] === null ? PHP_INT_MAX : (int) $job['continuation_ms'],
                );
            }
            if ($until <= max((int) $job['due_ms'], PostgresWorkerStore::clock($pdo))) {
                self::conflict();
            }
            PostgresStorage::sql($pdo, <<<'SQL'
                UPDATE vat_sdk_durable.jobs SET worker_state='retry_scheduled', worker_reason='manual_retry',
                    lease_owner=NULL, lease_until=NULL, manual_only=true,
                    manual_until=to_timestamp(?::numeric/1000), manual_request_sha256=?,
                    frozen_bytes=pg_catalog.decode(?,'hex'), frozen_sha256=?, frozen_format=?,
                    due_at=greatest(due_at,clock_timestamp())
                WHERE (binding_id,id)=(?,?)
                SQL, [
                $until, $frozen->digest, bin2hex($frozen->body), $frozen->digest, $frozen->format, $binding->id, $jobId,
            ]);
        });
    }

    /** Retain independently observed CORE acceptance from the exact unresolved attempt. */
    public function reconcile(
        #[SensitiveParameter] Binding $binding,
        string $jobId,
        string $attemptId,
        string $requestSha256,
        #[SensitiveParameter] stdClass $receipt,
        #[SensitiveParameter] OperatorAction $action,
    ): void {
        $this->transactions->owned(function (PDO $pdo) use (
            $binding,
            $jobId,
            $attemptId,
            $requestSha256,
            $receipt,
            $action,
        ): void {
            $job = $this->target($pdo, $binding, $jobId);
            $fields = (object) array_intersect_key(get_object_vars($receipt), array_fill_keys([
                'id', 'httpStatus', 'result', 'sourceProfileId', 'sourceId', 'revision', 'eventType', 'supplyDate',
                'provenance',
            ], true));
            ReceiptProof::validateFacts(
                $job['source_profile_id'],
                $job['revision'],
                $job['event_type'],
                $job['supply_date'],
                $fields,
            );
            if (
                strlen($fields->sourceId) > 65_000 || !preg_match('/\A[0-9a-f]{32}\z/D', $attemptId)
                || !preg_match('/\A[0-9a-f]{64}\z/D', $requestSha256)
            ) {
                self::conflict();
            }
            if (!self::audit($pdo, $action, 'reconcile', $binding, $jobId, [$attemptId, $requestSha256, $fields])) {
                return;
            }
            self::mutable($pdo, $job);
            if (
                (!$job['uncertain'] && !$job['restore_review'] && $job['effective_state'] !== 'leased')
                || $job['frozen_sha256'] !== $requestSha256
            ) {
                self::conflict();
            }
            $frozen = PostgresWorkerStore::frozen($pdo, $binding, $job);
            $attempt = self::attempt($pdo, $binding, $job, $attemptId);
            if ($attempt === false || $frozen->digest !== $requestSha256) {
                self::conflict();
            }
            self::suspendAttempts($pdo, $binding, $job);
            PostgresStorage::sql($pdo, <<<'SQL'
                UPDATE vat_sdk_durable.dispatch_attempts SET outcome='accepted' WHERE (binding_id,job_id,id)=(?,?,?)
                SQL, [$binding->id, $jobId, $attemptId]);
            $timestamp = PostgresStorage::sql($pdo, <<<'SQL'
                UPDATE vat_sdk_durable.jobs SET worker_state='delivered', worker_reason='reconciled',
                    lease_owner=NULL, lease_until=NULL, restore_review=false, uncertain=false,
                    manual_until=NULL, manual_request_sha256=NULL
                WHERE (binding_id,id)=(?,?)
                RETURNING to_char(clock_timestamp() AT TIME ZONE 'UTC','YYYY-MM-DD"T"HH24:MI:SS.US"Z"')
                SQL, [$binding->id, $jobId])->fetchColumn();
            PostgresWorkerStore::writeReceipt(
                $pdo,
                $binding,
                $jobId,
                $attemptId,
                $attempt['generation'],
                $attempt['epoch'],
                $requestSha256,
                $fields,
                $timestamp,
            );
        });
    }

    public function quarantine(
        #[SensitiveParameter] Binding $binding,
        string $jobId,
        #[SensitiveParameter] OperatorAction $action,
    ): void {
        $this->transactions->owned(function (PDO $pdo) use ($binding, $jobId, $action): void {
            $job = $this->target($pdo, $binding, $jobId);
            if (!self::audit($pdo, $action, 'quarantine', $binding, $jobId)) {
                return;
            }
            if ((int) $job['lease_ms'] > PostgresWorkerStore::clock($pdo)) {
                self::conflict();
            }
            try {
                PostgresStorage::verifyRetained($pdo, $binding, $job);
            } catch (DurableException $error) {
                PostgresWorkerStore::hold($pdo, $binding);
                $uncertain = self::suspendAttempts($pdo, $binding, $job) || $job['uncertain'];
                self::suspendJob($pdo, $binding, $jobId, 'quarantined', self::integrityReason($error), $uncertain);
                return;
            }
            self::conflict();
        });
    }

    public function releaseAdmissionHold(
        #[SensitiveParameter] Binding $binding,
        #[SensitiveParameter] OperatorAction $action,
    ): void {
        $this->transactions->owned(function (PDO $pdo) use ($binding, $action): void {
            PostgresWorkerStore::guard($pdo, $this->execution);
            $retained = PostgresStorage::binding($pdo, $binding);
            if (!self::audit($pdo, $action, 'release_admission', $binding)) {
                return;
            }
            self::requireNoRecovery($pdo);
            $held = PostgresStorage::sql($pdo, <<<'SQL'
                SELECT admission_held FROM vat_sdk_durable.bindings WHERE id=?
                SQL, [$binding->id])->fetchColumn();
            if (!$held || $retained > self::MAX_SCAN) {
                self::conflict();
            }
            $ids = PostgresStorage::sql($pdo, <<<'SQL'
                SELECT id FROM vat_sdk_durable.jobs WHERE binding_id=? ORDER BY id LIMIT 10001
                SQL, [$binding->id])->fetchAll(PDO::FETCH_COLUMN);
            if (count($ids) !== $retained) {
                self::conflict();
            }
            $deadline = hrtime(true) + 10_000_000_000;
            foreach ($ids as $id) {
                $job = PostgresStorage::job($pdo, $binding, [$id]);
                if ($job === false || hrtime(true) >= $deadline) {
                    self::conflict();
                }
                PostgresStorage::verifyRetained($pdo, $binding, $job);
            }
            PostgresStorage::sql($pdo, <<<'SQL'
                UPDATE vat_sdk_durable.bindings SET admission_held=false WHERE id=?
                SQL, [$binding->id]);
        });
    }

    /** Explicitly remove the delivered payload while retaining admission, attempt and receipt proofs. */
    public function compact(
        #[SensitiveParameter] Binding $binding,
        string $jobId,
        #[SensitiveParameter] OperatorAction $action,
    ): void {
        $this->transactions->owned(function (PDO $pdo) use ($binding, $jobId, $action): void {
            $job = $this->target($pdo, $binding, $jobId);
            if (!self::audit($pdo, $action, 'compact', $binding, $jobId)) {
                return;
            }
            self::requireNoRecovery($pdo);
            if ($job['effective_state'] !== 'delivered' || $job['restore_review']) {
                self::conflict();
            }
            PostgresStorage::verifyRetained($pdo, $binding, $job);
            if ($job['compacted_version'] !== null) {
                return;
            }
            $receipt = PostgresStorage::sql($pdo, <<<'SQL'
                SELECT proof FROM vat_sdk_durable.receipts WHERE (binding_id,job_id)=(?,?)
                SQL, [$binding->id, $jobId])->fetchColumn();
            if (!is_string($receipt)) {
                self::conflict();
            }
            $proof = RetainedJob::digest($binding, $job, $receipt);
            PostgresStorage::sql($pdo, <<<'SQL'
                UPDATE vat_sdk_durable.jobs SET compacted_version=1, compacted_sha256=?,
                    body_bytes=NULL, frozen_bytes=NULL WHERE (binding_id,id)=(?,?)
                SQL, [$proof, $binding->id, $jobId]);
        });
    }

    /**
     * Capture on the independent authoritative source after fencing all admissions and worker writes.
     * Retain the digest with the authenticated inventory and the snapshot/incident identity.
     */
    public function captureRecoveryInventory(): string
    {
        return $this->transactions->owned(function (PDO $pdo): string {
            self::requireNoRecovery($pdo);
            PostgresWorkerStore::guard($pdo, $this->execution);
            return self::recoveryInventory($pdo);
        }, exclusiveStore: true);
    }

    /** Call on the isolated restored primary after fencing and stopping all old worker processes. */
    public function beginRecovery(#[SensitiveParameter] OperatorAction $action): void
    {
        $this->transactions->owned(function (PDO $pdo) use ($action): void {
            PostgresWorkerStore::guard($pdo, $this->execution);
            if (!self::audit($pdo, $action, 'begin_restore')) {
                return;
            }
            self::requireNoRecovery($pdo);
            PostgresStorage::sql($pdo, <<<'SQL'
                UPDATE vat_sdk_durable.store SET generation=gen_random_uuid(), recovery_id=? WHERE singleton
                SQL, [$action->id]);
            Transactions::command($pdo, <<<'SQL'
                UPDATE vat_sdk_durable.dispatch_attempts SET outcome='unknown' WHERE outcome='pending'
                SQL);
            Transactions::command($pdo, <<<'SQL'
                UPDATE vat_sdk_durable.jobs SET restore_review=true, uncertain=true,
                    worker_state=CASE WHEN worker_state='quarantined' THEN worker_state ELSE 'outcome_unknown' END,
                    lease_owner=NULL, lease_until=NULL, manual_only=true, manual_until=NULL, manual_request_sha256=NULL
                WHERE coalesce(worker_state,state)<>'delivered'
                SQL);
        }, exclusiveStore: true);
    }

    /** A hold keeps possible remote effects unresolved. Verified unsent requires external evidence. */
    public function reviewRestoredJob(
        #[SensitiveParameter] Binding $binding,
        string $jobId,
        mixed $verifiedUnsent,
        #[SensitiveParameter] OperatorAction $action,
    ): void {
        if (!is_bool($verifiedUnsent)) {
            self::conflict();
        }
        $this->transactions->owned(function (PDO $pdo) use ($binding, $jobId, $verifiedUnsent, $action): void {
            $job = $this->target($pdo, $binding, $jobId);
            if (!self::audit($pdo, $action, 'review_restore', $binding, $jobId, [$verifiedUnsent])) {
                return;
            }
            if (PostgresStorage::recovery($pdo) === null || !$job['restore_review']) {
                self::conflict();
            }
            if (!$verifiedUnsent) {
                PostgresStorage::sql($pdo, <<<'SQL'
                    UPDATE vat_sdk_durable.jobs SET restore_review=false,
                        worker_reason=CASE WHEN worker_reason='remote_rejected' THEN worker_reason
                            ELSE 'recovery_unresolved' END WHERE (binding_id,id)=(?,?)
                    SQL, [$binding->id, $jobId]);
                return;
            }
            $attempt = PostgresStorage::sql($pdo, <<<'SQL'
                SELECT 1 FROM vat_sdk_durable.dispatch_attempts WHERE (binding_id,job_id)=(?,?) LIMIT 1
                SQL, [$binding->id, $jobId])->fetchColumn();
            if ($attempt !== false || (int) $job['permits'] !== 0 || $job['effective_state'] === 'quarantined') {
                self::conflict();
            }
            PostgresStorage::verifyRetained($pdo, $binding, $job);
            PostgresStorage::sql($pdo, <<<'SQL'
                UPDATE vat_sdk_durable.jobs SET restore_review=false, uncertain=false, worker_state=NULL,
                    worker_reason=NULL, manual_only=false WHERE (binding_id,id)=(?,?)
                SQL, [$binding->id, $jobId]);
        });
    }

    /**
     * The operator independently verifies inventory provenance and reconciles remote outcomes.
     * A digest calculated from the restored copy cannot establish that its inventory is complete.
     */
    public function completeRecovery(
        string $recoveryId,
        #[SensitiveParameter] OperatorAction $action,
        #[SensitiveParameter] ?string $fencedInventorySha256 = null,
    ): void {
        self::assertId($recoveryId);
        if ($fencedInventorySha256 === null || !preg_match('/\A[0-9a-f]{64}\z/D', $fencedInventorySha256)) {
            throw new DurableException('recovery_inventory_required');
        }
        $this->transactions->owned(function (PDO $pdo) use ($recoveryId, $action, $fencedInventorySha256): void {
            PostgresWorkerStore::guard($pdo, $this->execution);
            if (!self::audit($pdo, $action, 'complete_restore', details: [$recoveryId, $fencedInventorySha256])) {
                return;
            }
            $unreviewed = $pdo->query(<<<'SQL'
                SELECT 1 FROM vat_sdk_durable.jobs WHERE restore_review LIMIT 1
                SQL)->fetchColumn();
            if (PostgresStorage::recovery($pdo) !== $recoveryId || $unreviewed !== false) {
                self::conflict();
            }
            if (!hash_equals($fencedInventorySha256, self::recoveryInventory($pdo))) {
                throw new DurableException('recovery_inventory_mismatch');
            }
            Transactions::command($pdo, 'UPDATE vat_sdk_durable.store SET recovery_id=NULL WHERE singleton');
        }, exclusiveStore: true);
    }

    private static function recoveryInventory(#[SensitiveParameter] PDO $pdo): string
    {
        $rows = $pdo->query(<<<'SQL'
            SELECT encode(sha256(convert_to(facts::text,'UTF8')),'hex') FROM (
                SELECT 0 AS kind, ''::text AS binding, store_id::text AS id, ''::text AS attempt,
                    jsonb_build_array('store',store_id,schema_version,contract_sha256) AS facts
                FROM vat_sdk_durable.store
                UNION ALL
                SELECT 1,id,'','',jsonb_build_array('binding',id,base_url,context_id,environment,
                    credential_ref,capacity,retained,admission_held) FROM vat_sdk_durable.bindings
                UNION ALL
                SELECT 2,binding_id,id::text,'',jsonb_build_array('series',binding_id,id,source_profile_id,
                    order_ref,line_ref,event_ref,event_type,sale_job_id,family_id,registration_sha256,
                    identity_sha256,dispatch_high_water) FROM vat_sdk_durable.series
                UNION ALL
                SELECT 3,binding_id,id::text,'',jsonb_build_array('job',binding_id,id,series_id,revision,state,
                    currency,supply_kind,to_char(supply_date,'YYYY-MM-DD'),extract(epoch FROM admitted_at),
                    intent_sha256,body_sha256,frozen_sha256,frozen_format,preflights,permits,
                    extract(epoch FROM first_permit_at),
                    CASE WHEN permits=0 THEN extract(epoch FROM due_at) END,
                    CASE WHEN permits=0 THEN retry_ordinal END)
                FROM vat_sdk_durable.jobs
                UNION ALL
                SELECT 4,binding_id,job_id::text,id,jsonb_build_array('permit',binding_id,job_id,id,
                    generation,lease_epoch,lease_owner,request_sha256,extract(epoch FROM granted_at),
                    extract(epoch FROM send_until)) FROM vat_sdk_durable.dispatch_attempts
                UNION ALL
                SELECT 5,'','','',jsonb_build_array('execution',execution_digest)
                FROM vat_sdk_durable.worker_configuration
            ) inventory ORDER BY kind,binding COLLATE "C",id COLLATE "C",attempt COLLATE "C" LIMIT 50001
            SQL);
        $digest = hash_init('sha256');
        hash_update($digest, "vat-engine.durable.php.recovery-inventory.v1\0");
        $count = 0;
        while (($row = $rows->fetchColumn()) !== false) {
            if (++$count > self::MAX_RECOVERY_ROWS) {
                throw new DurableException('recovery_inventory_limit');
            }
            hash_update($digest, $row);
        }
        return hash_final($digest);
    }

    private function target(#[SensitiveParameter] PDO $pdo, #[SensitiveParameter] Binding $binding, string $id): array
    {
        self::assertId($id);
        PostgresWorkerStore::guard($pdo, $this->execution);
        PostgresStorage::binding($pdo, $binding);
        $job = PostgresStorage::job($pdo, $binding, [$id]);
        if ($job === false) {
            self::conflict();
        }
        PostgresWorkerStore::lock($pdo, $binding, $job['family_id'], $id);
        return $job;
    }

    private static function status(#[SensitiveParameter] array $job): array
    {
        $reason = $job['worker_reason'];
        if (
            !in_array($reason, [
            'delivered', 'reconciled', 'remote_rejected', 'binding_rejected', 'preflight_unavailable', 'rate_limited',
            'invocation_interrupted', 'resolver_budget_exhausted', 'predecessor_pending', 'budget_exhausted',
            'lease_unverifiable', 'permit_unverifiable', 'permit_unusable', 'dispatch_unverifiable',
            'dispatch_interrupted', 'receipt_unverifiable', 'corrupt_record', 'unsupported_record',
                'paused_by_operator', 'manual_retry', 'recovery_unresolved',
            ], true)
        ) {
            $reason = $job['state'] === 'needs_attention' ? 'historical_facts_missing' : null;
        }
        return [
            'jobId' => $job['job_id'], 'state' => $job['effective_state'],
            'reason' => $job['restore_review'] ? 'recovery_required' : $reason,
            'uncertain' => $job['uncertain'], 'preflightStarts' => (int) $job['preflights'],
            'postPermits' => (int) $job['permits'],
            'nextDueAtEpochMs' => !$job['restore_review']
                && in_array($job['effective_state'], ['queued', 'retry_scheduled'], true) ? (int) $job['due_ms'] : null,
        ];
    }

    private static function audit(
        #[SensitiveParameter] PDO $pdo,
        #[SensitiveParameter] OperatorAction $action,
        string $kind,
        #[SensitiveParameter] ?Binding $binding = null,
        ?string $jobId = null,
        #[SensitiveParameter] array $details = [],
    ): bool {
        $sha = hash('sha256', CanonicalJson::encode((object) [
            'action' => $action->id, 'actor' => $action->actorId, 'evidence' => $action->evidenceId,
            'kind' => $kind, 'binding' => $binding?->id, 'job' => $jobId, 'details' => (object) $details,
        ]));
        $fresh = PostgresStorage::sql($pdo, <<<'SQL'
            INSERT INTO vat_sdk_durable.operator_actions (id,actor_id,evidence_id,binding_id,job_id,kind,command_sha256)
            VALUES (?,?,?,?,?,?,?) ON CONFLICT (id) DO NOTHING RETURNING id
            SQL, [
            $action->id, $action->actorId, $action->evidenceId, $binding?->id, $jobId, $kind, $sha,
        ])->fetchColumn();
        if ($fresh !== false) {
            return true;
        }
        $prior = PostgresStorage::sql($pdo, <<<'SQL'
            SELECT command_sha256 FROM vat_sdk_durable.operator_actions WHERE id=?
            SQL, [$action->id])->fetchColumn();
        if ($prior !== $sha) {
            self::conflict();
        }
        return false;
    }

    private static function integrityReason(DurableException $error): string
    {
        return $error->reason === 'unsupported_record' ? 'unsupported_record' : 'corrupt_record';
    }

    private static function mutable(#[SensitiveParameter] PDO $pdo, #[SensitiveParameter] array $job): void
    {
        if (
            (int) $job['lease_ms'] > PostgresWorkerStore::clock($pdo)
            || in_array($job['effective_state'], ['quarantined', 'delivered'], true)
        ) {
            self::conflict();
        }
    }

    private static function attempt(
        #[SensitiveParameter] PDO $pdo,
        #[SensitiveParameter] Binding $binding,
        #[SensitiveParameter] array $job,
        ?string $attempt,
    ): array|false {
        $row = PostgresStorage::sql($pdo, <<<'SQL'
            SELECT id AS "attemptId", generation, lease_epoch::text AS epoch, request_sha256 AS "requestSha256",
                floor(extract(epoch FROM granted_at)*1000)::bigint AS "grantedAtEpochMs"
            FROM vat_sdk_durable.dispatch_attempts
            WHERE (binding_id,job_id)=(?,?) AND outcome IN ('pending','unknown') AND request_sha256=?
              AND (?::text IS NULL OR id=?)
            ORDER BY granted_at DESC,id LIMIT 1
            SQL, [$binding->id, $job['job_id'], $job['frozen_sha256'], $attempt, $attempt])->fetch(PDO::FETCH_ASSOC);
        return $row;
    }

    private static function suspendAttempts(
        #[SensitiveParameter] PDO $pdo,
        #[SensitiveParameter] Binding $binding,
        #[SensitiveParameter] array $job,
    ): bool {
        return PostgresStorage::sql($pdo, <<<'SQL'
            UPDATE vat_sdk_durable.dispatch_attempts SET outcome='unknown'
            WHERE (binding_id,job_id)=(?,?) AND outcome='pending'
            SQL, [$binding->id, $job['job_id']])->rowCount() > 0;
    }

    private static function replayCandidateDigest(
        #[SensitiveParameter] PDO $pdo,
        #[SensitiveParameter] Binding $binding,
        #[SensitiveParameter] array $job,
        #[SensitiveParameter] array $attempt,
    ): string {
        $generation = $pdo->query('SELECT generation FROM vat_sdk_durable.store WHERE singleton')->fetchColumn();
        return hash('sha256', "vat-engine.durable.php.replay-candidate.v1\0" . CanonicalJson::encode((object) [
            'binding' => $binding->id, 'job' => $job['job_id'], 'generation' => $generation,
            'attempt' => (object) $attempt, 'permits' => $job['permits'], 'preflights' => $job['preflights'],
            'state' => $job['effective_state'], 'dueMs' => $job['due_ms'], 'uncertain' => $job['uncertain'],
            'reason' => $job['worker_reason'],
        ]));
    }

    private static function suspendJob(
        #[SensitiveParameter] PDO $pdo,
        #[SensitiveParameter] Binding $binding,
        string $jobId,
        string $state,
        string $reason,
        bool $uncertain,
    ): void {
        PostgresStorage::sql($pdo, <<<'SQL'
            UPDATE vat_sdk_durable.jobs SET worker_state=?, worker_reason=?, uncertain=?::boolean,
                lease_owner=NULL, lease_until=NULL, manual_until=NULL, manual_request_sha256=NULL
            WHERE (binding_id,id)=(?,?)
            SQL, [$state, $reason, $uncertain ? 'true' : 'false', $binding->id, $jobId]);
    }

    private static function requireNoRecovery(#[SensitiveParameter] PDO $pdo): void
    {
        if (PostgresStorage::recovery($pdo) !== null) {
            throw new DurableException('recovery_required');
        }
    }

    private static function assertId(string $id): void
    {
        if (!SupplyIntent::isJobId($id)) {
            self::conflict();
        }
    }

    private static function conflict(): never
    {
        throw new DurableException('operation_conflict');
    }
}
