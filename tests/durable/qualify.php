<?php

declare(strict_types=1);

namespace VatEngine\DurableQualification;

use JsonException;
use PDO;
use VatEngine\Durable\Binding;
use VatEngine\Durable\DurableException;
use VatEngine\Durable\SupplyIntent;
use VatEngine\DurablePostgres\PostgresStorage;
use VatEngine\Sdk\Client\Environment;

require getenv('PHP09_AUTOLOAD');
require __DIR__ . '/functions.php';
require __DIR__ . '/WithheldAcknowledgement.php';

$fixture = json_decode(file_get_contents($argv[2]), false, 512, JSON_THROW_ON_ERROR);
$vectors = array_column($fixture->vectors, null, 'id');
$known = $fixture->bindings->{'merchant-a'};
$binding = new Binding($known->baseUrl, $known->contextId, Environment::Operational, 'ref:local-a', 60);
$bindingB = new Binding($known->baseUrl, 'ctx_' . str_repeat('b', 64), Environment::Operational, 'ref:local-b', 60);
$runtime = static fn(): PDO => connect(role: 'vat_php09_runtime');
$storage = new PostgresStorage($runtime, DB, STORE);
$migration = new PostgresStorage(static fn(): PDO => connect(role: 'vat_php09_migrator'), DB, STORE);
$sale = SupplyIntent::fromJson($vectors['sale']->inputBodyUtf8);
$rawSale = json_decode($vectors['sale']->inputBodyUtf8, false, 64, JSON_THROW_ON_ERROR);

if ($argv[1] === 'contender') {
    $tx = $runtime();
    $pid = $tx->query('SELECT pg_backend_pid()')->fetchColumn();
    $child = new PostgresStorage(static fn(): PDO => $tx, DB, STORE);
    echo $pid . "\n";
    flush();
    try {
        $body = json_decode($vectors[$argv[3]]->inputBodyUtf8, false, 64, JSON_THROW_ON_ERROR);
        $changes = json_decode($argv[4], false, 64, JSON_THROW_ON_ERROR);
        if ($changes->event !== null) {
            $body->event->external_event_id = $changes->event;
        }
        if ($changes->order !== null) {
            $body->event->external_order_id = $changes->order;
        }
        $candidate = SupplyIntent::capture($body, $changes->anchor);
        $result = $child->enqueue($binding, $candidate);
        echo json_encode([$result->jobId, $result->duplicate], JSON_THROW_ON_ERROR) . "\n";
    } catch (DurableException $error) {
        echo json_encode([$error->reason], JSON_THROW_ON_ERROR) . "\n";
    }
    exit;
}
if ($argv[1] === 'unsafe-primary') {
    $unsafe = new PostgresStorage(connect(...), DB, STORE);
    rejects('unqualified_durability', $unsafe->migrate(...));
    $absent = connect()->query("SELECT (to_regnamespace('vat_sdk_durable') IS NULL)::int")->fetchColumn();
    check($absent === 1, 'no unsafe bootstrap');
    echo "fsync=off refused before migration\n";
    exit;
}
if ($argv[1] === 'unavailable') {
    $candidate = namedSale($rawSale, 'warehouse-offline');
    rejects('storage_failure', fn() => $storage->enqueue($binding, $candidate));
    echo "stopped PostgreSQL returned no successful admission acknowledgement\n";
    exit;
}
if ($argv[1] === 'relay-restart') {
    $merchant = connect(role: 'vat_php09_runtime', database: 'vat_php09_merchant');
    $row = $merchant->query("SELECT encode(intent,'hex'), job_id FROM public.outbox WHERE id = 'relay'")->fetch();
    check($row['job_id'] === null, 'relay starts from independently committed pending intent');
    $enrollment = new Binding($argv[3], 'ctx_' . str_repeat('d', 64), Environment::Operational, 'ref:relay', 10);
    $result = $storage->enqueue($enrollment, SupplyIntent::fromJson(hex2bin($row['encode'])));
    check($result->duplicate && !$result->provisional, 'fresh relay confirmed same durably committed job');
    $acknowledge = $merchant->prepare("UPDATE public.outbox SET job_id = ? WHERE id = 'relay' AND job_id IS NULL");
    $acknowledge->execute([$result->jobId]);
    check($acknowledge->rowCount() === 1, 'merchant relay acknowledges once');
    echo $result->jobId . "\n";
    exit;
}
if ($argv[1] === 'after-crash') {
    $expected = json_decode(file_get_contents($argv[3]), true, flags: JSON_THROW_ON_ERROR);
    $pdo = connect();
    $table = $pdo->query("SELECT to_regclass('vat_sdk_durable.jobs')")->fetchColumn();
    check(is_string($table), 'durable schema recovered');
    foreach ($expected as $order => $jobId) {
        $same = $storage->enqueue($binding, namedSale($rawSale, $order));
        check($same->duplicate && $same->jobId === $jobId, 'acknowledged job recovered across crash');
    }
    $merchant = $pdo->query("SELECT count(*) FROM public.merchant_ledger WHERE id = 'committed'")->fetchColumn();
    check((int) $merchant === 1, 'merchant row survived with intent');
    $offlineIntent = namedSale($rawSale, 'warehouse-offline');
    $firstAdmission = $storage->enqueue($binding, $offlineIntent);
    check(!$firstAdmission->duplicate, 'outage did not create an earlier job');
    $same = $storage->enqueue($binding, $offlineIntent);
    check($same->duplicate && $same->jobId === $firstAdmission->jobId, 'recovery admits one job');
    echo "crash-restart recovered authoritative job, merchant row and caller intent\n";
    exit;
}

