<?php

declare(strict_types=1);

namespace VatEngine\Durable;

use SensitiveParameter;
use stdClass;

/** @internal v1 canonical JSON. The Direct decoder checks the original grammar before token extraction. */
final class CanonicalJson
{
    /** @return list<string> */
    private static function numbers(#[SensitiveParameter] string $json): array
    {
        $tokens = [];
        for ($offset = 0, $length = strlen($json); $offset < $length; ++$offset) {
            $char = $json[$offset];
            if ($char === '"') {
                do {
                    ++$offset;
                    $offset += strcspn($json, '"\\', $offset);
                    if ($json[$offset] === '"') {
                        break;
                    }
                    ++$offset; // Skip the escaped byte.
                } while (true);
            } elseif ($char === '-' || ($char >= '0' && $char <= '9')) {
                if (!preg_match('/\G-?[0-9]+(?:\.[0-9]+)?(?:[Ee][+-]?[0-9]+)?/', $json, $match, 0, $offset)) {
                    throw new DurableException('invalid_intent');
                }
                $tokens[] = $match[0];
                $offset += strlen($match[0]) - 1;
            }
        }
        return $tokens;
    }

    public static function encode(#[SensitiveParameter] mixed $value): string
    {
        $index = 0;
        return self::write($value, null, $index);
    }

    /** @internal The CORE validator has already checked the shape and event object. */
    public static function supplyBody(#[SensitiveParameter] stdClass $body, #[SensitiveParameter] string $input): string
    {
        $tokens = self::numbers($input);
        $index = 0;
        $members = [];
        foreach ($body as $key => $value) {
            if ($key === 'event') {
                $event = self::members($value, $tokens, $index);
                if (strlen($event['evidence'] ?? '') > 16384) {
                    throw new DurableException('invalid_intent');
                }
                $members[$key] = self::object($event);
            } else {
                $members[$key] = self::write($value, $tokens, $index);
            }
        }
        if ($index !== count($tokens)) {
            throw new DurableException('invalid_intent');
        }
        return self::object($members);
    }

    /** @param array<string|int, string> $members already encoded values */
    public static function object(#[SensitiveParameter] array $members): string
    {
        ksort($members, SORT_STRING);
        $entries = [];
        foreach ($members as $key => $value) {
            $entries[] = self::scalar((string) $key) . ':' . $value;
        }
        return '{' . implode(',', $entries) . '}';
    }

    /** @param ?list<string> $tokens */
    private static function write(
        #[SensitiveParameter] mixed $value,
        #[SensitiveParameter] ?array $tokens,
        int &$index,
    ): string {
        if (is_int($value) || is_float($value)) {
            if ($tokens !== null && is_finite((float) $value) && isset($tokens[$index])) {
                return $tokens[$index++];
            }
            if ($tokens === null && is_int($value)) {
                return (string) $value;
            }
            throw new DurableException('invalid_intent');
        }
        if ($value instanceof stdClass || is_array($value)) {
            $members = self::members($value, $tokens, $index);
            return $value instanceof stdClass ? self::object($members) : '[' . implode(',', $members) . ']';
        }
        return self::scalar($value);
    }

    /** @param ?list<string> $tokens @return array<string|int, string> */
    private static function members(
        #[SensitiveParameter] stdClass|array $value,
        #[SensitiveParameter] ?array $tokens,
        int &$index,
    ): array {
        $members = [];
        // Visit in original order to consume original numeric lexemes. Sort only after visiting.
        foreach ($value as $key => $child) {
            $members[$key] = self::write($child, $tokens, $index);
        }
        return $members;
    }

    private static function scalar(#[SensitiveParameter] mixed $value): string
    {
        return json_encode(
            $value,
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_LINE_TERMINATORS,
        );
    }
}
