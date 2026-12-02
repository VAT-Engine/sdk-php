<?php

declare(strict_types=1);

namespace VatEngine\Durable;

use SensitiveParameter;

/** @internal Proof of the worker's leased invocation. */
final readonly class Claim
{
    public function __construct(
        public string $jobId,
        public string $generation,
        public string $epoch,
        public string $owner,
        public string $familyId,
        public int $retryOrdinal,
        #[SensitiveParameter] public FrozenSupply $frozen,
    ) {
    }

    /** @return array{jobId: string} */
    public function __debugInfo(): array
    {
        return ['jobId' => $this->jobId];
    }
}
