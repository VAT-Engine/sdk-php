<?php

declare(strict_types=1);

namespace VatEngine\DurableQualification;

use PDO;
use VatEngine\Durable\Binding;
use VatEngine\Durable\Continuation;
use VatEngine\Durable\ManualReplay;
use VatEngine\Durable\SupplyIntent;
use VatEngine\Durable\Worker;
use VatEngine\DurablePostgres\PostgresStorage;
use VatEngine\Sdk\Client\Environment;

$upgradeDb = 'vat_php11_upgrade';
$pdo->exec('CREATE DATABASE vat_php11_upgrade');
$upgradeObserver = connect(database: $upgradeDb);
$upgradeObserver->exec('GRANT CREATE ON DATABASE vat_php11_upgrade TO vat_php09_migrator');
$context = 'ctx_' . hash('sha256', 'packed-legacy-composer');
$enrollment = new Binding($base, $context, Environment::Operational, 'ref:packed-upgrade', 20);
$options = [
    'database' => $upgradeDb, 'base' => $base, 'context' => $context,
    'reference' => $enrollment->credentialReference(), 'execution' => get_object_vars($execution),
    'ca' => $directory . '/local.pem', 'sale' => $vectors['sale']->inputBodyUtf8,
    'refund' => $vectors['refund']->inputBodyUtf8,
];
$child = static function (
    string $phase,
    string $autoload,
    ?string $existingJob = null,
) use (
    $directory,
    $options
): array {
    $spec = "$directory/$phase.json";
    $marker = "$directory/$phase.ready";
    file_put_contents($spec, json_encode([
        ...$options, 'phase' => $phase, 'marker' => $marker, 'existingJob' => $existingJob,
    ], JSON_THROW_ON_ERROR));
    $process = proc_open(
        [PHP_BINARY, __DIR__ . '/upgrade-child.php', $spec, $autoload],
        [1 => STDOUT, 2 => STDERR],
        $pipes,
    );
    check(is_resource($process), 'spawn a standalone packed consumer process');
    return [$process, $marker];
};
$before = count($traffic());
$plan($enrollment, [
    ...$emptyReply(0), 'effect' => 'upgrade-sale',
    'retainedReceipt' => $receipt($vectors['sale']->responses->accepted),
]);
[$old, $marker] = $child('previous-consumer', $argv[3]);
check(proc_close($old) === 0, 'previous ZIP consumer starts and stops cleanly');
$jobs = json_decode(file_get_contents($marker), true, flags: JSON_THROW_ON_ERROR);
$firstPosts = $traffic();
check(count($firstPosts) === $before + 1, 'previous consumer sent once');
$original = $firstPosts[$before];
check(str_starts_with($original['body'], '{"event":'), 'accepted previous wire serializer');
$frozen = $upgradeObserver->prepare(<<<'SQL'
    SELECT encode(frozen_bytes,'hex') AS bytes, frozen_sha256, worker_state, permits
    FROM vat_sdk_durable.jobs WHERE id=?
    SQL);
$frozen->execute([$jobs['sale']]);
$prior = $frozen->fetch(PDO::FETCH_ASSOC);
$generation = $upgradeObserver->query('SELECT generation FROM vat_sdk_durable.store WHERE singleton')->fetchColumn();
check($prior['worker_state'] === 'outcome_unknown' && $prior['permits'] === 1, 'old unresolved write is durable');
$next = new PostgresStorage(
    static fn(): PDO => connect(role: 'vat_php09_runtime', database: $upgradeDb),
    $upgradeDb,
    STORE,
);
$migrator = new PostgresStorage(
    static fn(): PDO => connect(role: 'vat_php09_migrator', database: $upgradeDb),
    $upgradeDb,
    STORE,
);
rejects('unqualified_store', fn() => $next->enqueue($enrollment, $saleIntent));
$corruptOrder = $upgradeObserver->prepare(<<<'SQL'
    UPDATE vat_sdk_durable.series SET order_ref=? WHERE (binding_id,id)=
        (SELECT binding_id,series_id FROM vat_sdk_durable.jobs WHERE id=?)
    SQL);
$corruptOrder->execute(['altered-historical-order', $jobs['sale']]);
rejects('corrupt_record', fn() => $migrator->migrate());
rejects('unqualified_store', fn() => $next->enqueue($enrollment, $saleIntent));
check(
    $upgradeObserver->query('SELECT count(*) FROM vat_sdk_durable.jobs')->fetchColumn() === 2
        && count($traffic()) === $before + 1,
    'untrusted historical registration cannot establish a second identity or POST',
);
$corruptOrder->execute([$saleIntent->orderReference, $jobs['sale']]);
$corruptAnchor = $upgradeObserver->prepare(<<<'SQL'
    UPDATE vat_sdk_durable.series SET sale_job_id=? WHERE (binding_id,id)=
        (SELECT binding_id,series_id FROM vat_sdk_durable.jobs WHERE id=?)
    SQL);
