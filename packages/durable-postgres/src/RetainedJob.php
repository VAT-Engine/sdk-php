<?php

declare(strict_types=1);

namespace VatEngine\DurablePostgres;

use SensitiveParameter;
use VatEngine\Durable\Binding;
use VatEngine\Durable\CanonicalJson;
use VatEngine\Durable\DurableException;
use VatEngine\Durable\SupplyIntent;

/** @internal Integrity of the immutable data that survives explicit delivered-job compaction. */
final class RetainedJob
{
    public static function digest(
        #[SensitiveParameter] Binding $binding,
        #[SensitiveParameter] array $job,
        string $receiptProof,
    ): string {
        $keys = [
            'job_id', 'series_id', 'family_id', 'sale_job_id', 'source_profile_id',
            'order_ref', 'line_ref', 'event_ref', 'event_type', 'revision', 'state',
            'currency', 'supply_kind', 'supply_date', 'admitted_ms',
            'envelope_version', 'comparison_version', 'normalization_version', 'serializer_version', 'wire_version',
            'contract_sha256', 'intent_sha256', 'body_sha256', 'frozen_sha256', 'frozen_format',
        ];
        $retained = array_intersect_key($job, array_fill_keys($keys, true));
        if (count($retained) !== count($keys)) {
            throw new DurableException('corrupt_record');
        }
        return hash('sha256', "vat-engine.durable.php.compacted.v1\0" . CanonicalJson::encode((object) [
            'binding' => $binding->id,
            'identity' => (object) $retained,
            'receiptProof' => $receiptProof,
        ]));
    }

    public static function verify(
        #[SensitiveParameter] Binding $binding,
        #[SensitiveParameter] array $job,
        string $receiptProof,
    ): void {
        if ((int) $job['compacted_version'] !== 1 || $job['contract_sha256'] !== SupplyIntent::CONTRACT_SHA256) {
            throw new DurableException('unsupported_record');
        }
        if (
            !$job['registration_verified'] || $job['body_hex'] !== null || $job['frozen_hex'] !== null
            || !is_string($job['compacted_sha256'])
            || !hash_equals($job['compacted_sha256'], self::digest($binding, $job, $receiptProof))
        ) {
            throw new DurableException('corrupt_record');
        }
    }
}
