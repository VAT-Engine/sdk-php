<?php

declare(strict_types=1);

namespace VatEngine\Sdk\Transport;

use SensitiveParameter;

/** Validated destination provided to a qualified adapter. */
final readonly class BaseUrl
{
    private string $origin;
    private string $prefix;

    public function __construct(#[SensitiveParameter] mixed $url)
    {
        $pattern = '#\Ahttps://(\[[0-9a-f:.]+\]|[a-z0-9.-]+)(?::([0-9]{1,5}))?(/[a-z0-9/._~-]*)?\z#iD';
        if (!is_string($url) || strlen($url) > 2048 || !preg_match($pattern, $url, $parts)) {
            throw new TransportException(Failure::Configuration);
        }
        $host = strtolower($parts[1]);
        if ($host[0] === '[') {
            $address = inet_pton(substr($host, 1, -1));
            if ($address === false || strlen($address) !== 16) {
                throw new TransportException(Failure::Configuration);
            }
            $host = '[' . inet_ntop($address) . ']';
        } elseif (!self::isIpv4OrDns($host)) {
            throw new TransportException(Failure::Configuration);
        }
        $portText = $parts[2] ?? '';
        $port = $portText === '' ? 443 : (int) $portText;
        $path = $parts[3] ?? '';
        if (
            $port < 1 || $port > 65535 || str_contains($path, '//')
            || preg_match('~(?:^|/)\.{1,2}(?:/|\z)~', $path)
        ) {
            throw new TransportException(Failure::Configuration);
        }
        $this->origin = 'https://' . $host . ($port === 443 ? '' : ':' . $port);
        $this->prefix = rtrim($path, '/');
    }

    /** @return array{} */
    public function __debugInfo(): array
    {
        return [];
    }

    private static function isIpv4OrDns(string $host): bool
    {
        $address = inet_pton($host);
        if ($address !== false) {
            return strlen($address) === 4 && inet_ntop($address) === $host;
        }

        // libcurl can interpret numeric and hexadecimal host spellings as IPv4 addresses.
        $label = '[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?';

        return strlen($host) <= 253 && preg_match('/\A' . $label . '(?:\.' . $label . ')*\z/D', $host) === 1
            && preg_match('/(?:^|\.)(?:[0-9]+|0x[0-9a-f]+)\z/', $host) === 0;
    }

    public function identity(): string
    {
        return $this->origin . $this->prefix;
    }

    public function resolve(#[SensitiveParameter] Request $request): string
    {
        $url = $this->identity() . $request->target();
        $key = $request->headers()['x-api-key'] ?? null;
        if ($key !== null && str_contains(rawurldecode($url), $key)) {
            throw new TransportException(Failure::Request);
        }

        return $url;
    }
}
