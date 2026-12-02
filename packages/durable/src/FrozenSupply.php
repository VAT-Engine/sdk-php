<?php

declare(strict_types=1);

namespace VatEngine\Durable;

use SensitiveParameter;

/** @internal The only wire operation the delivery bridge can send. */
final readonly class FrozenSupply
{
    public const CURRENT_FORMAT = 2;
    /** @var array<string, string> */
    public array $headers;
    public string $digest;
    public string $body;

    public function __construct(
        #[SensitiveParameter] public Binding $binding,
        #[SensitiveParameter] public SupplyIntent $intent,
        ?string $originalSale = null,
        #[SensitiveParameter] ?string $retainedBytes = null,
        public int $format = self::CURRENT_FORMAT,
    ) {
        $body = $intent->canonicalBody();
        if (($intent->saleJobId === null) !== ($originalSale === null)) {
            throw new DurableException('invalid_sale_anchor');
        }
        if ($originalSale !== null) {
            // The retained v1 object has exactly event and source_profile_id in canonical order.
            $offset = strrpos($body, ',"source_profile_id":');
            if ($offset === false || !SupplyIntent::isJobId($originalSale)) {
                throw new DurableException('corrupt_record');
            }
            $body = substr_replace($body, ',"original_supply_event_id":"' . $originalSale . '"', $offset, 0);
        }
        // The v2 wire member order matches the CORE input shape with the Source Profile first.
        // Both readers preserve exact nested bytes and decimal tokens from the retained intent.
        if ($format === 2) {
            $profile = strrpos($body, ',"source_profile_id":');
            if ($profile === false) {
                throw new DurableException('corrupt_record');
            }
            $body = '{' . substr($body, $profile + 1, -1) . ',' . substr($body, 1, $profile - 1) . '}';
        } elseif ($format !== 1) {
            throw new DurableException('unsupported_record');
        }
        if ($retainedBytes !== null && !hash_equals($body, $retainedBytes)) {
            throw new DurableException('corrupt_record');
        }
        $this->body = $retainedBytes ?? $body;
        $this->headers = self::headers($binding);
        $this->digest = self::wireDigest($binding, $this->body);
    }

    /** @return array<string,string> */
    private static function headers(#[SensitiveParameter] Binding $binding): array
    {
        return [
            'accept' => 'application/json',
            'content-type' => 'application/json',
            'x-vat-expected-context' => $binding->identity()['contextId'],
        ];
    }

    public static function wireDigest(
        #[SensitiveParameter] Binding $binding,
        #[SensitiveParameter] string $body,
    ): string {
        $metadata = CanonicalJson::encode((object) [
            'baseUrl' => $binding->identity()['baseUrl'],
            'method' => 'POST',
            'path' => '/v1/supplies',
            'query' => '',
            'semanticHeaders' => (object) self::headers($binding),
            'bodyLength' => strlen($body),
            'bodySha256' => hash('sha256', $body),
        ]);
        return hash('sha256', "vat-engine.durable.request.v1\0" . $metadata);
    }

    /** @return array{} */
    public function __debugInfo(): array
    {
        return [];
    }
}
