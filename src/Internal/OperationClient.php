<?php

declare(strict_types=1);

namespace VatEngine\Sdk\Internal;

use Closure;
use SensitiveParameter;
use stdClass;
use VatEngine\Sdk\ApiResponse;
use VatEngine\Sdk\Client\Client;
use VatEngine\Sdk\Client\ClientException;
use VatEngine\Sdk\Client\HttpFailure;
use VatEngine\Sdk\Download;
use VatEngine\Sdk\Dto\Record;
use VatEngine\Sdk\Generated\OperationPolicy;
use VatEngine\Sdk\Transport\Request;
use VatEngine\Sdk\Transport\Response;
use VatEngine\Sdk\Transport\TransportException;
use VatEngine\Sdk\Wire\ResponseMode;
use VatEngine\Sdk\Wire\SchemaValidator;
use VatEngine\Sdk\Wire\WireCodec;
use VatEngine\Sdk\Wire\WireException;

/** @internal The shared request/response boundary for the generated CORE methods. */
final readonly class OperationClient
{
    /** @var Closure(string, Request, ?Closure(): bool): Response */
    private Closure $request;
    private WireCodec $wire;
    private WireCodec $responseWire;
    private SchemaValidator $parameters;

    public function __construct(#[SensitiveParameter] Client $client)
    {
        $this->request = $client->request(...);
        $this->wire = new WireCodec();
        $this->responseWire = new WireCodec(16_777_216);
        $this->parameters = new SchemaValidator(false);
    }

    /**
     * @param array<string, mixed> $path
     * @param array<string, mixed> $query
     * @param array<array-key, mixed>|stdClass|null $body
     * @param array<string, mixed> $headers
     * @param ?Closure(): bool $isCancelled
     * @return ApiResponse<Record|Download>
     */
    public function execute(
        string $operation,
        #[SensitiveParameter] array $path = [],
        #[SensitiveParameter] array $query = [],
        #[SensitiveParameter] array|stdClass|null $body = null,
        #[SensitiveParameter] array $headers = [],
        #[SensitiveParameter] ?Closure $isCancelled = null,
    ): ApiResponse {
        $definition = CoreOperations::OPERATIONS[$operation] ?? throw new ClientException('invalid_operation');
        [$method, $target] = explode(' ', $operation, 2);
        try {
            $segments = $this->validateParameters($operation, 'path', $path, $definition['path']);
            foreach ($segments as $name => $segment) {
                if ($segment === '') {
                    throw new WireException('Empty CORE path parameter.');
                }
                $target = str_replace('{' . $name . '}', rawurlencode($segment), $target);
            }
            $filters = $this->validateParameters($operation, 'query', $query, $definition['query']);
            if ($filters !== []) {
                $target .= '?' . http_build_query($filters, '', '&', PHP_QUERY_RFC3986);
            }
            $headers = $this->validateParameters($operation, 'header', $headers, $definition['headers']);
            $media = $definition['selectFormat']
                ? (($filters['format'] ?? 'json') === 'csv' ? ['text/csv'] : ['application/json'])
                : $definition['accept'];
            $headers['Accept'] = implode(', ', $media);
            $bytes = null;
            if ($body !== null) {
                if (
                    (is_array($body) && $body !== [] && array_is_list($body))
                    || (is_object($body) && $body::class !== stdClass::class)
                ) {
                    throw new WireException('Expected a CORE request object.');
                }
                $object = $body instanceof stdClass ? $body : (object) $body;
                if ($operation === 'POST /v1/supplies') {
                    $object = SupplyReferences::normalize($object);
                }
                $bytes = $this->wire->encode($object, $operation . ' request', associativeObjects: true);
                $headers['Content-Type'] = 'application/json';
            }
            $request = new Request($method, $target, $headers, $bytes);
        } catch (WireException | TransportException) {
            throw new ClientException('invalid_request');
        }

        $response = ($this->request)($operation, $request, $isCancelled);
        return $this->decode($operation, $media, $request, $response, $definition);
    }

    /**
     * @param array<string, mixed> $values
     * @param array<string, bool> $fields
     * @return array<string, string>
     */
    private function validateParameters(
        string $operation,
        string $location,
        #[SensitiveParameter] array $values,
        array $fields,
    ): array {
        if (array_diff_key($values, $fields) !== []) {
            throw new WireException('Unexpected CORE parameter.');
        }
        $result = [];
        foreach ($fields as $name => $required) {
            if (!array_key_exists($name, $values)) {
                if ($required) {
                    throw new WireException('Required CORE parameter is absent.');
                }
                continue;
            }
            $value = $this->parameters->validate($values[$name], "$operation parameter $location:$name");
            $result[$name] = match (true) {
                is_bool($value) => $value ? 'true' : 'false',
                is_string($value), is_int($value) => (string) $value,
                default => throw new WireException('Unsupported CORE parameter value.'),
            };
        }
        return $result;
    }

    /**
     * @param list<string> $media
     * @param array{responses: array<int, array<string, class-string<Record>|false>>, informational: bool} $definition
     * @return ApiResponse<Record|Download>
     */
    private function decode(
        string $operation,
        array $media,
        #[SensitiveParameter] Request $request,
        #[SensitiveParameter] Response $response,
        array $definition,
    ): ApiResponse {
        $contentTypes = $response->header('content-type');
        $type = strtolower(trim(explode(';', $contentTypes[0] ?? '', 2)[0]));
        $model = $definition['responses'][$response->status][$type] ?? null;
        try {
            if ($model === null || count($contentTypes) !== 1 || !in_array($type, $media, true)) {
                throw new WireException('Unexpected CORE success status or media type.');
            }
            if ($model === false) {
                $data = new Download($response->body());
            } else {
                $mode = $definition['informational'] ? ResponseMode::Informational : ResponseMode::Strict;
                $fields = $this->responseWire->decode(
                    $response->body(),
                    "$operation response $response->status",
                    $mode,
                );
                if (!$fields instanceof stdClass) {
                    throw new WireException('Expected a CORE response object.');
                }
                if ($operation === 'GET /v1/auth/context') {
                    $environments = $response->header('x-vat-environment');
                    if ($environments !== [] && $environments !== [$fields->environment]) {
                        throw HttpFailure::fromResponse($response, $request, 'context_mismatch');
                    }
                }
                $data = $model::fromValidated($fields);
            }
        } catch (WireException) {
            $failure = HttpFailure::fromResponse($response, $request, 'malformed_response');
            if (OperationPolicy::OPERATIONS[$operation]['behavior'] === 'mutation') {
                throw new ClientException(
                    'unknown_outcome',
                    $response->status,
                    requestId: $failure->requestId(),
                    lastFailure: 'malformed_response',
                );
            }
            throw $failure;
        }
        return new ApiResponse($response->status, $type, $data, $response->headers());
    }
}