foreach ($vectors as $vector) {
    $anchor = $vector->dependency === null ? null : '01010101-0000-4000-8000-000000000011';
    $intent = SupplyIntent::fromJson($vector->inputBodyUtf8, $anchor);
    check($intent->canonicalBody() === $vector->normalizedBodyUtf8, 'canonical vector ' . $vector->id);
    if ($anchor === null) {
        check($intent->digest($binding) === $vector->intentSha256, 'intent digest vector ' . $vector->id);
    }
}
check(str_contains($sale->canonicalBody(), '9007199254740993'), 'exact int64 tokens');
foreach (['duplicate' => '{"source_profile_id":"1","source_profile_id":"2"}', 'not utf8' => "\"\xff\""] as $invalid) {
    rejects('invalid_intent', fn() => SupplyIntent::fromJson($invalid));
}

$referenceCount = 0;
foreach ($fixture->referenceCases as $case) {
    foreach ($case->fields as $field) {
        ++$referenceCount;
        $correction = ($case->eventType ?? ($field === 'external_event_id' ? 'refund' : 'sale')) !== 'sale';
        $json = $vectors[$correction ? 'refund' : 'sale']->inputBodyUtf8;
        $body = json_decode($json, false, 64, JSON_THROW_ON_ERROR);
        $anchor = $correction ? '01010101-0000-4000-8000-000000000011' : null;
        $probe = static function () use ($body, $field, $case, $anchor): SupplyIntent {
            $input = $case->input;
            if ($input->kind === 'absent') {
                unset($body->event->{$field});
            } else {
                try {
                    $body->event->{$field} = match ($input->kind) {
                        'text' => $input->text,
                        'repeat' => ($input->prefix ?? '') . str_repeat($input->unit, $input->count)
                            . ($input->suffix ?? ''),
                        'utf8_hex' => hex2bin($input->hex),
                        'utf16_units' => json_decode(
                            '"\\u' . implode('\\u', $input->units) . '"',
                            flags: JSON_THROW_ON_ERROR,
                        ),
                        'null' => null,
                    };
                } catch (JsonException) {
                    throw new DurableException('invalid_intent');
                }
            }
            return SupplyIntent::capture($body, $anchor);
        };
        if ($case->expect->outcome === 'invalid') {
            rejects('invalid_intent', $probe);
        } else {
            $body = json_decode($probe()->canonicalBody(), false, 64, JSON_THROW_ON_ERROR);
            check(
                ($body->event->{$field} ?? null) === ($case->expect->normalized ?? null)
                && ($case->expect->outcome !== 'absent' || !property_exists($body->event, $field)),
                'reference vector ' . $case->id . ' ' . $field,
            );
        }
    }
}
echo count($vectors) . " neutral intent vectors and $referenceCount reference field cases\n";

