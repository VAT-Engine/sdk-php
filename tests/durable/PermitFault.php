<?php

declare(strict_types=1);

namespace VatEngine\DurableQualification;

use PDO;
use PDOException;
use PDOStatement;
use stdClass;

/** Operates on real PostgreSQL and withholds the selected acknowledgement from the adapter. */
final class PermitFault extends PDO
{
    private bool $selected = false;
    private bool $readingAttempt = false;
    private ?string $transition = null;
    public stdClass $fault;

    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        $transitions = [
            'claim' => "SET worker_state='leased'", 'renew' => 'SET lease_until=clock_timestamp()',
            'permit' => 'INSERT INTO vat_sdk_durable.dispatch_attempts',
            'receipt' => 'INSERT INTO vat_sdk_durable.receipts',
        ];
        foreach ($transitions as $name => $prefix) {
            if (str_contains($query, $prefix)) {
                $this->transition = $name;
            }
        }
        $target = $this->fault->mode === 'renew-pause'
            ? 'UPDATE vat_sdk_durable.jobs SET lease_until='
            : 'INSERT INTO vat_sdk_durable.dispatch_attempts';
        if (str_contains($query, $target)) {
            $this->selected = true;
        }
        if (str_contains($query, 'FROM vat_sdk_durable.dispatch_attempts WHERE')) {
            $this->readingAttempt = true;
        }
        return parent::prepare($query, $options);
    }

    public function commit(): bool
    {
        if ($this->transition !== null && isset($this->fault->durability)) {
            $effective = $this->query('SHOW synchronous_commit')->fetchColumn();
            $this->fault->durability[$this->transition] = $effective;
        }
        if (isset($this->fault->jobId) && $this->selected) {
            $attempt = parent::prepare('SELECT id FROM vat_sdk_durable.dispatch_attempts WHERE job_id=?');
            $attempt->execute([$this->fault->jobId]);
            $this->fault->attempts[] = $attempt->fetchColumn();
        }
        if ($this->fault->mode === 'late-reconcile' && $this->fault->used && $this->readingAttempt) {
            $success = parent::commit();
            usleep(900_000);
            return $success;
        }
        if (!$this->selected || $this->fault->used) {
            return parent::commit();
        }
        $this->fault->used = true;
        if ($this->fault->mode === 'renew-pause') {
            stopSelf($this->fault->marker);
            return parent::commit();
        }
        if ($this->fault->mode === 'rollback') {
            parent::rollBack();
            throw new PDOException('synthetic lost rollback acknowledgement');
        }
        $success = parent::commit();
        if (isset($this->fault->afterCommit)) {
            ($this->fault->afterCommit)();
        }
        if ($this->fault->mode === 'observe-commit') {
            return $success;
        }
        if ($this->fault->mode === 'pause') {
            stopSelf($this->fault->marker);
            return $success;
        }
        if (in_array($this->fault->mode, ['timely', 'late'], true)) {
            usleep($this->fault->mode === 'timely' ? 100_000 : 900_000);
            return $success;
        }
        throw new PDOException('synthetic lost permit commit acknowledgement');
    }
}
