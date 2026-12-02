<?php

declare(strict_types=1);

namespace VatEngine\Durable;

use Closure;
use SensitiveParameter;
use stdClass;
use VatEngine\Sdk\Client\ClientException;
use VatEngine\Sdk\Client\HttpFailure;
use VatEngine\Sdk\Client\WorkerResolverBudget;
use VatEngine\Sdk\Transport\CurlAdapter;
use VatEngine\Sdk\Transport\Failure;
use VatEngine\Sdk\Transport\Options;
use VatEngine\Sdk\Transport\Request;
use VatEngine\Sdk\Transport\Response;
use VatEngine\Sdk\Transport\Transport;
use VatEngine\Sdk\Transport\TransportException;
use VatEngine\Sdk\Wire\WireCodec;

/** @internal One credential, one trusted scope probe and at most one protected POST. */
final class Delivery
{
    private readonly Transport $transport;
    private readonly Request $preflight;
    private readonly Request $request;
    private bool $checked = false;
    private bool $spent = false;

    public function __construct(
        #[SensitiveParameter] private readonly Claim $claim,
        #[SensitiveParameter] string $key,
        #[SensitiveParameter] ?CurlAdapter $adapter,
        private readonly Execution $execution,
    ) {
        $binding = $claim->frozen->binding->identity();
        $this->transport = new Transport($binding['baseUrl'], $adapter, new Options(maxResponseBytes: 65_536));
        WorkerResolverBudget::assertSupported($this->transport);
        $this->preflight = new Request('GET', '/v1/auth/context', [
            'accept' => 'application/json',
            'x-api-key' => $key,
        ]);
        $this->request = new Request(
            'POST',
            '/v1/supplies',
            $claim->frozen->headers + ['x-api-key' => $key],
            $claim->frozen->body,
        );
    }