$corruptAnchor->execute([$jobs['refund'], $jobs['refund']]);
rejects('corrupt_record', fn() => $migrator->migrate());
rejects('unqualified_store', fn() => $next->enqueue($enrollment, $saleIntent));
$corruptAnchor->execute([$jobs['sale'], $jobs['refund']]);
[$interrupted, $marker] = $child('interrupted-migration', getenv('PHP09_AUTOLOAD'));
try {
    check($waitFor(static fn(): bool => is_file($marker), 3000), 'real upgrade DDL ran before interruption');
    proc_terminate($interrupted, 9);
    check(proc_close($interrupted) !== 0, 'migration process terminated before COMMIT');
} finally {
    if (is_resource($interrupted)) {
        proc_terminate($interrupted, 9);
        proc_close($interrupted);
    }
}
$upgradeObserver->exec("SET statement_timeout='5s'");
$stateBefore = $upgradeObserver->query('SELECT schema_version,generation FROM vat_sdk_durable.store')->fetch();
check($stateBefore['schema_version'] === 2 && $stateBefore['generation'] === $generation, 'DDL rollback retained v2');
$frozen->execute([$jobs['sale']]);
check($frozen->fetch(PDO::FETCH_ASSOC) === $prior && count($traffic()) === $before + 1, 'rollback preserved old bytes');
[$afterRollback] = $child('old-rollback-reader', $argv[3], $jobs['sale']);
check(proc_close($afterRollback) === 0 && count($traffic()) === $before + 1, 'previous ZIP reopened without a send');

$migrator->migrate();
$upgradeObserver->exec('GRANT SELECT ON vat_sdk_durable.operator_actions TO vat_php09_runtime');
$upgradeObserver->exec('GRANT INSERT ON vat_sdk_durable.operator_actions TO vat_php11_operator');
$stateAfter = $upgradeObserver->query('SELECT schema_version,generation FROM vat_sdk_durable.store')->fetch();
check($stateAfter['schema_version'] === 3 && $stateAfter['generation'] !== $generation, 'upgrade fenced v2 workers');
[$oldReader] = $child('old-reader', $argv[3]);
check(proc_close($oldReader) === 0, 'actual old ZIP refuses incompatible store');
$frozen->execute([$jobs['sale']]);
check($frozen->fetch(PDO::FETCH_ASSOC) === $prior, 'committed upgrade retained exact frozen identity');
$latest = new Worker(
    $next->workerStore(),
    [$enrollment],
    static fn(): string => 'synthetic-new-upgrade-key',
    static fn(): bool => true,
    $execution,
    adapter: $adapter,
);
check(!$latest->runOnce() && count($traffic()) === $before + 1, 'no ambiguous replay by default on new package');
$qualification = (new PostgresStorage(
    static fn(): PDO => connect(role: 'vat_php11_operator', database: $upgradeDb),
    $upgradeDb,
    STORE,
))->operations($execution);
$candidate = $qualification->recoveryCandidate($enrollment, $jobs['sale']);
$policy = new Continuation('fixture-packed-upgrade', $enrollment, 60_000);
$replay = new ManualReplay(
    $policy,
    $candidate['attemptId'],
    $candidate['requestSha256'],
    $candidate['grantedAtEpochMs'] + 60_000,
    $candidate['candidateSha256'],
);
$qualification->retry($enrollment, $jobs['sale'], $action(), $replay);
$plan($enrollment, [...$receipt($vectors['sale']->responses->duplicate), 'duplicateOf' => 'upgrade-sale']);
check($latest->runOnce(), 'new ZIP performed exact approved replay');
$plan($enrollment, [...$receipt($vectors['refund']->responses->accepted), 'effect' => 'upgrade-refund']);
check($latest->runOnce(), 'new ZIP released the linked refund');
$history = array_slice($traffic(), $before);
check(count($history) === 3, 'three protected sends across old and new consumers');
foreach (['request', 'body', 'assertion', 'media', 'accept'] as $member) {
    check($history[0][$member] === $history[1][$member], 'original wire identity retained ' . $member);
}
$refund = json_decode($history[2]['body'], false, 64, JSON_THROW_ON_ERROR);
$observed = json_decode(file_get_contents($directory . '/upgrade-sale.receipt'), true, flags: JSON_THROW_ON_ERROR);
$saleReceipt = json_decode($observed['body'], false, 64, JSON_THROW_ON_ERROR);
check(str_starts_with($history[2]['body'], '{"source_profile_id":'), 'new serializer applies to first freeze');
check($refund->original_supply_event_id === $saleReceipt->id, 'exact retained sale UUID across upgrade');
check(
    $qualification->inspect($enrollment, $jobs['sale'])['state'] === 'delivered'
    && $qualification->inspect($enrollment, $jobs['refund'])['state'] === 'delivered',
    'candidate receipt proofs verified',
);
$effects = json_decode(file_get_contents($directory . '/effects.json'), true, flags: JSON_THROW_ON_ERROR);
check(isset($effects['upgrade-sale'], $effects['upgrade-refund']), 'independent TLS observer recorded both effects');
echo "packed A-to-B upgrade: interrupted DDL rolled back, old reader refused v3, three POSTs and two effects\n";
echo 'upgrade frozen request SHA-256 ' . $prior['frozen_sha256'] . "\n";

$corruptAnchor->execute([$jobs['refund'], $jobs['refund']]);
$higher = SupplyIntent::fromJson($vectors['refund-next']->inputBodyUtf8, $jobs['sale']);
rejects('corrupt_record', fn() => $next->enqueue($enrollment, $higher));
check(
    $upgradeObserver->query('SELECT count(*) FROM vat_sdk_durable.jobs')->fetchColumn() === 2
        && count($traffic()) === $before + 3,
    'later correction cannot inherit corrupted retained series invariants',
);
echo "historical migration rejected mutated lookup and correction anchor; later revision stayed held\n";
