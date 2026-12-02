<?php

declare(strict_types=1);

use VatEngine\Durable\Binding;
use VatEngine\Durable\DurableException;
use VatEngine\Durable\SupplyIntent;
use VatEngine\DurablePostgres\PostgresStorage;
use VatEngine\Sdk\Client\Environment;

require getenv('PHP09_AUTOLOAD');

const DB = 'vat_php09_test';
const STORE = '01010101-0000-4000-8000-000000000001';

function check(bool $ok, string $test): void
{
    if (!$ok) {
        throw new RuntimeException($test);
    }
}

function rejects(string $reason, Closure $call): void
{
    try {
        $call();
    } catch (DurableException $error) {
        check($error->reason === $reason, "expected $reason, got " . $error->reason);
        check($error->getPrevious() === null, 'driver errors remain private');
        return;
    }
    throw new RuntimeException("accepted $reason");
}

function connect(string $driver = PDO::class): PDO
{
    return new $driver(getenv('PHP09_DSN'), 'postgres', null, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]);
}

function callerTransaction(PDO $pdo): void
{
    $pdo->beginTransaction();
    $pdo->exec("SET LOCAL lock_timeout = '900ms'");
    $pdo->exec("SET LOCAL statement_timeout = '3s'");
    $pdo->exec('SET LOCAL synchronous_commit = local');
}

/** Independent observation of authoritative rows. */
function countRows(PDO $pdo, string $relation): int
{
    return (int) $pdo->query("SELECT count(*) FROM vat_sdk_durable.$relation")->fetchColumn();
}

function namedSale(stdClass $body, string $order): SupplyIntent
{
    $copy = clone $body;
    $copy->event = clone $body->event;
    $copy->event->external_order_id = $order;
    return SupplyIntent::capture($copy);
}

final class WithheldAcknowledgement extends PDO
{
    public string $fault = '';
    public string $effectiveCommit = '';
    private int $durabilityReads = 0;

    public function commit(): bool
    {
        $this->effectiveCommit = $this->query('SHOW synchronous_commit')->fetchColumn();
        if ($this->fault === 'commit_rolled_back') {
            parent::rollBack();
            throw new PDOException('synthetic withheld rollback result during COMMIT');
        }
        $result = parent::commit();
        if ($this->fault === 'commit_committed') {
            throw new PDOException('synthetic withheld COMMIT result');
        }
        return $result;
    }

    public function rollBack(): bool
    {
        $result = parent::rollBack();
        if ($this->fault === 'rollback_ack') {
            throw new PDOException('synthetic withheld rollback result');
        }
        return $result;
    }

    public function exec(string $statement): int|false
    {
        if ($this->fault === 'savepoint_release_ack' && str_starts_with($statement, 'RELEASE SAVEPOINT ')) {
            parent::exec($statement);
            throw new PDOException('synthetic withheld savepoint release result');
        }
        return parent::exec($statement);
    }

    public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): PDOStatement|false
    {
        if ($this->fault === 'rollback_ack' && str_contains($query, 'AS synchronous_commit')) {
            if (++$this->durabilityReads === 2) {
                throw new PDOException('synthetic failure after INSERT, before COMMIT');
            }
        }
        return parent::query($query, $fetchMode, ...$fetchModeArgs);
    }
}

$fixture = json_decode(file_get_contents($argv[2]), false, 512, JSON_THROW_ON_ERROR);
$vectors = array_column($fixture->vectors, null, 'id');
$known = $fixture->bindings->{'merchant-a'};
$binding = new Binding($known->baseUrl, $known->contextId, Environment::Operational, 'ref:local-a', 60);
$bindingB = new Binding($known->baseUrl, 'ctx_' . str_repeat('b', 64), Environment::Operational, 'ref:local-b', 60);
$storage = new PostgresStorage(connect(...), DB, STORE);
$sale = SupplyIntent::fromJson($vectors['sale']->inputBodyUtf8);
$rawSale = json_decode($vectors['sale']->inputBodyUtf8, false, 64, JSON_THROW_ON_ERROR);

