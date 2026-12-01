<?php

declare(strict_types=1);

namespace VatEngine\Sdk;

use LogicException;
use SensitiveParameter;
use WeakMap;

/** Original HTTP entity bytes, including immutable JSON artifacts. */
final class Download
{
    /** @var WeakMap<self, string>|null */
    private static ?WeakMap $contents = null;

    /** @internal */
    public function __construct(#[SensitiveParameter] string $bytes)
    {
        self::$contents ??= new WeakMap();
        self::$contents[$this] = $bytes;
    }

    public function bytes(): string
    {
        return self::$contents[$this] ?? throw new LogicException('Download bytes are unavailable.');
    }

    private function __clone()
    {
    }

    /** @return array{} */
    public function __debugInfo(): array
    {
        return [];
    }

    /** @return never */
    public function __serialize(): array
    {
        throw new LogicException('Downloads cannot be serialized.');
    }

    /** @param array<mixed> $data */
    public function __unserialize(#[SensitiveParameter] array $data): void
    {
        throw new LogicException('Downloads cannot be unserialized.');
    }
}
