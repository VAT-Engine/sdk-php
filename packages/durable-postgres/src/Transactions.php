<?php

declare(strict_types=1);

namespace VatEngine\DurablePostgres;

use Closure;
use PDO;
use SensitiveParameter;
use Throwable;
use VatEngine\Durable\DurableException;
use VatEngine\Durable\SupplyIntent;
use WeakMap;

/** @internal PDO qualification, durability and transaction ownership. */
final class Transactions
{
    /** @var WeakMap<PDO, bool> */
    private WeakMap $discarded;

    /** @param Closure(): PDO $connection */
    public function __construct(
        #[SensitiveParameter] private readonly Closure $connection,
        #[SensitiveParameter] private readonly string $database,
        #[SensitiveParameter] private readonly string $storeId,
    ) {
        $this->discarded = new WeakMap();
    }

    /**
     * @template Value
     * @param Closure(PDO): Value $operation
     * @return Value
     */
    public function owned(
        #[SensitiveParameter] Closure $operation,
        bool $bootstrap = false,
        int $budgetMs = 5000,
        bool $exclusiveStore = false,
    ): mixed {
        try {
            $pdo = ($this->connection)();
            $this->requireConnection($pdo);
            if ($pdo->inTransaction()) {
                throw new DurableException('connection_in_transaction');
            }
        } catch (Throwable $error) {
            throw self::sanitized($error);
        }

        try {
            if (!$pdo->beginTransaction()) {
                throw new DurableException('transaction_not_started');
            }
            self::command($pdo, 'SET TRANSACTION ISOLATION LEVEL READ COMMITTED');
            $statement = max(2, min(5000, $budgetMs));
            $lock = min(1000, $statement - 1);
            self::command($pdo, "SET LOCAL lock_timeout = '{$lock}ms'");
            self::command($pdo, "SET LOCAL statement_timeout = '{$statement}ms'");
            self::command($pdo, 'SET LOCAL synchronous_commit = local');
            $this->requireDurability($pdo);
            if ($exclusiveStore) {
                self::command($pdo, 'LOCK TABLE vat_sdk_durable.store IN ACCESS EXCLUSIVE MODE');
            }
            if (!$bootstrap) {
                $this->requireStore($pdo);
            }
            $value = $operation($pdo);
            $this->requireDurability($pdo);
        } catch (Throwable $error) {
            try {
                if (!$pdo->inTransaction() || !$pdo->rollBack()) {
                    throw new DurableException('rollback_unknown');
                }
            } catch (Throwable) {
                $this->discarded[$pdo] = true;
                throw new DurableException('rollback_unknown');
            }
            throw self::sanitized($error);
        }

        try {
            if (!$pdo->commit()) {
                throw new DurableException('commit_unknown');
            }
        } catch (Throwable) {
            $this->discarded[$pdo] = true;
            throw new DurableException('commit_unknown');
        }
        return $value;
    }

