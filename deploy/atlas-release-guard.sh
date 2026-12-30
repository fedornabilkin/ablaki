#!/bin/bash
# Keep the verified PG16 base backup and WAL on the same host, outside the live volume.
set -Eeuo pipefail
umask 077
stage=admission
trap 'echo "SNAPSHOT_FAILED $stage $LINENO"' ERR
cd /var/www/api.ablakin.ru
base=${1:?}
case "$base" in
  4ba5b74d929b6a0a9a4ef19643495c4f5ac4440b) phase=BASE ;;
  1df11327ba03bb9350bbb328ad7abcf474d4bedd) phase=RELEASE ;;
  *) exit 2 ;;
esac
[[ "$(pwd -P)" == /var/www/api.ablakin.ru && "$(git -c safe.directory="$PWD" rev-parse HEAD)" == "$base" ]]
[[ "$(git -c safe.directory="$PWD" symbolic-ref --short HEAD)" == master ]]
ctl=yii2/common/runtime/financial-maintenance
exec 8>"$ctl/operator.lock"
flock -n 8
[[ ! -e "$ctl/paused" && ! -e "$ctl/world-release.pending" ]]
python3 -B deploy/postgresql/environment.py verify-live "$base" >/dev/null </dev/null
stage=checkout
git() { command git -c safe.directory="$PWD" "$@"; }
git diff --cached --quiet
git diff --quiet -- . ':!docker-compose.yaml' ':!yii2/api/runtime/.gitignore' ':!yii2/backend/runtime/.gitignore' ':!yii2/frontend/runtime/.gitignore'
for marker in yii2/{api,backend,frontend}/runtime/.gitignore; do
  [[ "$(git hash-object --path="$marker" "$marker")" == "$(git rev-parse "HEAD:$marker")" ]]
done
[[ -s "$ctl/completed" && -s "$ctl/world-activation-verified.json" && -s "$ctl/rating-precision-verified.json" && ! -e "$ctl/rating-precision.pending" && ! -e "$ctl/world-activation.pending" ]]
stage=runtime
inputs=$(sha256sum docker/php/Dockerfile docker/php/runtime.ini docker/php/security-fpm.conf docker/php/entrypoint.sh docker/composer/Dockerfile docker/composer/entrypoint.sh yii2/composer.json yii2/composer.lock)
fingerprint=$(printf '%s\n' "$inputs" | sha256sum | cut -d' ' -f1)
[[ "$(cat .php-runtime-upgrade/active)" == "$fingerprint" && -f yii2/vendor/autoload.php ]]
docker-compose exec -T php service cron status </dev/null >/dev/null
docker-compose exec -T nginx nginx -t </dev/null >/dev/null
stage=migrations
docker-compose exec -T -e PGOPTIONS="-c default_transaction_read_only=on -c statement_timeout=15000" php php /web/yii2/yii release/migration-status </dev/null | python3 -c 'import json,sys; v=json.load(sys.stdin); assert v["pending_migrations"]==[] and v["php"]=="8.3.36" and v["postgresql_major"]==16'
stage=counts
stats=$(python3 -B - <<'PYSQL'
import sys
sys.path.insert(0,'deploy/postgresql')
from inventory import PRIMARY,psql
q="""BEGIN READ ONLY;
SELECT count(*), (current_setting('archive_mode') <> 'off')::int FROM game_operation;
COMMIT;"""
count,archive=psql(PRIMARY,'ablaki_production',q).strip().split('|')
print("operations=%d wal_archive=%d" % (int(count),int(archive)))
PYSQL
)
curl -fsS --max-time 10 http://127.0.0.1:2180/v1/stat >/dev/null
[[ $(df -Pk . | awk 'END{print $4}') -gt 2097152 ]]
if [[ "$phase" == RELEASE ]]; then
  echo "RELEASE verified php cron worker socket migrations=0 $stats"
  exit 0
