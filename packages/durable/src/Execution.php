<?php

declare(strict_types=1);

namespace VatEngine\Durable;

/** Shared immutable bounds. Workers on one store must agree on these settings. */
final readonly class Execution
{
    public function __construct(
        public int $jobAgeMs = 86_400_000,
        public int $postPermits = 10,
        public int $preflightStarts = 20,
        public int $retryFloorMs = 1_000,
        public int $backoffCapMs = 300_000,
        public int $invocationMs = 30_000,
        public int $preflightMs = 5_000,
        public int $permitReconcileMs = 5_000,
        public int $leaseMs = 60_000,
        public int $renewalMs = 15_000,
        public int $leaseMarginMs = 5_000,
        public int $concurrency = 4,
        public int $clockAllowanceMs = 50,
    ) {
        foreach (get_object_vars($this) as $limit) {
            if ($limit < 1 || $limit > 2147483647) {
                throw new DurableException('invalid_worker_bounds');
            }
        }
        if (
            $concurrency > 64 || $postPermits > 1000 || $preflightStarts > 1000 || $preflightStarts < $postPermits
            || $preflightMs + $permitReconcileMs >= $invocationMs
            || $renewalMs + $invocationMs + $leaseMarginMs >= $leaseMs
            || $clockAllowanceMs >= $leaseMarginMs || $retryFloorMs > $backoffCapMs
        ) {
            throw new DurableException('invalid_worker_bounds');
        }
    }

    /** @internal */
    public function storeIdentity(): string
    {
        return hash('sha256', CanonicalJson::encode((object) get_object_vars($this)));
    }

    /** @internal */
    public function delay(int $ordinal, int $retryAfterSeconds): int
    {
        $upper = min($this->backoffCapMs, $this->retryFloorMs * (1 << min(30, $ordinal)));
        $after = min(intdiv(PHP_INT_MAX, 1000), $retryAfterSeconds) * 1000;
        return max(random_int($this->retryFloorMs, $upper), $after);
    }
}
