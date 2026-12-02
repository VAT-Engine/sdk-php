<?php

declare(strict_types=1);

namespace VatEngine\Durable;

use SensitiveParameter;
use stdClass;

/** @internal V1 receipt integrity independent of mutable execution state. */
final class ReceiptProof
{
    /** Reject a valid-looking receipt for different economic facts or a different result/status pairing. */
    public static function validate(
        #[SensitiveParameter] SupplyIntent $intent,
        #[SensitiveParameter] stdClass $body,
    ): void {
        self::validateFacts(
            $intent->sourceProfileId,
            (string) $intent->revision,
            $intent->eventType,
            $intent->supplyDate,
            $body,
        );
    }

    /** @internal Validate against already verified immutable projections. */
    public static function validateFacts(
        string $sourceProfileId,
        string $revision,
        string $eventType,
        string $supplyDate,
        #[SensitiveParameter] stdClass $body,
    ): void {
        if (
            !((($body->httpStatus ?? null) === 201 && ($body->result ?? null) === 'imported')
                || (($body->httpStatus ?? null) === 200 && ($body->result ?? null) === 'duplicate'))
            || !is_string($body->id ?? null) || !SupplyIntent::isJobId($body->id)
            || ($body->sourceProfileId ?? null) !== $sourceProfileId
            || ($body->revision ?? null) !== $revision
            || ($body->eventType ?? null) !== $eventType || ($body->supplyDate ?? null) !== $supplyDate
            || !is_string($body->sourceId ?? null) || $body->sourceId === ''
            || ($body->provenance ?? null) !== 'api_committed_supply/v1'
        ) {
            throw new DurableException('receipt_unverifiable');
        }
    }

    public static function digest(
        #[SensitiveParameter] Binding $binding,
        string $jobId,
        string $attempt,
        string $generation,
        string $epoch,
        string $requestDigest,
        #[SensitiveParameter] stdClass $receipt,
    ): string {
        return hash('sha256', "vat-engine.durable.receipt.v1\0" . CanonicalJson::encode((object) [
            'binding' => (object) ['id' => $binding->id, ...$binding->identity()],
            'jobId' => $jobId,
            'attempt' => (object) [
                'id' => $attempt,
                'generation' => $generation,
                'epoch' => $epoch,
                'requestSha256' => $requestDigest,
            ],
            'receipt' => $receipt,
        ]));
    }
}