    /**
     * @template Value
     * @param Closure(PDO): Value $operation
     * @return Value
     */
    public function caller(#[SensitiveParameter] PDO $pdo, #[SensitiveParameter] Closure $operation): mixed
    {
        $savepoint = 'vat_intent_' . bin2hex(random_bytes(12));
        try {
            $this->requireConnection($pdo);
            if (!$pdo->inTransaction()) {
                throw new DurableException('caller_transaction_required');
            }
        } catch (Throwable $error) {
            throw self::sanitized($error);
        }

        try {
            self::command($pdo, 'SAVEPOINT ' . $savepoint);
        } catch (Throwable) {
            $this->discarded[$pdo] = true;
            throw new DurableException('caller_rollback_required');
        }

        try {
            $this->requireDurability($pdo);
            $this->requireStore($pdo);
            $value = $operation($pdo);
            $this->requireDurability($pdo);
        } catch (Throwable $error) {
            try {
                self::command($pdo, 'ROLLBACK TO SAVEPOINT ' . $savepoint);
                self::command($pdo, 'RELEASE SAVEPOINT ' . $savepoint);
            } catch (Throwable) {
                $this->discarded[$pdo] = true;
                throw new DurableException('caller_rollback_required');
            }
            throw self::sanitized($error);
        }

        try {
            self::command($pdo, 'RELEASE SAVEPOINT ' . $savepoint);
        } catch (Throwable) {
            $this->discarded[$pdo] = true;
            throw new DurableException('caller_rollback_required');
        }
        return $value;
    }

    public function requireStore(#[SensitiveParameter] PDO $pdo, int $version = 3): void
    {
        self::command($pdo, 'LOCK TABLE vat_sdk_durable.store IN ACCESS SHARE MODE');
        $row = $pdo->query(
            'SELECT store_id::text, schema_version::text, contract_sha256 FROM vat_sdk_durable.store WHERE singleton',
        )->fetch(PDO::FETCH_ASSOC);
        if (
            $row === false || $row['store_id'] !== $this->storeId || $row['schema_version'] !== (string) $version
            || $row['contract_sha256'] !== SupplyIntent::CONTRACT_SHA256
        ) {
            throw new DurableException('unqualified_store');
        }
        $names = ['store', 'bindings', 'sale_families', 'series', 'jobs'];
        if ($version >= 2) {
            array_push($names, 'worker_configuration', 'dispatch_attempts', 'receipts');
        }
        if ($version >= 3) {
            $names[] = 'operator_actions';
        }
        // Hold relation locks so concurrent DDL cannot replace logged relations after qualification.
        $relations = implode(', vat_sdk_durable.', array_slice($names, 1));
        self::command($pdo, "LOCK TABLE vat_sdk_durable.$relations IN ACCESS SHARE MODE");
        $quoted = "'" . implode("', '", $names) . "'";
        $logged = $pdo->query(<<<SQL
            SELECT count(*)::text FROM pg_catalog.pg_class c
            JOIN pg_catalog.pg_namespace n ON n.oid = c.relnamespace
            WHERE n.nspname = 'vat_sdk_durable' AND c.relkind = 'r' AND c.relpersistence = 'p'
              AND c.relname IN ($quoted)
            SQL)->fetchColumn();
        if ($logged !== (string) count($names)) {
            throw new DurableException('unqualified_store');
        }
    }

    private function requireConnection(#[SensitiveParameter] PDO $pdo): void
    {
        if (isset($this->discarded[$pdo])) {
            throw new DurableException('discarded_connection');
        }
        if (
            $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'pgsql'
            || $pdo->getAttribute(PDO::ATTR_ERRMODE) !== PDO::ERRMODE_EXCEPTION
            || $pdo->getAttribute(PDO::ATTR_EMULATE_PREPARES)
            || $pdo->getAttribute(PDO::ATTR_PERSISTENT)
        ) {
            throw new DurableException('unqualified_connection');
        }
    }

    private function requireDurability(#[SensitiveParameter] PDO $pdo): void
    {
        $check = $pdo->query(<<<'SQL'
            SELECT pg_catalog.current_database() AS database,
                   pg_catalog.current_setting('synchronous_commit') AS synchronous_commit,
                   (pg_catalog.current_setting('server_version_num')::int BETWEEN 180000 AND 189999
                    AND pg_catalog.current_setting('fsync') = 'on'
                    AND pg_catalog.current_setting('transaction_isolation') = 'read committed'
                    AND pg_catalog.current_setting('transaction_read_only') = 'off'
                    AND pg_catalog.current_setting('server_encoding') = 'UTF8'
                    AND pg_catalog.current_setting('client_encoding') = 'UTF8'
                    AND NOT pg_catalog.pg_is_in_recovery())::int AS qualified,
                   (SELECT setting::int FROM pg_catalog.pg_settings WHERE name = 'lock_timeout') AS lock_ms,
                   (SELECT setting::int FROM pg_catalog.pg_settings WHERE name = 'statement_timeout') AS statement_ms
            SQL)->fetch(PDO::FETCH_ASSOC);

        if (
            $check === false || $check['database'] !== $this->database || (int) $check['qualified'] !== 1
            || !in_array($check['synchronous_commit'], ['local', 'on', 'remote_write', 'remote_apply'], true)
        ) {
            throw new DurableException('unqualified_durability');
        }
        $lock = (int) $check['lock_ms'];
        $statement = (int) $check['statement_ms'];
        if ($lock <= 0 || $lock > 1000 || $statement <= $lock || $statement > 5000) {
            throw new DurableException('unqualified_timeouts');
        }
    }

    /** @internal Execute a fixed administrative or transaction statement and reject driver failure. */
    public static function command(#[SensitiveParameter] PDO $pdo, string $sql): void
    {
        if ($pdo->exec($sql) === false) {
            throw new DurableException('storage_failure');
        }
    }

    private static function sanitized(#[SensitiveParameter] Throwable $error): DurableException
    {
        return $error instanceof DurableException ? $error : new DurableException('storage_failure');
    }
}
