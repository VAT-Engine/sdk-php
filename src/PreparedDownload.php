<?php

declare(strict_types=1);

namespace VatEngine\Sdk;

use SensitiveParameter;
use VatEngine\Sdk\Client\ClientException;

/** Verified or inspected export with a safe filename suggestion and original entity bytes. */
final readonly class PreparedDownload
{
    private function __construct(
        private Download $download,
        public string $filename,
        public string $sha256Hex,
        public int $byteLength,
    ) {
    }

    /**
     * @internal Use ApiResponse::prepareDownload().
     * @param list<string> $dispositions
     */
    public static function prepare(
        Download $download,
        string $mediaType,
        #[SensitiveParameter] array $dispositions,
        #[SensitiveParameter] mixed $expectedSha256Hex,
        #[SensitiveParameter] mixed $expectedByteLength,
    ): self {
        if (
            ($expectedSha256Hex !== null && (
                !is_string($expectedSha256Hex) || preg_match('/\A[0-9a-f]{64}\z/iD', $expectedSha256Hex) !== 1
            ))
            || ($expectedByteLength !== null && (!is_int($expectedByteLength) || $expectedByteLength < 0))
        ) {
            throw new ClientException('invalid_request');
        }
        $bytes = $download->bytes();
        $length = strlen($bytes);
        if ($expectedByteLength !== null && $length !== $expectedByteLength) {
            throw new ClientException('integrity_mismatch');
        }
        $digest = hash('sha256', $bytes);
        if (is_string($expectedSha256Hex) && !hash_equals(strtolower($expectedSha256Hex), $digest)) {
            throw new ClientException('integrity_mismatch');
        }
        $extension = match ($mediaType) {
            'application/json' => 'json',
            'text/csv' => 'csv',
            default => 'bin',
        };
        $name = count($dispositions) === 1 ? self::dispositionName($dispositions[0]) : null;
        if (
            $name === null || strlen($name) > 128 || !str_ends_with(strtolower($name), '.' . $extension)
            || preg_match('/\A[\p{L}\p{N}][\p{L}\p{N}\p{M}._ -]*\z/uD', $name) !== 1
            || preg_match('/\A(?:CON|PRN|AUX|NUL|COM[1-9¹²³]|LPT[1-9¹²³])(?:[ .]|\z)/iuD', $name)
        ) {
            $name = 'vat-engine-export.' . $extension;
        }
        return new self($download, $name, $digest, $length);
    }

    public function bytes(): string
    {
        return $this->download->bytes();
    }

    /** @return array{byteLength: int} */
    public function __debugInfo(): array
    {
        return ['byteLength' => $this->byteLength];
    }

    private static function dispositionName(#[SensitiveParameter] string $header): ?string
    {
        if (strlen($header) > 4096 || preg_match('/\A(?:attachment|inline)[ \t]*(?=;|\z)/i', $header, $start) !== 1) {
            return null;
        }
        $offset = strlen($start[0]);
        $params = [];
        $token = <<<'REGEX'
[A-Za-z0-9!#$%&'*+.^_`|\x7e-]+
REGEX;
        $parameter = '~\G;[ \t]*(' . $token . ')[ \t]*=[ \t]*'
            . '(?:"([^"\\\\\r\n]*)"|(' . $token . '))[ \t]*(?=;|\z)~';
        while ($offset < strlen($header)) {
            if (preg_match($parameter, $header, $match, PREG_UNMATCHED_AS_NULL, $offset) !== 1) {
                return null;
            }
            $name = strtolower($match[1]);
            if (isset($params[$name])) {
                return null;
            }
            $params[$name] = $match[2] ?? $match[3];
            $offset += strlen($match[0]);
        }
        $extended = $params['filename*'] ?? null;
        if ($extended === null) {
            return $params['filename'] ?? null;
        }
        $pattern = <<<'REGEX'
~\Autf-8'[A-Za-z0-9-]*'((?:[A-Za-z0-9!#$&+.^_`|\x7e-]|%[0-9a-f]{2})+)\z~iD
REGEX;
        return preg_match($pattern, $extended, $match) === 1 ? rawurldecode($match[1]) : null;
    }
}
