<?php

declare(strict_types=1);

namespace VatEngine\Sdk\Transport;

use Closure;
use SensitiveParameter;
use Throwable;

/** One dispatch budget. Application adapters must honor the same deadline and cancellation poll. */
final readonly class Invocation
{
    private int $deadline;

    /** @param ?Closure(): bool $isCancelled */
    public function __construct(
        public Options $options,
        #[SensitiveParameter] private ?Closure $isCancelled,
        ?int $deadlineNs = null,
    ) {
        $limit = hrtime(true) + $options->timeoutMs * 1_000_000;
        $this->deadline = min($limit, $deadlineNs ?? $limit);
    }

    public function remainingMs(): int
    {
        return max(0, (int) ceil(($this->deadline - hrtime(true)) / 1_000_000));
    }

    public function abortReason(): ?Failure
    {
        if ($this->remainingMs() === 0) {
            return Failure::Deadline;
        }
        try {
            if ($this->isCancelled !== null && ($this->isCancelled)() !== false) {
                return Failure::Cancelled;
            }
        } catch (Throwable) {
            return Failure::Cancelled;
        }

        return $this->remainingMs() === 0 ? Failure::Deadline : null;
    }

    /** @return array{} */
    public function __debugInfo(): array
    {
        return [];
    }
}
