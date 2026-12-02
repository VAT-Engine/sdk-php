<?php

declare(strict_types=1);

namespace VatEngine\DurableQualification;

use PDO;
use stdClass;
use VatEngine\Durable\Binding;
use VatEngine\Durable\Claim;
use VatEngine\Durable\Continuation;
use VatEngine\Durable\Execution;
use VatEngine\Durable\FrozenSupply;
use VatEngine\Durable\Outcome;
use VatEngine\Durable\SupplyIntent;
use VatEngine\Durable\Worker;
use VatEngine\DurablePostgres\PostgresStorage;
use VatEngine\Sdk\Client\Environment;
use VatEngine\Sdk\Transport\CurlAdapter;

require getenv('PHP09_AUTOLOAD');
require __DIR__ . '/functions.php';
require __DIR__ . '/PermitFault.php';

$database = 'vat_php10_worker';
$fixture = json_decode(file_get_contents($argv[1]), false, 512, JSON_THROW_ON_ERROR);
$vectors = array_column($fixture->vectors, null, 'id');
$goldenBinding = new Binding(
    $vectors['sale']->frozen->baseUrl,
    $vectors['sale']->frozen->semanticHeaders->{'x-vat-expected-context'},
    Environment::Operational,
    'ref:neutral-fixture',
    20,
);
foreach ($vectors as $vector) {
    if (isset($vector->frozen)) {
        $digest = FrozenSupply::wireDigest($goldenBinding, $vector->frozen->bodyUtf8);
        check($digest === $vector->frozen->requestSha256, 'shared wire digest ' . $vector->id);
    }
}
$rawSale = json_decode($vectors['sale']->inputBodyUtf8, false, 64, JSON_THROW_ON_ERROR);
$directory = $argv[2];
$pdo = connect(database: $database);
$committed = static fn(): array => $pdo->query(<<<'SQL'
        SELECT j.id, j.worker_state, j.permits, a.id AS attempt, r.proof
        FROM vat_sdk_durable.jobs j
        JOIN vat_sdk_durable.dispatch_attempts a ON (a.binding_id,a.job_id)=(j.binding_id,j.id)
        LEFT JOIN vat_sdk_durable.receipts r ON (r.binding_id,r.job_id)=(j.binding_id,j.id)
        WHERE j.worker_state IN ('outcome_unknown','delivered') ORDER BY j.id,a.id
        SQL)->fetchAll(PDO::FETCH_ASSOC);
$holds = static fn(): array => $pdo->query(<<<'SQL'
    SELECT id,retained FROM vat_sdk_durable.bindings WHERE admission_held ORDER BY id
    SQL)->fetchAll(PDO::FETCH_ASSOC);