$observer = connect();
$observer->exec('CREATE ROLE vat_php09_migrator LOGIN NOSUPERUSER');
$observer->exec('CREATE ROLE vat_php09_runtime LOGIN NOSUPERUSER');
$observer->exec('GRANT CREATE ON DATABASE vat_php09_test TO vat_php09_migrator');
$observer->exec('CREATE DATABASE vat_php09_merchant');
$migration->migrate();
$migration->migrate();
$observer->exec('GRANT USAGE ON SCHEMA vat_sdk_durable TO vat_php09_runtime');
$observer->exec('GRANT SELECT ON ALL TABLES IN SCHEMA vat_sdk_durable TO vat_php09_runtime');
$observer->exec(
    'GRANT INSERT, UPDATE ON vat_sdk_durable.bindings, vat_sdk_durable.sale_families, '
    . 'vat_sdk_durable.series, vat_sdk_durable.jobs TO vat_php09_runtime',
);
$otherStore = new PostgresStorage(
    static fn(): PDO => connect(role: 'vat_php09_migrator'),
    DB,
    '02020202-0000-4000-8000-000000000001',
);
rejects('unqualified_store', $otherStore->migrate(...));
$storage->enroll($binding);
$storage->enroll($binding);
$storage->enroll($bindingB);
rejects('binding_conflict', fn() => $storage->enroll(new Binding(
    $known->baseUrl,
    $known->contextId,
    Environment::Operational,
    'ref:replacement-reference',
    60,
)));
rejects(
    'invalid_binding',
    fn() => new Binding($known->baseUrl, $known->contextId, Environment::Sandbox, 'ref:local-a', 60),
);

$observer->exec('CREATE TABLE public.merchant_ledger (id text PRIMARY KEY)');
$observer->exec('GRANT SELECT, INSERT ON public.merchant_ledger TO vat_php09_runtime');
$first = $storage->enqueue($binding, $sale);
$duplicate = $storage->enqueue($binding, SupplyIntent::fromJson($vectors['sale-padded']->inputBodyUtf8));
check($duplicate->duplicate && $duplicate->jobId === $first->jobId, 'normalized repeat returns same job');
check($storage->enqueue($bindingB, $sale)->jobId !== $first->jobId, 'binding isolation');
foreach (['same-revision-changed', 'same-revision-null', 'same-revision-omitted'] as $name) {
    $conflict = SupplyIntent::fromJson($vectors[$name]->inputBodyUtf8);
    rejects('revision_conflict', fn() => $storage->enqueue($binding, $conflict));
}
$bytes = $observer->query(
    "SELECT encode(body_bytes,'hex'), revision::text FROM vat_sdk_durable.jobs WHERE id = '$first->jobId'",
)->fetch(PDO::FETCH_NUM);
check($bytes === [bin2hex($sale->canonicalBody()), '9007199254740993'], 'persisted exact bytes and revision');
$numeric = json_decode($sale->canonicalBody(), false, 64, JSON_THROW_ON_ERROR);
$numeric->event->external_order_id = 'int64-boundary';
$numeric->event->event_version = PHP_INT_MAX;
$numeric->event->taxable_amount_minor = PHP_INT_MIN;
$numeric->source_profile_id = (string) PHP_INT_MAX;
$exact = SupplyIntent::capture($numeric);
$bound = $storage->enqueue($binding, $exact);
$bytes = $observer->query(
    "SELECT encode(body_bytes,'hex'), revision::text FROM vat_sdk_durable.jobs WHERE id = '$bound->jobId'",
)->fetch(PDO::FETCH_NUM);
check($bytes === [bin2hex($exact->canonicalBody()), '9223372036854775807'], 'signed int64 and bytea boundary');