if ($argv[1] === 'contender') {
    $tx = connect();
    $pid = $tx->query('SELECT pg_backend_pid()')->fetchColumn();
    $child = new PostgresStorage(static fn(): PDO => $tx, DB, STORE);
    echo $pid . "\n";
    flush();
    try {
        $body = json_decode($vectors[$argv[3]]->inputBodyUtf8, false, 64, JSON_THROW_ON_ERROR);
        if (isset($argv[5])) {
            $body->event->external_event_id = $argv[5];
        }
        $candidate = SupplyIntent::capture($body, $argv[4] ?? null);
        $result = $child->enqueue($binding, $candidate);
        echo json_encode([$result->jobId, $result->duplicate], JSON_THROW_ON_ERROR) . "\n";
    } catch (DurableException $error) {
        echo json_encode([$error->reason], JSON_THROW_ON_ERROR) . "\n";
    }
    exit;
}
if ($argv[1] === 'unsafe-primary') {
    rejects('unqualified_durability', $storage->migrate(...));
    check(connect()->query("SELECT (to_regnamespace('vat_sdk_durable') IS NULL)::int")->fetchColumn() === 1, 'no unsafe bootstrap');
    echo "fsync=off refused before migration\n";
    exit;
}
if ($argv[1] === 'after-crash') {
    $expected = json_decode(file_get_contents($argv[3]), true, flags: JSON_THROW_ON_ERROR);
    $pdo = connect();
    check($pdo->query("SELECT to_regclass('vat_sdk_durable.jobs')")->fetchColumn() !== null, 'durable schema recovered');
    foreach ($expected as $order => $jobId) {
        $same = $storage->enqueue($binding, namedSale($rawSale, $order));
        check($same->duplicate && $same->jobId === $jobId, 'acknowledged job recovered across crash');
    }
    check((int) $pdo->query("SELECT count(*) FROM public.merchant_ledger WHERE id = 'committed'")->fetchColumn() === 1, 'merchant row survived with intent');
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
                        'repeat' => ($input->prefix ?? '') . str_repeat($input->unit, $input->count) . ($input->suffix ?? ''),
                        'utf8_hex' => hex2bin($input->hex),
                        'utf16_units' => json_decode('"\\u' . implode('\\u', $input->units) . '"', flags: JSON_THROW_ON_ERROR),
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

$storage->migrate();
$storage->migrate();
rejects('unqualified_store', fn() => (new PostgresStorage(connect(...), DB, '02020202-0000-4000-8000-000000000001'))->migrate());
$storage->enroll($binding);
$storage->enroll($binding);
$storage->enroll($bindingB);
rejects('binding_conflict', fn() => $storage->enroll(new Binding(
    $known->baseUrl, $known->contextId, Environment::Operational, 'ref:replacement-reference', 60,
)));
rejects('invalid_binding', fn() => new Binding($known->baseUrl, $known->contextId, Environment::Sandbox, 'ref:local-a', 60));

$observer = connect();
$observer->exec('CREATE TABLE public.merchant_ledger (id text PRIMARY KEY)');
$first = $storage->enqueue($binding, $sale);
$duplicate = $storage->enqueue($binding, SupplyIntent::fromJson($vectors['sale-padded']->inputBodyUtf8));
check($duplicate->duplicate && $duplicate->jobId === $first->jobId, 'normalized repeat returns same job');
check($storage->enqueue($bindingB, $sale)->jobId !== $first->jobId, 'binding isolation');
foreach (['same-revision-changed', 'same-revision-null', 'same-revision-omitted'] as $name) {
    rejects('revision_conflict', fn() => $storage->enqueue($binding, SupplyIntent::fromJson($vectors[$name]->inputBodyUtf8)));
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
check($storage->enqueue($binding, SupplyIntent::fromJson($vectors['refund-padded']->inputBodyUtf8, $first->jobId))->jobId === $waiting->jobId, 'same correction');
rejects('invalid_sale_anchor', fn() => $storage->enqueue($bindingB, $refund));
rejects('series_conflict', fn() => $storage->enqueue($binding, SupplyIntent::fromJson($vectors['refund-next']->inputBodyUtf8, $newer->jobId)));
rejects('series_conflict', fn() => $storage->enqueue($binding, SupplyIntent::fromJson($vectors['refund-next-changed-type']->inputBodyUtf8, $first->jobId)));
check((int) $observer->query(
    "SELECT count(DISTINCT s.family_id) FROM vat_sdk_durable.series s JOIN vat_sdk_durable.jobs j "
    . "ON j.binding_id = s.binding_id AND j.series_id = s.id WHERE j.id IN ('$first->jobId', '$newer->jobId', '$waiting->jobId')",
)->fetchColumn() === 1, 'original sale revision family remains stable');
$observer->exec("UPDATE vat_sdk_durable.series SET dispatch_high_water=9007199254740994 WHERE id = (SELECT series_id FROM vat_sdk_durable.jobs WHERE id = '$first->jobId')");
rejects('revision_below_dispatch_watermark', fn() => $storage->enqueue($binding, SupplyIntent::fromJson($vectors['sale-unseen-older']->inputBodyUtf8)));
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
check(countRows($observer, 'jobs') === (int) $observer->query('SELECT sum(retained) FROM vat_sdk_durable.bindings')->fetchColumn(), 'capacity counter tracks jobs');
echo "idempotency, exact bytea and bigint, immutable anchor and family, tenant isolation, capacity\n";

$pdo = connect();
$pdo->exec('SET synchronous_commit = off');
callerTransaction($pdo);
$pdo->exec('SET LOCAL synchronous_commit = off');
$before = countRows($observer, 'jobs');
rejects('unqualified_durability', fn() => $storage->enqueueWithin($pdo, $binding, namedSale($rawSale, 'invalid-caller')));
check($pdo->query('SHOW synchronous_commit')->fetchColumn() === 'off', 'caller GUC is not changed');
$pdo->rollBack();
check(countRows($observer, 'jobs') === $before, 'no nonqualifying admission');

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
check(countRows($observer, 'jobs') === $before && (int) $observer->query('SELECT count(*) FROM public.merchant_ledger')->fetchColumn() === 0, 'merchant and outbox rollback together');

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
    $pdo, $binding, SupplyIntent::fromJson($vectors['same-revision-changed']->inputBodyUtf8),
));
check((int) $pdo->query("SELECT count(*) FROM public.merchant_ledger WHERE id = 'savepoint'")->fetchColumn() === 1, 'kept caller work');
$pdo->rollBack();

