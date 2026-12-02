<?php

declare(strict_types=1);

namespace VatEngine\DurableQualification;

use PDO;
use PDOException;
use PDOStatement;

final class WithheldAcknowledgement extends PDO
{
    public string $fault = '';
    public string $effectiveCommit = '';
    private int $durabilityReads = 0;

    public function commit(): bool
    {
        $this->effectiveCommit = $this->query('SHOW synchronous_commit')->fetchColumn();
        if ($this->fault === 'commit_rolled_back') {
            parent::rollBack();
            throw new PDOException('synthetic withheld rollback result during COMMIT');
        }
        $result = parent::commit();
        if ($this->fault === 'commit_committed') {
            throw new PDOException('synthetic withheld COMMIT result');
        }
        return $result;
    }

    public function rollBack(): bool
    {
        $result = parent::rollBack();
        if ($this->fault === 'rollback_ack') {
            throw new PDOException('synthetic withheld rollback result');
        }
        return $result;
    }

    public function exec(string $statement): int|false
    {
        if ($this->fault === 'savepoint_release_ack' && str_starts_with($statement, 'RELEASE SAVEPOINT ')) {
            parent::exec($statement);
            throw new PDOException('synthetic withheld savepoint release result');
        }
        return parent::exec($statement);
    }

    public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): PDOStatement|false
    {
        if ($this->fault === 'rollback_ack' && str_contains($query, 'AS synchronous_commit')) {
            if (++$this->durabilityReads === 2) {
                throw new PDOException('synthetic failure after INSERT, before COMMIT');
            }
        }
        return parent::query($query, $fetchMode, ...$fetchModeArgs);
    }
}
