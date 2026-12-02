<?php

declare(strict_types=1);

namespace VatEngine\Durable;

use SensitiveParameter;
use stdClass;
use VatEngine\Sdk\Internal\SupplyReferences;
use VatEngine\Sdk\Wire\JsonDocument;
use VatEngine\Sdk\Platform;
use VatEngine\Sdk\Wire\SchemaValidator;

final readonly class SupplyIntent
{
    public const CONTRACT_SHA256 = '55486627750498566b07bfb09941ffaea5772fe06657879ce6793c86f8d0502e';
    public const MAX_BYTES = 65536;
    // Bound the Direct encoder's intermediate Unicode escapes separately from the retained canonical body.
    private const MAX_ENCODED_INPUT_BYTES = 6 * self::MAX_BYTES;
    private const UNRESOLVED = '00000000-0000-0000-0000-000000000000';

    private function __construct(
        private string $body,
        public string $sourceProfileId,
        public string $orderReference,
        public string $lineReference,
        public ?string $eventReference,
        public string $eventType,
        public int $revision,
        public ?string $saleJobId,
        public string $currency,
        public string $supplyKind,
        public string $supplyDate,
        public string $initialState,
    ) {
    }

    /** Capture transaction-time facts. Corrections identify the existing local sale job. */
    public static function capture(#[SensitiveParameter] array|stdClass $body, mixed $saleJobId = null): self
    {
        try {
            $json = (new JsonDocument(self::MAX_ENCODED_INPUT_BYTES, 64))->encode((object) $body, true);
            return self::prepare($json, $saleJobId);
        } catch (\Exception $error) {
            throw $error instanceof DurableException ? $error : new DurableException('invalid_intent');
        }
    }

    /** Preserve numeric tokens and distinguish omitted, null and false. */
    public static function fromJson(#[SensitiveParameter] mixed $json, mixed $saleJobId = null): self
    {
        if (!is_string($json) || strlen($json) > self::MAX_BYTES) {
            throw new DurableException('invalid_intent');
        }
        return self::prepare($json, $saleJobId);
    }

    private static function prepare(#[SensitiveParameter] string $json, mixed $saleJobId): self
    {
        try {
            Platform::assertSupported();
            if ($saleJobId !== null && (!is_string($saleJobId) || !self::isJobId($saleJobId))) {
                throw new DurableException('invalid_intent');
            }
            $body = (new JsonDocument(self::MAX_ENCODED_INPUT_BYTES, 64))->decode($json);
            if (
                !($body instanceof stdClass)
                || property_exists($body, 'original_supply_event_id')
                || !(($body->event ?? null) instanceof stdClass)
                || (($body->event->event_type ?? null) === 'sale') !== ($saleJobId === null)
                || ($saleJobId !== null && property_exists($body->event, 'classification'))
            ) {
                throw new DurableException('invalid_intent');
            }
            // Validate correction shape without storing or dispatching a substitute remote UUID.
            if ($saleJobId !== null) {
                $body->original_supply_event_id = self::UNRESOLVED;
            }
            $body = SupplyReferences::normalize($body);
            (new SchemaValidator(false))->validate($body, 'POST /v1/supplies request');
            unset($body->original_supply_event_id);
            $event = $body->event;
            if (
                !is_string($body->source_profile_id)
                || !preg_match('/\A[1-9][0-9]{0,18}\z/D', $body->source_profile_id)
                || (strlen($body->source_profile_id) === 19 && strcmp($body->source_profile_id, (string) PHP_INT_MAX) > 0)
                || !is_int($event->event_version)
                || $event->event_version <= 0
            ) {
                throw new DurableException('invalid_intent');
            }

            $canonical = CanonicalJson::supplyBody($body, $json);
            $remoteAnchorBytes = $saleJobId === null ? 0 : strlen(',"original_supply_event_id":"' . self::UNRESOLVED . '"');
            if (strlen($canonical) + $remoteAnchorBytes > self::MAX_BYTES) {
                throw new DurableException('invalid_intent');
            }
            $supplier = HistoricalCountry::isPresent($event->supplier_establishment_country ?? null);
            $dispatch = HistoricalCountry::isPresent($event->dispatch_country ?? null);
            return new self(
                $canonical,
                $body->source_profile_id,
                $event->external_order_id,
                $event->external_line_id,
                $event->external_event_id ?? null,
                $event->event_type,
                $event->event_version,
                $saleJobId,
                $event->currency,
                $event->supply_kind,
                $event->supply_date,
                !$supplier || !$dispatch ? 'needs_attention' : ($saleJobId === null ? 'queued' : 'waiting_dependency'),
            );
        } catch (\Exception) {
            throw new DurableException('invalid_intent');
        }
    }

    /** @internal */
    public static function isJobId(string $value): bool
    {
        return preg_match('/\A[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}\z/D', $value) === 1;
    }

    /** @internal */
    public function canonicalBody(): string
    {
        return $this->body;
    }

    public function digest(#[SensitiveParameter] Binding $binding): string
    {
        $identity = $binding->identity();
        $canonical = CanonicalJson::object([
            'binding' => CanonicalJson::encode((object) $identity),
            'body' => $this->body,
            'dependency' => CanonicalJson::encode($this->saleJobId === null ? null : (object) ['saleJobId' => $this->saleJobId]),
            'operation' => '"POST /v1/supplies"',
            'semanticHeaders' => CanonicalJson::encode((object) [
                'accept' => 'application/json',
                'content-type' => 'application/json',
                'x-vat-expected-context' => $identity['contextId'],
            ]),
        ]);
        return hash('sha256', "vat-engine.durable.intent.v1\0" . $canonical);
    }

    /** @return array{} */
    public function __debugInfo(): array
    {
        return [];
    }
}
