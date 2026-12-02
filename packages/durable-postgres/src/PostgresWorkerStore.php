<?php

declare(strict_types=1);

namespace VatEngine\DurablePostgres;

use PDO;
use SensitiveParameter;
use stdClass;
use VatEngine\Durable\Binding;
use VatEngine\Durable\CanonicalJson;
use VatEngine\Durable\Claim;
use VatEngine\Durable\Continuation;
use VatEngine\Durable\DurableException;
use VatEngine\Durable\Execution;
use VatEngine\Durable\FrozenSupply;
use VatEngine\Durable\Outcome;
use VatEngine\Durable\PermitDecision;
use VatEngine\Durable\ReceiptProof;
use VatEngine\Durable\SupplyIntent;
use VatEngine\Durable\WorkerStorage;
use VatEngine\Sdk\Wire\JsonDocument;

/** @internal Authoritative SQL commands. A worker never retains these PDO locks during I/O. */
final readonly class PostgresWorkerStore implements WorkerStorage
{
    private const UNRESOLVED = "('queued','waiting_dependency','retry_scheduled','leased')";

    /** @internal */
    public function __construct(private Transactions $transactions)
    {
    }

    /** @param non-empty-list<Binding> $bindings */
    public function claim(
        #[SensitiveParameter] array $bindings,
        Execution $execution,
        ?Continuation $continuation,
    ): ?Claim {
        return $this->transactions->owned(static function (PDO $pdo) use (
            $bindings,
            $execution,
            $continuation,
        ): ?Claim {
            $generation = self::guard($pdo, $execution);
            if (PostgresStorage::recovery($pdo) !== null) {
                return null;
            }
            $active = $pdo->query(<<<'SQL'
                SELECT count(*) FROM vat_sdk_durable.jobs
                WHERE lease_owner IS NOT NULL AND lease_until > clock_timestamp()
                SQL)->fetchColumn();
            if ((int) $active >= $execution->concurrency) {
                return null;
            }
            $byId = array_column($bindings, null, 'id');
            $ids = implode(',', array_fill(0, count($byId), '?'));
            $states = self::UNRESOLVED;
            $candidate = PostgresStorage::sql($pdo, <<<SQL
                SELECT j.id, j.binding_id, s.family_id
                FROM vat_sdk_durable.jobs j
                JOIN vat_sdk_durable.series s ON (s.binding_id,s.id)=(j.binding_id,j.series_id)
                JOIN vat_sdk_durable.bindings b ON b.id=j.binding_id
                WHERE j.binding_id IN ($ids)
                AND NOT b.admission_held AND NOT j.restore_review
                AND coalesce(j.worker_state,j.state) IN $states
                AND j.due_at <= clock_timestamp()
                AND (j.lease_until IS NULL OR j.lease_until <= clock_timestamp())
                AND (s.sale_job_id IS NULL OR EXISTS (
                    SELECT FROM vat_sdk_durable.receipts r WHERE (r.binding_id,r.job_id)=(s.binding_id,s.sale_job_id)
                ))
                AND NOT EXISTS (
                    SELECT FROM vat_sdk_durable.jobs a JOIN vat_sdk_durable.series f
                      ON (f.binding_id,f.id)=(a.binding_id,a.series_id)
                    WHERE a.binding_id=j.binding_id AND f.family_id=s.family_id AND a.lease_until > clock_timestamp()
                )
                AND NOT EXISTS (
                    SELECT FROM vat_sdk_durable.jobs p WHERE p.binding_id=j.binding_id AND p.series_id=j.series_id
                      AND p.revision<j.revision AND coalesce(p.worker_state,p.state) <> 'delivered'
                )
                ORDER BY j.due_at, j.admitted_at, j.id
                LIMIT 1 FOR UPDATE OF b SKIP LOCKED
                SQL, array_keys($byId))->fetch(PDO::FETCH_ASSOC);
            if ($candidate === false) {
                return null;
            }
            $binding = $byId[$candidate['binding_id']];
            $jobId = $candidate['id'];
            self::lock($pdo, $binding, $candidate['family_id'], $jobId);
            $row = PostgresStorage::job($pdo, $binding, [$jobId]);
            if ($row === false || self::predecessor($pdo, $binding, $row)) {
                return null;
            }
            $interrupted = PostgresStorage::sql($pdo, <<<'SQL'
                UPDATE vat_sdk_durable.dispatch_attempts SET outcome='unknown'
                WHERE (binding_id,job_id)=(?,?) AND outcome='pending'
                SQL, [$binding->id, $jobId])->rowCount() > 0;
            $uncertain = $interrupted || $row['uncertain'];
            if (!self::mayStart($row, $binding, $execution, $continuation, $uncertain, self::clock($pdo))) {
                self::pause($pdo, $binding, $jobId, $uncertain, 'budget_exhausted');
                return null;
            }
            try {
                $frozen = self::frozen($pdo, $binding, $row);
            } catch (DurableException $error) {
                self::hold($pdo, $binding);
                $reason = $error->reason === 'unsupported_record' ? 'unsupported_record' : 'corrupt_record';
                self::pause($pdo, $binding, $jobId, $uncertain, $reason, 'quarantined');
                return null;
            }
            $owner = PostgresStorage::uuid();
            $epoch = PostgresStorage::sql($pdo, <<<'SQL'
                UPDATE vat_sdk_durable.jobs SET worker_state='leased', lease_owner=?, lease_epoch=lease_epoch+1,
                    lease_until=clock_timestamp()+?::integer*interval '1 millisecond', uncertain=?::boolean,
                    frozen_bytes=pg_catalog.decode(?, 'hex'), frozen_sha256=?, frozen_format=?, worker_reason=NULL
                WHERE (binding_id,id)=(?,?) RETURNING lease_epoch::text
                SQL, [
                $owner, $execution->leaseMs, $uncertain ? 'true' : 'false',
                bin2hex($frozen->body), $frozen->digest, $frozen->format, $binding->id, $jobId,
            ])->fetchColumn();
            return new Claim(
                $jobId,
                $generation,
                $epoch,
                $owner,
                $row['family_id'],
                (int) $row['retry_ordinal'],
                $frozen,
            );
        });
    }

    public function renew(#[SensitiveParameter] Claim $claim, Execution $execution): bool
    {
        return $this->transactions->owned(static function (PDO $pdo) use ($claim, $execution): bool {
            if (self::leased($pdo, $claim, $execution) === null) {
                return false;
            }
            return PostgresStorage::sql($pdo, <<<'SQL'
                UPDATE vat_sdk_durable.jobs SET lease_until=clock_timestamp()+?::integer*interval '1 millisecond'
                WHERE (binding_id,id)=(?,?) AND lease_until > clock_timestamp()
                SQL, [$execution->leaseMs, $claim->frozen->binding->id, $claim->jobId])->rowCount() === 1;
        }, budgetMs: min($execution->renewalMs, $execution->permitReconcileMs));
    }

    public function startPreflight(#[SensitiveParameter] Claim $claim, Execution $execution): bool
    {
        return $this->transactions->owned(static function (PDO $pdo) use ($claim, $execution): bool {
            $row = self::leased($pdo, $claim, $execution);
            if (
                $row === null || (int) $row['preflights'] >= $execution->preflightStarts
                || $row['preflight_epoch'] === $claim->epoch
            ) {
                return false;
            }
            return PostgresStorage::sql($pdo, <<<'SQL'
                UPDATE vat_sdk_durable.jobs SET preflights=preflights+1, preflight_epoch=lease_epoch
                WHERE (binding_id,id)=(?,?) AND lease_until > clock_timestamp()
                SQL, [$claim->frozen->binding->id, $claim->jobId])->rowCount() === 1;
        }, budgetMs: $execution->preflightMs);
    }

    public function beginDispatch(
        #[SensitiveParameter] Claim $claim,
        string $attempt,
        Execution $execution,
        ?Continuation $continuation,
        int $remainingMs,
        int $databaseBudgetMs,
    ): int|PermitDecision|null {
        return $this->transactions->owned(static function (PDO $pdo) use (
            $claim,
            $attempt,
            $execution,
            $continuation,
            $remainingMs,
        ): int|PermitDecision|null {
            $row = self::leased($pdo, $claim, $execution);
            $binding = $claim->frozen->binding;
            if ($row === null || $row['preflight_epoch'] !== $claim->epoch || $remainingMs < 1) {
                return null;
            }
            $previous = self::attempt($pdo, $claim);
            if ($previous !== false) {
                return self::remaining($pdo, $claim, $attempt, $previous, $execution, $row);
            }
            $now = self::clock($pdo);
            $horizon = min(
                (int) $row['lease_ms'] - $execution->leaseMarginMs,
                self::horizon($row, $binding, $execution, $continuation, $row['uncertain']),
            );
            if (
                !self::mayStart($row, $binding, $execution, $continuation, $row['uncertain'], $now)
                || (int) $row['lease_ms'] - $now <= $remainingMs + $execution->leaseMarginMs
                || self::frozen($pdo, $binding, $row)->digest !== $claim->frozen->digest
            ) {
                return null;
            }
            if (self::predecessor($pdo, $binding, $row)) {
                self::pause($pdo, $binding, $claim->jobId, $row['uncertain'], 'predecessor_pending', 'retry_scheduled');
                return PermitDecision::WaitingPredecessor;
            }
            $lifetime = min($remainingMs, $horizon - $now);
            $granted = PostgresStorage::sql($pdo, <<<'SQL'
                WITH instant AS (SELECT clock_timestamp() AS t)
                INSERT INTO vat_sdk_durable.dispatch_attempts (
                    binding_id, job_id, generation, lease_epoch, lease_owner, id, request_sha256, granted_at, send_until
                )
                SELECT ?,?,?,?,?,?,?,t,least(t+?::integer*interval '1 millisecond',to_timestamp(?::numeric/1000))
                FROM instant WHERE t < to_timestamp(?::numeric/1000)
                RETURNING granted_at::text
                SQL, [
                $binding->id, $claim->jobId, $claim->generation, $claim->epoch, $claim->owner,
                $attempt, $claim->frozen->digest, $lifetime, $horizon, $horizon,
            ])->fetchColumn();
            if ($granted === false) {
                return null;
            }
            $policy = $continuation?->binding->id === $binding->id ? $continuation : null;
            PostgresStorage::sql($pdo, <<<'SQL'
                UPDATE vat_sdk_durable.jobs SET permits=permits+1,
                    continuation_digest=CASE WHEN first_permit_at IS NULL THEN ? ELSE continuation_digest END,
                    continuation_until=CASE WHEN first_permit_at IS NULL
                        THEN ?::timestamptz+?::integer*interval '1 millisecond' ELSE continuation_until END,
                    first_permit_at=coalesce(first_permit_at,?::timestamptz),
                    manual_until=NULL, manual_request_sha256=NULL
                WHERE (binding_id,id)=(?,?)
                SQL, [
                $policy?->digest, $granted, $policy?->windowMs, $granted, $binding->id, $claim->jobId,
            ]);
            PostgresStorage::sql($pdo, <<<'SQL'
                UPDATE vat_sdk_durable.series SET dispatch_high_water=greatest(dispatch_high_water,?::bigint)
                WHERE (binding_id,id)=(?,?)
                SQL, [$row['revision'], $binding->id, $row['series_id']]);
            return self::remaining($pdo, $claim, $attempt, self::attempt($pdo, $claim), $execution, $row) ?? 0;
        }, budgetMs: $databaseBudgetMs);
    }

    public function reconcileDispatch(
        #[SensitiveParameter] Claim $claim,
        string $attempt,
        Execution $execution,
        int $databaseBudgetMs,
    ): ?int {
        return $this->transactions->owned(static function (PDO $pdo) use ($claim, $attempt, $execution): ?int {
            $row = self::leased($pdo, $claim, $execution);
            if ($row === null || $row['preflight_epoch'] !== $claim->epoch) {
                return null;
            }
            $previous = self::attempt($pdo, $claim);
            if ($previous === false) {
                return 0;
            }
            return self::remaining($pdo, $claim, $attempt, $previous, $execution, $row);
        }, budgetMs: $databaseBudgetMs);
    }

    public function finish(
        #[SensitiveParameter] Claim $claim,
        ?string $attempt,
        #[SensitiveParameter] Outcome $outcome,
        Execution $execution,
        ?Continuation $continuation,
    ): bool {
        return $this->transactions->owned(static function (PDO $pdo) use (
            $claim,
            $attempt,
            $outcome,
            $execution,
            $continuation,
        ): bool {
            $row = self::leased($pdo, $claim, $execution);
            if ($row === null) {
                return false;
            }
            $previous = self::attempt($pdo, $claim);
            if ($previous === false ? $attempt !== null : !self::matches($claim, $attempt, $previous)) {
                return false;
            }
            $binding = $claim->frozen->binding;
            $uncertain = $row['uncertain'] || $outcome->uncertain;
            $now = self::clock($pdo);
            $delay = $outcome->retryDelayMs;
            $retry = $delay !== null && $delay > 0
                && (!$row['manual_only'] || $previous === false)
                && (int) $row['permits'] < $execution->postPermits
                && (int) $row['preflights'] < $execution->preflightStarts
                && $delay < self::horizon($row, $binding, $execution, $continuation, $uncertain) - $now;
            $receipt = $outcome->receipt;
            if ($receipt !== null && ($previous === false || $attempt === null)) {
                return false;
            }
            $state = $receipt !== null ? 'delivered'
                : ($retry ? 'retry_scheduled' : ($uncertain ? 'outcome_unknown' : 'needs_attention'));
            $finished = PostgresStorage::sql($pdo, <<<'SQL'
                UPDATE vat_sdk_durable.jobs SET worker_state=?, uncertain=?::boolean, worker_reason=?,
                    lease_owner=NULL, lease_until=NULL,
                    due_at=greatest(due_at,clock_timestamp()+?::integer*interval '1 millisecond'),
                    retry_ordinal=retry_ordinal+?::integer
                WHERE (binding_id,id)=(?,?) AND lease_until > clock_timestamp()
                RETURNING to_char(clock_timestamp() AT TIME ZONE 'UTC','YYYY-MM-DD"T"HH24:MI:SS.US"Z"')
                SQL, [
                $state, $uncertain && $receipt === null ? 'true' : 'false', $outcome->reason,
                min(max(0, $delay ?? 0), 2147483647), $retry ? 1 : 0, $binding->id, $claim->jobId,
            ])->fetchColumn();
            if ($finished === false) {
                return false;
            }
            if ($previous !== false) {
                $final = $receipt !== null ? 'accepted' : ($outcome->uncertain ? 'unknown' : 'rejected');
                PostgresStorage::sql($pdo, <<<'SQL'
                    UPDATE vat_sdk_durable.dispatch_attempts SET outcome=? WHERE (binding_id,job_id,id)=(?,?,?)
                    SQL, [$final, $binding->id, $claim->jobId, $attempt]);
            }
            if ($receipt !== null) {
                $frozen = self::frozen($pdo, $binding, $row);
                if ($frozen->digest !== $claim->frozen->digest) {
                    throw new DurableException('corrupt_record');
                }
                ReceiptProof::validate($frozen->intent, $receipt);
                self::writeReceipt(
                    $pdo,
                    $binding,
                    $claim->jobId,
                    $attempt,
                    $claim->generation,
                    $claim->epoch,
                    $frozen->digest,
                    $receipt,
                    $finished,
                );
            }
            return true;
        });
    }

    /** @internal Save a validated receipt under the existing authoritative job and attempt locks. */
    public static function writeReceipt(
        #[SensitiveParameter] PDO $pdo,
        #[SensitiveParameter] Binding $binding,
        string $jobId,
        string $attempt,
        string $generation,
        string $epoch,
        string $requestDigest,
        #[SensitiveParameter] stdClass $receipt,
        string $acceptedAt,
    ): void {
        $sealed = (object) [...get_object_vars($receipt), 'acceptedAt' => $acceptedAt];
        $proof = ReceiptProof::digest($binding, $jobId, $attempt, $generation, $epoch, $requestDigest, $sealed);
        PostgresStorage::sql($pdo, <<<'SQL'
            INSERT INTO vat_sdk_durable.receipts (binding_id, job_id, attempt_id, proof_version, receipt_bytes, proof)
            VALUES (?,?,?,1,pg_catalog.decode(?,'hex'),?)
            SQL, [$binding->id, $jobId, $attempt, bin2hex(CanonicalJson::encode($sealed)), $proof]);
    }

    /** @internal Verify retained receipt before exposing a dependency or repeat admission. */
    public static function readReceipt(
        #[SensitiveParameter] PDO $pdo,
        #[SensitiveParameter] Binding $binding,
        #[SensitiveParameter] array $job,
        #[SensitiveParameter] ?SupplyIntent $intent,
    ): string {
        $row = PostgresStorage::sql($pdo, <<<'SQL'
            SELECT r.proof_version, r.proof, pg_catalog.encode(r.receipt_bytes,'hex') AS bytes,
                a.id, a.generation, a.lease_epoch::text, a.request_sha256, a.outcome
            FROM vat_sdk_durable.receipts r JOIN vat_sdk_durable.dispatch_attempts a
            ON (a.binding_id,a.job_id,a.id)=(r.binding_id,r.job_id,r.attempt_id)
            WHERE (r.binding_id,r.job_id)=(?,?)
            SQL, [$binding->id, $job['job_id']])->fetch(PDO::FETCH_ASSOC);
        try {
            if (!in_array((int) $job['frozen_format'], [1, FrozenSupply::CURRENT_FORMAT], true)) {
                throw new DurableException('unsupported_record');
            }
            if (
                $row === false || (int) $row['proof_version'] !== 1 || $row['outcome'] !== 'accepted'
                || $row['request_sha256'] !== $job['frozen_sha256']
            ) {
                throw new DurableException('corrupt_record');
            }
            if ($intent === null) {
                RetainedJob::verify($binding, $job, $row['proof']);
            } elseif (
                !is_string($job['frozen_hex']) || !hash_equals(
                    $row['request_sha256'],
                    FrozenSupply::wireDigest($binding, hex2bin($job['frozen_hex'])),
                )
            ) {
                throw new DurableException('corrupt_record');
            }
            $bytes = hex2bin($row['bytes']);
            $receipt = (new JsonDocument(65_536, 16))->decode($bytes);
            if (
                !$receipt instanceof stdClass || !is_string($receipt->acceptedAt ?? null)
                || !preg_match(
                    '/\A[0-9]{4}-[0-9]{2}-[0-9]{2}T[0-9]{2}:[0-9]{2}:[0-9]{2}\.[0-9]{6}Z\z/D',
                    $receipt->acceptedAt,
                )
                || CanonicalJson::encode($receipt) !== $bytes
            ) {
                throw new DurableException('corrupt_record');
            }
            ReceiptProof::validateFacts(
                $job['source_profile_id'],
                $job['revision'],
                $job['event_type'],
                $job['supply_date'],
                $receipt,
            );
            $proof = ReceiptProof::digest(
                $binding,
                $job['job_id'],
                $row['id'],
                $row['generation'],
                $row['lease_epoch'],
                $row['request_sha256'],
                $receipt,
            );
            if (!hash_equals($row['proof'], $proof)) {
                throw new DurableException('corrupt_record');
            }
            return $receipt->id;
        } catch (DurableException $error) {
            throw $error->reason === 'unsupported_record' ? $error : new DurableException('corrupt_record');
        } catch (\Exception) {
            throw new DurableException('corrupt_record');
        }
    }

    /** @internal First row lock for every worker or operational transition. */
    public static function guard(#[SensitiveParameter] PDO $pdo, Execution $execution): string
    {
        $existing = $pdo->query(<<<'SQL'
            SELECT execution_digest FROM vat_sdk_durable.worker_configuration WHERE singleton FOR UPDATE
            SQL)->fetch(PDO::FETCH_ASSOC);
        $digest = $execution->storeIdentity();
        if (
            $existing === false
            || ($existing['execution_digest'] !== null && $existing['execution_digest'] !== $digest)
        ) {
            throw new DurableException('worker_configuration_mismatch');
        }
        if ($existing['execution_digest'] === null) {
            PostgresStorage::sql($pdo, <<<'SQL'
                UPDATE vat_sdk_durable.worker_configuration SET execution_digest=? WHERE singleton
                SQL, [$digest]);
        }
        return $pdo->query('SELECT generation FROM vat_sdk_durable.store WHERE singleton')->fetchColumn();
    }

    /** @internal Take the established binding, family and job locks in order. */
    public static function lock(#[SensitiveParameter] PDO $pdo, Binding $binding, string $family, string $jobId): void
    {
        PostgresStorage::binding($pdo, $binding);
        $owned = PostgresStorage::sql($pdo, <<<'SQL'
            SELECT id FROM vat_sdk_durable.sale_families WHERE (binding_id,id)=(?,?) FOR UPDATE
            SQL, [$binding->id, $family])->fetchColumn();
        if ($owned === false) {
            throw new DurableException('corrupt_record');
        }
        PostgresStorage::sql($pdo, <<<'SQL'
            SELECT id FROM vat_sdk_durable.jobs WHERE (binding_id,id)=(?,?) FOR UPDATE
            SQL, [$binding->id, $jobId])->closeCursor();
    }

    private static function leased(#[SensitiveParameter] PDO $pdo, Claim $claim, Execution $execution): ?array
    {
        if (self::guard($pdo, $execution) !== $claim->generation || PostgresStorage::recovery($pdo) !== null) {
            return null;
        }
        $binding = $claim->frozen->binding;
        self::lock($pdo, $binding, $claim->familyId, $claim->jobId);
        $row = PostgresStorage::job($pdo, $binding, [$claim->jobId]);
        return $row !== false && $row['lease_owner'] === $claim->owner && $row['lease_epoch'] === $claim->epoch
            && $row['family_id'] === $claim->familyId && (int) $row['lease_ms'] > self::clock($pdo)
            ? $row : null;
    }

    /** @internal Verify immutable wire bytes and resolve corrections only through a proven receipt. */
    public static function frozen(#[SensitiveParameter] PDO $pdo, Binding $binding, array $job): FrozenSupply
    {
        $intent = PostgresStorage::verifyJob($binding, $job);
        $original = null;
        if ($intent->saleJobId !== null) {
            $anchor = PostgresStorage::job($pdo, $binding, [$intent->saleJobId]);
            if (
                $anchor === false || $anchor['effective_state'] !== 'delivered' || $anchor['event_type'] !== 'sale'
                || $anchor['family_id'] !== $job['family_id']
            ) {
                throw new DurableException('invalid_sale_anchor');
            }
            $sale = $anchor['compacted_version'] === null ? PostgresStorage::verifyJob($binding, $anchor) : null;
            $original = self::readReceipt($pdo, $binding, $anchor, $sale);
            if (
                $intent->sourceProfileId !== $anchor['source_profile_id'] || $intent->currency !== $anchor['currency']
                || $intent->supplyKind !== $anchor['supply_kind'] || $anchor['supply_date'] > $intent->supplyDate
            ) {
                throw new DurableException('invalid_sale_anchor');
            }
        }
        $retained = $job['frozen_hex'] === null ? null : hex2bin($job['frozen_hex']);
        $format = $retained === null ? FrozenSupply::CURRENT_FORMAT : (int) $job['frozen_format'];
        $frozen = new FrozenSupply($binding, $intent, $original, $retained, $format);
        if ($retained !== null && !hash_equals($job['frozen_sha256'], $frozen->digest)) {
            throw new DurableException('corrupt_record');
        }
        return $frozen;
    }

    private static function predecessor(#[SensitiveParameter] PDO $pdo, Binding $binding, array $job): bool
    {
        return (int) PostgresStorage::sql($pdo, <<<'SQL'
            SELECT EXISTS (SELECT FROM vat_sdk_durable.jobs
                WHERE (binding_id,series_id)=(?,?) AND revision < ?::bigint
                AND coalesce(worker_state,state) <> 'delivered')::integer
            SQL, [$binding->id, $job['series_id'], $job['revision']])->fetchColumn() === 1;
    }

    private static function horizon(
        array $row,
        Binding $binding,
        Execution $execution,
        ?Continuation $policy,
        bool $uncertain,
    ): int {
        $age = (int) $row['admitted_ms'] + $execution->jobAgeMs;
        if ($row['manual_only']) {
            return $row['manual_request_sha256'] === $row['frozen_sha256'] ? min($age, (int) $row['manual_ms']) : 0;
        }
        if (!$uncertain) {
            return $age;
        }
        return $policy?->binding->id === $binding->id && $policy->digest === $row['continuation_digest']
            ? min($age, (int) $row['continuation_ms']) : 0;
    }

    private static function mayStart(
        array $row,
        Binding $binding,
        Execution $execution,
        ?Continuation $policy,
        bool $uncertain,
        int $now,
    ): bool {
        return (int) $row['permits'] < $execution->postPermits
            && (int) $row['preflights'] <= $execution->preflightStarts
            && self::horizon($row, $binding, $execution, $policy, $uncertain) > $now;
    }

    private static function pause(
        #[SensitiveParameter] PDO $pdo,
        Binding $binding,
        string $jobId,
        bool $uncertain,
        string $reason,
        ?string $state = null,
    ): void {
        PostgresStorage::sql($pdo, <<<'SQL'
            UPDATE vat_sdk_durable.jobs SET worker_state=?, uncertain=?::boolean, worker_reason=?,
                lease_owner=NULL, lease_until=NULL WHERE (binding_id,id)=(?,?)
            SQL, [
            $state ?? ($uncertain ? 'outcome_unknown' : 'needs_attention'),
            $uncertain ? 'true' : 'false', $reason, $binding->id, $jobId,
        ]);
    }

    private static function attempt(#[SensitiveParameter] PDO $pdo, Claim $claim): array|false
    {
        return PostgresStorage::sql($pdo, <<<'SQL'
            SELECT id, lease_owner, request_sha256, outcome,
                floor(extract(epoch FROM send_until)*1000)::bigint AS until_ms
            FROM vat_sdk_durable.dispatch_attempts WHERE (binding_id,job_id,generation,lease_epoch)=(?,?,?,?)
            SQL, [
            $claim->frozen->binding->id, $claim->jobId, $claim->generation, $claim->epoch,
        ])->fetch(PDO::FETCH_ASSOC);
    }

    private static function matches(Claim $claim, ?string $attempt, array $row): bool
    {
        return $row['id'] === $attempt && $row['lease_owner'] === $claim->owner
            && $row['request_sha256'] === $claim->frozen->digest && $row['outcome'] === 'pending';
    }

    private static function remaining(
        #[SensitiveParameter] PDO $pdo,
        Claim $claim,
        string $attempt,
        array|false $row,
        Execution $execution,
        array $job,
    ): ?int {
        if ($row === false || !self::matches($claim, $attempt, $row)) {
            return null;
        }
        $remaining = min((int) $row['until_ms'], (int) $job['lease_ms'] - $execution->leaseMarginMs)
            - self::clock($pdo);
        return $remaining > 0 ? $remaining : null;
    }

    /** @internal The binding row lock is already owned by the caller. */
    public static function hold(#[SensitiveParameter] PDO $pdo, #[SensitiveParameter] Binding $binding): void
    {
        PostgresStorage::sql($pdo, <<<'SQL'
            UPDATE vat_sdk_durable.bindings SET admission_held=true WHERE id=?
            SQL, [$binding->id]);
    }

    /** @internal Authoritative store time in integer milliseconds. */
    public static function clock(#[SensitiveParameter] PDO $pdo): int
    {
        return (int) $pdo->query('SELECT floor(extract(epoch FROM clock_timestamp()) * 1000)::bigint')->fetchColumn();
    }
}
