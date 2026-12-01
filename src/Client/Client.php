<?php

declare(strict_types=1);

namespace VatEngine\Sdk\Client;

use Closure;
use LogicException;
use SensitiveParameter;
use Throwable;
use VatEngine\Sdk\Generated\OperationPolicy;
use VatEngine\Sdk\Internal\CoreOperations;
use VatEngine\Sdk\Transport\Request;
use VatEngine\Sdk\Transport\Response;
use VatEngine\Sdk\Transport\Transport;
use VatEngine\Sdk\Transport\TransportException;
use VatEngine\Sdk\Wire\WireCodec;
use VatEngine\Sdk\Wire\WireException;

final class Client
{
    private const CONTEXT = 'GET /v1/auth/context';
    private const MUTATION_REPLAY_NS = 30_000_000_000;

    private ?string $key = null;
    private readonly ResilienceOptions $options;
    private readonly Circuit $anonymous;
    private Circuit $authenticated;
    private int $revocation = 0;
    private int $credentialGeneration = 0;
    private bool $bindingInvalid = false;

    /** @param ?Closure(array{phase: string, operation: string, attempt: int}): void $diagnostic */
    public function __construct(
        private readonly Transport $transport = new Transport(),
        #[SensitiveParameter] mixed $apiKey = null,
        #[SensitiveParameter] private readonly ?TrustedBinding $binding = null,
        ?ResilienceOptions $resilience = null,
        #[SensitiveParameter] private readonly ?Closure $diagnostic = null,
    ) {
        WorkerResolverBudget::assertSupported($this->transport);
        if ($this->binding !== null && !$this->binding->matchesDestination($this->transport->destination())) {
            throw new ClientException('context_destination');
        }
        $this->options = $resilience ?? new ResilienceOptions();
        $this->anonymous = new Circuit($this->options);
        $this->authenticated = new Circuit($this->options);
        if ($apiKey !== null) {
            $this->rotateApiKey($apiKey);
        }
    }

