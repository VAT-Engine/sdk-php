<?php

declare(strict_types=1);

namespace VatEngine\Sdk\Tests;

use Closure;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use VatEngine\Sdk\Client\ClientException;
use VatEngine\Sdk\Client\Environment;
use VatEngine\Sdk\Client\TrustedBinding;
use VatEngine\Sdk\Dto\TransactionItem;
use VatEngine\Sdk\Transport\Response;
use VatEngine\Sdk\Transport\Transport;
use VatEngine\Sdk\VatClient;

final class PaginationTest extends TestCase
{
    private const CONTEXT = 'ctx_aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
    private const UUID_CURSOR = 'aa000000-0000-4000-8000-000000000001';

    public static function setUpBeforeClass(): void
    {
        require_once __DIR__ . '/ClientTestAdapter.php';
    }

    public function testLazyPagesFreezeFiltersAndAnchorEveryOrdinaryRead(): void
    {
        $adapter = new ClientTestAdapter([
            self::context(),
            self::page('{"transactions":[],"next_cursor":"opaque+/= a"}'),
            self::page('{"transactions":[],"next_cursor":null}'),
        ]);
        $client = self::client($adapter);
        $country = 'DE';
        $query = ['country' => &$country, 'limit' => 10];
        $iterator = $client->transactions()->pages($query);
        $country = 'FR';
        $query['limit'] = 1;
        self::assertCount(0, $adapter->requests);
        $iterator->rewind();
        self::assertSame('opaque+/= a', $iterator->current()->data->getNextCursor());
        self::assertCount(2, $adapter->requests);
        self::assertSame('/v1/auth/context', $adapter->requests[0]->target());
        self::assertArrayNotHasKey('x-vat-expected-context', $adapter->requests[0]->headers());
        self::assertSame('/v1/transactions?country=DE&limit=10', $adapter->requests[1]->target());
        $iterator->next();
        self::assertNull($iterator->current()->data->getNextCursor());
        $iterator->next();
        self::assertFalse($iterator->valid());
        self::assertSame(
            '/v1/transactions?country=DE&cursor=opaque%2B%2F%3D%20a&limit=10',
            $adapter->requests[2]->target(),
        );
        foreach (array_slice($adapter->requests, 1) as $page) {
            self::assertSame(self::CONTEXT, $page->headers()['x-vat-expected-context']);
            self::assertSame('synthetic-page-key', $page->headers()['x-api-key']);
        }
    }

    /** @return iterable<string, array{string, string, string, ?string}> */
    public static function terminations(): iterable
    {
        yield 'transaction null' => ['transactions', 'pages', '{"transactions":[],"next_cursor":null}', null];
        yield 'transaction omitted' => ['transactions', 'pages', '{"transactions":[]}', null];
        yield 'supply null' => ['supplies', 'pages', '{"items":[],"next_cursor":null}', null];
        yield 'supply omitted' => ['supplies', 'pages', '{"items":[]}', 'malformed_response'];
        yield 'event omitted' => [
            'customerVat', 'eventPages', '{"events":[],"informational_only":true,"filing_ready":false}', null,
        ];
        yield 'event null' => [
            'customerVat',
            'eventPages',
            '{"events":[],"informational_only":true,"filing_ready":false,"next_cursor":null}',
            'malformed_response',
        ];
    }

    #[DataProvider('terminations')]
    public function testOperationSpecificTermination(string $module, string $method, string $body, ?string $error): void
    {
        $adapter = new ClientTestAdapter([self::context(), self::page($body)]);
        $iterator = self::client($adapter)->{$module}()->{$method}();
        self::assertCount(0, $adapter->requests);
        if ($error === null) {
            self::assertCount(1, iterator_to_array($iterator));
        } else {
            self::error($error, static fn () => iterator_to_array($iterator));
        }
        self::assertCount(2, $adapter->requests);
    }

    public function testUuidCursorCycleAndInitialValueValidation(): void
    {
        $cursor = self::UUID_CURSOR;
        $adapter = new ClientTestAdapter([
            self::context(),
            self::page('{"items":[],"next_cursor":"' . strtoupper($cursor) . '"}'),
        ]);
        $client = self::client($adapter);
        $bad = $client->supplies()->pages(['cursor' => 'bad-uuid']);
        self::error('invalid_cursor', $bad->rewind(...));
        self::assertCount(0, $adapter->requests);

        $loop = $client->supplies()->pages(['cursor' => $cursor]);
        self::error('invalid_cursor', $loop->rewind(...));
        self::assertSame('/v1/supplies?cursor=' . $cursor, $adapter->requests[1]->target());
        self::assertCount(2, $adapter->requests);
    }