fi
db=ablaki-pg-production
image=$(docker inspect -f '{{.Image}}' "$db")
vol=ablaki-storage-z-pg16-$base
stage=space
memory() { [[ $(awk '/MemAvailable:/{print $2}' /proc/meminfo) -gt 184320 ]]; }
memory
free=$(docker exec "$db" df -Pk /var/lib/postgresql/data | awk 'END{print $4}')
used=$(docker exec "$db" du -sk /var/lib/postgresql/data | awk 'END{print $1}')
# Keep 2 GiB free before writing the release. Limit the archive while streaming it.
[[ "$used" =~ ^[0-9]+$ && "$used" -gt 0 ]]
# pg_basebackup includes WAL needed for the copy, not all recycled WAL in PGDATA.
# Limit the stream and measure the actual expanded tar before creating a recovery directory.
cap=$(( (free - 2097152 - 131072) * 1024 / 2 ))
[[ "$cap" -gt 67108864 ]]
stage=volume
if docker volume inspect "$vol" >/dev/null 2>&1; then
  [[ "$(docker volume inspect --format '{{index .Labels "ru.ablaki.storage-release"}}' "$vol")" == "$base" ]]
else
  docker volume create --label "ru.ablaki.storage-release=$base" "$vol" >/dev/null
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
    nice -n 15 gzip -3 | head -c "$cap" |
    "${run[@]}" -i -v "$vol:$dst" --entrypoint sh "$image" -ec 'umask 077; set -C; cat > "$PGDATA/partial"'
  "${save[@]}" 'test -s "$PGDATA/partial"; gzip -t "$PGDATA/partial"; mv "$PGDATA/partial" "$PGDATA/backup.tar.gz"'
fi
stage=verify
free=$(docker exec "$db" df -Pk /var/lib/postgresql/data | awk 'END{print $4}')
expanded=$("${save[@]}" 'gzip -dc "$PGDATA/backup.tar.gz" | wc -c')
[[ "$expanded" =~ ^[0-9]+$ && "$expanded" -gt 0 ]]
# Only the disposable container needs the expanded copy. Leave 1.5 GiB plus
# 128 MiB of headroom for WAL replay. The live release requires 2 GiB below.
if [[ "$free" -le $((expanded / 1024 + 1572864 + 131072)) ]]; then
  echo "SPACE available_mib=$((free/1024)) cluster_mib=$(((expanded+1048575)/1048576))"
  exit 1
fi
memory
stage=restore
"${run[@]}" -v "$vol:$dst:ro" --entrypoint sh "$image" -ec '
  umask 077
  mkdir -m700 /tmp/recovery
  tar -xzf "$PGDATA/backup.tar.gz" -C /tmp/recovery
  test "$(df -Pk /tmp/recovery | tail -1 | tr -s " " | cut -d" " -f4)" -gt 1638400
  test ! -e /tmp/recovery/standby.signal
  test ! -e /tmp/recovery/recovery.signal
  pg_verifybackup -e /tmp/recovery >/dev/null
  export PGDATA=/tmp/recovery PGHOST=/tmp
  pg_ctl -D "$PGDATA" -o "-c data_directory=/tmp/recovery -k /tmp -c listen_addresses= -c ssl=off -c archive_mode=off -c autovacuum=off -c shared_preload_libraries= -c shared_buffers=8MB -c max_worker_processes=8 -c default_transaction_read_only=on" -l /tmp/start.log -w -t 90 start >/dev/null
  test "$(psql -XwAtq -v ON_ERROR_STOP=1 -d ablaki_production -c "select (completed IS NOT NULL)::integer from ablaki_cutover.receipt where id=1")" = 1
  test "$(psql -XwAtq -v ON_ERROR_STOP=1 -d ablaki_production -c "select (count(*)>0)::integer from world_map_cell")" = 1
  pg_ctl -D "$PGDATA" -m fast -w stop >/dev/null
  test "$(df -Pk /tmp/recovery | tail -1 | tr -s " " | cut -d" " -f4)" -gt 1572864'
stage=live
[[ -z "$(docker ps -aq --filter volume="$vol")" ]]
[[ $(df -Pk . | awk 'END{print $4}') -gt 2097152 ]]
memory
python3 -B deploy/postgresql/environment.py verify-live "$base" >/dev/null </dev/null
curl -fsS --max-time 10 http://127.0.0.1:2180/v1/stat >/dev/null
"${save[@]}" 'umask 077; test -f "$PGDATA/verified" || date +%s > "$PGDATA/verified"'
echo "BASE verified php cron worker socket migrations=0 $stats pg16 wal verified restored isolated live"