    /** Replace the candidate for future invocations. Strict mode verifies it before protected dispatch. */
    public function rotateApiKey(#[SensitiveParameter] mixed $key): void
    {
        if (!is_string($key) || !preg_match('/\A[!-~]{1,4096}\z/D', $key)) {
            throw new ClientException('invalid_credential');
        }
        if ($key !== $this->key) {
            ++$this->credentialGeneration;
            $this->key = $key;
            $this->authenticated = new Circuit($this->options);
        }
    }

    /** Remove the local key and prevent further dispatch with any in-flight credential snapshot. */
    public function revokeApiKey(): void
    {
        ++$this->revocation;
        ++$this->credentialGeneration;
        $this->key = null;
        $this->authenticated = new Circuit($this->options);
    }

    /**
     * Execute a pinned CORE operation using prepared path, query and semantic request bytes.
     *
     * @param ?Closure(): bool $isCancelled
     */
    public function request(
        #[SensitiveParameter] string $operation,
        #[SensitiveParameter] Request $request,
        #[SensitiveParameter] ?Closure $isCancelled = null,
    ): Response {
        return $this->invoke($operation, $request, $isCancelled);
    }

    /**
     * @internal Capture the credential generation and destination synchronously, without network I/O.
     * @return array{Closure(): bool, ?TrustedBinding, string}
     */
    public function paginationSession(): array
    {
        $generation = $this->credentialGeneration;
        return [
            fn (): bool => $this->credentialGeneration === $generation,
            $this->binding,
            $this->transport->destination(),
        ];
    }

    /**
     * @internal Only an anchored CORE cursor read can add a pagination assertion.
     * @param Closure(): bool $isCancelled
     */
    public function requestPage(
        #[SensitiveParameter] string $operation,
        #[SensitiveParameter] Request $request,
        #[SensitiveParameter] Closure $isCancelled,
        #[SensitiveParameter] TrustedBinding $anchor,
    ): Response {
        $policy = OperationPolicy::OPERATIONS[$operation] ?? null;
        if (
            $policy === null || !isset(CoreOperations::OPERATIONS[$operation]['pagination'])
            || $policy['authentication'] !== 'api_key'
            || $policy['behavior'] !== 'read_only'
            || !$anchor->matchesDestination($this->transport->destination())
        ) {
            throw new ClientException('invalid_operation');
        }
        return $this->invoke($operation, $request, $isCancelled, $anchor);
    }

    /** @param ?Closure(): bool $isCancelled */
    private function invoke(
        #[SensitiveParameter] string $operation,
        #[SensitiveParameter] Request $request,
        #[SensitiveParameter] ?Closure $isCancelled,
        #[SensitiveParameter] ?TrustedBinding $anchor = null,
    ): Response {
        $started = hrtime(true);
        $deadline = $started + $this->options->timeoutMs * 1_000_000;
        $policy = OperationPolicy::OPERATIONS[$operation] ?? null;
        if ($policy === null || !self::matches($operation, $request)) {
            throw new ClientException('invalid_operation');
        }
        $usesKey = $policy['authentication'] === 'api_key';
        $key = $usesKey ? ($this->key ?? throw new ClientException('credential_required')) : null;
        $binding = $usesKey ? $this->binding : null;
        $expectedContext = $binding ?? $anchor;
        $mutation = $policy['behavior'] === 'mutation';
        $retryUntil = $mutation ? min($deadline, $started + self::MUTATION_REPLAY_NS) : $deadline;
        $headers = $request->headers();
        if (isset($headers['x-api-key']) || isset($headers['x-vat-expected-context'])) {
            throw new ClientException('managed_header');
        }
        if ($key !== null) {
            $headers['x-api-key'] = $key;
        }
        if ($expectedContext !== null && $policy['contextAssertion']) {
            $headers['x-vat-expected-context'] = $expectedContext->assertion();
        }
        $frozen = new Request($request->method, $request->target(), $headers, $request->body());
        $epoch = $this->revocation;
        $cancel = fn (): bool => self::cancelled($isCancelled) || ($usesKey && $epoch !== $this->revocation);
        $circuit = $usesKey ? $this->authenticated : $this->anonymous;
        $this->ensureLive($deadline, $cancel);
        if ($binding !== null && $mutation && $this->bindingInvalid) {
            throw new ClientException('context_invalidated');
        }
        ['ticket' => $ticket, 'probe' => $probe] = $circuit->admit();
        $health = 'neutral';
        $uncertain = false;
        try {
            if ($probe) {
                $this->emit('circuit_half_open', $operation, 0);
            }
            if ($binding !== null && $operation !== self::CONTEXT) {
                $preflight = new Request('GET', '/v1/auth/context', [
                    'X-API-Key' => $key, 'Accept' => 'application/json',
                ]);
                $this->emit('preflight', $operation, 0);
                try {
                    $observed = $this->dispatch($preflight, $cancel, $deadline);
                } catch (TransportException $error) {
                    $health = self::transportHealth($error);
                    if (in_array($error->failure->value, ['cancelled', 'deadline_exceeded'], true)) {
                        throw new ClientException($error->failure->value);
                    }
                    throw new ClientException('context_unverified');
                }
                $health = self::httpHealth($observed);
                $scopes = self::verifyContext($observed, $binding, $preflight);
                if (array_intersect($scopes, $policy['scopes']) === []) {
                    throw new ClientException('context_scope');
                }
                if (!in_array($binding->environment->policyName(), $policy['environments'] ?? [], true)) {
                    throw new ClientException('context_environment');
                }
            }
            $attempts = $probe ? 1 : $this->options->maxAttempts;
            $replay = $attempts > 1 && ReplayPolicy::allows(
                $operation,
                $policy['retryClass'],
                $policy['behavior'] === 'read_only',
                $frozen,
            );
            for ($attempt = 1;; ++$attempt) {
                $retryable = false;
                $attemptDeadline = $attempt === 1 ? $deadline : $retryUntil;
                try {
                    $this->ensureLive($attemptDeadline, $cancel);
                    $this->emit('attempt', $operation, $attempt);
                    if (!$circuit->current($ticket)) {
                        throw new ClientException('circuit_open');
                    }
                    if ($binding !== null && $mutation && $this->bindingInvalid) {
                        throw new ClientException('context_invalidated');
                    }
                    $this->ensureLive($attemptDeadline, $cancel);
                    $response = $this->dispatch($frozen, $cancel, $attemptDeadline);
                    $health = self::httpHealth($response);
                    $successful = $response->status >= 200 && $response->status < 300;
                    $reported = $response->header('x-vat-environment');
                    $possibleWrite = $response->status === 408 || $response->status >= 500 || $successful;
                    if (
                        $expectedContext !== null && $reported !== []
                        && $reported !== [$expectedContext->environment->value]
                    ) {
                        if ($mutation && $possibleWrite) {
                            $this->bindingInvalid = true;
                            $uncertain = true;
                        }
                        if ($possibleWrite) {
                            throw HttpFailure::fromResponse($response, $frozen, 'context_mismatch');
                        }
                    }
                    if ($successful) {
                        if ($binding !== null && $operation === self::CONTEXT) {
                            self::verifyContext($response, $binding, $frozen);
                        }

                        return $response;
                    }
                    $failure = HttpFailure::fromResponse($response, $frozen);
                    $uncertain = $uncertain || ($mutation && $possibleWrite);
                    $retryable = in_array($response->status, [408, 429, 502, 503, 504], true)
                        && !in_array($failure->serverCode(), ['auth_context_mismatch', 'auth_context_unavailable',
                            'insufficient_scope', 'operational_key_required'], true);
                } catch (TransportException $error) {
                    $health = self::transportHealth($error);
                    $failure = new ClientException($error->failure->value);
                    $uncertain = $uncertain || ($mutation && $error->possiblyDispatched);
                    $retryable = $error->adapterEntered
                        && in_array($failure->kind, ['connection_failed', 'network_failed', 'deadline_exceeded'], true);
                } catch (ClientException $error) {
                    $failure = $error;
                }
                if (!$replay || !$retryable || $attempt >= $attempts || !$circuit->current($ticket)) {
                    throw self::terminal($failure, $uncertain);
                }
                try {
                    $this->waitForRetry($failure, $attempt, $retryUntil, $cancel, $operation);
                } catch (ClientException $error) {
                    throw self::terminal($error, $uncertain);
                }
            }
        } finally {
            $transition = $circuit->finish($ticket, $health);
            if ($transition !== null) {
                $this->emit($transition, $operation, 0);
            }
        }
    }

    private static function matches(string $operation, #[SensitiveParameter] Request $request): bool
    {
        [$method, $template] = explode(' ', $operation, 2);
        $expected = explode('/', $template);
        $path = rawurldecode(explode('?', $request->target(), 2)[0]);
        $concrete = $request->method . ' ' . strtolower($path);
        if ($concrete !== $operation && isset(OperationPolicy::OPERATIONS[$concrete])) {
            return false;
        }
        $actual = explode('/', $path);
        if ($method !== $request->method || count($expected) !== count($actual)) {
            return false;
        }
        foreach ($expected as $index => $segment) {
            if (str_starts_with($segment, '{') ? $actual[$index] === '' : $actual[$index] !== $segment) {
                return false;
            }
        }

        return true;
    }

    /** @param Closure(): bool $cancel */
    private function dispatch(
        #[SensitiveParameter] Request $request,
        #[SensitiveParameter] Closure $cancel,
        int $deadline,
    ): Response {
        return WorkerResolverBudget::dispatch(fn () => $this->transport->send($request, $cancel, $deadline));
    }

    /** @return list<string> */
    private static function verifyContext(
        #[SensitiveParameter] Response $response,
        #[SensitiveParameter] TrustedBinding $binding,
        #[SensitiveParameter] Request $request,
    ): array {
        $media = strtolower(trim(explode(';', $response->contentType() ?? '', 2)[0]));
        if ($response->status !== 200 || $media !== 'application/json') {
            throw HttpFailure::fromResponse($response, $request, 'context_unverified');
        }
        $cache = array_map('trim', explode(',', strtolower(implode(',', $response->header('cache-control')))));
        $headers = $response->header('x-vat-environment');
        try {
            $data = (new WireCodec())->decode($response->body(), 'AuthContext');
        } catch (WireException) {
            throw HttpFailure::fromResponse($response, $request, 'context_unverified');
        }
        if (!$data instanceof \stdClass || !in_array('no-store', $cache, true) || count($headers) !== 1) {
            throw HttpFailure::fromResponse($response, $request, 'context_unverified');
        }
        if (
            $data->context_id !== $binding->assertion() || $data->environment !== $binding->environment->value
            || $headers !== [$data->environment]
        ) {
            throw HttpFailure::fromResponse($response, $request, 'context_mismatch');
        }
        /** @var list<string> $scopes */
        $scopes = $data->scopes;
        if (in_array('', $scopes, true)) {
            throw HttpFailure::fromResponse($response, $request, 'context_unverified');
        }

        return array_values(array_filter($scopes, static fn (string $scope): bool => Scope::tryFrom($scope) !== null));
    }

    private static function terminal(ClientException $failure, bool $uncertain): ClientException
    {
        return $uncertain ? new ClientException(
            'unknown_outcome',
            $failure->status,
            $failure->serverCode(),
            $failure->requestId(),
            $failure->retryAfterSeconds(),
            $failure->kind,
            serverDetail: $failure->serverDetail(),
        ) : $failure;
    }

    /** @return 'healthy'|'failure'|'neutral' */
    private static function httpHealth(#[SensitiveParameter] Response $response): string
    {
        return match (true) {
            $response->status === 429 => 'neutral',
            $response->status >= 500 || $response->status === 408 => 'failure',
            default => 'healthy',
        };
    }

    /** @return 'failure'|'neutral' */
    private static function transportHealth(TransportException $error): string
    {
        return $error->adapterEntered
            && in_array($error->failure->value, ['connection_failed', 'network_failed', 'deadline_exceeded'], true)
            ? 'failure' : 'neutral';
    }

    /** @param Closure(): bool $cancel */
    private function waitForRetry(
        ClientException $failure,
        int $attempt,
        int $deadline,
        #[SensitiveParameter] Closure $cancel,
        string $operation,
    ): void {
        $cap = min($this->options->maxDelayMs, $this->options->baseDelayMs * (1 << ($attempt - 1)));
        $seconds = $failure->retryAfterSeconds() ?? 0;
        if ($seconds > 120) {
            throw $failure;
        }
        try {
            $jitter = random_int(0, $cap);
        } catch (\Random\RandomException) {
            throw $failure;
        }
        $delay = max($jitter, $seconds * 1000);
        $until = hrtime(true) + $delay * 1_000_000;
        if ($until >= $deadline) {
            throw $failure;
        }
        $this->emit('retry', $operation, $attempt + 1);
        do {
            $this->ensureLive($deadline, $cancel);
            $remaining = $until - hrtime(true);
            if ($remaining > 0) {
                usleep(min(20_000, (int) ceil($remaining / 1000)));
            }
        } while ($remaining > 0);
    }

    /** @param ?Closure(): bool $cancel */
    private static function cancelled(#[SensitiveParameter] ?Closure $cancel): bool
    {
        try {
            return $cancel !== null && $cancel() !== false;
        } catch (Throwable) {
            return true;
        }
    }

    /** @param Closure(): bool $cancel */
    private function ensureLive(int $deadline, #[SensitiveParameter] Closure $cancel): void
    {
        if ($cancel()) {
            throw new ClientException('cancelled');
        }
        if (hrtime(true) >= $deadline) {
            throw new ClientException('deadline_exceeded');
        }
    }

    private function emit(string $phase, string $operation, int $attempt): void
    {
        try {
            ($this->diagnostic)?->__invoke(['phase' => $phase, 'operation' => $operation, 'attempt' => $attempt]);
        } catch (Throwable) {
            // Diagnostics do not control SDK dispatch or outcomes.
        }
    }

    /** @return array{} */
    public function __debugInfo(): array
    {
        return [];
    }

    /** @return never */
    public function __serialize(): array
    {
        throw new LogicException('Clients cannot be serialized.');
    }

    /** @param array<mixed> $data */
    public function __unserialize(#[SensitiveParameter] array $data): void
    {
        throw new LogicException('Clients cannot be unserialized.');
    }

    private function __clone()
    {
    }
}
