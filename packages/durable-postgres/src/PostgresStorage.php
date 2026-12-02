<?php

declare(strict_types=1);

namespace VatEngine\DurablePostgres;

use Closure;
use PDO;
use PDOStatement;
use SensitiveParameter;
use VatEngine\Durable\Binding;
use VatEngine\Durable\DurableException;
use VatEngine\Durable\Enqueued;
use VatEngine\Durable\Execution;
use VatEngine\Durable\Storage;
use VatEngine\Durable\SupplyIntent;
use VatEngine\Durable\WorkerStorage;
use VatEngine\Sdk\Client\Environment;

/** Application-owned queue admission. Construct with a factory for the independently trusted primary. */
final class PostgresStorage implements Storage
{
    private readonly Transactions $transactions;

    /** @param Closure(): PDO $connection exclusive, nonpersistent connection to the qualified primary */
    public function __construct(
        #[SensitiveParameter] Closure $connection,
        #[SensitiveParameter] string $expectedDatabase,
        #[SensitiveParameter] private readonly string $expectedStoreId,
    ) {
        if ($expectedDatabase === '' || !SupplyIntent::isJobId($expectedStoreId)) {
            throw new DurableException('invalid_store_identity');
        }
        $this->transactions = new Transactions($connection, $expectedDatabase, $expectedStoreId);
    }

    /** Explicit bootstrap and compatible migration on the expected authoritative store. */
    public function migrate(): void
    {
        $this->transactions->owned(function (PDO $pdo): void {
            $pdo->query('SELECT pg_catalog.pg_advisory_xact_lock(917517, 1)')->closeCursor();
            $absent = $pdo->query(
                "SELECT (pg_catalog.to_regnamespace('vat_sdk_durable') IS NULL)::text",
            )->fetchColumn();
            if ($absent === 'true') {
                self::migration($pdo, '001.sql');
                self::sql($pdo, <<<'SQL'
                    INSERT INTO vat_sdk_durable.store (store_id, schema_version, contract_sha256) VALUES (?, 1, ?)
                    SQL, [$this->expectedStoreId, SupplyIntent::CONTRACT_SHA256]);
            }
            Transactions::command($pdo, 'LOCK TABLE vat_sdk_durable.store IN ACCESS EXCLUSIVE MODE');
            $version = (int) $pdo->query(<<<'SQL'
                SELECT schema_version FROM vat_sdk_durable.store WHERE singleton
                SQL)->fetchColumn();
            if ($version === 1) {
                $this->transactions->requireStore($pdo, 1);
                self::migration($pdo, '002.sql');
                $version = 2;
            }
            if ($version === 2) {
                $this->transactions->requireStore($pdo, 2);
                if (
                    $pdo->query('SELECT 1 FROM vat_sdk_durable.jobs WHERE lease_until > clock_timestamp() LIMIT 1')
                    ->fetchColumn() !== false
                ) {
                    throw new DurableException('workers_not_drained');
                }
                self::migration($pdo, '003.sql');
                // Nothing from the tentative backfill can be committed until the v2 evidence verifies.
                self::verifyHistoricalAdmissions($pdo);
            }
            $this->transactions->requireStore($pdo);
        }, bootstrap: true);
    }

