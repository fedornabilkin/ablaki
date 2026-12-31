#!/bin/bash
# One host-local PG16 logical recovery aid. No external backup assertion.
set -Eeuo pipefail
umask 077
phase=guards
trap 'echo "LOCAL46 stopped $phase $LINENO"' ERR
base=f96bb72d6c600f32ca772ed0eb6e4dcf3579de4c
candidate=f1de7bdf5746662333763286960b2245a254ea68
cd /var/www/api.ablakin.ru
[[ "$(pwd -P)" == /var/www/api.ablakin.ru && "$(git -c safe.directory="$PWD" rev-parse HEAD)" = "$base" ]]
[[ "$(git -c safe.directory="$PWD" symbolic-ref --short HEAD)" == master && $(date +%s) -lt 1798750800 ]]
ctl=yii2/common/runtime/financial-maintenance
exec 8<"$ctl/operator.lock"
flock -n 8
[[ ! -e "$ctl/paused" && ! -e "$ctl/world-release.pending" ]]
python3 -B deploy/postgresql/environment.py verify-live "$base" >/dev/null </dev/null
db=ablaki-pg-production
image=$(docker inspect -f '{{.Image}}' "$db")
[[ "$image" =~ ^sha256:6b7038c60456[a-f0-9]{52}$ ]]
vol=ablaki-release-46-pg16-$candidate
free() { docker exec "$db" df -Pk /var/lib/postgresql/data | awk 'END{print $4}'; }
memory=$(awk '/MemAvailable:/{print $2}' /proc/meminfo)
space=$(free)
# Limit to 384 MiB. Leave 3 GiB for services, WAL and maintenance.
if (( memory < 204800 || space < 3637248 )); then echo "LOCAL46 insufficient headroom, skipped"; exit 0; fi
if docker volume inspect "$vol" >/dev/null 2>&1; then
  [[ "$(docker volume inspect --format '{{index .Labels "ru.ablaki.release"}}' "$vol")" = "$candidate" ]]
else
  docker volume create --label "ru.ablaki.release=$candidate" "$vol" >/dev/null
fi
[[ -z "$(docker ps -aq --filter volume="$vol")" ]]
dst=/var/lib/postgresql/data
run=(docker run --rm --network none --user postgres -e PGDATA="$dst" --cpus=0.35 --memory=96m --cap-drop=ALL --security-opt=no-new-privileges)
save=("${run[@]}" -v "$vol:$dst" --entrypoint sh "$image" -ec)
phase=copy
if ! "${save[@]}" 'test -s "$PGDATA/database.dump"'; then
  "${save[@]}" 'test ! -e "$PGDATA/partial"'
  docker exec --user postgres -e PGOPTIONS='-c default_transaction_read_only=on -c lock_timeout=1000' "$db" sh -ec 'exec nice -n 15 pg_dump --no-password -U "${POSTGRES_USER:-postgres}" --lock-wait-timeout=1000 --format=custom --compress=1 --dbname=ablaki_production' |
    head -c 402653184 |
    "${run[@]}" -i -v "$vol:$dst" --entrypoint sh "$image" -ec 'cd "$PGDATA"; umask 077; set -C; cat >partial'
  "${save[@]}" 'cd "$PGDATA"; test -s partial; test "$(wc -c <partial)" -lt 402653184; mv partial database.dump'
fi
phase=readback
"${save[@]}" 'cd "$PGDATA"; umask 077
test "$(stat -c %a database.dump)" = 600
pg_restore -l database.dump > /tmp/catalog
for t in world_node world_presence migration craft_inventory economy_transfer; do
  grep -q " TABLE DATA public $t " /tmp/catalog
done
pg_restore --exit-on-error --file=/dev/null database.dump
if test ! -f SHA256; then sha256sum database.dump >SHA256; fi
sha256sum -c SHA256 >/dev/null
echo LOCAL46 verified "$(stat -c %s database.dump)" "$(stat -c %Y database.dump)"'
phase=live
python3 -B deploy/postgresql/environment.py verify-live "$base" >/dev/null </dev/null
curl -fsS --max-time 10 http://127.0.0.1:2180/v1/stat >/dev/null
echo LOCAL46 remaining_KiB "$(free)"
