<?php

declare(strict_types=1);

namespace VatEngine\Sdk\Client;

use LogicException;
use RuntimeException;
use SensitiveParameter;

final class ClientException extends RuntimeException
{
    public function __construct(
        public readonly string $kind,
        public readonly ?int $status = null,
        public readonly ?string $serverCode = null,
        public readonly ?string $requestId = null,
        public readonly ?int $retryAfterSeconds = null,
        public readonly ?string $lastFailure = null,
    ) {
        parent::__construct('VAT Engine: ' . $kind);
    }

    /** @return never */
    public function __serialize(): array
    {
        throw new LogicException('Client errors cannot be serialized.');
    }

    /** @param array<mixed> $data */
    public function __unserialize(#[SensitiveParameter] array $data): void
    {
        throw new LogicException('Client errors cannot be unserialized.');
    }
}
