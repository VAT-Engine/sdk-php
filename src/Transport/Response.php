<?php

declare(strict_types=1);

namespace VatEngine\Sdk\Transport;

use LogicException;
use SensitiveParameter;

/** Complete HTTP response. The body is a byte string, including for JSON, CSV and binary artifacts. */
final readonly class Response
{
    /** @param array<string, list<string>> $headers Lowercase HTTP header names. */
    public function __construct(
        public int $status,
        #[SensitiveParameter] private array $headers,
        #[SensitiveParameter] private string $body,
    ) {
    }

    /** @return array<string, list<string>> */
    public function headers(): array
    {
        return $this->headers;
    }

    /** @return list<string> */
    public function header(string $name): array
    {
        return $this->headers[strtolower($name)] ?? [];
    }

    public function body(): string
    {
        return $this->body;
    }

    public function contentType(): ?string
    {
        return $this->header('content-type')[0] ?? null;
    }

    public function requestId(): ?string
    {
        return $this->header('x-request-id')[0] ?? null;
    }

    /** @return array{status: int} */
    public function __debugInfo(): array
    {
        return ['status' => $this->status];
    }

    /** @return never */
    public function __serialize(): array
    {
        throw new LogicException('HTTP responses cannot be serialized.');
    }
}
