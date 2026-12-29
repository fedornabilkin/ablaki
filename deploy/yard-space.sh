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
exec 8<"$ctl/operator.lock"
flock -n 8
[[ ! -e "$ctl/paused" && ! -e "$ctl/world-release.pending" ]]
python3 -B deploy/postgresql/environment.py verify-live "$base" >/dev/null </dev/null
db=ablaki-pg-production
image=$(docker inspect -f '{{.Image}}' "$db")
vol=ablaki-yard-pg16-$base
stage=space
free=$(docker exec "$db" df -Pk /var/lib/postgresql/data | awk 'END{print $4}')
used=$(docker exec "$db" du -sk /var/lib/postgresql/data | awk 'END{print $1}')
mem=$(awk '/MemAvailable:/{print $2}' /proc/meminfo)
bytes=$(docker exec --user postgres -e PGOPTIONS=-cdefault_transaction_read_only=on "$db" psql -XwAtq -v ON_ERROR_STOP=1 -d ablaki_production -c 'select pg_database_size(current_database())/1024')
home=$(df -Pk .|awk 'END{print $4}')
tmp=$(df -Pk /tmp|awk 'END{print $4}')
ramdisk=$(df -Pk /dev/shm|awk 'END{print $4}')
echo "CAPACITY $free $used $mem $bytes $home $tmp $ramdisk"
