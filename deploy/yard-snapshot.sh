#!/bin/bash
# Keep the verified PG16 base backup and WAL on the same host, outside the live volume.
set -Eeuo pipefail
umask 077
stage=admission
trap 'echo "SNAPSHOT_FAILED $stage $LINENO"' ERR
cd /var/www/api.ablakin.ru
base=13cb7d3d296b602ba2b8d26a9ab79524d148cca4
[[ "$(pwd -P)" == /var/www/api.ablakin.ru && "$(git -c safe.directory="$PWD" rev-parse HEAD)" == "$base" ]]
[[ "$(git -c safe.directory="$PWD" symbolic-ref --short HEAD)" == master ]]
ctl=yii2/common/runtime/financial-maintenance
exec 8>"$ctl/operator.lock"
flock -n 8
[[ ! -e "$ctl/paused" && ! -e "$ctl/world-release.pending" ]]
python3 -B deploy/postgresql/environment.py verify-live "$base" >/dev/null </dev/null
db=ablaki-pg-production
image=$(docker inspect -f '{{.Image}}' "$db")
vol=ablaki-yard-z-pg16-$base
stage=space
memory() { [[ $(awk '/MemAvailable:/{print $2}' /proc/meminfo) -gt 184320 ]]; }
memory
free=$(docker exec "$db" df -Pk /var/lib/postgresql/data | awk 'END{print $4}')
used=$(docker exec "$db" du -sk /var/lib/postgresql/data | awk 'END{print $1}')
# Keep 2 GiB free even during a full restore. Cap the compressed file before writing.
[[ "$used" =~ ^[0-9]+$ && "$used" -gt 0 ]]
cap=$(( (free - used - 2097152 - 65536) * 1024 ))
[[ "$cap" -gt 67108864 ]]
stage=volume
if docker volume inspect "$vol" >/dev/null 2>&1; then
  [[ "$(docker volume inspect --format '{{index .Labels "ru.ablaki.yard"}}' "$vol")" == "$base" ]]
else
  docker volume create --label "ru.ablaki.yard=$base" "$vol" >/dev/null
fi
[[ -z "$(docker ps -aq --filter volume="$vol")" ]]
run=(docker run --rm --network none --user postgres -e PGDATA=/var/lib/postgresql/data --cpus=0.5 --memory=128m --cap-drop=ALL --security-opt=no-new-privileges)
dst=/var/lib/postgresql/data
save=("${run[@]}" -v "$vol:$dst" --entrypoint sh "$image" -ec)
stage=copy
# No SQL dump or backup stream is sent to the runner. Never replace an earlier copy.
if ! "${save[@]}" 'test -s "$PGDATA/backup.tar.gz"'; then
  "${save[@]}" 'test ! -e "$PGDATA/partial"'
  docker exec --user postgres "$db" sh -ec 'exec nice -n 15 pg_basebackup -U "${POSTGRES_USER:-postgres}" --no-password --format=tar --wal-method=fetch --checkpoint=spread --max-rate=12M --pgdata=-' |
    nice -n 15 gzip -1 | head -c "$cap" |
    "${run[@]}" -i -v "$vol:$dst" --entrypoint sh "$image" -ec 'umask 077; set -C; cat > "$PGDATA/partial"'
  "${save[@]}" 'test -s "$PGDATA/partial"; gzip -t "$PGDATA/partial"; mv "$PGDATA/partial" "$PGDATA/backup.tar.gz"'
fi
stage=verify
free=$(docker exec "$db" df -Pk /var/lib/postgresql/data | awk 'END{print $4}')
[[ "$free" -gt $((used + 2097152 + 32768)) ]]
memory
stage=restore
"${run[@]}" -v "$vol:$dst:ro" --entrypoint sh "$image" -ec '
  umask 077
  mkdir -m700 /tmp/recovery
  tar -xzf "$PGDATA/backup.tar.gz" -C /tmp/recovery
  test ! -e /tmp/recovery/standby.signal
  test ! -e /tmp/recovery/recovery.signal
  pg_verifybackup -e /tmp/recovery >/dev/null
  export PGDATA=/tmp/recovery PGHOST=/tmp
  pg_ctl -D "$PGDATA" -o "-c data_directory=/tmp/recovery -k /tmp -c listen_addresses= -c ssl=off -c archive_mode=off -c autovacuum=off -c shared_preload_libraries= -c shared_buffers=8MB -c max_worker_processes=8 -c default_transaction_read_only=on" -l /tmp/start.log -w -t 90 start >/dev/null
  test "$(psql -XwAtq -v ON_ERROR_STOP=1 -d ablaki_production -c "select (completed IS NOT NULL)::integer from ablaki_cutover.receipt where id=1")" = 1
  test "$(psql -XwAtq -v ON_ERROR_STOP=1 -d ablaki_production -c "select (count(*)>0)::integer from world_map_cell")" = 1
  pg_ctl -D "$PGDATA" -m fast -w stop >/dev/null'
stage=live
python3 -B deploy/postgresql/environment.py verify-live "$base" >/dev/null </dev/null
curl -fsS --max-time 10 http://127.0.0.1:2180/v1/stat >/dev/null
"${save[@]}" 'umask 077; test -f "$PGDATA/verified" || date +%s > "$PGDATA/verified"'
echo 'SNAPSHOT_OK pg16 wal verified restored isolated live'
