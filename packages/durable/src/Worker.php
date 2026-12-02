<?php

declare(strict_types=1);

namespace VatEngine\Durable;

use Closure;
use SensitiveParameter;
use Throwable;
use VatEngine\Sdk\Transport\CurlAdapter;

/** Synchronous, one leased invocation per supervised Linux CLI process. */
final class Worker
{
    private static bool $resolverRetired = false;
    private bool $active = false;
    private bool $running = false;
    private ?int $drainUntil = null;
    private readonly CurlAdapter $adapter;

    /**
     * @param non-empty-list<Binding> $bindings
     * @param Closure(string,int):?string $resolveCredential Exact reference and absolute preflight deadline.
     * @param Closure():bool $supervisorAllowsWork Local nonblocking admission signal, true only on a qualified host.
     * @param ?Closure(string,?string):void $diagnostic Sanitized reason and local job ID.
     */
    public function __construct(
        private readonly WorkerStorage $store,
        #[SensitiveParameter] private readonly array $bindings,
        #[SensitiveParameter] private readonly Closure $resolveCredential,
        #[SensitiveParameter] private readonly Closure $supervisorAllowsWork,
        private readonly Execution $execution = new Execution(),
        private readonly ?Continuation $continuation = null,
        #[SensitiveParameter] ?CurlAdapter $adapter = null,
        #[SensitiveParameter] private readonly ?Closure $diagnostic = null,
    ) {
        if (
            PHP_SAPI !== 'cli' || PHP_OS_FAMILY !== 'Linux' || PHP_INT_SIZE !== 8
            || $bindings === [] || count($bindings) > 1024
        ) {
            throw new DurableException('unsupported_worker');
        }
        $ids = [];
        foreach ($bindings as $binding) {
            if (!$binding instanceof Binding || isset($ids[$binding->id])) {
                throw new DurableException('invalid_binding');
            }
            $ids[$binding->id] = true;
        }
        if (
            $continuation !== null
            && (!isset($ids[$continuation->binding->id]) || $continuation->windowMs > $execution->jobAgeMs)
        ) {
            throw new DurableException('invalid_continuation');
        }
        try {
            $native = $adapter ?? new CurlAdapter();
            $qualified = $native->isQualified();
        } catch (Throwable) {
            throw new DurableException('worker_transport_unqualified');
        }
        if (!$qualified) {
            throw new DurableException('worker_transport_unqualified');
        }
        $this->adapter = $native;
    }

    /** Start polling in the current process. The application supervisor owns process replacement. */
    public function start(int $idleMs = 250): void
    {
        if ($this->running || $this->active || $this->drainUntil !== null || $idleMs < 1 || $idleMs > 1000) {
            throw new DurableException('invalid_worker_lifecycle');
        }
        $this->running = true;
        try {
            while ($this->drainUntil === null && $this->allowsWork()) {
                if (!$this->runOnce() && $this->drainUntil === null) {
                    usleep($idleMs * 1000);
                }
            }
        } finally {
            $this->running = false;
        }
    }

    /** Stop claiming and give an active turn at most this much cooperative drain time. */
    public function stop(int $drainMs = 0): void
    {
        if ($drainMs < 0 || $drainMs > $this->execution->invocationMs) {
            throw new DurableException('invalid_drain');
        }
        $until = hrtime(true) + $drainMs * 1_000_000;
        $this->drainUntil = min($this->drainUntil ?? $until, $until);
    }

    public function drained(): bool
    {
        return !$this->active && !$this->running;
    }

    /** Restart the process when the installed Direct transport retires its resolver budget. */
    public function stopReason(): ?string
    {
        return self::$resolverRetired ? 'resolver_budget_exhausted' : null;
    }

    /** Perform at most one claimed invocation. */
    public function runOnce(): bool
    {
        if ($this->active || $this->drainUntil !== null || !$this->allowsWork()) {
            return false;
        }
        $this->active = true;
        $claim = null;
        try {
            $claim = $this->store->claim($this->bindings, $this->execution, $this->continuation);
            if ($claim === null) {
                return false;
            }
            $this->invoke($claim);
            return true;
        } catch (Throwable) {
            $this->report('worker_storage_or_profile_unavailable', $claim?->jobId);
            return false;
        } finally {
            $this->active = false;
        }
    }

