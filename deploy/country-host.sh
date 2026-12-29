#!/usr/bin/env bash
# Guard a one-shot data transaction. Do not fetch code, restart processes or rewrite the checkout.
set -Eeuo pipefail
umask 077
stage=admission
trap 'echo "COUNTRY_FAILED $stage $LINENO"' ERR
cd /var/www/api.ablakin.ru
base=13cb7d3d296b602ba2b8d26a9ab79524d148cca4
[[ "$(pwd -P)" == /var/www/api.ablakin.ru && "$(git -c safe.directory="$PWD" rev-parse HEAD)" == "$base" ]]
[[ "$(git -c safe.directory="$PWD" symbolic-ref --short HEAD)" == master ]]
ctl=yii2/common/runtime/financial-maintenance
exec 8>"$ctl/operator.lock"
flock -n 8
[[ ! -e "$ctl/paused" && ! -e "$ctl/world-release.pending" ]]
python3 -B deploy/postgresql/environment.py verify-live "$base" >/dev/null </dev/null
curl -fsS --max-time 10 http://127.0.0.1:2180/v1/stat >/dev/null
stage=snapshot
vol=ablaki-country-pg16-$base
[[ "$(docker volume inspect --format '{{index .Labels "ru.ablaki.country"}}' "$vol")" == "$base" ]]
[[ -z "$(docker ps -aq --filter volume="$vol")" ]]
image=$(docker inspect -f '{{.Image}}' ablaki-pg-production)
at=$(docker run --rm --network none --user postgres --cpus=0.5 --memory=64m --cap-drop=ALL --security-opt=no-new-privileges -v "$vol:/var/lib/postgresql/data:ro" --entrypoint sh "$image" -ec 'test -s /var/lib/postgresql/data/backup/backup_manifest; cat /var/lib/postgresql/data/verified')
[[ "$at" =~ ^[0-9]+$ && $(( $(date +%s) - at )) -ge 0 && $(( $(date +%s) - at )) -lt 7200 ]]
stage=transaction
# PHP_INPUT
stage=health
python3 -B deploy/postgresql/environment.py verify-live "$base" >/dev/null </dev/null
curl -fsS --max-time 10 http://127.0.0.1:2180/v1/stat >/dev/null
echo 'COUNTRY_HEALTH_OK'
