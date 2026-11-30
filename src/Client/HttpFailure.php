<?php

declare(strict_types=1);

namespace VatEngine\Sdk\Client;

use DateTimeImmutable;
use DateTimeZone;
use SensitiveParameter;
use VatEngine\Sdk\Transport\Request;
use VatEngine\Sdk\Transport\Response;
use VatEngine\Sdk\Wire\JsonDocument;
use VatEngine\Sdk\Wire\WireException;

/** @internal Extract an allowlisted error code and bounded, non-payload metadata. */
final class HttpFailure
{
    private const CODES = [
        'invalid_json', 'invalid_api_key', 'auth_context_mismatch', 'auth_context_unavailable',
        'invalid_expected_context', 'insufficient_scope', 'operational_key_required',
        'sandbox_filing_unavailable', 'authorization_pending', 'invalid_claim_token',
        'idempotency_conflict', 'rate_limited',
    ];

    public static function fromResponse(
        #[SensitiveParameter] Response $response,
        #[SensitiveParameter] Request $request,
        ?string $override = null,
    ): ClientException {
        $code = null;
        if ($response->status >= 400 && strlen($response->body()) <= 16_384) {
            try {
                $data = (new JsonDocument(16_384, 16))->decode($response->body());
                if ($data instanceof \stdClass && in_array($data->error ?? null, self::CODES, true)) {
                    $code = $data->error;
                }
            } catch (WireException) {
                // Incomplete or non-JSON errors still carry HTTP status and approved headers.
            }
        }
        $status = $response->status;
        $kind = $override ?? match ($status) {
            400, 413, 415, 422 => 'validation',
            401 => 'authentication',
            403 => 'authorization',
            404 => 'not_found',
            408 => 'request_timeout',
            409 => 'conflict',
            429 => 'rate_limit',
            default => $status >= 500 ? 'server_error' : 'http_error',
        };
        $retryAfter = null;
        foreach ($response->header('retry-after') as $value) {
            $seconds = self::retryAfter($value);
            if ($seconds !== null) {
                $retryAfter = max($retryAfter ?? 0, $seconds);
            }
        }
        $id = $response->requestId();
        // The SDK never supplies X-Request-ID. CORE generates a UUID in that case.
        if (
            $id === null || !preg_match('/\A[0-9a-f]{8}-(?:[0-9a-f]{4}-){3}[0-9a-f]{12}\z/iD', $id)
            || str_contains($request->body() ?? '', $id) || str_contains($response->body(), $id)
            || str_contains(rawurldecode($request->target()), $id)
            || self::containsCredential($request, $id)
        ) {
            $id = null;
        }

        return new ClientException($kind, $status, $code, $id, $retryAfter);
    }

    private static function containsCredential(
        #[SensitiveParameter] Request $request,
        #[SensitiveParameter] string $id,
    ): bool {
        foreach ($request->headers() as $value) {
            if (str_contains($value, $id)) {
                return true;
            }
        }
        if (explode('?', rawurldecode($request->target()), 2)[0] !== '/agent/auth/claim') {
            return false;
        }
        try {
            $claim = (new JsonDocument(16_384, 16))->decode($request->body());
        } catch (WireException) {
            return true;
        }

        return !$claim instanceof \stdClass || !is_string($claim->claim_token ?? null)
            || str_contains($claim->claim_token, $id);
    }

    private static function retryAfter(#[SensitiveParameter] string $value): ?int
    {
        if (preg_match('/\A[0-9]+\z/D', $value)) {
            return (int) $value;
        }
        if (!preg_match('/\A[A-Z][a-z]{2}, [0-9]{2} [A-Z][a-z]{2} [0-9]{4} [0-9:]{8} GMT\z/D', $value)) {
            return null;
        }
        $format = 'D, d M Y H:i:s \G\M\T';
        $date = DateTimeImmutable::createFromFormat('!' . $format, $value, new DateTimeZone('UTC'));

        return $date !== false && $date->format($format) === $value ? max(0, $date->getTimestamp() - time()) : null;
    }
}