if (($argv[3] ?? null) === 'after-crash') {
    $retained = json_decode(file_get_contents($directory . '/committed.json'), true, flags: JSON_THROW_ON_ERROR);
    check($committed() === $retained, 'charged permits and exact accepted proofs survived an abrupt primary restart');
    $previousHolds = json_decode(file_get_contents($directory . '/holds.json'), true, flags: JSON_THROW_ON_ERROR);
    check(
        count($previousHolds) >= 4 && $holds() === $previousHolds,
        'admission holds survived process and primary restart',
    );
    $fencedRestores = json_decode(
        file_get_contents($directory . '/fenced-restores.json'),
        true,
        flags: JSON_THROW_ON_ERROR,
    );
    foreach ($fencedRestores as $database => $recoveryId) {
        $restarted = connect(database: $database);
        check(
            $restarted->query('SELECT recovery_id FROM vat_sdk_durable.store')->fetchColumn() === $recoveryId,
            'incomplete restore stayed fenced across abrupt PostgreSQL restart',
        );
    }
    echo "worker permit and receipt commits recovered after abrupt PostgreSQL restart\n";
    exit;
}
mkdir($directory, 0700);
$cert = proc_open([
    'openssl', 'req', '-x509', '-newkey', 'rsa:2048', '-nodes', '-days', '1',
    '-subj', '/CN=Durable test TLS', '-addext', 'subjectAltName=IP:127.0.0.1',
    '-keyout', $directory . '/local.key', '-out', $directory . '/local.pem',
], [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $certificatePipes);
check(is_resource($cert) && proc_close($cert) === 0, 'synthetic TLS certificate');
$peer = proc_open(
    [PHP_BINARY, __DIR__ . '/worker-peer.php', $directory],
    [1 => ['pipe', 'w'], 2 => STDERR],
    $peerPipes,
);
check(is_resource($peer), 'isolated TLS peer');
stream_set_timeout($peerPipes[1], 5);
$address = trim((string) fgets($peerPipes[1]));
check((bool) preg_match('/\A127\.0\.0\.1:[0-9]+\z/', $address), 'verified loopback endpoint');
$base = 'https://' . $address . '/core';
$adapter = new CurlAdapter($directory . '/local.pem');
$execution = new Execution(
    jobAgeMs: 180_000,
    retryFloorMs: 20,
    backoffCapMs: 100,
    invocationMs: 2500,
    preflightMs: 1000,
    permitReconcileMs: 750,
    leaseMs: 5000,
    renewalMs: 800,
    leaseMarginMs: 500,
    concurrency: 2,
    clockAllowanceMs: 10,
);
$pdo->exec('GRANT CREATE ON DATABASE vat_php10_worker TO vat_php09_migrator');
$pdo->exec('ALTER ROLE vat_php09_runtime IN DATABASE vat_php10_worker SET synchronous_commit = off');
$migrator = new PostgresStorage(
    static fn(): PDO => connect(role: 'vat_php09_migrator', database: $database),
    $database,
    STORE,
);
$migrator->migrate();
$pdo->exec('GRANT USAGE ON SCHEMA vat_sdk_durable TO vat_php09_runtime');
$pdo->exec('GRANT SELECT ON ALL TABLES IN SCHEMA vat_sdk_durable TO vat_php09_runtime');
$pdo->exec(<<<'SQL'
    GRANT INSERT, UPDATE ON vat_sdk_durable.bindings, vat_sdk_durable.sale_families, vat_sdk_durable.series,
        vat_sdk_durable.jobs, vat_sdk_durable.worker_configuration, vat_sdk_durable.dispatch_attempts,
        vat_sdk_durable.receipts TO vat_php09_runtime
    SQL);
$pdo->exec('CREATE ROLE vat_php11_operator LOGIN');
$pdo->exec('GRANT vat_php09_runtime TO vat_php11_operator');
$pdo->exec('GRANT INSERT ON vat_sdk_durable.operator_actions TO vat_php11_operator');
$operationFactory = static fn(): PDO => connect(role: 'vat_php11_operator', database: $database);
$factory = static fn(): PDO => connect(role: 'vat_php09_runtime', database: $database);
$storage = new PostgresStorage($factory, $database, STORE);
$commands = $storage->workerStore();

$enroll = static function (string $fixtureId) use ($base, $storage): Binding {
    $context = 'ctx_' . hash('sha256', $fixtureId);
    $enrollment = new Binding($base, $context, Environment::Operational, 'ref:' . $fixtureId, 20);
    $storage->enroll($enrollment);
    return $enrollment;
};
$plan = static function (
    Binding $enrollment,
    array $post,
    ?string $context = null,
    string $environment = 'production',
    array $scopes = ['full'],
) use ($directory): void {
    $probe = [
        'context_id' => $context ?? $enrollment->identity()['contextId'],
        'environment' => $environment,
        'scopes' => $scopes,
    ];
    $data = ['probe' => [
        'status' => 200, 'environment' => $environment, 'body' => json_encode($probe, JSON_THROW_ON_ERROR),
    ], 'post' => $post];
    file_put_contents($directory . '/plan.json', json_encode($data, JSON_THROW_ON_ERROR));
};
$traffic = static function (bool $posts = true) use ($directory): array {
    $path = $directory . '/traffic.jsonl';
    $rows = !is_file($path) ? [] : array_map(
        static fn(string $line): array => json_decode($line, true, flags: JSON_THROW_ON_ERROR),
        file($path, FILE_IGNORE_NEW_LINES),
    );
    return $posts
        ? array_values(array_filter($rows, static fn(array $r): bool => str_starts_with($r['request'], 'POST ')))
        : $rows;
};
$state = static function (string $job) use ($pdo): array {
    $statement = $pdo->prepare(<<<'SQL'
        SELECT worker_state, preflights, permits, uncertain, due_at, lease_owner, lease_epoch::text
        FROM vat_sdk_durable.jobs WHERE id=?
        SQL);
    $statement->execute([$job]);
    return $statement->fetch(PDO::FETCH_ASSOC);
};
$worker = static function (
    Binding $enrollment,
    ?Continuation $policy = null,
    string $key = 'synthetic-key-one',
) use (
    $commands,
    $execution,
    $adapter
): Worker {
    return new Worker(
        $commands,
        [$enrollment],
        static fn(string $reference, int $deadline): string => $key,
        static fn(): bool => true,
        $execution,
        $policy,
        $adapter,
        static fn() => throw new \RuntimeException('synthetic observer fault'),
    );
};
$receipt = static fn(stdClass $response): array => ['status' => $response->status, 'body' => $response->bodyUtf8];
$emptyReply = static fn(int $status): array => ['status' => $status, 'body' => '{}'];

try {
    // Successful recovery requires a policy selected before the first permit.
    $binding = $enroll('ambiguous-policy-fixture');
    $policy = new Continuation('fixture-only', $binding, 60_000);
    $sale = $storage->enqueue($binding, SupplyIntent::fromJson($vectors['sale']->inputBodyUtf8));
    $refundIntent = SupplyIntent::fromJson($vectors['refund']->inputBodyUtf8, $sale->jobId);
    $refund = $storage->enqueue($binding, $refundIntent);
    $plan($binding, [...$emptyReply(0), 'effect' => 'sale']);
    check($worker($binding, $policy)->runOnce(), 'sale invocation after one context probe');
    check(
        count($traffic()) === 1 && $state($sale->jobId)['worker_state'] === 'retry_scheduled',
        'lost receipt retained',
    );
    check($state($refund->jobId)['worker_state'] === null, 'refund remains blocked');
    usleep(120_000);
    $plan($binding, [...$receipt($vectors['sale']->responses->duplicate), 'duplicateOf' => 'sale']);
    check($worker($binding, $policy, 'synthetic-key-replaced')->runOnce(), 'same-context credential rotation');
    check($state($sale->jobId)['worker_state'] === 'delivered', 'duplicate receipt accepted');
    $posts = $traffic();
    check(
        count($posts) === 2 && str_starts_with($posts[0]['body'], '{"source_profile_id":"9007199254740995","event":')
        && str_contains($posts[0]['body'], '"taxable_amount_minor":9007199254740993')
        && $posts[0]['body'] === $posts[1]['body'],
        'frozen byte replay preserves the exact canonical body',
    );
    check(
        $posts[0]['assertion'] === $posts[1]['assertion'] && $posts[0]['keyHash'] !== $posts[1]['keyHash'],
        'rotated secret and unchanged context assertion',
    );
    $plan($binding, [...$receipt($vectors['refund']->responses->accepted), 'effect' => 'refund']);
    check($worker($binding, $policy)->runOnce(), 'verified sale receipt released refund');
    $posts = $traffic();
    $wire = json_decode($posts[2]['body'], false, 64, JSON_THROW_ON_ERROR);
    check(
        $state($refund->jobId)['worker_state'] === 'delivered' && count($posts) === 3
        && $wire->original_supply_event_id === '00000000-0000-4000-8000-000000000021',
        'linked refund exactly once',
    );
    check($storage->enqueue($binding, $refundIntent)->state === 'delivered', 'mutable state preserves duplicate');
    $effects = json_decode(file_get_contents($directory . '/effects.json'), true, flags: JSON_THROW_ON_ERROR);
    check(array_keys($effects) === ['sale', 'refund'], 'three POSTs created only two observed fixture effects');
    echo "native HTTPS lost response, exact duplicate, credential rotation and linked refund\n";

    // Invalid context or scope may be observed remotely, but no POST is permitted.
    foreach (['account', 'environment', 'scope'] as $fault) {
        $binding = $enroll('preflight-' . $fault);
        $sale = $storage->enqueue($binding, SupplyIntent::fromJson($vectors['sale']->inputBodyUtf8));
        $plan(
            $binding,
            $emptyReply(201),
            $fault === 'account' ? 'ctx_' . str_repeat('0', 64) : null,
            $fault === 'environment' ? 'sandbox' : 'production',
            $fault === 'scope' ? ['read-only'] : ['full'],
        );
        check($worker($binding)->runOnce(), 'preflight rejection');
        check(count($traffic()) === 3 && $state($sale->jobId)['permits'] === 0, 'zero protected dispatch');
    }

    $binding = $enroll('default-off');
    $sale = $storage->enqueue($binding, SupplyIntent::fromJson($vectors['sale']->inputBodyUtf8));
    $plan($binding, $emptyReply(0));
    $worker($binding)->runOnce();
    check($state($sale->jobId)['worker_state'] === 'outcome_unknown', 'ambiguous replay disabled by default');
    check(!$worker($binding)->runOnce() && count($traffic()) === 4, 'default policy prevents a second POST');

    foreach ([307, 421, 405, 501, 'context'] as $response) {
        $binding = $enroll('terminal-' . $response);
        $policy = new Continuation('fixture-only', $binding, 60_000);
        $sale = $storage->enqueue($binding, SupplyIntent::fromJson($vectors['sale']->inputBodyUtf8));
        $before = count($traffic());
        $reply = $response === 'context'
            ? [...$receipt($vectors['sale']->responses->accepted), 'environment' => 'sandbox']
            : $emptyReply($response);
        $plan($binding, $reply);
        $worker($binding, $policy)->runOnce();
        $row = $state($sale->jobId);
        check(
            $row['worker_state'] === 'outcome_unknown' && $row['permits'] === 1
            && !$worker($binding, $policy)->runOnce() && count($traffic()) === $before + 1,
            'terminal outcome cannot auto continue',
        );
    }

    foreach ([405, 409, 'context-code'] as $response) {
        $binding = $enroll('ambiguous-then-terminal-' . $response);
        $policy = new Continuation('fixture-only', $binding, 60_000);
        $sale = $storage->enqueue($binding, SupplyIntent::fromJson($vectors['sale']->inputBodyUtf8));
        $refund = $storage->enqueue($binding, SupplyIntent::fromJson($vectors['refund']->inputBodyUtf8, $sale->jobId));
        $before = count($traffic());
        $plan($binding, $emptyReply(0));
        check($worker($binding, $policy)->runOnce(), 'allowed first uncertain attempt');
        usleep(120_000);
        $reply = $response === 'context-code'
            ? ['status' => 503, 'body' => '{"error":"auth_context_mismatch","detail":"Synthetic assertion denial"}']
            : $emptyReply($response);
        $plan($binding, $reply);
        check($worker($binding, $policy)->runOnce(), 'one qualified continuation');
        $row = $state($sale->jobId);
        check(
            $row['worker_state'] === 'outcome_unknown' && $row['permits'] === 2 && $row['uncertain']
            && $state($refund->jobId)['worker_state'] === null && !$worker($binding, $policy)->runOnce()
            && count($traffic()) === $before + 2,
            'terminal outcome preserves prior uncertainty, attempt charges and dependency hold',
        );
    }

    $binding = $enroll('retry-after');
    $sale = $storage->enqueue($binding, SupplyIntent::fromJson($vectors['sale']->inputBodyUtf8));
    $plan($binding, [...$emptyReply(429), 'retryAfter' => '120']);
    $worker($binding)->runOnce();
    $due = $pdo->prepare(
        'SELECT extract(epoch from due_at-clock_timestamp()) FROM vat_sdk_durable.jobs WHERE id=?',
    );
    $due->execute([$sale->jobId]);
    check(
        $state($sale->jobId)['worker_state'] === 'retry_scheduled' && (float) $due->fetchColumn() > 119,
        'Retry-After persisted above the minimum',
    );
    $binding = $enroll('retry-after-beyond-continuation');
    $policy = new Continuation('fixture-only', $binding, 60_000);
    $sale = $storage->enqueue($binding, SupplyIntent::fromJson($vectors['sale']->inputBodyUtf8));
    $plan($binding, [...$emptyReply(503), 'retryAfter' => '120']);
    $worker($binding, $policy)->runOnce();
    check($state($sale->jobId)['worker_state'] === 'outcome_unknown', 'Retry-After cannot outlive continuation');
    echo "strict account/environment/scope, redirects, undocumented statuses, wrong response context and Retry-After\n";

    foreach (['committed', 'rollback', 'timely', 'late', 'late-reconcile'] as $mode) {
        $binding = $enroll('permit-' . $mode);
        $sale = $storage->enqueue($binding, SupplyIntent::fromJson($vectors['sale']->inputBodyUtf8));
        $fault = (object) [
            'mode' => $mode, 'used' => false, 'jobId' => $sale->jobId, 'attempts' => [], 'durability' => [],
        ];
        $fixtureStore = new PostgresStorage(static function () use ($database, $fault): PDO {
            $connection = connect(PermitFault::class, role: 'vat_php09_runtime', database: $database);
            $connection->fault = $fault;
            return $connection;
        }, $database, STORE);
        $plan($binding, $receipt($vectors['sale']->responses->accepted));
        $before = count($traffic());
        $test = new Worker(
            $fixtureStore->workerStore(),
            [$binding],
            static fn(): string => 'synthetic-key-one',
            static fn(): bool => true,
            $execution,
            adapter: $adapter,
        );
        check($test->runOnce() && $fault->used, 'real permit COMMIT fault exercised ' . $mode);
        $row = $state($sale->jobId);
        check($row['permits'] === 1, 'one committed permit for ' . $mode);
        $expected = str_starts_with($mode, 'late') ? 0 : 1;
        check(count($traffic()) === $before + $expected, 'conservative deadline after acknowledgement ' . $mode);
        check($row['worker_state'] === ($expected === 0 ? 'outcome_unknown' : 'delivered'), 'permit recovery state');
        check(
            count($fault->attempts) === ($mode === 'rollback' ? 2 : 1)
            && count(array_unique($fault->attempts)) === 1 && is_string($fault->attempts[0]),
            'no second permit identity was issued',
        );
        $transitions = $expected === 0 ? ['claim', 'renew', 'permit'] : ['claim', 'renew', 'permit', 'receipt'];
        check($fault->durability === array_fill_keys($transitions, 'local'), 'all authoritative commits use local WAL');
    }
    echo "lost committed or rolled-back permit acknowledgement and late COMMIT deadline\n";

    $binding = $enroll('permit-reconciliation-lock-timeout');
    $sale = $storage->enqueue($binding, SupplyIntent::fromJson($vectors['sale']->inputBodyUtf8));
    $blocked = $factory();
    $fault = (object) [
        'mode' => 'committed', 'used' => false,
        'afterCommit' => static function () use ($blocked, $binding): void {
            $blocked->beginTransaction();
            $blocked->prepare('SELECT id FROM vat_sdk_durable.bindings WHERE id=? FOR UPDATE')->execute([$binding->id]);
        },
    ];
    $lockedStore = new PostgresStorage(static function () use ($database, $fault): PDO {
        $connection = connect(PermitFault::class, role: 'vat_php09_runtime', database: $database);
        $connection->fault = $fault;
        return $connection;
    }, $database, STORE);
    $test = new Worker(
        $lockedStore->workerStore(),
        [$binding],
        static fn(): string => 'synthetic-key-one',
        static fn(): bool => true,
        $execution,
        adapter: $adapter,
    );
    $before = count($traffic());
    $plan($binding, $receipt($vectors['sale']->responses->accepted));
    try {
        check(!$test->runOnce() && $fault->used, 'reconciliation failed closed at the authoritative lock');
    } finally {
        if ($blocked->inTransaction()) {
            $blocked->rollBack();
        }
    }
    check(count($traffic()) === $before && $state($sale->jobId)['permits'] === 1, 'no send based on an unlocked read');
    $pdo->prepare("UPDATE vat_sdk_durable.jobs SET lease_until=clock_timestamp()-interval '1s' WHERE id=?")
        ->execute([$sale->jobId]);
    check(!$worker($binding)->runOnce(), 'original permit cannot be consumed by another invocation');
    check($state($sale->jobId)['worker_state'] === 'outcome_unknown', 'unverified committed permit remains uncertain');

    $corruptions = [
        'swap-uuid' => <<<'SQL'
            UPDATE vat_sdk_durable.receipts
            SET receipt_bytes = convert_to(replace(convert_from(receipt_bytes,'UTF8'),
                '00000000-0000-4000-8000-000000000021','01010101-0000-4000-8000-000000000021'),'UTF8')
            WHERE job_id=?
            SQL,
        'request-identity' => <<<'SQL'
            UPDATE vat_sdk_durable.dispatch_attempts SET request_sha256=repeat('0',64) WHERE job_id=?
            SQL,
        'receipt-version' => 'UPDATE vat_sdk_durable.receipts SET proof_version=2 WHERE job_id=?',
    ];
    foreach ($corruptions as $fault => $sql) {
        $binding = $enroll('receipt-' . $fault);
        $saleIntent = SupplyIntent::fromJson($vectors['sale']->inputBodyUtf8);
        $sale = $storage->enqueue($binding, $saleIntent);
        $refund = $storage->enqueue($binding, SupplyIntent::fromJson($vectors['refund']->inputBodyUtf8, $sale->jobId));
        $plan($binding, $receipt($vectors['sale']->responses->accepted));
        check($worker($binding)->runOnce() && $state($sale->jobId)['worker_state'] === 'delivered', 'first receipt');
        $pdo->prepare($sql)->execute([$sale->jobId]);
        $before = count($traffic());
        $plan($binding, $receipt($vectors['refund']->responses->accepted));
        check(!$worker($binding)->runOnce(), 'corrupt receipt returns no valid claim');
        check($state($refund->jobId)['worker_state'] === 'quarantined', 'corruption cannot release correction');
        check(count($traffic()) === $before, 'corrupt retained receipt stopped all dependent POSTs');
        rejects('admission_held', fn() => $storage->enqueue($binding, $saleIntent));
    }

    $binding = $enroll('ordered-revisions');
    $tail = $storage->enqueue($binding, SupplyIntent::fromJson($vectors['sale-newer']->inputBodyUtf8));
    $hook = static function () use ($storage, $binding, $vectors, &$head): string {
        // A separate application connection commits an older revision after the worker's claim.
        $head = $storage->enqueue($binding, SupplyIntent::fromJson($vectors['sale']->inputBodyUtf8));
        return 'synthetic-key-one';
    };
    $before = count($traffic());
    $test = new Worker($commands, [$binding], $hook, static fn(): bool => true, $execution, adapter: $adapter);
    $plan($binding, $receipt($vectors['sale-newer']->responses->accepted));
    check($test->runOnce() && isset($head), 'lower revision arrived after the higher revision claim');
    $deferred = $state($tail->jobId);
    check(
        $deferred['worker_state'] === 'retry_scheduled' && $deferred['permits'] === 0
        && $deferred['lease_owner'] === null && count($traffic()) === $before,
        'predecessor deferral committed without a permit or POST',
    );
    $plan($binding, $receipt($vectors['sale']->responses->accepted));
    check($worker($binding)->runOnce() && $state($head->jobId)['worker_state'] === 'delivered', 'lowest revision sent');
    check($state($tail->jobId)['permits'] === 0, 'later admitted job did not overtake earlier economic revision');
    $plan($binding, $receipt($vectors['sale-newer']->responses->accepted));
    check($worker($binding)->runOnce() && $state($tail->jobId)['worker_state'] === 'delivered', 'next revision sent');
    $unseen = SupplyIntent::fromJson($vectors['sale-unseen-older']->inputBodyUtf8);
    rejects('revision_below_dispatch_watermark', fn() => $storage->enqueue($binding, $unseen));
    echo "late predecessor deferred higher revision without a permit or POST, then both delivered in order\n";

    $binding = $enroll('families-and-stale-worker');
    $first = $storage->enqueue($binding, namedSale($rawSale, 'first-family'));
    $storage->enqueue($binding, namedSale($rawSale, 'independent-family'));
    $a = $commands->claim([$binding], $execution, null);
    $b = $commands->claim([$binding], $execution, null);
    check($a instanceof Claim && $b instanceof Claim && $a->familyId !== $b->familyId, 'parallel family leases');
    check($commands->claim([$binding], $execution, null) === null, 'global concurrency bound');
    $expired = $pdo->prepare("UPDATE vat_sdk_durable.jobs SET lease_until=clock_timestamp()-interval '1s' WHERE id=?");
    $expired->execute([$a->jobId]);
    check(!$commands->renew($a, $execution), 'expired lease cannot renew');
    check(!$commands->finish($a, null, new Outcome('stale'), $execution, null), 'expired lease cannot complete');
    $reclaimed = $commands->claim([$binding], $execution, null);
    check($reclaimed?->jobId === $first->jobId, 'fresh lease reacquired');
    check(!$commands->finish($a, null, new Outcome('stale'), $execution, null), 'stale epoch still cannot complete');
    $commands->finish($reclaimed, null, new Outcome('fixture_complete'), $execution, null);
    $commands->finish($b, null, new Outcome('fixture_complete'), $execution, null);
    echo "receipt integrity blocks dependent send, family concurrency and stale completion verified\n";
    require __DIR__ . '/worker-fences.php';
    require __DIR__ . '/operations.php';
    if (isset($argv[3])) {
        require __DIR__ . '/upgrade.php';
        require __DIR__ . '/restore.php';
    }
    check($factory()->query('SHOW synchronous_commit')->fetchColumn() === 'off', 'session durability is unchanged');
    $rows = $committed();
    check(count($rows) > 10, 'capture both charged permits and receipt identities before crash');
    file_put_contents($directory . '/committed.json', json_encode($rows, JSON_THROW_ON_ERROR));
    file_put_contents($directory . '/holds.json', json_encode($holds(), JSON_THROW_ON_ERROR));
} finally {
    fclose($peerPipes[1]);
    proc_terminate($peer);
    proc_close($peer);
}
