<?php

declare(strict_types=1);

namespace VatEngine\Sdk\Wire;

use VatEngine\Sdk\Platform;

/** @internal */
final readonly class WireCodec
{
    private int $maxBytes;
    private int $maxDepth;

    public function __construct(mixed $maxBytes = 1_048_576, mixed $maxDepth = 64)
    {
        Platform::assertSupported();
        if (!is_int($maxBytes) || $maxBytes < 1 || $maxBytes > 16_777_216) {
            throw new WireException('JSON byte limit must be an integer from 1 to 16777216.');
        }
        if (!is_int($maxDepth) || $maxDepth < 1 || $maxDepth > 128) {
            throw new WireException('JSON depth limit must be an integer from 1 to 128.');
        }
        $this->maxBytes = $maxBytes;
        $this->maxDepth = $maxDepth;
    }

    public function decode(mixed $json, string $schema, ResponseMode $mode = ResponseMode::Strict): mixed
    {
        $value = (new JsonDocument($this->maxBytes, $this->maxDepth))->decode($json);
        return (new SchemaValidator(true, $mode === ResponseMode::Informational))->validate($value, $schema);
    }

    public function encode(mixed $value, string $schema, bool $associativeObjects = false): string
    {
        return $this->checkedInput($value, $schema, $associativeObjects)[0];
    }

    public function validateInput(mixed $value, string $schema): mixed
    {
        return $this->checkedInput($value, $schema)[1];
    }

    /** @return array{string, mixed} */
    private function checkedInput(mixed $value, string $schema, bool $associativeObjects = false): array
    {
        $document = new JsonDocument($this->maxBytes, $this->maxDepth);
        $json = $document->encode($value, $associativeObjects);
        return [$json, (new SchemaValidator(false))->validate($document->decode($json), $schema)];
    }
}
