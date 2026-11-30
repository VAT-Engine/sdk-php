<?php

declare(strict_types=1);

namespace VatEngine\Sdk\Client;

use LogicException;
use SensitiveParameter;
use VatEngine\Sdk\Transport\BaseUrl;

final readonly class TrustedBinding
{
    private string $destination;
    private string $contextId;

    /** Enroll values from a trusted source independent of the candidate API key. */
    public function __construct(
        #[SensitiveParameter] mixed $destination,
        #[SensitiveParameter] mixed $contextId,
        public Environment $environment,
    ) {
        if (!is_string($contextId) || !preg_match('/\Actx_[0-9a-f]{64}\z/D', $contextId)) {
            throw new ClientException('invalid_binding');
        }
        $this->destination = (new BaseUrl($destination))->identity();
        $this->contextId = $contextId;
    }

    /** @internal */
    public function assertion(): string
    {
        return $this->contextId;
    }

    /** @internal */
    public function matchesDestination(#[SensitiveParameter] string $destination): bool
    {
        return $this->destination === $destination;
    }

    /** @return array{} */
    public function __debugInfo(): array
    {
        return [];
    }

    /** @return never */
    public function __serialize(): array
    {
        throw new LogicException('Trusted bindings cannot be serialized.');
    }

    /** @param array<mixed> $data */
    public function __unserialize(#[SensitiveParameter] array $data): void
    {
        throw new LogicException('Trusted bindings cannot be unserialized.');
    }
}