    public function testOpaqueCyclePageCapAndTooLongContinuation(): void
    {
        $adapter = new ClientTestAdapter([
            self::context(),
            self::page('{"transactions":[],"next_cursor":"first"}'),
            self::page('{"transactions":[],"next_cursor":"second"}'),
            self::page('{"transactions":[],"next_cursor":"first"}'),
        ]);
        $client = self::client($adapter);
        $pages = $client->transactions()->pages();
        $pages->rewind();
        $pages->next();
        self::error('invalid_cursor', $pages->next(...));
        self::assertCount(4, $adapter->requests);

        $adapter = new ClientTestAdapter([self::context(), self::page('{"transactions":[],"next_cursor":"next"}')]);
        $pages = self::client($adapter)->transactions()->pages(maxPages: 1);
        $pages->rewind();
        self::assertTrue($pages->valid());
        self::error('pagination_limit', $pages->next(...));
        self::assertCount(2, $adapter->requests);

        $long = '{"transactions":[],"next_cursor":"' . str_repeat('a', 513) . '"}';
        $adapter = new ClientTestAdapter([self::context(), self::page($long)]);
        $pages = self::client($adapter)->transactions()->pages();
        self::error('malformed_response', $pages->rewind(...));
        self::assertCount(2, $adapter->requests);
    }

    /** @return iterable<string, array{bool}> */
    public static function invalidCursorLocations(): iterable
    {
        yield 'starting cursor' => [true];
        yield 'response cursor' => [false];
    }

    #[DataProvider('invalidCursorLocations')]
    public function testInvalidCursorIsRedactedWithTraceArgumentsEnabled(bool $starting): void
    {
        $marker = 'cursor-fixture-redaction';
        $cursor = $marker . "\x01";
        $body = json_encode(['transactions' => [], 'next_cursor' => $cursor], JSON_THROW_ON_ERROR);
        $adapter = new ClientTestAdapter($starting ? [] : [self::context(), self::page($body)]);
        $events = [];
        $client = new VatClient(
            'synthetic-page-key',
            new Transport(adapter: $adapter),
            diagnostic: static function (array $event) use (&$events): void {
                $events[] = $event;
            },
        );
        $pages = $client->transactions()->pages($starting ? ['cursor' => $cursor] : []);
        $previous = ini_set('zend.exception_ignore_args', '0');
        self::assertNotFalse($previous);
        try {
            $failure = self::error('invalid_cursor', $pages->rewind(...));
            self::assertStringContainsString('SensitiveParameterValue', print_r($failure->getTrace(), true));
            self::assertStringNotContainsString($marker, print_r($failure->getTrace(), true));
            self::assertStringNotContainsString($marker, (string) $failure . print_r($failure, true));
            self::assertStringNotContainsString($marker, print_r($events, true));
            self::assertCount($starting ? 0 : 2, $events);
            self::assertCount($starting ? 0 : 2, $adapter->requests);
        } finally {
            ini_set('zend.exception_ignore_args', $previous);
        }
    }

    public function testMalformedPageLimitArgumentIsRedacted(): void
    {
        $adapter = new ClientTestAdapter([]);
        $client = self::client($adapter);
        $marker = 'pagination-limit-fixture-redaction';
        $previous = ini_set('zend.exception_ignore_args', '0');
        self::assertNotFalse($previous);
        try {
            // Exercise a dynamically typed caller passing the wrong input.
            // @phpstan-ignore argument.type
            $client->transactions()->pages(maxPages: $marker);
            self::fail('A non-integer page limit was accepted.');
        } catch (ClientException $failure) {
            self::assertSame('invalid_request', $failure->kind);
            self::assertStringContainsString('SensitiveParameterValue', print_r($failure->getTrace(), true));
            self::assertStringNotContainsString($marker, print_r($failure->getTrace(), true));
            self::assertCount(0, $adapter->requests);
        } finally {
            ini_set('zend.exception_ignore_args', $previous);
        }
    }

    public function testRotationBeforeFirstPageOrBetweenPagesClosesTheScan(): void
    {
        $adapter = new ClientTestAdapter([]);
        $client = self::client($adapter);
        $before = $client->customerVat()->eventPages();
        $client->rotateApiKey('replacement-key');
        $client->rotateApiKey('synthetic-page-key');
        self::error('pagination_context_changed', $before->rewind(...));
        self::assertCount(0, $adapter->requests);

        $adapter = new ClientTestAdapter([self::context(), self::page('{"transactions":[],"next_cursor":"next"}')]);
        $client = self::client($adapter);
        $pages = $client->transactions()->pages();
        $client->rotateApiKey('synthetic-page-key');
        $pages->rewind();
        $client->revokeApiKey();
        self::error('pagination_context_changed', $pages->next(...));
        self::assertCount(2, $adapter->requests);
    }

