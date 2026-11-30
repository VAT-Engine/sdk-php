<?php

declare(strict_types=1);

namespace VatEngine\Sdk\Transport;

final readonly class Options
{
    public int $connectTimeoutMs;
    public int $timeoutMs;
    public int $maxHeaderBytes;
    public int $maxResponseBytes;
    public bool $allowGzip;

    public function __construct(
        mixed $connectTimeoutMs = 5_000,
        mixed $timeoutMs = 30_000,
        mixed $maxHeaderBytes = 65_536,
        mixed $maxResponseBytes = 16_777_216,
        mixed $allowGzip = false,
    ) {
        $this->connectTimeoutMs = self::bounded($connectTimeoutMs, 120_000);
        $this->timeoutMs = self::bounded($timeoutMs, 120_000);
        $this->maxHeaderBytes = self::bounded($maxHeaderBytes, 262_144);
        $this->maxResponseBytes = self::bounded($maxResponseBytes, 134_217_728);
        if (!is_bool($allowGzip) || ($allowGzip && !extension_loaded('zlib'))) {
            throw new TransportException(Failure::Configuration);
        }
        $this->allowGzip = $allowGzip;
    }

    private static function bounded(mixed $value, int $max): int
    {
        if (!is_int($value) || $value < 1 || $value > $max) {
            throw new TransportException(Failure::Configuration);
        }

        return $value;
    }
}
