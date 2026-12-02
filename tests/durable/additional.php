<?php

declare(strict_types=1);

namespace VatEngine\DurableQualification;

use PDO;
use VatEngine\Durable\Binding;
use VatEngine\Durable\SupplyIntent;
use VatEngine\DurablePostgres\PostgresStorage;
use VatEngine\Sdk\Client\Environment;

// The expected bytes come from the neutral canonical sale, with only the stated substitutions.
$raw = $vectors['sale']->inputBodyUtf8;
$normalized = $vectors['sale']->normalizedBodyUtf8;
$replaceEvidence = static fn(string $json, string $evidence, string $order): string => str_replace(
    ['{"fixture_observation":false}', '"fixture-order"'],
    [$evidence, '"' . $order . '"'],
    $json,
);
$unicodeEvidence = '{"text":"' . str_repeat('é', 3000) . '"}';
$fractionalEvidence = '{"nested":[{"n":1.' . str_repeat('0', 16384 - strlen('{"nested":[{"n":1.}]}')) . '}]}';
check(strlen($fractionalEvidence) === 16384, 'fixture has exact canonical evidence size');

foreach (['unicode-evidence' => $unicodeEvidence, 'canonical-limit' => $fractionalEvidence] as $order => $evidence) {
    $candidate = SupplyIntent::fromJson($replaceEvidence($raw, $evidence, $order));
    check($candidate->canonicalBody() === $replaceEvidence($normalized, $evidence, $order), 'canonical evidence bytes');
    $result = $storage->enqueue($binding, $candidate);
    verifyPersisted($observer, $result->jobId, $binding, $candidate);
}
$oneByteOver = str_replace('}]}', '0}]}', $fractionalEvidence);
check(strlen($oneByteOver) === 16385, 'oversize evidence fixture');
foreach ([$oneByteOver, '{"amount":1.' . str_repeat('0', 17000) . '}'] as $oversized) {
    rejects('invalid_intent', fn() => SupplyIntent::fromJson($replaceEvidence($raw, $oversized, 'oversize')));
}
echo "canonical nested evidence permits 16384 exact bytes and rejects 16385, preserving Unicode and lexical numbers\n";

foreach (['vat_php09_migrator', 'vat_php09_runtime'] as $role) {
    $privileges = connect(role: $role)->query(
        'SELECT rolsuper FROM pg_roles WHERE rolname = current_user',
    )->fetchColumn();
    check($privileges === false, 'ordinary qualification role is not a superuser');
}
check(
    $runtime()->query("SELECT has_database_privilege(current_user, current_database(), 'CREATE')")->fetchColumn()
    === false,
    'runtime role cannot create schemas',
);

$merchantAdmin = connect(database: 'vat_php09_merchant');
$merchantAdmin->exec(
    'CREATE TABLE public.merchant_ledger (id text PRIMARY KEY); '
    . 'CREATE TABLE public.outbox (id text PRIMARY KEY REFERENCES public.merchant_ledger, intent bytea, job_id uuid)',
);
$merchantAdmin->exec(
    'GRANT SELECT, INSERT ON public.merchant_ledger TO vat_php09_runtime; '
    . 'GRANT SELECT, INSERT ON public.outbox TO vat_php09_runtime; '
    . 'GRANT UPDATE (job_id) ON public.outbox TO vat_php09_runtime',
);
$merchant = connect(role: 'vat_php09_runtime', database: 'vat_php09_merchant');
check($merchant->query('SELECT current_database()')->fetchColumn() !== DB, 'separate merchant transaction domain');

$listener = stream_socket_server('tcp://127.0.0.1:0', $errno, $socketError);
check(is_resource($listener), 'independent egress witness');
try {
    $base = 'https://' . stream_socket_get_name($listener, false) . '/witness';
    $enrollment = new Binding($base, 'ctx_' . str_repeat('d', 64), Environment::Operational, 'ref:relay', 10);
    $storage->enroll($enrollment);
    $intent = namedSale($rawSale, 'independent-outbox-relay');
    $merchant->beginTransaction();
    $merchant->exec('SET LOCAL synchronous_commit = local');
    $merchant->exec("INSERT INTO public.merchant_ledger VALUES ('relay')");
    $write = $merchant->prepare("INSERT INTO public.outbox VALUES ('relay', decode(?, 'hex'), NULL)");
    $write->execute([bin2hex($intent->canonicalBody())]);
    check((int) $merchantAdmin->query('SELECT count(*) FROM public.outbox')->fetchColumn() === 0, 'merchant isolation');
    check($merchant->commit(), 'merchant commits event and outbox together');

    $ackLost = connect(WithheldAcknowledgement::class, 'vat_php09_runtime');
    $ackLost->fault = 'commit_committed';
    $relay = new PostgresStorage(static fn(): PDO => $ackLost, DB, STORE);
    rejects('commit_unknown', fn() => $relay->enqueue($enrollment, $intent));
    check(
        $merchantAdmin->query("SELECT job_id FROM public.outbox WHERE id = 'relay'")->fetchColumn() === null,
        'no outbox acknowledgement after uncertain queue commit',
    );
    $rows = $observer->prepare('SELECT id FROM vat_sdk_durable.jobs WHERE binding_id = ?');
    $rows->execute([$enrollment->id]);
    $original = $rows->fetchAll(PDO::FETCH_COLUMN);
    check(count($original) === 1, 'one independently visible queue commit');

    $process = proc_open(
        [PHP_BINARY, __DIR__ . '/qualify.php', 'relay-restart', $argv[2], $base],
        [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => STDERR],
        $pipes,
    );
    check(is_resource($process), 'fresh relay process');
    stream_set_timeout($pipes[1], 5);
    $recovered = trim((string) fgets($pipes[1]));
    fclose($pipes[1]);
    check(proc_close($process) === 0 && $recovered === $original[0], 'relay recovered the original job identity');
    $rows->execute([$enrollment->id]);
    check($rows->fetchAll(PDO::FETCH_COLUMN) === $original, 'retry created no competing queue job');
    check(
        $merchantAdmin->query("SELECT job_id FROM public.outbox WHERE id = 'relay'")->fetchColumn() === $recovered,
        'merchant acknowledges only confirmed identity',
    );
    verifyPersisted($observer, $recovered, $enrollment, $intent);
    $ready = [$listener];
    $writable = $exceptional = null;
    $connections = stream_select($ready, $writable, $exceptional, 0, 0);
    check($connections === 0, 'admission and recovery opened no HTTP connection');
} finally {
    fclose($listener);
}
echo "separate non-superuser roles, merchant outbox and restarted relay preserved one exact job, zero HTTP\n";
