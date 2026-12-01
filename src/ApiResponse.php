<?php

declare(strict_types=1);

namespace VatEngine\Sdk;

use LogicException;
use SensitiveParameter;
use VatEngine\Sdk\Client\ClientException;
use VatEngine\Sdk\Dto\Record;
use WeakMap;

/**
 * Typed data and HTTP metadata from a successful CORE call.
 *
 * @template-covariant T of Record|Download
 */
final class ApiResponse
{
    /** @var WeakMap<object, array<string, list<string>>>|null */
    private static ?WeakMap $headers = null;
    /** @var WeakMap<object, Download>|null */
    private static ?WeakMap $downloads = null;

    /**
     * @internal
     * @param T $data
     * @param array<string, list<string>> $headers
     */
    public function __construct(
        public readonly int $status,
        public readonly string $mediaType,
        #[SensitiveParameter] public readonly Record|Download $data,
        #[SensitiveParameter] array $headers,
        #[SensitiveParameter] ?Download $download = null,
    ) {
        self::$headers ??= new WeakMap();
        self::$headers[$this] = $headers;
        if ($download !== null) {
            self::$downloads ??= new WeakMap();
            self::$downloads[$this] = $download;
        }
    }

    /** @return list<string> Untrusted server metadata. */
    public function header(string $name): array
    {
        return self::$headers[$this][strtolower($name)] ?? [];
    }

    public function requestId(): ?string
    {
        return $this->header('x-request-id')[0] ?? null;
    }

    /** Verify a documented export against independently supplied SHA-256 and/or decoded byte length. */
    public function prepareDownload(
        #[SensitiveParameter] mixed $expectedSha256Hex = null,
        #[SensitiveParameter] mixed $expectedByteLength = null,
    ): PreparedDownload {
        $download = self::$downloads[$this] ?? throw new ClientException('invalid_request');
        return PreparedDownload::prepare(
            $download,
            $this->mediaType,
            $this->header('content-disposition'),
            $expectedSha256Hex,
            $expectedByteLength,
        );
    }

    private function __clone()
    {
    }

    /** @return array{status: int, mediaType: string} */
    public function __debugInfo(): array
    {
        return ['status' => $this->status, 'mediaType' => $this->mediaType];
    }

    /** @return never */
    public function __serialize(): array
    {
        throw new LogicException('API responses cannot be serialized.');
    }

    /** @param array<mixed> $data */
    public function __unserialize(#[SensitiveParameter] array $data): void
    {
        throw new LogicException('API responses cannot be unserialized.');
    }
}
