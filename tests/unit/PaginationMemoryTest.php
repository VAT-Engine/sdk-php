<?php

declare(strict_types=1);

namespace VatEngine\Sdk\Tests;

use Closure;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use VatEngine\Sdk\Client\ClientException;
use VatEngine\Sdk\Transport\Adapter;
use VatEngine\Sdk\Transport\BaseUrl;
use VatEngine\Sdk\Transport\Invocation;
use VatEngine\Sdk\Transport\Request;
use VatEngine\Sdk\Transport\Response;
use VatEngine\Sdk\Transport\Transport;
use VatEngine\Sdk\VatClient;
use WeakReference;

final class PaginationMemoryTest extends TestCase
{
    /** @return iterable<string, array{int, bool}> */
    public static function traversalEnds(): iterable
    {
        yield 'normal termination' => [4096, false];
        yield 'cancel before another page' => [2048, true];
    }

    #[DataProvider('traversalEnds')]
    #[RunInSeparateProcess]
    public function testLongTraversalReleasesCompletedPagesAndBodies(int $count, bool $cancel): void
    {
        $adapter = new class ($count + (int) $cancel, self::cursor(...)) implements Adapter {
            public int $calls = 0;
            /** @var WeakReference<Response>|null */
            public ?WeakReference $lastResponse = null;

            /** @param Closure(int): string $cursor */
            public function __construct(private readonly int $terminalPage, private readonly Closure $cursor)
            {
            }

            public function isQualified(): bool
            {
                return true;
            }

            public function send(Request $request, BaseUrl $baseUrl, Invocation $invocation): Response
            {
                $number = $this->calls++;
                $context = 'ctx_' . str_repeat('a', 64);
                $headers = ['content-type' => ['application/json'], 'x-vat-environment' => ['production']];
                if ($number === 0 && $request->target() === '/v1/auth/context') {
                    return new Response(200, $headers + ['cache-control' => ['no-store']], json_encode([
                        'context_id' => $context, 'environment' => 'production', 'scopes' => ['read-only'],
                    ], JSON_THROW_ON_ERROR));
                }

                $target = '/v1/transactions' . ($number > 1 ? '?cursor=' . ($this->cursor)($number - 1) : '');
                if (
                    $number < 1 || $number > $this->terminalPage || $request->target() !== $target
                    || ($request->headers()['x-vat-expected-context'] ?? null) !== $context
                ) {
                    throw new RuntimeException('Unexpected dispatch during pagination qualification.');
                }

                // Both strings are unique per page so retaining either the DTO data or only raw
                // entity bytes would grow memory. The unknown field is dropped by the wire codec.
                $body = json_encode([
                    'transactions' => [[
                        'id' => '00000000-0000-4000-8000-000000000001',
                        'request_id' => $number . '-' . str_repeat('a', 4096),
                        'country' => 'DE', 'currency' => 'EUR', 'tax_class_id' => 'test',
                        'gross_amount_minor' => 100, 'net_amount_minor' => 84, 'vat_amount_minor' => 16,
                        'vat_rate_bps' => 1900, 'transaction_date' => '2026-01-02',
                        'rate_evidence_status' => 'legacy_unverifiable',
                    ]],
                    'next_cursor' => $number === $this->terminalPage ? null : ($this->cursor)($number),
                    'synthetic_padding' => $number . '-' . str_repeat('b', 4096),
                ], JSON_THROW_ON_ERROR);
                $response = new Response(200, $headers, $body);
                // One weak observation and counters, with no request or response queue.
                $this->lastResponse = WeakReference::create($response);
                return $response;
            }
        };
        $fingerprints = $cancel ? $count : $count - 1;
        $historyBytes = self::fingerprintHistoryBytes($fingerprints);
        $cancelled = false;
        $isCancelled = static function () use (&$cancelled): bool {
            return $cancelled;
        };
        $client = new VatClient('synthetic-page-key', new Transport(adapter: $adapter));
        $pages = $client->transactions()->pages(isCancelled: $isCancelled);
        self::assertSame(0, $adapter->calls);
        $pages->rewind();

        $baseline = memory_get_usage();
        $largestSample = $baseline;
        $releasedPage = null;
        $releasedData = null;
        for ($number = 1; $number <= $count; ++$number) {
            self::assertTrue($pages->valid());
            $page = $pages->current();
            $records = $page->data->getTransactions();
            self::assertSame($number . '-', substr($records[0]->getRequestId(), 0, strlen((string) $number) + 1));
            self::assertNotNull($adapter->lastResponse);
            self::assertNull($adapter->lastResponse->get(), 'Transport response outlived its dispatch.');
            $releasedPage = WeakReference::create($page);
            $releasedData = WeakReference::create($page->data);
            $releasedItem = WeakReference::create($records[0]);
            unset($page, $records);
            if ($cancel && $number === $count) {
                $cancelled = true;
                try {
                    $pages->next();
                    self::fail('Cancellation advanced the generator.');
                } catch (ClientException $error) {
                    self::assertSame('cancelled', $error->kind);
                }
            } else {
                $pages->next();
            }
            // PHP can retain the final yielded value until the closed Generator is released.
            if ($number < $count) {
                self::assertNull($releasedPage->get(), 'Completed ApiResponse is still live.');
                self::assertNull($releasedData->get(), 'Completed page DTO is still live.');
            }
            self::assertNull($releasedItem->get(), 'Completed item DTO is still live.');
            $largestSample = max($largestSample, memory_get_usage());
        }

        // Permit 1 MiB beyond the full measured hash table for PHP bookkeeping and one active page.
        // Retaining the distinct roughly 8 KiB bodies or 4 KiB DTO payloads would add many MiB.
        $growth = $largestSample - $baseline;
        self::assertLessThanOrEqual(
            $historyBytes + 1_048_576,
            $growth,
            "Live heap grew by $growth bytes with $historyBytes bytes budgeted for cursor history.",
        );
        self::assertFalse($pages->valid());
        $pages->next();
        unset($pages);
        self::assertNotNull($releasedPage);
        self::assertNotNull($releasedData);
        self::assertNull($releasedPage->get(), 'Final ApiResponse survived release of the closed generator.');
        self::assertNull($releasedData->get(), 'Final page DTO survived release of the closed generator.');
        self::assertSame($count + 1, $adapter->calls, 'Expected one context read and exactly one dispatch per page.');
    }

    private static function cursor(int $number): string
    {
        return str_repeat('c', 470) . $number;
    }

    private static function fingerprintHistoryBytes(int $entries): int
    {
        // Model the retained SHA-256 keys separately under this runtime's allocator.
        $before = memory_get_usage();
        $history = [];
        for ($number = 1; $number <= $entries; ++$number) {
            $history[hash('sha256', self::cursor($number))] = true;
        }
        return memory_get_usage() - $before;
    }
}
