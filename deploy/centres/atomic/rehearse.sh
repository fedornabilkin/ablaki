#!/usr/bin/env bash
# Run only against the synthetic world-domain-regression fixture.
# Arguments are the isolated PG16 container and the PHP container sharing its loopback.
set -Eeuo pipefail
umask 077
cd "$(dirname "$0")/../../.."
[[ $# == 2 && $1 =~ ^[a-zA-Z0-9][a-zA-Z0-9_.-]*$ && $2 =~ ^[a-zA-Z0-9][a-zA-Z0-9_.-]*$ ]]
pg=$1
cli=$2
[[ $(docker inspect -f '{{.HostConfig.NetworkMode}}' "$cli") == "container:$(docker inspect -f '{{.Id}}' "$pg")" ]]
[[ $(docker inspect -f '{{.HostConfig.NetworkMode}}' "$pg") != host ]]
docker exec "$cli" sh -ec '
   test "$ABL_TEST_DSN" = "pgsql:host=127.0.0.1;port=5432;dbname=ablakin_ci"
   test -z "${WORLD_PRODUCTION_UPGRADE:-}"
   test -r /app/yii2/vendor/autoload.php'
fixture=$(docker exec "$pg" psql -X -U ablakin_ci -d ablakin_ci -Atv ON_ERROR_STOP=1 -c "
   SELECT current_setting('server_version_num')::int/10000 FROM world_node
   WHERE current_database()='ablakin_ci' AND current_user='ablakin_ci' AND id=49 AND plot_kind='campsite'
   AND EXISTS(SELECT 1 FROM world_node WHERE id=51 AND template_id=38)
   AND NOT EXISTS(SELECT 1 FROM world_node WHERE code LIKE 'yard-%')")
[[ $fixture == 16 ]]
suffix=$(od -An -N6 -tx1 /dev/urandom | tr -d '[:space:]')
[[ $suffix =~ ^[0-9a-f]{12}$ ]]
db=yard_rehearse_$suffix
backup=yard_rollback_$suffix
root=/tmp/yard-atomic-$suffix
printf 'Isolated rehearsal %s\n' "$suffix"
docker exec "$cli" mkdir -m 700 "$root"
git archive 9568e59d1286719365ef10728bdd6f0b49f872e8 yii2 | docker exec -i -w "$root" "$cli" tar xf -
docker exec -w "$root" "$cli" ln -s /app/yii2/vendor yii2/vendor
tar cf - deploy/centres | docker exec -i -w "$root" "$cli" tar xf -
function run_yard() {
    docker exec -w "$root" -e YARD_DB="$db" "$cli" php deploy/centres/atomic/run.php "$@"
}
function restore_yard() {
    docker exec -i "$pg" sh -es -- "$1" "$2" "$3" <<'PG'
umask 077
src=$1
dst=$2
dir=/dev/shm/$dst
mkdir -m 700 "$dir"
pg_dump -U ablakin_ci -d "$src" -Fc --no-owner --no-acl ${3:+"$3"} -f "$dir/snapshot.dump"
pg_restore -l "$dir/snapshot.dump" > "$dir/list"
grep -v ' SCHEMA - public ' "$dir/list" > "$dir/restore"
createdb -U ablakin_ci -T template0 "$dst"
pg_restore -U ablakin_ci -d "$dst" --exit-on-error --no-acl --no-owner -L "$dir/restore" "$dir/snapshot.dump"
wc -c "$dir/snapshot.dump"
PG
}
restore_yard ablakin_ci "$db" --schema=public
run_yard seed
run_yard plan
restore_yard "$db" "$backup" ""
run_yard test