    private static function migration(#[SensitiveParameter] PDO $pdo, string $file): void
    {
        $migration = file_get_contents(__DIR__ . '/../migrations/' . $file);
        if ($migration === false || $pdo->exec($migration) === false) {
            throw new DurableException('migration_failed');
        }
    }

    private static function verifyHistoricalAdmissions(#[SensitiveParameter] PDO $pdo): void
    {
        $inconsistent = $pdo->query(<<<'SQL'
            SELECT 1 FROM vat_sdk_durable.series s
            LEFT JOIN (
                SELECT binding_id,series_id,count(*) AS jobs,max(revision) FILTER (WHERE permits>0) AS watermark
                FROM vat_sdk_durable.jobs GROUP BY binding_id,series_id
            ) j ON (j.binding_id,j.series_id)=(s.binding_id,s.id)
            WHERE j.jobs IS NULL OR s.dispatch_high_water IS DISTINCT FROM j.watermark LIMIT 1
            SQL)->fetchColumn();
        $inconsistentPermits = $pdo->query(<<<'SQL'
            SELECT 1 FROM vat_sdk_durable.jobs j
            LEFT JOIN (
                SELECT binding_id,job_id,count(*) AS total,min(request_sha256) AS first_sha,
                    max(request_sha256) AS last_sha
                FROM vat_sdk_durable.dispatch_attempts GROUP BY binding_id,job_id
            ) a ON (a.binding_id,a.job_id)=(j.binding_id,j.id)
            WHERE j.permits<>coalesce(a.total,0) OR (
                a.total>0 AND (a.first_sha IS DISTINCT FROM j.frozen_sha256
                    OR a.last_sha IS DISTINCT FROM j.frozen_sha256)
            ) LIMIT 1
            SQL)->fetchColumn();
        if ($inconsistent !== false || $inconsistentPermits !== false) {
            throw new DurableException('corrupt_record');
        }

        $bindings = $pdo->query(<<<'SQL'
            SELECT id,base_url,context_id,credential_ref,capacity,retained,environment
            FROM vat_sdk_durable.bindings ORDER BY id LIMIT 10001
            SQL)->fetchAll(PDO::FETCH_ASSOC);
        $deadline = hrtime(true) + 10_000_000_000;
        $remaining = 10_000;
        if (count($bindings) > $remaining) {
            throw new DurableException('migration_verification_limit');
        }
        foreach ($bindings as $row) {
            if ($row['retained'] > $remaining || hrtime(true) >= $deadline) {
                throw new DurableException('migration_verification_limit');
            }
            $binding = new Binding(
                $row['base_url'],
                $row['context_id'],
                Environment::from($row['environment']),
                $row['credential_ref'],
                (int) $row['capacity'],
            );
            if ($binding->id !== $row['id']) {
                throw new DurableException('corrupt_record');
            }
            $ids = self::sql($pdo, <<<'SQL'
                SELECT id FROM vat_sdk_durable.jobs WHERE binding_id=? ORDER BY id LIMIT ?::int
                SQL, [$binding->id, $remaining + 1])->fetchAll(PDO::FETCH_COLUMN);
            if (count($ids) !== $row['retained']) {
                throw new DurableException('corrupt_record');
            }
            $remaining -= count($ids);
            foreach ($ids as $id) {
                if (hrtime(true) >= $deadline) {
                    throw new DurableException('migration_verification_limit');
                }
                $job = self::job($pdo, $binding, [$id]);
                if ($job === false) {
                    throw new DurableException('corrupt_record');
                }
                $intent = self::verifyRetained($pdo, $binding, $job)
                    ?? throw new DurableException('corrupt_record');
                if (
                    $intent->saleJobId !== null && $job['family_id'] !== self::originalFamily($pdo, $binding, $intent)
                ) {
                    throw new DurableException('corrupt_record');
                }
            }
        }
    }

    public function workerStore(): WorkerStorage
    {
        return new PostgresWorkerStore($this->transactions);
    }

    /** Bind operational commands to the same reviewed execution bounds as the workers. */
    public function operations(Execution $execution = new Execution()): PostgresOperations
    {
        return new PostgresOperations($this->transactions, $execution);
    }

    public function enroll(#[SensitiveParameter] Binding $binding): void
    {
        $this->transactions->owned(static function (PDO $pdo) use ($binding): void {
            if (self::recovery($pdo) !== null) {
                throw new DurableException('recovery_required');
            }
            $identity = $binding->identity();
            self::sql($pdo, <<<'SQL'
                INSERT INTO vat_sdk_durable.bindings
                    (id, base_url, context_id, environment, credential_ref, capacity)
                VALUES (?, ?, ?, ?, ?, ?)
                ON CONFLICT (id) DO NOTHING
                SQL, [
                $binding->id, $identity['baseUrl'], $identity['contextId'], $identity['environment'],
                $binding->credentialReference(), $binding->capacity,
            ]);
            self::binding($pdo, $binding);
        });
    }

    public function enqueue(
        #[SensitiveParameter] Binding $binding,
        #[SensitiveParameter] SupplyIntent $intent,
    ): Enqueued {
        $result = $this->transactions->owned(
            static fn(PDO $pdo): Enqueued|DurableException => self::admit($pdo, $binding, $intent, false),
        );
        return $result instanceof DurableException ? throw $result : $result;
    }

    /** The caller owns the outer transaction and must preserve local durability through COMMIT. */
    public function enqueueWithin(
        #[SensitiveParameter] PDO $transaction,
        #[SensitiveParameter] Binding $binding,
        #[SensitiveParameter] SupplyIntent $intent,
    ): Enqueued {
        $result = $this->transactions->caller(
            $transaction,
            static fn(PDO $pdo): Enqueued|DurableException => self::admit($pdo, $binding, $intent, true),
        );
        return $result instanceof DurableException ? throw $result : $result;
    }

    private static function admit(
        #[SensitiveParameter] PDO $pdo,
        #[SensitiveParameter] Binding $binding,
        #[SensitiveParameter] SupplyIntent $intent,
        bool $provisional,
    ): Enqueued|DurableException {
        $retained = self::binding($pdo, $binding, admit: true);
        $savepoint = 'vat_admit_' . bin2hex(random_bytes(12));
        Transactions::command($pdo, 'SAVEPOINT ' . $savepoint);
        try {
            $result = self::admitLocked($pdo, $binding, $intent, $provisional, $retained);
        } catch (DurableException $error) {
            if (!in_array($error->reason, ['corrupt_record', 'unsupported_record', 'unverified_series'], true)) {
                throw $error;
            }
            Transactions::command($pdo, 'ROLLBACK TO SAVEPOINT ' . $savepoint);
            PostgresWorkerStore::hold($pdo, $binding);
            $result = $error;
        }
        Transactions::command($pdo, 'RELEASE SAVEPOINT ' . $savepoint);
        return $result;
    }

    private static function admitLocked(
        #[SensitiveParameter] PDO $pdo,
        #[SensitiveParameter] Binding $binding,
        #[SensitiveParameter] SupplyIntent $intent,
        bool $provisional,
        int $retained,
    ): Enqueued {
        $series = self::series($pdo, $binding, $intent);
        $id = $series['id'];
        $family = $series['family_id'];
        if (
            $series['event_type'] !== $intent->eventType || $series['sale_job_id'] !== $intent->saleJobId
            || ($intent->saleJobId === null && $family !== $id)
        ) {
            throw new DurableException('series_conflict');
        }

        // Derive the guard from the verified original sale before taking a family lock.
        if ($intent->saleJobId !== null && $family !== self::originalFamily($pdo, $binding, $intent)) {
            throw new DurableException('corrupt_record');
        }
        $lockedFamily = self::sql($pdo, <<<'SQL'
            SELECT id FROM vat_sdk_durable.sale_families WHERE binding_id = ? AND id = ? FOR UPDATE
            SQL, [$binding->id, $family])->fetchColumn();
        if ($lockedFamily !== $family) {
            throw new DurableException('corrupt_record');
        }

        $digest = $intent->digest($binding);
        $existing = self::job($pdo, $binding, [$id, (string) $intent->revision]);
        if ($existing !== false) {
            self::verifyRetained($pdo, $binding, $existing);
            if (!hash_equals($existing['intent_sha256'], $digest)) {
                throw new DurableException('revision_conflict');
            }
            return new Enqueued($existing['job_id'], $existing['effective_state'], true, $provisional);
        }
        if ($series['dispatch_high_water'] !== null && $intent->revision <= (int) $series['dispatch_high_water']) {
            throw new DurableException('revision_below_dispatch_watermark');
        }
        if ($retained >= $binding->capacity) {
            throw new DurableException('capacity_exhausted');
        }
        $jobId = self::uuid();
        $body = $intent->canonicalBody();
        self::sql($pdo, <<<'SQL'
            INSERT INTO vat_sdk_durable.jobs (
                binding_id, id, series_id, revision, state, currency, supply_kind, supply_date,
                envelope_version, comparison_version, normalization_version, serializer_version, wire_version,
                contract_sha256, intent_sha256, body_sha256, body_bytes
            ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, 1, 1, 1, 1, 1, ?, ?, ?, pg_catalog.decode(?, 'hex'))
            SQL, [
            $binding->id, $jobId, $id, (string) $intent->revision, $intent->initialState, $intent->currency,
            $intent->supplyKind, $intent->supplyDate, SupplyIntent::CONTRACT_SHA256, $digest, hash('sha256', $body),
            bin2hex($body),
        ]);
        self::sql($pdo, 'UPDATE vat_sdk_durable.bindings SET retained = retained + 1 WHERE id = ?', [$binding->id]);
        return new Enqueued($jobId, $intent->initialState, false, $provisional);
    }

    /** @internal */
    public static function binding(
        #[SensitiveParameter] PDO $pdo,
        #[SensitiveParameter] Binding $binding,
        bool $admit = false,
    ): int {
        $row = self::sql($pdo, <<<'SQL'
            SELECT base_url, context_id, environment, credential_ref, capacity, retained, admission_held
            FROM vat_sdk_durable.bindings WHERE id = ? FOR UPDATE
            SQL, [$binding->id])->fetch(PDO::FETCH_ASSOC);
        if ($row === false) {
            throw new DurableException('binding_not_enrolled');
        }
        $identity = $binding->identity();
        if (
            $row['base_url'] !== $identity['baseUrl'] || $row['context_id'] !== $identity['contextId']
            || $row['environment'] !== $identity['environment']
            || $row['credential_ref'] !== $binding->credentialReference()
            || (int) $row['capacity'] !== $binding->capacity
        ) {
            throw new DurableException('binding_conflict');
        }
        if ($admit && ($row['admission_held'] || self::recovery($pdo) !== null)) {
            throw new DurableException('admission_held');
        }
        return (int) $row['retained'];
    }

    /** @internal */
    public static function recovery(#[SensitiveParameter] PDO $pdo): ?string
    {
        $recovery = $pdo->query('SELECT recovery_id FROM vat_sdk_durable.store WHERE singleton')->fetchColumn();
        return $recovery === false ? throw new DurableException('unqualified_store') : $recovery;
    }

    /** @return array<string, mixed> */
    private static function series(
        #[SensitiveParameter] PDO $pdo,
        #[SensitiveParameter] Binding $binding,
        #[SensitiveParameter] SupplyIntent $intent,
    ): array {
        $key = [
            $binding->id, $intent->sourceProfileId, $intent->orderReference, $intent->lineReference,
            $intent->eventReference ?? '',
        ];
        $select = <<<'SQL'
            SELECT id, event_type, sale_job_id, family_id, dispatch_high_water::text,
                source_profile_id::text, order_ref, line_ref, event_ref,
                identity_sha256=vat_sdk_durable.series_identity_digest(
                    binding_id,id,registration_sha256,event_type,sale_job_id,family_id) AS identity_verified
            FROM vat_sdk_durable.series
            WHERE binding_id = ? AND registration_sha256=vat_sdk_durable.registration_digest(?,?,?,?)
            FOR UPDATE
            SQL;
        $existing = self::sql($pdo, $select, $key)->fetch(PDO::FETCH_ASSOC);
        if ($existing !== false) {
            if (
                !$existing['identity_verified']
                || [
                    $existing['source_profile_id'], $existing['order_ref'],
                    $existing['line_ref'], $existing['event_ref'],
                ] !== array_slice($key, 1)
            ) {
                throw new DurableException('corrupt_record');
            }
            return $existing;
        }

        $id = self::uuid();
        $family = $intent->saleJobId === null ? $id : self::originalFamily($pdo, $binding, $intent);
        $inserted = self::sql($pdo, <<<'SQL'
            INSERT INTO vat_sdk_durable.series (
                binding_id, source_profile_id, order_ref, line_ref, event_ref, id, event_type, sale_job_id, family_id,
                registration_sha256, identity_sha256
            ) SELECT p.*, vat_sdk_durable.series_identity_digest(
                p.binding_id,p.id,p.registration_sha256,p.event_type,p.sale_job_id,p.family_id)
              FROM (SELECT ?::text AS binding_id, ?::bigint, ?::text, ?::text, ?::text, ?::uuid AS id,
                  ?::text AS event_type, ?::uuid AS sale_job_id, ?::uuid AS family_id,
                  vat_sdk_durable.registration_digest(?,?,?,?) AS registration_sha256) p
            ON CONFLICT (binding_id, source_profile_id, order_ref, line_ref, event_ref) DO NOTHING
            SQL, [...$key, $id, $intent->eventType, $intent->saleJobId, $family, ...array_slice($key, 1)]);
        if ($inserted->rowCount() === 1 && $intent->saleJobId === null) {
            self::sql($pdo, <<<'SQL'
                INSERT INTO vat_sdk_durable.sale_families (binding_id, id) VALUES (?, ?)
                SQL, [$binding->id, $id]);
        }
        $winner = self::sql($pdo, $select, $key)->fetch(PDO::FETCH_ASSOC);
        if ($winner === false) {
            throw new DurableException('unverified_series');
        }
        return $winner;
    }

    private static function originalFamily(
        #[SensitiveParameter] PDO $pdo,
        #[SensitiveParameter] Binding $binding,
        #[SensitiveParameter] SupplyIntent $intent,
    ): string {
        $sale = self::job($pdo, $binding, [$intent->saleJobId]);
        if ($sale === false || $sale['event_type'] !== 'sale') {
            throw new DurableException('invalid_sale_anchor');
        }
        self::verifyRetained($pdo, $binding, $sale);
        if (
            $sale['source_profile_id'] !== $intent->sourceProfileId || $sale['currency'] !== $intent->currency
            || $sale['supply_kind'] !== $intent->supplyKind || $sale['supply_date'] > $intent->supplyDate
        ) {
            throw new DurableException('invalid_sale_anchor');
        }
        return $sale['family_id'];
    }

    /**
     * @internal
     * @param list<?string> $identity
     * @return array<string, mixed>|false
     */
    public static function job(
        #[SensitiveParameter] PDO $pdo,
        #[SensitiveParameter] Binding $binding,
        #[SensitiveParameter] array $identity,
    ): array|false {
        $query = <<<'SQL'
            SELECT j.id AS job_id, j.revision::text, j.state, coalesce(j.worker_state,j.state) AS effective_state,
                   j.currency, j.supply_kind,
                   pg_catalog.to_char(j.supply_date, 'YYYY-MM-DD') AS supply_date,
                   j.envelope_version, j.comparison_version, j.normalization_version, j.serializer_version,
                   j.wire_version, j.contract_sha256, j.intent_sha256, j.body_sha256,
                   pg_catalog.encode(j.body_bytes, 'hex') AS body_hex,
                   pg_catalog.encode(j.frozen_bytes, 'hex') AS frozen_hex, j.frozen_sha256, j.frozen_format,
                   j.lease_owner, j.lease_epoch::text, j.preflight_epoch::text, j.uncertain,
                   j.preflights, j.permits, j.retry_ordinal, j.continuation_digest, j.worker_reason,
                   j.compacted_version, j.compacted_sha256, j.manual_only, j.manual_request_sha256, j.restore_review,
                   floor(extract(epoch FROM j.admitted_at) * 1000)::bigint AS admitted_ms,
                   floor(extract(epoch FROM j.lease_until) * 1000)::bigint AS lease_ms,
                   floor(extract(epoch FROM j.due_at) * 1000)::bigint AS due_ms,
                   floor(extract(epoch FROM j.manual_until) * 1000)::bigint AS manual_ms,
                   floor(extract(epoch FROM j.first_permit_at) * 1000)::bigint AS first_permit_ms,
                   floor(extract(epoch FROM j.continuation_until) * 1000)::bigint AS continuation_ms,
                   s.source_profile_id::text, s.order_ref, s.line_ref, s.event_ref, s.event_type,
                   s.sale_job_id, s.family_id, s.id AS series_id, s.dispatch_high_water::text,
                   EXISTS (SELECT FROM vat_sdk_durable.receipts r WHERE (r.binding_id,r.job_id)=(j.binding_id,j.id))
                       AS receipt_retained,
                   (s.registration_sha256=vat_sdk_durable.registration_digest(
                       s.source_profile_id::text,s.order_ref,s.line_ref,s.event_ref)
                    AND s.identity_sha256=vat_sdk_durable.series_identity_digest(
                       s.binding_id,s.id,s.registration_sha256,s.event_type,s.sale_job_id,s.family_id))
                       AS registration_verified
            FROM vat_sdk_durable.jobs j JOIN vat_sdk_durable.series s
                ON s.binding_id = j.binding_id AND s.id = j.series_id
            WHERE j.binding_id = ? AND
            SQL;
        $predicate = count($identity) === 1 ? 'j.id = ?' : 'j.series_id = ? AND j.revision = ?';
        return self::sql($pdo, $query . ' ' . $predicate, [$binding->id, ...$identity])->fetch(PDO::FETCH_ASSOC);
    }

    /**
     * @internal
     * @param array<string, mixed> $row
     */
    public static function verifyJob(
        #[SensitiveParameter] Binding $binding,
        #[SensitiveParameter] array $row,
    ): SupplyIntent {
        foreach (['envelope', 'comparison', 'normalization', 'serializer', 'wire'] as $version) {
            if ((string) $row[$version . '_version'] !== '1') {
                throw new DurableException('unsupported_record');
            }
        }
        if ($row['contract_sha256'] !== SupplyIntent::CONTRACT_SHA256) {
            throw new DurableException('unsupported_record');
        }
        $hex = $row['body_hex'];
        $body = strlen($hex) <= 2 * SupplyIntent::MAX_BYTES && strlen($hex) % 2 === 0
            && preg_match('/\A[0-9a-f]+\z/D', $hex)
            ? hex2bin($hex)
            : false;
        if ($body === false || !hash_equals($row['body_sha256'], hash('sha256', $body))) {
            throw new DurableException('corrupt_record');
        }
        try {
            $intent = SupplyIntent::fromJson($body, $row['sale_job_id']);
        } catch (DurableException) {
            throw new DurableException('corrupt_record');
        }
        if (
            !$row['registration_verified']
            || $intent->canonicalBody() !== $body || !hash_equals($row['intent_sha256'], $intent->digest($binding))
            || $intent->sourceProfileId !== $row['source_profile_id'] || $intent->orderReference !== $row['order_ref']
            || $intent->lineReference !== $row['line_ref'] || ($intent->eventReference ?? '') !== $row['event_ref']
            || $intent->eventType !== $row['event_type'] || (string) $intent->revision !== $row['revision']
            || $intent->currency !== $row['currency'] || $intent->supplyKind !== $row['supply_kind']
            || $intent->supplyDate !== $row['supply_date'] || $intent->initialState !== $row['state']
            || ($intent->saleJobId === null && $row['family_id'] !== $row['series_id'])
        ) {
            throw new DurableException('corrupt_record');
        }
        return $intent;
    }

    /** @internal Verify retained identities, including receipt evidence for delivered jobs. */
    public static function verifyRetained(
        #[SensitiveParameter] PDO $pdo,
        #[SensitiveParameter] Binding $binding,
        #[SensitiveParameter] array $job,
    ): ?SupplyIntent {
        if (!$job['registration_verified']) {
            throw new DurableException('corrupt_record');
        }
        $intent = $job['compacted_version'] === null ? self::verifyJob($binding, $job) : null;
        if ($intent !== null && $job['frozen_hex'] !== null) {
            PostgresWorkerStore::frozen($pdo, $binding, $job);
        }
        if ($intent === null || $job['effective_state'] === 'delivered' || $job['receipt_retained']) {
            PostgresWorkerStore::readReceipt($pdo, $binding, $job, $intent);
        }
        return $intent;
    }

    /**
     * @internal
     * @param list<int|string|null> $parameters
     */
    public static function sql(
        #[SensitiveParameter] PDO $pdo,
        string $query,
        #[SensitiveParameter] array $parameters,
    ): PDOStatement {
        $statement = $pdo->prepare($query);
        if ($statement === false || !$statement->execute($parameters)) {
            throw new DurableException('storage_failure');
        }
        return $statement;
    }

    /** @internal */
    public static function uuid(): string
    {
        $octets = random_bytes(16);
        $octets[6] = chr((ord($octets[6]) & 15) | 64);
        $octets[8] = chr((ord($octets[8]) & 63) | 128);
        $hex = bin2hex($octets);
        return substr($hex, 0, 8) . '-' . substr($hex, 8, 4) . '-' . substr($hex, 12, 4) . '-'
            . substr($hex, 16, 4) . '-' . substr($hex, 20);
    }
}
