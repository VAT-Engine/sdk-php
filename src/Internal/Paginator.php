<?php

declare(strict_types=1);

namespace VatEngine\Sdk\Internal;

use Closure;
use Generator;
use SensitiveParameter;
use Throwable;
use VatEngine\Sdk\ApiResponse;
use VatEngine\Sdk\Client\ClientException;
use VatEngine\Sdk\Client\TrustedBinding;
use VatEngine\Sdk\Dto\CommittedSupplyPage;
use VatEngine\Sdk\Dto\CommittedSupplyRecord;
use VatEngine\Sdk\Dto\CustomerVATEventsResponse;
use VatEngine\Sdk\Dto\CustomerVATResult;
use VatEngine\Sdk\Dto\TransactionItem;
use VatEngine\Sdk\Dto\TransactionListResponse;

/**
 * @internal Separate page invocations with one immutable iterator context.
 * @phpstan-type PageData CommittedSupplyPage|CustomerVATEventsResponse|TransactionListResponse
 */
final readonly class Paginator
{
    /**
     * @param array<string, mixed> $filters
     * @param list<string> $end
     * @param Closure(): bool $current
     * @param ?Closure(): bool $isCancelled
     * @param Closure(Closure(): bool): TrustedBinding $anchor
     * @param Closure(array<string, mixed>, TrustedBinding, Closure(): bool): ApiResponse<PageData> $fetch
     * @param Closure(mixed): string $fingerprint
     */
    public function __construct(
        #[SensitiveParameter] private array $filters,
        private array $end,
        private int $maxPages,
        #[SensitiveParameter] private Closure $current,
        #[SensitiveParameter] private ?Closure $isCancelled,
        #[SensitiveParameter] private Closure $anchor,
        #[SensitiveParameter] private Closure $fetch,
        #[SensitiveParameter] private Closure $fingerprint,
    ) {
    }

    /** @return Generator<int, ApiResponse<CommittedSupplyPage|CustomerVATEventsResponse|TransactionListResponse>> */
    public function pages(): Generator
    {
        $this->check();
        $filters = $this->filters;
        $seen = [];
        if (array_key_exists('cursor', $filters)) {
            $seen[($this->fingerprint)($filters['cursor'])] = true;
        }

        try {
            $anchor = ($this->anchor)($this->cancelled(...));
        } catch (ClientException $error) {
            $this->check();
            throw $error;
        }
        for ($number = 1;; ++$number) {
            $this->check();
            try {
                $page = ($this->fetch)($filters, $anchor, $this->cancelled(...));
            } catch (ClientException $error) {
                $this->check();
                throw $error;
            }
            $this->check();
            $present = $page->data->has('next_cursor');
            $next = $page->data->getNextCursor();
            $finished = $next === null && in_array($present ? 'null' : 'omitted', $this->end, true);
            if (!$finished) {
                $identity = ($this->fingerprint)($next);
                if (isset($seen[$identity])) {
                    throw new ClientException('invalid_cursor');
                }
                $seen[$identity] = true;
                $filters['cursor'] = $next;
            }
            yield $page;
            unset($page);
            if ($finished) {
                return;
            }
            $this->check();
            if ($number === $this->maxPages) {
                throw new ClientException('pagination_limit');
            }
        }
    }

    /** @return Generator<int, CommittedSupplyRecord|CustomerVATResult|TransactionItem> */
    public function items(): Generator
    {
        foreach ($this->pages() as $page) {
            $records = match (true) {
                $page->data instanceof CommittedSupplyPage => $page->data->getItems(),
                $page->data instanceof CustomerVATEventsResponse => $page->data->getEvents(),
                default => $page->data->getTransactions(),
            };
            foreach ($records as $record) {
                $this->check();
                yield $record;
            }
            unset($records, $page);
        }
    }

    private function check(): void
    {
        $cancelled = $this->cancelled();
        if (!(($this->current)())) {
            throw new ClientException('pagination_context_changed');
        }
        if ($cancelled) {
            throw new ClientException('cancelled');
        }
    }

    private function cancelled(): bool
    {
        if (!(($this->current)())) {
            return true;
        }
        try {
            $cancelled = $this->isCancelled !== null && ($this->isCancelled)() !== false;
        } catch (Throwable) {
            return true;
        }
        // A caller callback can rotate the key even when it returns false.
        return $cancelled || !(($this->current)());
    }
}
