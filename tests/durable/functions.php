<?php

declare(strict_types=1);

namespace VatEngine\DurableQualification;

use Closure;
use PDO;
use RuntimeException;
use stdClass;
use VatEngine\Durable\DurableException;
use VatEngine\Durable\SupplyIntent;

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

function connect(string $driver = PDO::class, string $role = 'postgres', string $database = DB): PDO
{
    $dsn = str_replace('dbname=' . DB . ';', 'dbname=' . $database . ';', getenv('PHP09_DSN'));
    return new $driver($dsn, $role, null, [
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

/** Hold the application-owned binding lock until the independent writer is waiting on it. */
function collide(
    PDO $observer,
    PDO $owner,
    string $fixture,
    string $vector,
    ?string $anchor = null,
    ?string $event = null,
    ?string $order = null,
): array {
    $changes = json_encode(compact('anchor', 'event', 'order'), JSON_THROW_ON_ERROR);
    $command = [PHP_BINARY, __DIR__ . '/qualify.php', 'contender', $fixture, $vector, $changes];
    $process = proc_open($command, [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => STDERR], $pipes);
    check(is_resource($process), 'spawn local contender');
    try {
        stream_set_timeout($pipes[1], 2);
        $pid = (int) fgets($pipes[1]);
        check($pid > 0, 'child ready');
        $deadline = hrtime(true) + 600_000_000;
        do {
            $waiting = $observer->query(
                "SELECT coalesce((SELECT wait_event_type = 'Lock' "
                . "FROM pg_catalog.pg_stat_activity WHERE pid = $pid), false)::int",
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

/** Independently compare the stored request bytes and both admission digests. */
function verifyPersisted(PDO $pdo, string $jobId, \VatEngine\Durable\Binding $binding, SupplyIntent $intent): void
{
    $query = $pdo->prepare(
        "SELECT encode(body_bytes,'hex'), body_sha256, intent_sha256 FROM vat_sdk_durable.jobs "
        . "WHERE binding_id = ? AND id = ?",
    );
    $query->execute([$binding->id, $jobId]);
    $body = $intent->canonicalBody();
    check(
        $query->fetch(PDO::FETCH_NUM) === [bin2hex($body), hash('sha256', $body), $intent->digest($binding)],
        'exact persisted body and digests',
    );
}

function stopSelf(string $marker): void
{
    file_put_contents($marker . '.tmp', (string) getmypid());
    rename($marker . '.tmp', $marker);
    signalProcess(getmypid(), 'STOP');
}

function signalProcess(int $pid, string $signal): void
{
    $process = proc_open(
        ['/bin/sh', '-c', 'kill -s "$1" "$2"', 'fixture-signal', $signal, (string) $pid],
        [1 => ['file', '/dev/null', 'w']],
        $pipes,
    );
    check(is_resource($process) && proc_close($process) === 0, 'signal the isolated fixture process');
}
