<?php

declare(strict_types=1);

namespace VatEngine\Sdk\Dto;

use LogicException;
use SensitiveParameter;
use stdClass;
use WeakMap;

/** Immutable, schema-validated response data. */
abstract class Record
{
    /** @var WeakMap<self, stdClass>|null */
    private static ?WeakMap $values = null;

    final protected function __construct(#[SensitiveParameter] stdClass $fields)
    {
        self::$values ??= new WeakMap();
        self::$values[$this] = $fields;
    }

    /** @internal Use the typed module methods to receive response records. */
    final public static function fromValidated(#[SensitiveParameter] stdClass $fields): static
    {
        return new static($fields);
    }

    /** Test presence by CORE field name. An explicitly null field is present. */
    final public function has(string $field): bool
    {
        return property_exists($this->values(), $field);
    }

    /** Return a detached snapshot of the contracted fields, which may contain sensitive data. */
    final public function toObject(): stdClass
    {
        return self::copy($this->values());
    }

    final protected function field(string $field): mixed
    {
        $value = $this->values()->{$field} ?? null;
        return self::copy($value);
    }

    /**
     * @template T
     * @param T $value
     * @return T
     */
    private static function copy(#[SensitiveParameter] mixed $value): mixed
    {
        if ($value instanceof stdClass) {
            $result = new stdClass();
            foreach (get_object_vars($value) as $key => $child) {
                $result->{$key} = self::copy($child);
            }
            return $result;
        }
        return is_array($value) ? array_map(self::copy(...), $value) : $value;
    }

    private function values(): stdClass
    {
        return self::$values[$this] ?? throw new LogicException('Response record is unavailable.');
    }

    private function __clone()
    {
    }

    /** @return array{} */
    final public function __debugInfo(): array
    {
        return [];
    }

    /** @return never */
    final public function __serialize(): array
    {
        throw new LogicException('Response records cannot be serialized.');
    }

    /** @param array<mixed> $data */
    final public function __unserialize(#[SensitiveParameter] array $data): void
    {
        throw new LogicException('Response records cannot be unserialized.');
    }
}
