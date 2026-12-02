#!/usr/bin/env bash
set -euo pipefail

root=$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")/../.." && pwd)
cd "$root"
php_cmd=${PHP09_PHP:-php}
gate_b=0
if [[ ${1:-} == --gate-b ]]; then
  gate_b=1
  shift
fi
work=$(mktemp -d "${PHP09_WORK_ROOT:-/tmp}/vat-php09.XXXXXXXX")
server=
unsafe_server=
worker_pid=
outage_pids=()
cleanup() {
  for outage_pid in "${outage_pids[@]}"; do
    kill "$outage_pid" 2>/dev/null || true
    wait "$outage_pid" 2>/dev/null || true
  done
  if [[ -n "$worker_pid" ]]; then
    wait "$worker_pid" || true
    cat "$work/worker.log"
  fi
  if [[ -n "$server" ]]; then docker rm -fv "$server" >/dev/null; fi
  if [[ -n "$unsafe_server" ]]; then docker rm -fv "$unsafe_server" >/dev/null; fi
  rm -r -- "$work"
}
trap cleanup EXIT
python3 -B tests/durable/pack.py "$work/pack" "$@"
export PHP09_AUTOLOAD="$work/pack/consumer/vendor/autoload.php"

image=postgres:18.7-alpine3.24@sha256:0115267ab5a509022df9319c77be365cef335adb71556c75f60f5360ee247e71
start() {
  docker run -d --label vat-sdk-php09-disposable=yes --publish 127.0.0.1::5432 \
    -e POSTGRES_DB=vat_php09_test -e POSTGRES_HOST_AUTH_METHOD=trust "$image" "$@"
}
endpoint() {
  local instance=$1
  local address
  address=$(docker port "$instance" 5432/tcp)
  export PHP09_DSN="pgsql:host=127.0.0.1;port=${address##*:};dbname=vat_php09_test;connect_timeout=2"
}
wait_for_server() {
  local instance=$1
  for ((probe=0; probe<100; probe++)); do
    if docker exec "$instance" pg_isready -h 127.0.0.1 -U postgres -d vat_php09_test >/dev/null 2>&1; then
      endpoint "$instance"
      return
    fi
    sleep 0.1
  done
  echo 'Disposable PostgreSQL did not reach readiness' >&2
  return 1
}
suite="$root/tests/durable/qualify.php"
fixtures="$root/contract/durable/v1/cases.json"
server=$(start -c fsync=on)
wait_for_server "$server"
docker exec "$server" psql -d vat_php09_test -U postgres -Atc 'SHOW server_version'
if (( gate_b )); then
  docker exec "$server" psql -X -v ON_ERROR_STOP=1 -U postgres -q -c \
    'CREATE ROLE vat_php12_writer LOGIN; CREATE ROLE vat_php12_migrator LOGIN; CREATE ROLE vat_php12_observer LOGIN;'
  for scenario in receipt 75 200; do
    docker exec "$server" psql -X -v ON_ERROR_STOP=1 -U postgres -q -c "CREATE DATABASE vat_php12_outage_$scenario"
    # Allow the outage plus default maximum backoff (300 s), invocation (30 s) and setup/drain margin.
    allowance=45
    [[ $scenario != receipt ]] && allowance=$((scenario + 350))
    timeout --kill-after=5s "${allowance}s" "$php_cmd" "$root/tests/durable/gate-b-outage.php" \
      "$fixtures" "$work/outage-$scenario" "$scenario" > "$work/outage-$scenario.log" 2>&1 &
    outage_pids+=("$!")
  done
  status=0
  for outage_pid in "${outage_pids[@]}"; do
    wait "$outage_pid" || status=1
  done
  outage_pids=()
  for scenario in receipt 75 200; do cat "$work/outage-$scenario.log"; done
  exit "$status"
fi
"$php_cmd" "$suite" normal "$fixtures" "$work/recovery.json"
docker exec "$server" psql -d vat_php09_test -U postgres -q -c 'CREATE DATABASE vat_php10_worker'
timeout --kill-after=5s 170s "$php_cmd" "$root/tests/durable/worker.php" "$fixtures" "$work/worker" \
  "$work/pack/previous/consumer/vendor/autoload.php" > "$work/worker.log" 2>&1 &
worker_pid=$!
wait_for_marker() {
  local marker=$1
  local cutoff=$((SECONDS + 180))
  until [[ -f "$work/worker/$marker" ]]; do
    if ! kill -0 "$worker_pid" 2>/dev/null || (( SECONDS >= cutoff )); then
      echo "Worker qualification stopped before $marker" >&2
      return 1
    fi
    sleep 0.05
  done
}
for stage in before-admission before-permit; do
  wait_for_marker "$stage-backup-request"
  docker exec "$server" pg_dump -U postgres --format=custom vat_php11_restore_source > "$work/$stage.dump"
  : > "$work/worker/$stage-backup-ready"
done
wait_for_marker backup-request
docker exec "$server" pg_dump -U postgres --format=custom vat_php11_restore_source > "$work/recovery.dump"
docker exec -i "$server" pg_restore --list < "$work/recovery.dump" > "$work/recovery.toc"
sha256sum "$work/recovery.dump"
: > "$work/worker/backup-ready"
wait_for_marker restore-request
restore() {
  local dump=$1 db=$2
  docker exec "$server" psql -d vat_php09_test -U postgres -q -c "CREATE DATABASE $db"
  docker exec -i "$server" pg_restore -U postgres --exit-on-error --single-transaction --dbname="$db" < "$work/$dump.dump"
}
restore recovery vat_php11_restored
restore recovery vat_php11_unresolved_restore
restore before-admission vat_php11_missing_job
restore before-admission vat_php11_fresh_restore
restore before-permit vat_php11_missing_permit
: > "$work/worker/restore-ready"
for schedule in stale current; do
  wait_for_marker "$schedule-schedule-backup-request"
  docker exec "$server" pg_dump -U postgres --format=custom vat_php11_restore_source > "$work/$schedule-schedule.dump"
  restore "$schedule-schedule" "vat_php11_schedule_$schedule"
  : > "$work/worker/$schedule-schedule-backup-ready"
done
if wait "$worker_pid"; then worker_status=0; else worker_status=$?; fi
worker_pid=
cat "$work/worker.log"
if [[ "$worker_status" != 0 ]]; then exit "$worker_status"; fi

# Stop the disposable postmaster abruptly without a clean checkpoint and reopen the same storage.
docker kill --signal KILL "$server" >/dev/null
"$php_cmd" "$suite" unavailable "$fixtures"
docker start "$server" >/dev/null
wait_for_server "$server"
"$php_cmd" "$suite" after-crash "$fixtures" "$work/recovery.json"
"$php_cmd" "$root/tests/durable/worker.php" "$fixtures" "$work/worker" after-crash

unsafe_server=$(start -c fsync=off)
wait_for_server "$unsafe_server"
"$php_cmd" "$suite" unsafe-primary "$fixtures"
