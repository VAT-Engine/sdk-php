<?php

declare(strict_types=1);

namespace VatEngine\Durable;

use SensitiveParameter;

/** Atomic commands backed by an application-owned qualified durable store. */
interface WorkerStorage
{
    /** @param non-empty-list<Binding> $bindings */
    public function claim(
        #[SensitiveParameter] array $bindings,
        Execution $execution,
        ?Continuation $continuation,
    ): ?Claim;

    public function renew(#[SensitiveParameter] Claim $claim, Execution $execution): bool;

    public function startPreflight(#[SensitiveParameter] Claim $claim, Execution $execution): bool;

    /** Return the server remainder, 0 for an expired permit, a committed deferral, or null if blocked. */
    public function beginDispatch(
        #[SensitiveParameter] Claim $claim,
        string $attempt,
        Execution $execution,
        ?Continuation $continuation,
        int $remainingMs,
        int $databaseBudgetMs,
    ): int|PermitDecision|null;

    /** Return remaining milliseconds, 0 for affirmative rollback, or null for unverifiable authority. */
    public function reconcileDispatch(
        #[SensitiveParameter] Claim $claim,
        string $attempt,
        Execution $execution,
        int $databaseBudgetMs,
    ): ?int;

    public function finish(
        #[SensitiveParameter] Claim $claim,
        ?string $attempt,
        #[SensitiveParameter] Outcome $outcome,
        Execution $execution,
        ?Continuation $continuation,
    ): bool;
}