$newer = $storage->enqueue($binding, SupplyIntent::fromJson($vectors['sale-newer']->inputBodyUtf8));
$refund = SupplyIntent::fromJson($vectors['refund']->inputBodyUtf8, $first->jobId);
$waiting = $storage->enqueue($binding, $refund);
check($waiting->state === 'waiting_dependency', 'correction waits for original receipt');
$paddedRefund = SupplyIntent::fromJson($vectors['refund-padded']->inputBodyUtf8, $first->jobId);
check($storage->enqueue($binding, $paddedRefund)->jobId === $waiting->jobId, 'same correction');
rejects('invalid_sale_anchor', fn() => $storage->enqueue($bindingB, $refund));
$reanchoredRefund = SupplyIntent::fromJson($vectors['refund-next']->inputBodyUtf8, $newer->jobId);
rejects('series_conflict', fn() => $storage->enqueue($binding, $reanchoredRefund));
$differentType = SupplyIntent::fromJson($vectors['refund-next-changed-type']->inputBodyUtf8, $first->jobId);
rejects('series_conflict', fn() => $storage->enqueue($binding, $differentType));
check((int) $observer->query(
    "SELECT count(DISTINCT s.family_id) FROM vat_sdk_durable.series s JOIN vat_sdk_durable.jobs j "
    . "ON j.binding_id = s.binding_id AND j.series_id = s.id "
    . "WHERE j.id IN ('$first->jobId', '$newer->jobId', '$waiting->jobId')",
)->fetchColumn() === 1, 'original sale revision family remains stable');
$observer->exec(
    "UPDATE vat_sdk_durable.series SET dispatch_high_water=9007199254740994 "
    . "WHERE id = (SELECT series_id FROM vat_sdk_durable.jobs WHERE id = '$first->jobId')",
);
$unseen = SupplyIntent::fromJson($vectors['sale-unseen-older']->inputBodyUtf8);
rejects('revision_below_dispatch_watermark', fn() => $storage->enqueue($binding, $unseen));
check($storage->enqueue($binding, $sale)->duplicate, 'already admitted revision remains repeatable');

$missing = SupplyIntent::fromJson($vectors['sale-unverified-profile-default']->inputBodyUtf8);
check($missing->initialState === 'needs_attention', 'explicit unknown profile facts block eligibility');
$whitespace = json_decode($vectors['sale']->inputBodyUtf8, false, 64, JSON_THROW_ON_ERROR);
$whitespace->event->dispatch_country = "\u{0085}\u{00a0}";
check(SupplyIntent::capture($whitespace)->initialState === 'needs_attention', 'effective blank historical country');
$whitespace->event->dispatch_country = 'ZZ';
rejects('invalid_intent', fn() => SupplyIntent::capture($whitespace));

$cap = new Binding($known->baseUrl, 'ctx_' . str_repeat('c', 64), Environment::Operational, 'ref:small', 1);
$storage->enroll($cap);
$last = $storage->enqueue($cap, $sale);
rejects('capacity_exhausted', fn() => $storage->enqueue($cap, namedSale($rawSale, 'over-capacity')));
check($storage->enqueue($cap, $sale)->jobId === $last->jobId, 'repeat at capacity');
$retained = $observer->query('SELECT sum(retained) FROM vat_sdk_durable.bindings')->fetchColumn();
check(countRows($observer, 'jobs') === (int) $retained, 'capacity counter tracks jobs');
echo "idempotency, exact bytea and bigint, immutable anchor and family, tenant isolation, capacity\n";

$pdo = $runtime();
$pdo->exec('SET synchronous_commit = off');
$pdo->beginTransaction();
$pdo->exec("SET LOCAL lock_timeout = '900ms'");
$pdo->exec("SET LOCAL statement_timeout = '3s'");
rejects('unqualified_durability', fn() => $storage->enqueueWithin($pdo, $binding, $sale));
check($pdo->query('SHOW synchronous_commit')->fetchColumn() === 'off', 'async default preserved');
$pdo->rollBack();
$pdo->exec('SET synchronous_commit = on');
callerTransaction($pdo);
$pdo->exec('SET LOCAL synchronous_commit = off');
$before = countRows($observer, 'jobs');
$invalidCallerIntent = namedSale($rawSale, 'invalid-caller');
rejects('unqualified_durability', fn() => $storage->enqueueWithin($pdo, $binding, $invalidCallerIntent));
check($pdo->query('SHOW synchronous_commit')->fetchColumn() === 'off', 'caller GUC is not changed');
$pdo->rollBack();
check(countRows($observer, 'jobs') === $before, 'no nonqualifying admission');

$pdo->exec('SET synchronous_commit = off');
$pdo->beginTransaction();
$pdo->exec("SET LOCAL lock_timeout = '900ms'");
$pdo->exec("SET LOCAL statement_timeout = '3s'");
$pdo->exec('SAVEPOINT before_sync');
$pdo->exec('SET LOCAL synchronous_commit = local');
$pdo->exec('ROLLBACK TO SAVEPOINT before_sync');
rejects('unqualified_durability', fn() => $storage->enqueueWithin($pdo, $binding, $sale));
$pdo->rollBack();

