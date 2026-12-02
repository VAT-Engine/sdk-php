<?php

declare(strict_types=1);

namespace VatEngine\DurableQualification;

use Closure;
use RuntimeException;
use SensitiveParameter;
use stdClass;
use Throwable;
use VatEngine\Durable\Claim;
use VatEngine\Durable\Continuation;
use VatEngine\Durable\Execution;
use VatEngine\Durable\Outcome;
use VatEngine\Durable\PermitDecision;
use VatEngine\Durable\ReceiptProof;
use VatEngine\Durable\WorkerStorage;

/** Application-owned, one-shot pilot instrument. Does not intercept TLS or modify the SDK. */
final class ReceiptAcknowledgementFault implements WorkerStorage
{
    private bool $armed = true;

    /**
     * @param Closure(Claim, string):bool $confirmPermit Independently verify the committed first permit.
     * @param Closure(Claim, string, stdClass):void $retain Store the received, validated receipt privately.
     */
    public function __construct(
        private readonly WorkerStorage $store,
        #[SensitiveParameter] private readonly string $bindingId,
        private readonly string $jobId,
        private readonly string $requestSha256,
        #[SensitiveParameter] private readonly Closure $confirmPermit,
        #[SensitiveParameter] private readonly Closure $retain,
    ) {
    }

    public function armed(): bool
    {
        return $this->armed;
    }

    public function claim(
        #[SensitiveParameter] array $bindings,
        Execution $execution,
        ?Continuation $continuation,
    ): ?Claim {
        return $this->store->claim($bindings, $execution, $continuation);
    }

    public function renew(#[SensitiveParameter] Claim $claim, Execution $execution): bool
    {
        return $this->store->renew($claim, $execution);
    }

    public function startPreflight(#[SensitiveParameter] Claim $claim, Execution $execution): bool
    {
        return $this->store->startPreflight($claim, $execution);
    }

    public function beginDispatch(
        #[SensitiveParameter] Claim $claim,
        string $attempt,
        Execution $execution,
        ?Continuation $continuation,
        int $remainingMs,
        int $databaseBudgetMs,
    ): int|PermitDecision|null {
        return $this->store->beginDispatch(
            $claim,
            $attempt,
            $execution,
            $continuation,
            $remainingMs,
            $databaseBudgetMs,
        );
    }

    public function reconcileDispatch(
        #[SensitiveParameter] Claim $claim,
        string $attempt,
        Execution $execution,
        int $databaseBudgetMs,
    ): ?int {
        return $this->store->reconcileDispatch($claim, $attempt, $execution, $databaseBudgetMs);
    }

    public function finish(
        #[SensitiveParameter] Claim $claim,
        ?string $attempt,
        #[SensitiveParameter] Outcome $outcome,
        Execution $execution,
        ?Continuation $continuation,
    ): bool {
        if (
            !$this->armed || $claim->jobId !== $this->jobId || $claim->frozen->binding->id !== $this->bindingId
            || $outcome->receipt === null
        ) {
            return $this->store->finish($claim, $attempt, $outcome, $execution, $continuation);
        }

        $this->armed = false;
        $retained = false;
        try {
            if (
                $continuation !== null || $attempt === null || $claim->frozen->digest !== $this->requestSha256
                || $outcome->reason !== 'delivered' || $outcome->receipt->httpStatus !== 201
                || $outcome->receipt->eventType !== 'sale' || !($this->confirmPermit)($claim, $attempt)
            ) {
                throw new RuntimeException('Receipt acknowledgement pilot identity mismatch');
            }
            ReceiptProof::validate($claim->frozen->intent, $outcome->receipt);
            ($this->retain)($claim, $attempt, $outcome->receipt);
            $retained = true;
        } catch (Throwable) {
            // Report only a fixed message after persisting uncertainty.
        } finally {
            // Even a witness failure must never save a successful receipt or authorize a second send.
            $saved = $this->store->finish(
                $claim,
                $attempt,
                new Outcome('pilot_receipt_acknowledgement_lost', uncertain: true),
                $execution,
                null,
            );
        }
        if (!$retained || !$saved) {
            throw new RuntimeException('Receipt acknowledgement pilot evidence could not be established');
        }
        return true;
    }
}
