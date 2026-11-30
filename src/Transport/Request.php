<?php

declare(strict_types=1);

namespace VatEngine\Sdk\Transport;

use LogicException;
use SensitiveParameter;

/** Immutable, operation-neutral request bytes. Path and query are already RFC 3986 encoded. */
final readonly class Request
{
    private const HEADERS = [
        'accept', 'content-type', 'x-api-key', 'x-vat-expected-context', 'x-source-id', 'idempotency-key',
    ];

    public string $method;
    private string $target;
    /** @var array<string, string> */
    private array $headers;
    private ?string $body;

    public function __construct(
        #[SensitiveParameter] mixed $method,
        #[SensitiveParameter] mixed $target,
        #[SensitiveParameter] mixed $headers = [],
        #[SensitiveParameter] mixed $body = null,
    ) {
        if (
            !in_array($method, ['GET', 'POST', 'PATCH'], true)
            || !is_string($target) || !is_array($headers)
            || ($body !== null && (!is_string($body) || $method === 'GET'))
        ) {
            throw new TransportException(Failure::Request);
        }
        self::validateTarget($target);

        $normalized = [];
        foreach ($headers as $name => $value) {
            $lower = is_string($name) ? strtolower($name) : '';
            if (
                !in_array($lower, self::HEADERS, true) || isset($normalized[$lower])
                || !is_string($value) || strlen($value) > 4096
                || !preg_match('/\A[!-~](?:[ -~]*[!-~])?\z/D', $value)
            ) {
                throw new TransportException(Failure::Request);
            }
            $normalized[$lower] = $value;
        }

        $this->method = $method;
        $this->target = $target;
        $this->headers = $normalized;
        $this->body = $body;
    }

    private static function validateTarget(#[SensitiveParameter] string $target): void
    {
        if (
            strlen($target) > 8192
            || !preg_match('#\A/(?:[A-Za-z0-9._~/%-]*)(?:\?[A-Za-z0-9._~%=&-]+)?\z#D', $target)
            || preg_match('/%(?![0-9a-f]{2})/i', $target)
        ) {
            throw new TransportException(Failure::Request);
        }
        [$path, $query] = array_pad(explode('?', $target, 2), 2, null);
        $decoded = rawurldecode($target);
        if (
            str_contains($path, '//') || preg_match('/%(?:2f|5c|25|3f|23)/i', $path)
            || preg_match('~(?:^|/)\.{1,2}(?:/|\z)~', rawurldecode($path))
            || preg_match('/[\x00-\x1f\x7f]/', $decoded) || preg_match('//u', $decoded) !== 1
        ) {
            throw new TransportException(Failure::Request);
        }
        if ($query !== null) {
            foreach (explode('&', $query) as $pair) {
                [$name, $value] = array_pad(explode('=', $pair, 2), 2, null);
                $name = strtolower(rawurldecode($name));
                if (
                    $value === null || str_contains($value, '=') || !preg_match('/\A[a-z0-9_.-]+\z/', $name)
                    || in_array($name, ['key', 'token', 'api_key', 'apikey', 'api-key', 'x-api-key',
                        'access_token', 'authorization', 'password', 'credential'], true)
                ) {
                    throw new TransportException(Failure::Request);
                }
            }
        }
    }

    public function target(): string
    {
        return $this->target;
    }

    /** @return array<string, string> */
    public function headers(): array
    {
        return $this->headers;
    }

    public function body(): ?string
    {
        return $this->body;
    }

    /** @return array{method: string} */
    public function __debugInfo(): array
    {
        return ['method' => $this->method];
    }

    /** @return never */
    public function __serialize(): array
    {
        throw new LogicException('HTTP requests cannot be serialized.');
    }

    /** @param array<mixed> $data */
    public function __unserialize(#[SensitiveParameter] array $data): void
    {
        throw new LogicException('HTTP requests cannot be unserialized.');
    }
}
