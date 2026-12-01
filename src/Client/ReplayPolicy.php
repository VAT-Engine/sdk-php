<?php

declare(strict_types=1);

namespace VatEngine\Sdk\Client;

use SensitiveParameter;
use VatEngine\Sdk\Transport\Request;
use VatEngine\Sdk\Wire\JsonDocument;
use VatEngine\Sdk\Wire\SchemaValidator;
use VatEngine\Sdk\Wire\WireException;

/** @internal Evaluate eligibility using the frozen request without changing its bytes. */
final class ReplayPolicy
{
    public static function allows(
        string $operation,
        string $policy,
        bool $readOnly,
        #[SensitiveParameter] Request $request,
    ): bool {
        if ($policy === 'read_candidate') {
            return $readOnly;
        }
        $body = $request->body();
        if (
            !in_array($policy, ['calculation_conditional', 'supply_conditional'], true)
            || $body === null || !isset($request->headers()['x-api-key'])
        ) {
            return false;
        }
        try {
            $decoded = (new JsonDocument(1_048_576, 64))->decode($body);
            $validated = (new SchemaValidator(false))->validate($decoded, $operation . ' request');
        } catch (WireException) {
            return false;
        }
        if (!$validated instanceof \stdClass) {
            return false;
        }

        return $policy === 'calculation_conditional'
            ? self::calculation($validated, $request)
            : self::supply($validated);
    }

    private static function calculation(
        #[SensitiveParameter] \stdClass $body,
        #[SensitiveParameter] Request $request,
    ): bool {
        $headers = $request->headers();
        $key = $headers['idempotency-key'] ?? '';
        $source = $headers['x-source-id'] ?? null;
        $date = $body->transaction_date ?? null;

        return preg_match('/\A[\x21-\x7e]{1,255}\z/D', $key) === 1
            && ($source === null || preg_match('#\A[A-Za-z0-9_/-]{1,100}\z#D', $source) === 1)
            && is_string($date) && preg_match(
                '/\A(\d{4})-(\d{2})-(\d{2})(?:T(?:[01]\d|2[0-3]):[0-5]\d:[0-5]\d'
                . '(?:\.\d+)?(?:Z|[+-](?:[01]\d|2[0-3]):[0-5]\d))?\z/D',
                $date,
                $parts,
            ) === 1 && checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1]);
    }

    private static function supply(#[SensitiveParameter] \stdClass $body): bool
    {
        $event = $body->event ?? null;
        $profile = $body->source_profile_id ?? null;
        if (
            !$event instanceof \stdClass || !is_string($profile) || !preg_match('/\A[1-9]\d*\z/D', $profile)
            || !self::reference($event->external_order_id ?? null) || !self::reference($event->external_line_id ?? null)
            || !is_int($event->event_version ?? null) || $event->event_version < 1
        ) {
            return false;
        }
        foreach ([$event->supplier_establishment_country ?? null, $event->dispatch_country ?? null] as $country) {
            if (!is_string($country) || !preg_match('/\A[A-Z]{2}\z/D', $country)) {
                return false;
            }
        }
        if ($event->event_type === 'sale') {
            return !property_exists($event, 'external_event_id') && !property_exists($body, 'original_supply_event_id');
        }

        return in_array($event->event_type, ['refund', 'cancellation', 'credit_note', 'adjustment'], true)
            && self::reference($event->external_event_id ?? null)
            && is_string($body->original_supply_event_id ?? null);
    }

    private static function reference(#[SensitiveParameter] mixed $value): bool
    {
        if (!is_string($value) || $value === '' || strlen($value) > 160 || str_contains($value, "\0")) {
            return false;
        }
        $space = '[\x{0009}-\x{000D}\x{0020}\x{0085}\x{00A0}\x{1680}\x{2000}-\x{200A}'
            . '\x{2028}\x{2029}\x{202F}\x{205F}\x{3000}]';

        return preg_match('/\A' . $space . '|' . $space . '\z/u', $value) === 0;
    }
}
