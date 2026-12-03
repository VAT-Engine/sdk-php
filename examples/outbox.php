<?php

declare(strict_types=1);

namespace VatEngine\Examples;

use PDO;
use SensitiveParameter;
use VatEngine\Durable\Binding;
use VatEngine\Durable\Enqueued;
use VatEngine\Durable\SupplyIntent;
use VatEngine\DurablePostgres\PostgresStorage;

/**
 * Call within the application-owned transaction that also persists the merchant event.
 * The application must retain qualifying transaction settings through COMMIT.
 */
function enqueueWithinMerchantTransaction(
    PostgresStorage $queue,
    #[SensitiveParameter] PDO $transaction,
    #[SensitiveParameter] Binding $binding,
    #[SensitiveParameter] SupplyIntent $intent,
): Enqueued {
    return $queue->enqueueWithin($transaction, $binding, $intent);
}

/** Relay from a committed merchant outbox. Mark the outbox entry delivered after confirmed enqueue. */
function relayCommittedIntent(
    PostgresStorage $queue,
    #[SensitiveParameter] Binding $binding,
    #[SensitiveParameter] SupplyIntent $intent,
): Enqueued {
    return $queue->enqueue($binding, $intent);
}
