<?php

declare(strict_types=1);

namespace VatEngine\Examples;

use SensitiveParameter;
use VatEngine\Sdk\Client\Environment;
use VatEngine\Sdk\Client\TrustedBinding;
use VatEngine\Sdk\Dto\CommittedSupplyReceipt;
use VatEngine\Sdk\Dto\UnionOSSLockedReturnExportResponse;
use VatEngine\Sdk\Dto\VatCalculateResponse;
use VatEngine\Sdk\PreparedDownload;
use VatEngine\Sdk\Transport\Transport;
use VatEngine\Sdk\VatClient;

function authenticatedClient(
    #[SensitiveParameter] string $key,
    string $trustedUrl,
    #[SensitiveParameter] string $trustedContextId,
    Environment $environment,
): VatClient {
    return new VatClient(
        apiKey: $key,
        transport: new Transport(baseUrl: $trustedUrl),
        binding: new TrustedBinding($trustedUrl, $trustedContextId, $environment),
    );
}

/** @return \Generator<int, \VatEngine\Sdk\Dto\TransactionItem> */
function recentTransactions(VatClient $client): \Generator
{
    yield from $client->transactions()->iterate(['limit' => 100], maxPages: 20);
}

function lockedExport(VatClient $client, UnionOSSLockedReturnExportResponse $record): PreparedDownload
{
    return $client->reports()->downloadLockedUnionOssExport($record->getId())
        ->prepareDownload($record->getSha256Hex(), $record->getByteSize());
}

/** @param array<string, mixed>|\stdClass $body An application-owned, validated calculation input. */
function persistAuthorizedCalculation(
    VatClient $client,
    #[SensitiveParameter] array|\stdClass $body,
    #[SensitiveParameter] string $stableIdempotencyKey,
): VatCalculateResponse {
    return $client->vat()->calculateAndPersist($body, ['Idempotency-Key' => $stableIdempotencyKey])->data;
}

/** @param array<string, mixed>|\stdClass $body The original transaction-time supply facts. */
function commitAuthorizedSupply(VatClient $client, #[SensitiveParameter] array|\stdClass $body): CommittedSupplyReceipt
{
    return $client->supplies()->commit($body)->data;
}
