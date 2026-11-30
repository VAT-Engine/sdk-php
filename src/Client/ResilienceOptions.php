<?php

declare(strict_types=1);

namespace VatEngine\Sdk\Client;

final readonly class ResilienceOptions
{
    public int $timeoutMs;
    public int $maxAttempts;
    public int $baseDelayMs;
    public int $maxDelayMs;
    public int $failureThreshold;
    public int $cooldownMs;

    public function __construct(
        mixed $timeoutMs = 30_000,
        mixed $maxAttempts = 1,
        mixed $baseDelayMs = 200,
        mixed $maxDelayMs = 2_000,
        mixed $failureThreshold = 5,
        mixed $cooldownMs = 30_000,
    ) {
        $this->timeoutMs = self::check($timeoutMs, 1, 120_000);
        $this->maxAttempts = self::check($maxAttempts, 1, 3);
        $this->maxDelayMs = self::check($maxDelayMs, 1, 30_000);
        $this->baseDelayMs = self::check($baseDelayMs, 1, $this->maxDelayMs);
        $this->failureThreshold = self::check($failureThreshold, 1, 100);
        $this->cooldownMs = self::check($cooldownMs, 1, 300_000);
    }

    private static function check(mixed $value, int $min, int $max): int
    {
        if (!is_int($value) || $value < $min || $value > $max) {
            throw new ClientException('invalid_resilience_configuration');
        }

        return $value;
    }
}