callerTransaction($pdo);
$pdo->exec("INSERT INTO public.merchant_ledger VALUES ('rollback')");
$provisional = $storage->enqueueWithin($pdo, $binding, namedSale($rawSale, 'rollback-outbox'));
check($provisional->provisional && countRows($observer, 'jobs') === $before, 'provisional job invisible');
$pdo->rollBack();
$ledgerCount = (int) $observer->query('SELECT count(*) FROM public.merchant_ledger')->fetchColumn();
check(countRows($observer, 'jobs') === $before && $ledgerCount === 0, 'merchant and outbox rollback together');

callerTransaction($pdo);
$pdo->exec("INSERT INTO public.merchant_ledger VALUES ('committed')");
$provisional = $storage->enqueueWithin($pdo, $binding, namedSale($rawSale, 'committed-outbox'));
check($provisional->provisional && countRows($observer, 'jobs') === $before, 'commit result remains provisional');
$pdo->commit();
check($pdo->query('SHOW synchronous_commit')->fetchColumn() === 'off', 'caller session default remains off');
check(countRows($observer, 'jobs') === $before + 1, 'qualified caller commit visible');
$recovery = ['committed-outbox' => $provisional->jobId];

callerTransaction($pdo);
$pdo->exec("INSERT INTO public.merchant_ledger VALUES ('savepoint')");
$pdo->exec("SET LOCAL DateStyle TO 'SQL, DMY'");
rejects('revision_conflict', fn() => $storage->enqueueWithin(
    $pdo,
    $binding,
    SupplyIntent::fromJson($vectors['same-revision-changed']->inputBodyUtf8),
));
$savepointCount = $pdo->query("SELECT count(*) FROM public.merchant_ledger WHERE id = 'savepoint'")->fetchColumn();
check((int) $savepointCount === 1, 'kept caller work');
$pdo->rollBack();

$pdo->exec('SET synchronous_commit = on');
$pdo->beginTransaction();
rejects('unqualified_timeouts', fn() => $storage->enqueueWithin($pdo, $binding, $sale));
$pdo->rollBack();

$broken = connect(WithheldAcknowledgement::class, 'vat_php09_runtime');
callerTransaction($broken);
$broken->fault = 'savepoint_release_ack';
$uncertain = namedSale($rawSale, 'uncertain-savepoint');
rejects('caller_rollback_required', fn() => $storage->enqueueWithin($broken, $binding, $uncertain));
$broken->rollBack();
rejects('discarded_connection', fn() => $storage->enqueueWithin($broken, $binding, $sale));

foreach (['commit_committed', 'commit_rolled_back', 'rollback_ack'] as $fault) {
    $broken = connect(WithheldAcknowledgement::class, 'vat_php09_runtime');
    $broken->exec('SET synchronous_commit = off');
    $qualified = new PostgresStorage(static fn(): PDO => $broken, DB, STORE);
    $candidate = namedSale($rawSale, $fault);
    $before = countRows($observer, 'jobs');
    $broken->fault = $fault;
    $outcome = $fault === 'rollback_ack' ? 'rollback_unknown' : 'commit_unknown';
    rejects($outcome, fn() => $qualified->enqueue($binding, $candidate));
    if ($fault !== 'rollback_ack') {
        check($broken->effectiveCommit === 'local', 'actual transaction enforces local WAL flush');
    }
    $sessionDefault = $broken->query('SHOW synchronous_commit')->fetchColumn();
    check($sessionDefault === 'off', 'owned transaction preserved session default');
    rejects('discarded_connection', fn() => $qualified->enqueue($binding, $candidate));
    $resolved = $storage->enqueue($binding, $candidate);
    check($resolved->duplicate === ($fault === 'commit_committed'), 'durable recovery classifies actual commit');
    check(countRows($observer, 'jobs') === $before + 1, 'one admitted row after recovery');
    $recovery[$fault] = $resolved->jobId;
}