$pdo->exec('SET synchronous_commit = on');
$pdo->beginTransaction();
rejects('unqualified_timeouts', fn() => $storage->enqueueWithin($pdo, $binding, $sale));
$pdo->rollBack();

$broken = connect(WithheldAcknowledgement::class);
callerTransaction($broken);
$broken->fault = 'savepoint_release_ack';
rejects('caller_rollback_required', fn() => $storage->enqueueWithin($broken, $binding, namedSale($rawSale, 'uncertain-savepoint')));
$broken->rollBack();
rejects('discarded_connection', fn() => $storage->enqueueWithin($broken, $binding, $sale));

foreach (['commit_committed', 'commit_rolled_back', 'rollback_ack'] as $fault) {
    $broken = connect(WithheldAcknowledgement::class);
    $broken->exec('SET synchronous_commit = off');
    $qualified = new PostgresStorage(static fn(): PDO => $broken, DB, STORE);
    $candidate = namedSale($rawSale, $fault);
    $before = countRows($observer, 'jobs');
    $broken->fault = $fault;
    rejects($fault === 'rollback_ack' ? 'rollback_unknown' : 'commit_unknown', fn() => $qualified->enqueue($binding, $candidate));
    if ($fault !== 'rollback_ack') {
        check($broken->effectiveCommit === 'local', 'actual transaction enforces local WAL flush');
    }
    check($broken->query('SHOW synchronous_commit')->fetchColumn() === 'off', 'owned transaction preserved session default');
    rejects('discarded_connection', fn() => $qualified->enqueue($binding, $candidate));
    $resolved = $storage->enqueue($binding, $candidate);
    check($resolved->duplicate === ($fault === 'commit_committed'), 'durable recovery classifies actual commit');
    check(countRows($observer, 'jobs') === $before + 1, 'one admitted row after recovery');
    $recovery[$fault] = $resolved->jobId;
}

$pdo->exec("SET SESSION CHARACTERISTICS AS TRANSACTION READ ONLY");
$readOnly = new PostgresStorage(static fn(): PDO => $pdo, DB, STORE);
rejects('unqualified_durability', fn() => $readOnly->enqueue($binding, $sale));
$observer->exec('ALTER TABLE vat_sdk_durable.store SET UNLOGGED');
rejects('unqualified_store', fn() => $storage->enqueue($binding, $sale));
$observer->exec('ALTER TABLE vat_sdk_durable.store SET LOGGED');
echo "caller commit and rollback, savepoints, actual synchronous_commit, three uncertain transaction outcomes\n";

/** Hold the application-owned binding lock until the independent writer is waiting on it. */
function collide(
    PDO $observer,
    PDO $owner,
    string $fixture,
    string $vector,
    ?string $anchor = null,
    ?string $event = null,
): array {
    $command = [PHP_BINARY, __FILE__, 'contender', $fixture, $vector];
    if ($anchor !== null) {
        $command[] = $anchor;
    }
    if ($event !== null) {
        $command[] = $event;
    }
    $process = proc_open($command, [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => STDERR], $pipes);
    check(is_resource($process), 'spawn local contender');
    try {
        stream_set_timeout($pipes[1], 2);
        $pid = (int) fgets($pipes[1]);
        check($pid > 0, 'child ready');
        $deadline = hrtime(true) + 600_000_000;
        do {
            $waiting = $observer->query(
                "SELECT coalesce((SELECT wait_event_type = 'Lock' FROM pg_catalog.pg_stat_activity WHERE pid = $pid), false)::int",
            )->fetchColumn();
            if ((int) $waiting === 1) {
                break;
            }
            usleep(1000);
        } while (hrtime(true) < $deadline);
        check((int) $waiting === 1, 'concurrent writer observed on PostgreSQL lock');
        $owner->commit();
        $result = json_decode(fgets($pipes[1]), true, flags: JSON_THROW_ON_ERROR);
    } finally {
        if ($owner->inTransaction()) {
            $owner->rollBack();
        }
        fclose($pipes[1]);
        $exit = proc_close($process);
    }
    check($exit === 0, 'contender exit');
    return $result;
}

// Hold a new revision provisional until the independent writer is waiting.
$owner = connect();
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

$observer->exec("UPDATE vat_sdk_durable.jobs SET body_bytes = decode('7b7d', 'hex') WHERE id = '$first->jobId'");
rejects('corrupt_record', fn() => $storage->enqueue($binding, $sale));
$correction->event->external_event_id = 'corrupt-anchor';
rejects('corrupt_record', fn() => $storage->enqueue($binding, SupplyIntent::capture($correction, $first->jobId)));

file_put_contents($argv[3], json_encode($recovery, JSON_THROW_ON_ERROR));
echo "observed independent PostgreSQL lock barriers for duplicate and competing correction\n";
