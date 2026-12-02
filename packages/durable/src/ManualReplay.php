<?php

declare(strict_types=1);

namespace VatEngine\Durable;

use SensitiveParameter;

/** Once-only operator authorization for an exact retained request within a reviewed client policy. */
final readonly class ManualReplay
{
    public int $cutoffEpochMs;

    public function __construct(
        #[SensitiveParameter] public Continuation $policy,
        public string $attemptId,
        public string $requestSha256,
        mixed $cutoffEpochMs,
        public string $candidateSha256,
    ) {
        if (
            !preg_match('/\A[0-9a-f]{32}\z/D', $attemptId)
            || !preg_match('/\A[0-9a-f]{64}\z/D', $requestSha256)
            || !preg_match('/\A[0-9a-f]{64}\z/D', $candidateSha256)
            || !is_int($cutoffEpochMs) || $cutoffEpochMs <= 0
        ) {
            throw new DurableException('operation_conflict');
        }
        $this->cutoffEpochMs = $cutoffEpochMs;
    }

    /** @return array{} */
    public function __debugInfo(): array
    {
        return [];
    }
}
