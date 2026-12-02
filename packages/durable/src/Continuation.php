<?php

declare(strict_types=1);

namespace VatEngine\Durable;

use SensitiveParameter;

/** Explicit reviewed continuation for exactly one binding and the current durable contract. */
final readonly class Continuation
{
    /** No server replay TTL is implied by this application policy. */
    public function __construct(
        string $reviewedPolicyId,
        #[SensitiveParameter] public Binding $binding,
        public int $windowMs,
    ) {
        if (
            $windowMs < 1 || $windowMs > 86_400_000
            || !preg_match('/\A[a-zA-Z0-9][a-zA-Z0-9._-]{0,63}\z/D', $reviewedPolicyId)
        ) {
            throw new DurableException('invalid_continuation');
        }
        $this->digest = hash('sha256', CanonicalJson::encode((object) [
            'policy' => $reviewedPolicyId,
            'binding' => $binding->id,
            'windowMs' => $windowMs,
            'contract' => SupplyIntent::CONTRACT_SHA256,
        ]));
    }

    public string $digest;
}
