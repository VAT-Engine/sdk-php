<?php

declare(strict_types=1);

namespace VatEngine\Sdk\Wire;

use stdClass;
use VatEngine\Sdk\Generated\Schema;

/** @internal */
final readonly class SchemaValidator
{
    public function __construct(private bool $response, private bool $futureEnums = false)
    {
    }

    public function validate(mixed $value, string $schema): mixed
    {
        return $this->match($value, Schema::DEFINITIONS[$schema] ?? throw new WireException('Unknown CORE schema.'));
    }

    /** @param array<string, mixed> $schema */
    private function match(mixed $value, array $schema): mixed
    {
        if (isset($schema['ref'])) {
            return $this->validate($value, $schema['ref']);
        }
        if ($value === null && ($schema['nullable'] ?? false)) {
            return null;
        }
        if (isset($schema['anyOf'])) {
            // Alternative branches are exact. A future enum must never turn a literal alternative into a wildcard.
            $exact = new self($this->response);
            foreach ($schema['anyOf'] as $branch) {
                try {
                    return $exact->match($value, $branch);
                } catch (WireException) {
                    // Try the next declared shape.
                }
            }
            throw new WireException('Value does not match an allowed CORE shape.');
        }

        $result = match ($schema['type']) {
            'object' => $this->object($value, $schema),
            'array' => $this->list($value, $schema),
            'string' => $this->text($value, $schema),
            'boolean' => is_bool($value) ? $value : throw new WireException('Expected a boolean.'),
            'integer' => $this->integer($value, $schema),
            'number' => $this->number($value, $schema),
            default => throw new WireException('Unsupported CORE schema type.'),
        };
        if (
            isset($schema['enum']) && !in_array($result, $schema['enum'], true)
            && !($this->futureEnums && is_string($result) && count($schema['enum']) > 1)
        ) {
            throw new WireException('Unexpected CORE enum value.');
        }
        return $result;
    }

    /** @param array<string, mixed> $schema */
    private function integer(mixed $value, array $schema): int
    {
        if (!is_int($value)) {
            throw new WireException('Expected an exact signed integer token.');
        }
        if (($schema['format'] ?? null) === 'int32' && ($value < -2147483648 || $value > 2147483647)) {
            throw new WireException('Integer exceeds signed int32.');
        }
        $this->range($value, $schema, 'minimum', 'maximum');
        return $value;
    }

    /** @param array<string, mixed> $schema */
    private function number(mixed $value, array $schema): float
    {
        if ((!is_int($value) && !is_float($value)) || !is_finite((float) $value)) {
            throw new WireException('Expected a finite JSON number.');
        }
        $this->range($value, $schema, 'minimum', 'maximum');
        return (float) $value;
    }

    /** @param array<string, mixed> $schema */
    private function text(mixed $value, array $schema): string
    {
        if (!is_string($value)) {
            throw new WireException('Expected a JSON string.');
        }
        if (isset($schema['minLength']) || isset($schema['maxLength'])) {
            $length = preg_match_all('/./us', $value);
            if ($length === false) {
                throw new WireException('Expected valid UTF-8.');
            }
            $this->range($length, $schema, 'minLength', 'maxLength');
        }
        if (isset($schema['pattern'])) {
            $pattern = '~' . str_replace('~', '\\~', $schema['pattern']) . '~uD';
            if (preg_match($pattern, $value) !== 1) {
                throw new WireException('String does not match the CORE pattern.');
            }
        }
        $format = $schema['format'] ?? null;
        if ($format === 'date') {
            if (
                preg_match('/\A([0-9]{4})-([0-9]{2})-([0-9]{2})\z/', $value, $parts) !== 1
                || !checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1])
            ) {
                throw new WireException('Expected a calendar date.');
            }
        }
        if (
            $format === 'uuid'
            && preg_match('/\A[0-9A-Fa-f]{8}-(?:[0-9A-Fa-f]{4}-){3}[0-9A-Fa-f]{12}\z/', $value) !== 1
        ) {
            throw new WireException('Expected a UUID in hexadecimal-and-hyphen form.');
        }
        return $value;
    }

    /**
     * @param array<string, mixed> $schema
     * @return list<mixed>
     */
    private function list(mixed $value, array $schema): array
    {
        if (!is_array($value) || !array_is_list($value)) {
            throw new WireException('Expected a JSON list.');
        }
        $this->range(count($value), $schema, 'minItems', 'maxItems');
        foreach ($value as $index => $item) {
            $value[$index] = $this->match($item, $schema['items']);
        }
        return $value;
    }

    /** @param array<string, mixed> $schema */
    private function object(mixed $value, array $schema): stdClass
    {
        if (!$value instanceof stdClass) {
            throw new WireException('Expected a JSON object.');
        }
        $fields = get_object_vars($value);
        $this->range(count($fields), $schema, 'minProperties', 'maxProperties');
        foreach ($schema['required'] ?? [] as $field) {
            if (!property_exists($value, $field)) {
                throw new WireException('Required CORE field is absent.');
            }
        }
        $result = new stdClass();
        $properties = $schema['properties'] ?? [];
        $additional = $schema['additionalProperties'] ?? true;
        foreach ($fields as $field => $item) {
            if (isset($properties[$field])) {
                $result->{$field} = $this->match($item, $properties[$field]);
            } elseif (is_array($additional)) {
                $result->{$field} = $this->match($item, $additional);
            } elseif (!$this->response) {
                if (!$additional) {
                    throw new WireException('Unexpected field in a closed CORE request object.');
                }
                $result->{$field} = $item;
            }
        }
        return $result;
    }

    /** @param array<string, mixed> $schema */
    private function range(int|float $value, array $schema, string $min, string $max): void
    {
        if ((isset($schema[$min]) && $value < $schema[$min]) || (isset($schema[$max]) && $value > $schema[$max])) {
            throw new WireException('Value exceeds a CORE schema bound.');
        }
    }
}
