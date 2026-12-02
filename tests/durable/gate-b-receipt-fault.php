<?php

declare(strict_types=1);

namespace VatEngine\DurableQualification;

use PDO;
use stdClass;
use VatEngine\Durable\Binding;
use VatEngine\Durable\Claim;
use VatEngine\Durable\Execution;
use VatEngine\Durable\FrozenSupply;
use VatEngine\Durable\SupplyIntent;
use VatEngine\Durable\Worker;
use VatEngine\DurablePostgres\PostgresStorage;
use VatEngine\Sdk\Client\Environment;
use VatEngine\Sdk\Transport\CurlAdapter;

/** Qualify receipt acknowledgement loss on the same packed applications and real HTTPS boundary. */
function qualifyReceiptFault(
    PostgresStorage $queue,
    PDO $observer,
    Execution $execution,
    string $address,
    string $directory,
    array $vectors,
): void {
    $context = 'ctx_' . hash('sha256', 'packed-pilot-receipt-acknowledgement');
    $binding = new Binding("https://$address/core", $context, Environment::Operational, 'ref:receipt-ack', 4);
    $queue->enroll($binding);
    $intent = SupplyIntent::fromJson($vectors['sale']->inputBodyUtf8);
    $sale = $queue->enqueue($binding, $intent);
    $refund = $queue->enqueue($binding, SupplyIntent::fromJson($vectors['refund']->inputBodyUtf8, $sale->jobId));
    $body = json_decode($vectors['sale']->inputBodyUtf8, flags: JSON_THROW_ON_ERROR);
    $body->event->arrival_country = $body->event->arrival_country === 'DE' ? 'FR' : 'DE';
    $conflict = SupplyIntent::capture($body);
    rejects('revision_conflict', static fn() => $queue->enqueue($binding, $conflict));
    $expected = new FrozenSupply($binding, $intent);
    $attempts = $observer->prepare(<<<'SQL'
        SELECT a.id, a.generation, a.lease_epoch::text AS epoch, a.lease_owner, a.request_sha256, a.outcome
        FROM vat_sdk_durable.dispatch_attempts a
        WHERE (a.binding_id,a.job_id)=(?,?)
        SQL);
    $readAttempts = static function () use ($attempts, $binding, $sale): array {
        $attempts->execute([$binding->id, $sale->jobId]);
        return $attempts->fetchAll(PDO::FETCH_ASSOC);
    };
    $permitProof = static fn(Claim $claim, string $attempt): bool => $readAttempts() === [[
        'id' => $attempt, 'generation' => $claim->generation, 'epoch' => $claim->epoch,
        'lease_owner' => $claim->owner, 'request_sha256' => $expected->digest, 'outcome' => 'pending',
    ]];
    $retained = $directory . '/retained-validated-receipt.json';
    $fault = new ReceiptAcknowledgementFault(
        $queue->workerStore(),
        $binding->id,
        $sale->jobId,
        $expected->digest,
        $permitProof,
        static function (Claim $claim, string $attempt, stdClass $receipt) use ($retained): void {
            $file = fopen($retained, 'xb');
            check(is_resource($file), 'exclusive private receipt witness');
            try {
                $bytes = json_encode([
                    'binding' => $claim->frozen->binding->id, 'job' => $claim->jobId,
                    'generation' => $claim->generation, 'epoch' => $claim->epoch,
                    'attempt' => $attempt, 'requestSha256' => $claim->frozen->digest, 'receipt' => $receipt,
                ], JSON_THROW_ON_ERROR);
                check(fwrite($file, $bytes) === strlen($bytes), 'retain actual validated receipt');
            } finally {
                fclose($file);
            }
        },
    );
    $response = $vectors['sale']->responses->accepted;
    $requestId = 'c0ffee00-0000-4000-8000-000000000001';
    file_put_contents($directory . '/plan.json.tmp', json_encode([
        'probe' => ['status' => 200, 'body' => json_encode([
            'context_id' => $context, 'environment' => 'production', 'scopes' => ['full'],
        ], JSON_THROW_ON_ERROR)],
        'post' => [
            'status' => $response->status, 'body' => $response->bodyUtf8,
            'effect' => 'receipt-acknowledgement-sale', 'requestId' => $requestId,
        ],
    ], JSON_THROW_ON_ERROR));
    check(rename($directory . '/plan.json.tmp', $directory . '/plan.json'), 'publish fault response plan');
    $worker = new Worker(
        $fault,
        [$binding],
        static fn(): string => 'synthetic-receipt-ack-key',
        static fn(): bool => true,
        execution: $execution,
        adapter: new CurlAdapter($directory . '/local.pem'),
    );
    check($worker->runOnce() && !$fault->armed(), 'one-shot receipt fault used and disarmed');
    check(!$worker->runOnce() && !$worker->runOnce(), 'no automatic continuation or dependent dispatch');
    $worker->stop(0);

    $jobs = $observer->prepare(<<<'SQL'
        SELECT id, state, worker_state, permits, uncertain, lease_owner
        FROM vat_sdk_durable.jobs WHERE binding_id=? ORDER BY permits DESC
        SQL);
    $jobs->execute([$binding->id]);
    $rows = $jobs->fetchAll(PDO::FETCH_ASSOC);
    $receipts = $observer->prepare('SELECT count(*) FROM vat_sdk_durable.receipts WHERE binding_id=?');
    $receipts->execute([$binding->id]);
    check(
        $worker->drained() && count($rows) === 2 && $rows[0]['id'] === $sale->jobId
            && $rows[0]['worker_state'] === 'outcome_unknown' && $rows[0]['permits'] === 1
            && $rows[0]['uncertain'] === true && $rows[0]['lease_owner'] === null
            && $rows[1]['id'] === $refund->jobId && $rows[1]['state'] === 'waiting_dependency'
            && $rows[1]['permits'] === 0 && $rows[1]['lease_owner'] === null && $receipts->fetchColumn() === 0,
        'sale is unknown with no local receipt and refund remains blocked',
    );
    $attempt = $readAttempts();
    $witness = json_decode(file_get_contents($retained), true, flags: JSON_THROW_ON_ERROR);
    $actual = json_decode($response->bodyUtf8, true, flags: JSON_THROW_ON_ERROR);
    check(
        count($attempt) === 1 && $attempt[0]['outcome'] === 'unknown' && $witness['attempt'] === $attempt[0]['id']
            && $witness['generation'] === $attempt[0]['generation'] && $witness['epoch'] === $attempt[0]['epoch']
            && $witness['requestSha256'] === $expected->digest && $witness['receipt']['id'] === $actual['id']
            && $witness['receipt']['httpStatus'] === 201 && $witness['receipt']['result'] === 'imported',
        'actual validated receipt bound to one committed permit',
    );
    $traffic = array_map(
        static fn(string $line): array => json_decode($line, true, flags: JSON_THROW_ON_ERROR),
        file($directory . '/traffic.jsonl', FILE_IGNORE_NEW_LINES),
    );
    $posts = array_values(array_filter(
        $traffic,
        static fn(array $item): bool => str_starts_with($item['request'], 'POST '),
    ));
    $effects = json_decode(file_get_contents($directory . '/effects.json'), true, flags: JSON_THROW_ON_ERROR);
    check(
        count($posts) === 1 && $posts[0]['assertion'] === $context && $posts[0]['responseRequestId'] === $requestId
            && $posts[0]['body'] === $expected->body && count($effects) === 1
            && $effects['receipt-acknowledgement-sale'] === $expected->body,
        'independent TLS observer confirms one correlated sale effect and no additional POST',
    );
    echo "{\"scenario\":\"receipt-acknowledgement-loss\",\"posts\":1,\"effects\":1,\"permits\":1,"
        . "\"receipts\":0,\"refundPermits\":0,\"automaticContinuationPosts\":0,\"activeLeases\":0}\n";
}