    private function invoke(#[SensitiveParameter] Claim $claim): void
    {
        $start = hrtime(true);
        $deadline = $start + $this->execution->invocationMs * 1_000_000;
        $preflight = min($deadline, $start + $this->execution->preflightMs * 1_000_000);
        $cancel = fn(): bool => !$this->allowsWork() || hrtime(true) >= ($this->drainUntil ?? PHP_INT_MAX);
        if ($cancel() || hrtime(true) >= $preflight) {
            $this->deferUnsent($claim);
            return;
        }
        if (!$this->store->startPreflight($claim, $this->execution)) {
            $this->finish($claim, null, new Outcome('preflight_unavailable'));
            return;
        }
        try {
            // Call once, after the persisted charge, and never carry a credential into another invocation.
            $key = ($this->resolveCredential)($claim->frozen->binding->credentialReference(), $preflight);
            if (!is_string($key) || $key === '' || hrtime(true) >= $preflight || $cancel()) {
                throw new DurableException('preflight_unavailable');
            }
            $delivery = new Delivery($claim, $key, $this->adapter, $this->execution);
            $failure = $delivery->verify($preflight, $cancel);
            unset($key);
        } catch (Throwable) {
            $failure = new Outcome(
                'preflight_unavailable',
                retryDelayMs: $this->execution->delay($claim->retryOrdinal, 0),
            );
        }
        if ($failure !== null) {
            $this->finish($claim, null, $failure);
            return;
        }
        if ($cancel() || hrtime(true) >= $deadline) {
            $this->deferUnsent($claim);
            return;
        }
        if (!$this->store->renew($claim, $this->execution)) {
            $this->finish($claim, null, new Outcome('lease_unverifiable'));
            return;
        }
        $attempt = bin2hex(random_bytes(16));
        $grant = $this->grant($claim, $attempt, $deadline, $cancel);
        if ($grant === null) {
            $this->report('predecessor_pending', $claim->jobId);
            return;
        }
        [$cutoff, $knownAttempt] = $grant;
        if ($cutoff === null) {
            if ($knownAttempt === null && ($cancel() || hrtime(true) >= $deadline)) {
                $this->deferUnsent($claim);
                return;
            }
            $this->finish($claim, $knownAttempt, new Outcome('permit_unverifiable', $knownAttempt !== null));
            return;
        }
        // The operation bridge performs the final nonblocking check and one-shot consumption.
        $result = $delivery->send($cutoff, $cancel);
        $this->finish($claim, $attempt, $result);
    }

    private function deferUnsent(#[SensitiveParameter] Claim $claim): void
    {
        $this->finish($claim, null, new Outcome(
            'invocation_interrupted',
            retryDelayMs: $this->execution->delay($claim->retryOrdinal, 0),
        ));
    }

    /**
     * @param Closure():bool $cancel
     * @return array{?int, ?string}|null Null means the store already committed a deferral.
     */
    private function grant(Claim $claim, string $attempt, int $deadline, Closure $cancel): ?array
    {
        $cut = min($deadline, hrtime(true) + $this->execution->permitReconcileMs * 1_000_000);
        for ($round = 0; $round < 2; ++$round) {
            $t0 = hrtime(true);
            $budget = intdiv($cut - $t0, 1_000_000);
            if ($cancel() || $budget < 1) {
                return [null, null];
            }
            try {
                $remaining = $this->store->beginDispatch(
                    $claim,
                    $attempt,
                    $this->execution,
                    $this->continuation,
                    intdiv($deadline - $t0, 1_000_000),
                    $budget,
                );
            } catch (DurableException $error) {
                if (!in_array($error->reason, ['commit_unknown', 'rollback_unknown'], true)) {
                    return [null, null];
                }
                $t0 = hrtime(true);
                $budget = intdiv($cut - $t0, 1_000_000);
                if ($cancel() || $budget < 1) {
                    return [null, $attempt];
                }
                $remaining = $this->store->reconcileDispatch($claim, $attempt, $this->execution, $budget);
                if ($remaining === 0) {
                    continue;
                }
                if ($remaining === null) {
                    return [null, $attempt];
                }
            }
            if ($remaining === PermitDecision::WaitingPredecessor) {
                return null;
            }
            if ($remaining === null) {
                return [null, null];
            }
            $projected = $t0 + ($remaining - $this->execution->clockAllowanceMs) * 1_000_000;
            if (hrtime(true) >= min($projected, $cut, $deadline)) {
                return [null, $attempt];
            }
            // A timely committed permit reaches the bridge even on cooperative stop. The bridge checks
            // cancellation before consumption and can affirmatively classify the request as unsent.
            return [min($projected, $deadline), $attempt];
        }
        return [null, null];
    }

    private function finish(Claim $claim, ?string $attempt, Outcome $result): void
    {
        $retired = $result->reason === 'resolver_budget_exhausted';
        if ($retired) {
            self::$resolverRetired = true;
            $this->report($result->reason, $claim->jobId);
        }
        $ok = $this->store->finish($claim, $attempt, $result, $this->execution, $this->continuation);
        if (!$retired) {
            $this->report($ok ? $result->reason : 'stale_completion', $claim->jobId);
        }
    }

    private function allowsWork(): bool
    {
        try {
            return !self::$resolverRetired && ($this->supervisorAllowsWork)() === true;
        } catch (Throwable) {
            return false;
        }
    }

    private function report(string $reason, ?string $jobId): void
    {
        try {
            if ($this->diagnostic !== null) {
                ($this->diagnostic)($reason, $jobId);
            }
        } catch (Throwable) {
            // An application diagnostics failure cannot interrupt durable transitions.
        }
    }

    /** @return array{} */
    public function __debugInfo(): array
    {
        return [];
    }
}
