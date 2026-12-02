<?php

declare(strict_types=1);

namespace VatEngine\Durable;

use SensitiveParameter;
use VatEngine\Sdk\Client\Environment;
use VatEngine\Sdk\Client\TrustedBinding;
use VatEngine\Sdk\Transport\BaseUrl;

final readonly class Binding
{
    private string $baseUrl;
    private string $contextId;
    private string $credentialReference;

    /** Supply context and destination from an independent trusted enrollment record. */
    public function __construct(
        #[SensitiveParameter] mixed $baseUrl,
        #[SensitiveParameter] mixed $contextId,
        Environment $environment,
        #[SensitiveParameter] mixed $credentialReference,
        mixed $capacity,
    ) {
        if (
            $environment !== Environment::Operational
            || !is_string($credentialReference)
            || !preg_match('~\Aref:[a-zA-Z0-9][a-zA-Z0-9._/-]{0,123}\z~D', $credentialReference)
            || !is_int($capacity)
            || $capacity < 1
            || $capacity > 2147483647
        ) {
            throw new DurableException('invalid_binding');
        }
        try {
            $this->baseUrl = (new BaseUrl($baseUrl))->identity();
            $this->contextId = (new TrustedBinding($baseUrl, $contextId, $environment))->assertion();
        } catch (\Exception) {
            throw new DurableException('invalid_binding');
        }
        $this->credentialReference = $credentialReference;
        $this->capacity = $capacity;
        $this->id = hash('sha256', "vat-engine.durable.binding.v1\0" . CanonicalJson::encode((object) $this->identity()));
    }

    public int $capacity;
    public string $id;

    /** @internal @return array{baseUrl: string, contextId: string, environment: string} */
    public function identity(): array
    {
        return [
            'baseUrl' => $this->baseUrl,
            'contextId' => $this->contextId,
            'environment' => Environment::Operational->value,
        ];
    }

    /** @internal */
    public function credentialReference(): string
    {
        return $this->credentialReference;
    }

    /** @return array{} */
    public function __debugInfo(): array
    {
        return [];
    }
}
