<?php

declare(strict_types=1);

namespace VatEngine\Sdk\Client;

use LogicException;
use RuntimeException;
use SensitiveParameter;
use WeakMap;

final class ClientException extends RuntimeException
{
    /** @var WeakMap<self, array{code: ?string, detail: ?string, requestId: ?string, retryAfter: ?int}>|null */
    private static ?WeakMap $serverFields = null;

    public function __construct(
        public readonly string $kind,
        public readonly ?int $status = null,
        #[SensitiveParameter] ?string $serverCode = null,
        #[SensitiveParameter] ?string $requestId = null,
        ?int $retryAfterSeconds = null,
        public readonly ?string $lastFailure = null,
        #[SensitiveParameter] mixed $serverDetail = null,
    ) {
        parent::__construct('VAT Engine: ' . $kind);
        $detail = is_string($serverDetail) && $serverDetail !== '' && strlen($serverDetail) <= 1024
            && preg_match('/[\p{Cc}\p{Cf}\p{Zl}\p{Zp}]/u', $serverDetail) === 0
            ? $serverDetail
            : null;
        if ($serverCode !== null || $detail !== null || $requestId !== null || $retryAfterSeconds !== null) {
            // Keep untrusted fields out of the instance, its default dump and var_export().
            self::$serverFields ??= new WeakMap();
            self::$serverFields[$this] = [
                'code' => $serverCode,
                'detail' => $detail,
                'requestId' => $requestId,
                'retryAfter' => $retryAfterSeconds,
            ];
        }
    }

    /** Untrusted server metadata for deliberate application handling. */
    public function serverCode(): ?string
    {
        return self::$serverFields[$this]['code'] ?? null;
    }

    /** Untrusted, optional server text for explicit handling. Do not copy it to logs or display it without escaping. */
    public function serverDetail(): ?string
    {
        return self::$serverFields[$this]['detail'] ?? null;
    }

    /** Untrusted server metadata for deliberate application handling. */
    public function requestId(): ?string
    {
        return self::$serverFields[$this]['requestId'] ?? null;
    }

    public function retryAfterSeconds(): ?int
    {
        return self::$serverFields[$this]['retryAfter'] ?? null;
    }

    /** @return array{kind: string, status: ?int, lastFailure: ?string} */
    public function __debugInfo(): array
    {
        return ['kind' => $this->kind, 'status' => $this->status, 'lastFailure' => $this->lastFailure];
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
