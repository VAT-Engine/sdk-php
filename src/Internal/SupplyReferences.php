<?php

declare(strict_types=1);

namespace VatEngine\Sdk\Internal;

use SensitiveParameter;
use stdClass;
use VatEngine\Sdk\Wire\WireException;

/** @internal CORE committed supplies. */
final class SupplyReferences
{
    private const GO_SPACE = '[\x{0009}-\x{000d}\x{0020}\x{0085}\x{00a0}\x{1680}\x{2000}-\x{200a}'
        . '\x{2028}\x{2029}\x{202f}\x{205f}\x{3000}]';

    public static function normalize(#[SensitiveParameter] stdClass $body): stdClass
    {
        $body = self::snapshot($body);
        $input = $body->event ?? null;
        if (
            (is_object($input) && $input::class !== stdClass::class)
            || (!is_object($input) && (!is_array($input) || array_is_list($input)))
        ) {
            throw new WireException('Expected a committed supply event object.');
        }
        $event = self::snapshot($input);
        $event->external_order_id = self::reference($event->external_order_id ?? null, true);
        $event->external_line_id = self::reference($event->external_line_id ?? null, true);
        $type = $event->event_type ?? null;
        $correction = in_array($type, ['refund', 'cancellation', 'credit_note', 'adjustment'], true);
        $reference = self::reference($event->external_event_id ?? null, $correction);
        if (
            ($type === 'sale' && ($reference !== null || property_exists($body, 'original_supply_event_id')))
            || ($correction && !isset($body->original_supply_event_id))
        ) {
            throw new WireException('Invalid original-sale dependency or correction reference.');
        }
        if ($reference === null) {
            unset($event->external_event_id);
        } else {
            $event->external_event_id = $reference;
        }
        $body->event = $event;
        return $body;
    }

    /** @param array<array-key, mixed>|stdClass $input */
    private static function snapshot(#[SensitiveParameter] array|stdClass $input): stdClass
    {
        $copy = new stdClass();
        $fields = $input instanceof stdClass ? get_object_vars($input) : $input;
        // Assign by value so normalizing a field cannot change a reference owned by the caller.
        foreach ($fields as $key => $value) {
            $copy->{$key} = $value;
        }
        return $copy;
    }

    private static function reference(#[SensitiveParameter] mixed $value, bool $required): ?string
    {
        if ($value === null && !$required) {
            return null;
        }
        if (!is_string($value) || str_contains($value, "\0")) {
            throw new WireException('Invalid committed supply reference.');
        }
        $normalized = preg_replace('/\A' . self::GO_SPACE . '+|' . self::GO_SPACE . '+\z/u', '', $value);
        if ($normalized === null || strlen($normalized) > 160 || ($required && $normalized === '')) {
            throw new WireException('Invalid normalized UTF-8 supply reference.');
        }
        return $normalized === '' ? null : $normalized;
    }
}
