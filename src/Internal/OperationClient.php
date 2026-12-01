<?php

declare(strict_types=1);

namespace VatEngine\Sdk\Internal;

use Closure;
use SensitiveParameter;
use stdClass;
use VatEngine\Sdk\ApiResponse;
use VatEngine\Sdk\Client\Client;
use VatEngine\Sdk\Client\ClientException;
use VatEngine\Sdk\Client\Environment;
use VatEngine\Sdk\Client\HttpFailure;
use VatEngine\Sdk\Client\TrustedBinding;
use VatEngine\Sdk\Download;
use VatEngine\Sdk\Dto\AuthContext;
use VatEngine\Sdk\Dto\CommittedSupplyPage;
use VatEngine\Sdk\Dto\CustomerVATEventsResponse;
use VatEngine\Sdk\Dto\Record;
use VatEngine\Sdk\Dto\TransactionListResponse;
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
    /** @var Closure(string, Request, Closure(): bool, TrustedBinding): Response */
    private Closure $requestPage;
    /** @var Closure(): array{Closure(): bool, ?TrustedBinding, string} */
    private Closure $paginationSession;
    private WireCodec $wire;
    private WireCodec $responseWire;
    private SchemaValidator $parameters;

    public function __construct(#[SensitiveParameter] Client $client)
    {
        $this->request = $client->request(...);
        $this->requestPage = $client->requestPage(...);
        $this->paginationSession = $client->paginationSession(...);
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
        #[SensitiveParameter] ?TrustedBinding $anchor = null,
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

        $response = $anchor === null
            ? ($this->request)($operation, $request, $isCancelled)
            : ($this->requestPage)($operation, $request, $isCancelled ?? static fn (): bool => false, $anchor);
        return $this->decode($operation, $media, $request, $response, $definition);
    }

    /**
     * @param array<string, mixed> $query
     * @param ?Closure(): bool $isCancelled
     */
    public function paginator(
        string $operation,
        #[SensitiveParameter] array $query,
        #[SensitiveParameter] mixed $maxPages,
        #[SensitiveParameter] ?Closure $isCancelled,
    ): Paginator {
        $definition = CoreOperations::OPERATIONS[$operation] ?? null;
        $rules = $definition['pagination'] ?? null;
        if ($rules === null || !is_int($maxPages) || $maxPages < 1 || $maxPages > 100_000) {
            throw new ClientException('invalid_request');
        }
        [$current, $binding, $destination] = ($this->paginationSession)();
        $filters = [];
        foreach ($query as $name => $value) {
            $filters[$name] = $value;
        }
        try {
            // Validate non-cursor filters before making the lazy context read.
            $this->validateParameters(
                $operation,
                'query',
                array_diff_key($filters, ['cursor' => true]),
                $definition['query'],
            );
        } catch (WireException) {
            throw new ClientException('invalid_request');
        }

        return new Paginator(
            $filters,
            $rules['end'],
            $maxPages,
            $current,
            $isCancelled,
            fn (#[SensitiveParameter] Closure $cancel): TrustedBinding =>
                $binding ?? $this->discoverPaginationContext($destination, $cancel),
            function (
                #[SensitiveParameter] array $pageQuery,
                #[SensitiveParameter] TrustedBinding $anchor,
                #[SensitiveParameter] Closure $cancel,
            ) use ($operation): ApiResponse {
                $page = $this->execute($operation, query: $pageQuery, isCancelled: $cancel, anchor: $anchor);
                if (
                    !$page->data instanceof CommittedSupplyPage
                    && !$page->data instanceof CustomerVATEventsResponse
                    && !$page->data instanceof TransactionListResponse
                ) {
                    throw new ClientException('malformed_response');
                }
                /** @var ApiResponse<CommittedSupplyPage|CustomerVATEventsResponse|TransactionListResponse> $page */
                return $page;
            },
            fn (#[SensitiveParameter] mixed $cursor): string =>
                $this->cursorFingerprint($operation, $cursor, $rules['uuid']),
        );
    }

    /** @param Closure(): bool $cancel */
    private function discoverPaginationContext(
        #[SensitiveParameter] string $destination,
        #[SensitiveParameter] Closure $cancel,
    ): TrustedBinding {
        $response = $this->execute('GET /v1/auth/context', isCancelled: $cancel);
        $context = $response->data;
        $cache = array_map('trim', explode(',', strtolower(implode(',', $response->header('cache-control')))));
        if (
            !$context instanceof AuthContext || !in_array('no-store', $cache, true)
            || $response->header('x-vat-environment') !== [$context->getEnvironment()]
        ) {
            throw new ClientException('context_unverified');
        }
        $environment = Environment::tryFrom($context->getEnvironment());
        if ($environment === null) {
            throw new ClientException('context_unverified');
        }
        return new TrustedBinding($destination, $context->getContextId(), $environment);
    }

    private function cursorFingerprint(string $operation, #[SensitiveParameter] mixed $cursor, bool $uuid): string
    {
        try {
            $this->parameters->validate($cursor, "$operation parameter query:cursor");
        } catch (WireException) {
            throw new ClientException('invalid_cursor');
        }
        if (!is_string($cursor) || preg_match('/\S/u', $cursor) !== 1 || preg_match('/[\x00-\x1f\x7f]/', $cursor)) {
            throw new ClientException('invalid_cursor');
        }
        return hash('sha256', $uuid ? strtolower($cursor) : $cursor);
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
     * @param array{
     *     responses: array<int, array<string, class-string<Record>|false>>,
     *     informational: bool,
     *     export: bool
     * } $definition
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
        $download = $definition['export']
            ? ($data instanceof Download ? $data : new Download($response->body()))
            : null;
        return new ApiResponse($response->status, $type, $data, $response->headers(), $download);
    }
}
