<?php

declare(strict_types=1);

namespace VatEngine\Sdk\Wire;

use stdClass;

/** @internal */
abstract class Model
{
    protected const string SCHEMA = '';

    final protected function __construct(private readonly mixed $value)
    {
    }

    final public static function fromWire(mixed $value, ?WireCodec $codec = null): static
    {
        return new static(($codec ?? new WireCodec())->validateInput($value, static::SCHEMA));
    }

    final public static function fromJson(
        mixed $json,
        ?WireCodec $codec = null,
        ResponseMode $mode = ResponseMode::Strict,
    ): static {
        return new static(($codec ?? new WireCodec())->decode($json, static::SCHEMA, $mode));
    }

    final public function has(string $field): bool
    {
        return $this->value instanceof stdClass && property_exists($this->value, $field);
    }

    final public function toWire(): mixed
    {
        return self::copy($this->value);
    }

    final protected function field(string $field): mixed
    {
        return $this->value instanceof stdClass ? self::copy($this->value->{$field} ?? null) : null;
    }

    // The validator constructs a plain tree. A defensive copy preserves DTO ownership of nested values.
    private static function copy(mixed $value): mixed
    {
        if ($value instanceof stdClass) {
            $copy = new stdClass();
            foreach (get_object_vars($value) as $key => $child) {
                $copy->{$key} = self::copy($child);
            }
            return $copy;
        }
        return is_array($value) ? array_map(self::copy(...), $value) : $value;
    }
}