    public function testRotationInDispatchDiagnosticCannotUseReplacementCredential(): void
    {
        $adapter = new ClientTestAdapter([self::context()]);
        $client = null;
        $client = new VatClient(
            'synthetic-page-key',
            new Transport(adapter: $adapter),
            diagnostic: static function (array $event) use (&$client): void {
                if ($event['operation'] === 'GET /v1/transactions') {
                    $client?->rotateApiKey('replacement-key');
                }
            },
        );
        $pages = $client->transactions()->pages();
        self::error('pagination_context_changed', $pages->rewind(...));
        self::assertCount(1, $adapter->requests);
    }

    public function testCancellationStopsAlreadyBufferedTypedItems(): void
    {
        $item = [
            'id' => '00000000-0000-4000-8000-000000000001', 'request_id' => 'request-1', 'country' => 'DE',
            'currency' => 'EUR', 'tax_class_id' => 'test', 'gross_amount_minor' => 9007199254740993,
            'net_amount_minor' => 100, 'vat_amount_minor' => 19, 'vat_rate_bps' => 1900,
            'transaction_date' => '2026-01-02', 'rate_evidence_status' => 'legacy_unverifiable',
        ];
        $body = json_encode(['transactions' => [$item, $item], 'next_cursor' => 'next'], JSON_THROW_ON_ERROR);
        $adapter = new ClientTestAdapter([self::context(), self::page($body)]);
        $cancelled = false;
        $isCancelled = static function () use (&$cancelled): bool {
            return $cancelled;
        };
        $items = self::client($adapter)->transactions()->iterate(isCancelled: $isCancelled);
        $items->rewind();
        self::assertInstanceOf(TransactionItem::class, $items->current());
        self::assertSame(9007199254740993, $items->current()->getGrossAmountMinor());
        $cancelled = true;
        self::error('cancelled', $items->next(...));
        self::assertCount(2, $adapter->requests);
    }

    public function testAnchorFailsClosedAndStrictModeKeepsItsOwnPreflight(): void
    {
        $missingEvidence = new Response(200, ['content-type' => ['application/json']], self::context()->body());
        $adapter = new ClientTestAdapter([$missingEvidence]);
        $pages = self::client($adapter)->transactions()->pages();
        self::error('context_unverified', $pages->rewind(...));
        self::assertCount(1, $adapter->requests);

        $adapter = new ClientTestAdapter([self::context(), self::page('{"items":[],"next_cursor":null}')]);
        $binding = new TrustedBinding('https://api.vat-engine.app', self::CONTEXT, Environment::Operational);
        $client = new VatClient('synthetic-page-key', new Transport(adapter: $adapter), $binding);
        self::assertCount(1, iterator_to_array($client->supplies()->pages()));
        self::assertCount(2, $adapter->requests);
        self::assertSame(self::CONTEXT, $adapter->requests[1]->headers()['x-vat-expected-context']);
    }

    public function testContradictoryPageEnvironmentIsNeverYielded(): void
    {
        $adapter = new ClientTestAdapter([self::context(), self::page('{"transactions":[]}', 'sandbox')]);
        $pages = self::client($adapter)->transactions()->pages();
        $failure = self::error('context_mismatch', $pages->rewind(...));
        self::assertCount(2, $adapter->requests);
        self::assertStringNotContainsString(self::CONTEXT, (string) $failure . print_r($failure, true));
    }

    private static function client(ClientTestAdapter $adapter): VatClient
    {
        return new VatClient('synthetic-page-key', new Transport(adapter: $adapter));
    }

    private static function context(): Response
    {
        return new Response(200, [
            'content-type' => ['application/json'],
            'cache-control' => ['private, no-store'],
            'x-vat-environment' => ['production'],
        ], json_encode([
            'context_id' => self::CONTEXT, 'environment' => 'production', 'scopes' => ['read-only'],
        ], JSON_THROW_ON_ERROR));
    }

    private static function page(string $body, string $environment = 'production'): Response
    {
        return new Response(200, [
            'content-type' => ['application/json'],
            'x-vat-environment' => [$environment],
        ], $body);
    }

    /** @param Closure(): mixed $call */
    private static function error(string $kind, Closure $call): ClientException
    {
        try {
            $call();
        } catch (ClientException $error) {
            self::assertSame($kind, $error->kind);
            return $error;
        }
        self::fail('Expected a bounded pagination failure.');
    }
}
