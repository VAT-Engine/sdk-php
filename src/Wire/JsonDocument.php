<?php

declare(strict_types=1);

namespace VatEngine\Sdk\Wire;

use JsonException;
use stdClass;

/** @internal */
final class JsonDocument
{
    private int $offset = 0;
    private string $output = '';

    public function __construct(private readonly int $maxBytes, private readonly int $maxDepth)
    {
    }

    public function decode(mixed $document): mixed
    {
        if (!is_string($document) || strlen($document) > $this->maxBytes) {
            throw new WireException('Expected a JSON string within the byte limit.');
        }
        try {
            // A native integer token in range becomes int. Exponents, fractions and overflow become float.
            $value = json_decode($document, false, $this->maxDepth + 1, JSON_THROW_ON_ERROR);
            $this->offset = 0;
            $this->scan($document);
        } catch (JsonException) {
            throw new WireException('Invalid JSON or JSON depth limit exceeded.');
        }
        return $value;
    }

    public function encode(mixed $value, bool $associativeObjects = false): string
    {
        $this->output = '';
        try {
            $this->write($value, 1, $associativeObjects);
        } catch (JsonException) {
            throw new WireException('Invalid JSON value.');
        }
        return $this->output;
    }

    // The native decoder has already checked grammar, UTF-8 and depth. Walk only to detect duplicate keys.
    private function scan(string $document): void
    {
        $this->skipWhitespace($document);
        $first = $document[$this->offset];
        if ($first === '"') {
            $this->skipString($document);
            return;
        }
        if ($first !== '{' && $first !== '[') {
            $this->offset += strcspn($document, " \t\r\n,]}", $this->offset);
            return;
        }
        $closing = $first === '{' ? '}' : ']';
        ++$this->offset;
        $this->skipWhitespace($document);
        $keys = [];
        while ($document[$this->offset] !== $closing) {
            if ($first === '{') {
                $start = $this->offset;
                $this->skipString($document);
                /** @var string $key */
                $key = json_decode(substr($document, $start, $this->offset - $start), flags: JSON_THROW_ON_ERROR);
                $key = ':' . $key;
                if (isset($keys[$key])) {
                    throw new WireException('Duplicate JSON object key.');
                }
                $keys[$key] = true;
                $this->skipWhitespace($document);
                ++$this->offset; // colon
            }
            $this->scan($document);
            $this->skipWhitespace($document);
            if ($document[$this->offset] === ',') {
                ++$this->offset;
                $this->skipWhitespace($document);
            }
        }
        ++$this->offset;
    }

    private function skipWhitespace(string $document): void
    {
        $this->offset += strspn($document, " \t\r\n", $this->offset);
    }

    private function skipString(string $document): void
    {
        ++$this->offset;
        $this->offset += strcspn($document, '"\\', $this->offset);
        while ($document[$this->offset] === '\\') {
            $this->offset += 2;
            $this->offset += strcspn($document, '"\\', $this->offset);
        }
        ++$this->offset;
    }

    private function write(mixed $value, int $depth, bool $associativeObjects): void
    {
        if ($value === null || is_scalar($value)) {
            $this->writeScalar($value);
            return;
        }
        if ($depth > $this->maxDepth) {
            throw new WireException('JSON depth limit exceeded.');
        }
        $object = (is_object($value) && get_class($value) === stdClass::class)
            || ($associativeObjects && is_array($value) && !array_is_list($value));
        if (!$object && (!is_array($value) || !array_is_list($value))) {
            throw new WireException('Expected stdClass for a JSON object or a list for a JSON array.');
        }
        $this->append($object ? '{' : '[');
        $separator = '';
        foreach ($value as $key => $child) {
            $this->append($separator);
            if ($object) {
                $this->writeScalar((string) $key);
                $this->append(':');
            }
            $this->write($child, $depth + 1, $associativeObjects);
            $separator = ',';
        }
        $this->append($object ? '}' : ']');
    }

    private function writeScalar(bool|float|int|string|null $value): void
    {
        if (is_float($value)) {
            if (!is_finite($value)) {
                throw new WireException('Expected a finite JSON number.');
            }
            // Locale-independent round trip, unaffected by the application's serialize_precision.
            $number = sprintf('%.17H', $value);
            $this->append(strpbrk($number, '.Ee') === false ? $number . '.0' : $number);
            return;
        }
        if (is_string($value) && strlen($value) > $this->maxBytes - strlen($this->output)) {
            throw new WireException('JSON byte limit exceeded.');
        }
        $this->append(json_encode($value, JSON_THROW_ON_ERROR));
    }

    private function append(string $chunk): void
    {
        if (strlen($chunk) > $this->maxBytes - strlen($this->output)) {
            throw new WireException('JSON byte limit exceeded.');
        }
        $this->output .= $chunk;
    }
}