// Recover from a caller's detected downgrade without treating a provisional result as durable.
callerTransaction($pdo);
$downgrade = namedSale($rawSale, 'caller-downgrade');
$pending = $storage->enqueueWithin($pdo, $binding, $downgrade);
$pdo->exec('SET LOCAL synchronous_commit = off');
check($pending->provisional, 'caller retains responsibility after provisional return');
check($pdo->query('SHOW synchronous_commit')->fetchColumn() === 'off', 'caller downgrade was effective');
check($pdo->rollBack(), 'caller aborts after detecting nonqualifying commit settings');
$reconciled = $storage->enqueue($binding, $downgrade);
check(!$reconciled->duplicate && $reconciled->jobId !== $pending->jobId, 'reconcile after confirmed caller rollback');
verifyPersisted($observer, $reconciled->jobId, $binding, $downgrade);
echo "caller detected a post-provisional durability downgrade, rolled back and reconciled\n";

$pdo->exec("SET SESSION CHARACTERISTICS AS TRANSACTION READ ONLY");
$readOnly = new PostgresStorage(static fn(): PDO => $pdo, DB, STORE);
rejects('unqualified_durability', fn() => $readOnly->enqueue($binding, $sale));
$observer->exec('ALTER TABLE vat_sdk_durable.store SET UNLOGGED');
rejects('unqualified_store', fn() => $storage->enqueue($binding, $sale));
$observer->exec('ALTER TABLE vat_sdk_durable.store SET LOGGED');
echo "caller commit and rollback, savepoints, actual synchronous_commit, three uncertain transaction outcomes\n";

// Hold a new revision provisional until the independent writer is waiting.
$owner = $runtime();
$race = json_decode($vectors['sale-independent']->inputBodyUtf8, false, 64, JSON_THROW_ON_ERROR);
callerTransaction($owner);
$winner = $storage->enqueueWithin($owner, $binding, SupplyIntent::capture($race));
check(!$storage->enqueue($bindingB, SupplyIntent::capture($race))->duplicate, 'independent binding progresses');
$answer = collide($observer, $owner, $argv[2], 'sale-independent');
check($answer === [$winner->jobId, true], 'racing duplicate returns committed winner');

$correction = json_decode($vectors['refund']->inputBodyUtf8, false, 64, JSON_THROW_ON_ERROR);
$correction->event->external_event_id = 'first-correction-race';
$olderAnchor = SupplyIntent::capture($correction, $first->jobId);
callerTransaction($owner);
$locked = $storage->enqueueWithin($owner, $binding, $olderAnchor);
$answer = collide($observer, $owner, $argv[2], 'refund', $winner->jobId, $correction->event->external_event_id);
check($answer === ['series_conflict'], 'different original sale family loses registration race');
check($storage->enqueue($binding, $olderAnchor)->jobId === $locked->jobId, 'winner retained');

$corruptBinding = new Binding(
    $known->baseUrl,
    'ctx_' . str_repeat('f', 64),
    Environment::Operational,
    'ref:corrupt',
    10,
);
$storage->enroll($corruptBinding);
$corrupt = $storage->enqueue($corruptBinding, $sale);
$observer->prepare("UPDATE vat_sdk_durable.jobs SET body_bytes=decode('7b7d','hex') WHERE id=?")
    ->execute([$corrupt->jobId]);
rejects('corrupt_record', fn() => $storage->enqueue($corruptBinding, $sale));
$correction->event->external_event_id = 'corrupt-anchor';
$corruptAnchor = SupplyIntent::capture($correction, $corrupt->jobId);
rejects('admission_held', fn() => $storage->enqueue($corruptBinding, $corruptAnchor));

// The winner and contender have the same ordering key and revision but different immutable bytes.
$conflictingOrder = 'concurrent-different-intents';
$raceIntent = namedSale($rawSale, $conflictingOrder);
$before = countRows($observer, 'jobs');
callerTransaction($owner);
$winner = $storage->enqueueWithin($owner, $binding, $raceIntent);
$loser = collide($observer, $owner, $argv[2], 'same-revision-changed', order: $conflictingOrder);
check($loser === ['revision_conflict'] && countRows($observer, 'jobs') === $before + 1, 'concurrent revision conflict');
verifyPersisted($observer, $winner->jobId, $binding, $raceIntent);

require __DIR__ . '/additional.php';

file_put_contents($argv[3], json_encode($recovery, JSON_THROW_ON_ERROR));
echo "observed PostgreSQL lock barriers for duplicates, competing corrections and different same-revision intents\n";