    /** @param Closure():bool $cancel */
    public function verify(int $deadline, #[SensitiveParameter] Closure $cancel): ?Outcome
    {
        try {
            $response = $this->once($this->preflight, $deadline, $cancel);
        } catch (ClientException $error) {
            if ($error->kind === 'resolver_budget_exhausted') {
                return $this->retry('resolver_budget_exhausted', false);
            }
            throw $error;
        } catch (TransportException $error) {
            return self::interrupted($error)
                ? $this->retry('preflight_unavailable', false)
                : new Outcome('binding_rejected');
        }
        if ($this->contradictory($response) || self::contextRejected($response, $this->preflight)) {
            return new Outcome('binding_rejected');
        }
        if ($response->status === 429 || $response->status === 503) {
            return $this->retry('preflight_unavailable', false, $response, $this->preflight);
        }
        if ($response->status !== 200 || !self::jsonMedia($response)) {
            return new Outcome('binding_rejected');
        }
        try {
            $body = (new WireCodec(65_536))->decode($response->body(), 'AuthContext');
        } catch (\Exception) {
            return new Outcome('binding_rejected');
        }
        $cache = array_map('trim', explode(',', strtolower(implode(',', $response->header('cache-control')))));
        $identity = $this->claim->frozen->binding->identity();
        if (
            !$body instanceof stdClass || $body->context_id !== $identity['contextId']
            || $body->environment !== $identity['environment']
            || $response->header('x-vat-environment') !== [$identity['environment']]
            || !in_array('no-store', $cache, true) || !in_array('full', $body->scopes, true)
            || in_array('', $body->scopes, true)
        ) {
            return new Outcome('binding_rejected');
        }
        $this->checked = true;
        return null;
    }

    /** @param Closure():bool $cancel */
    public function send(int $deadline, #[SensitiveParameter] Closure $cancel): Outcome
    {
        if (!$this->checked || $this->spent) {
            return new Outcome('permit_unusable');
        }
        if ($cancel() || hrtime(true) >= $deadline) {
            return $this->retry('invocation_interrupted', false);
        }
        // Consume once with no blocking work between the last check and the protected handoff.
        $this->spent = true;
        try {
            $response = $this->once($this->request, $deadline, $cancel);
        } catch (ClientException $error) {
            if ($error->kind === 'resolver_budget_exhausted') {
                return $this->retry('resolver_budget_exhausted', false);
            }
            return new Outcome('dispatch_unverifiable', true);
        } catch (TransportException $error) {
            if (self::interrupted($error)) {
                return $this->retry('dispatch_interrupted', $error->possiblyDispatched);
            }
            return new Outcome('dispatch_unverifiable', $error->possiblyDispatched);
        } catch (\Throwable) {
            return new Outcome('dispatch_unverifiable', true);
        }
        if ($this->contradictory($response)) {
            return new Outcome('binding_rejected', true);
        }
        if (self::contextRejected($response, $this->request)) {
            return new Outcome('binding_rejected', $response->status !== 403);
        }
        if ($response->status === 429) {
            return $this->retry('rate_limited', false, $response, $this->request);
        }
        if ($response->status === 503) {
            return $this->retry('dispatch_interrupted', true, $response, $this->request);
        }
        if (in_array($response->status, [400, 401, 403, 404, 409, 413, 422], true)) {
            return new Outcome('remote_rejected');
        }
        if (!in_array($response->status, [200, 201], true)) {
            return new Outcome('dispatch_unverifiable', true);
        }
        try {
            if (!self::jsonMedia($response)) {
                throw new DurableException('receipt_unverifiable');
            }
            $data = (new WireCodec(65_536))->decode($response->body(), 'CommittedSupplyReceipt');
            if (!$data instanceof stdClass || $data->source_id === '') {
                throw new DurableException('receipt_unverifiable');
            }
            $receipt = (object) [
                'id' => $data->id,
                'httpStatus' => $response->status,
                'result' => $data->result,
                'sourceProfileId' => $data->source_profile_id,
                'sourceId' => $data->source_id,
                'revision' => $data->event_version,
                'eventType' => $data->event_type,
                'supplyDate' => $data->supply_date,
                'provenance' => $data->provenance,
            ];
            ReceiptProof::validate($this->claim->frozen->intent, $receipt);
            return new Outcome('delivered', receipt: $receipt);
        } catch (\Exception) {
            return $this->retry('receipt_unverifiable', true, $response, $this->request);
        }
    }

    /** @param Closure():bool $cancel */
    private function once(#[SensitiveParameter] Request $request, int $deadline, Closure $cancel): Response
    {
        return WorkerResolverBudget::dispatch(fn() => $this->transport->send($request, $cancel, $deadline));
    }

    private function contradictory(#[SensitiveParameter] Response $response): bool
    {
        $environment = $response->header('x-vat-environment');
        return $environment !== [] && $environment !== [$this->claim->frozen->binding->identity()['environment']];
    }

    private static function jsonMedia(#[SensitiveParameter] Response $response): bool
    {
        return count($response->header('content-type')) === 1
            && strtolower(trim(explode(';', $response->contentType() ?? '', 2)[0])) === 'application/json';
    }

    private static function contextRejected(
        #[SensitiveParameter] Response $response,
        #[SensitiveParameter] Request $request,
    ): bool {
        return HttpFailure::fromResponse($response, $request)->serverCode() === 'auth_context_mismatch';
    }

    private static function interrupted(TransportException $error): bool
    {
        return in_array($error->failure, [
            Failure::Connection, Failure::Deadline, Failure::Cancelled, Failure::Network, Failure::Incomplete,
        ], true);
    }

    private function retry(
        string $reason,
        bool $uncertain,
        #[SensitiveParameter] ?Response $response = null,
        #[SensitiveParameter] ?Request $request = null,
    ): Outcome {
        $after = $response !== null && $request !== null
            ? (HttpFailure::fromResponse($response, $request)->retryAfterSeconds() ?? 0)
            : 0;
        return new Outcome($reason, $uncertain, $this->execution->delay($this->claim->retryOrdinal, $after));
    }

    /** @return array{} */
    public function __debugInfo(): array
    {
        return [];
    }
}
