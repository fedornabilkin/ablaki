#!/usr/bin/env bash
# Sourced only on the approved transition, with the regular production operator lock held.
# Nothing in this transition changes container images, Composer, Compose or the nginx proxy.
[[ "$actual" == "$yard_base" && "$base" == "$yard_base" && -e /proc/self/fd/8 ]]
[[ -z "$previous_lock" && ! -e "$control/paused" && ! -e "$control/world-release.pending" ]]
[[ -f "$control/writers.lock" && ! -L "$control/writers.lock" ]]
worker=ablaki-world-worker-production
socket=ablaki-world-socket-production
running() { docker inspect -f '{{.State.Running}}' "$1"; }
[[ "$(docker inspect -f '{{index .Config.Labels "ablaki.world.worker"}}' "$worker")" == production ]]
[[ "$(docker inspect -f '{{index .Config.Labels "ablaki.world.socket"}}' "$socket")" == production ]]
[[ "$(running "$worker")" == true && "$(running "$socket")" == true ]]
docker-compose exec -T php service cron status </dev/null >/dev/null
python3 -B deploy/postgresql/environment.py verify-live "$actual" >/dev/null </dev/null
volume=ablaki-yard-z-pg16-$base
[[ "$(docker volume inspect --format '{{index .Labels "ru.ablaki.yard"}}' "$volume")" == "$base" ]]
[[ -z "$(docker ps -aq --filter volume="$volume")" ]]
image=$(docker inspect -f '{{.Image}}' ablaki-pg-production)
stamp=$(docker run --rm --network none --user postgres --cpus=0.5 --memory=64m --cap-drop=ALL --security-opt=no-new-privileges \
  -v "$volume:/var/lib/postgresql/data:ro" --entrypoint sh "$image" -ec \
  'cd /var/lib/postgresql/data; test -s backup.tar.gz; cat verified')
[[ "$stamp" =~ ^[0-9]{10}$ && "$stamp" -le "$(date +%s)" && "$stamp" -gt $(($(date +%s)-7200)) ]]
[[ $(df -Pk . | awk 'END{print $4}') -gt 2097152 ]]
[[ $(awk '/MemAvailable:/{print $2}' /proc/meminfo) -gt 122880 ]]
healthy() { curl --fail --silent --max-time 10 http://127.0.0.1:2180/v1/stat -o /dev/null; }
healthy
compose_checksum=$(sha256sum docker-compose.yaml)
nonce=$(od -An -N16 -tx1 /dev/urandom | tr -d '[:space:]')
[[ "$nonce" =~ ^[a-f0-9]{32}$ ]]
yard_task() {
  local mode=$1 output rc=0
  local options=()
  if [[ "$mode" != apply ]]; then options+=(-e PGOPTIONS=-cdefault_transaction_read_only=on); fi
  output=$(bash "$stage/deploy/yard/bundle.sh" | docker-compose exec -T "${options[@]}" -e YARD_MODE="$mode" \
      -e YARD_SHA="$expected_sha" -e YARD_WINDOW="$nonce" php php -d display_errors=0 2>/dev/null) || rc=$?
  if [[ "$output" =~ ^YARD_STOP\ [a-z]+\ [0-9]+\ (guard|[A-Z0-9]{5})$ ]]; then echo "$output"; fi
  [[ "$rc" == 0 && "$output" == "$2" ]] || return 1
  echo "$output"
}
yard_task preview 'YARD_PREVIEW 5 41 23 14 4 15 3 45 450'
echo '[yard] verified local recovery point, old release and plan'
# The old release can be reopened on drain failure. Never reopen on an uncertain DB outcome.
activated=false
restore_writers() {
  [[ "$(cat "$control/paused")" == "$nonce" && "$(cat "$control/world-release.pending")" == "$expected_sha" ]] || return 1
  rm -- "$control/paused" || return 1
  flock -u 9 || return 1
  docker start "$worker" "$socket" >/dev/null || return 1
  docker-compose exec -T php service cron start </dev/null >/dev/null || return 1
  sleep 2
  [[ "$(running "$worker")" == true && "$(running "$socket")" == true ]] || return 1
  docker-compose exec -T php service cron status </dev/null >/dev/null || return 1
  healthy || return 1
  rm -- "$control/world-release.pending"
  echo '[yard] admission open, worker socket cron and API healthy'
}
yard_exit() {
  local rc=$?
  trap - EXIT
  if [[ "$rc" != 0 && "$activated" == false && "$(git rev-parse HEAD)" == "$base" && -f "$control/paused" ]]; then
    restore_writers || echo '::error::Check original writer services'
  fi
  exit "$rc"
}
exec 9<"$control/writers.lock"
trap yard_exit EXIT
(umask 022; set -C; printf '%s\n' "$expected_sha" > "$control/world-release.pending"; printf '%s\n' "$nonce" > "$control/paused")
docker stop --time 180 "$worker" >/dev/null
docker stop --time 20 "$socket" >/dev/null
docker-compose exec -T php service cron stop </dev/null >/dev/null
[[ "$(running "$worker")" == false && "$(running "$socket")" == false ]]
docker-compose exec -T php sh < deploy/php-drain.sh
flock -x -w 180 9
[[ "$(stat -Lc '%d:%i' /proc/self/fd/9)" == "$(stat -Lc '%d:%i' "$control/writers.lock")" ]]
echo '[yard] drained; stopped worker socket cron; exclusive writer lease'
yard_task preview 'YARD_PREVIEW 5 41 23 14 4 15 3 45 450'
git merge --ff-only "$expected_sha" >/dev/null
activated=true
[[ "$(git rev-parse HEAD)" == "$expected_sha" && "$(sha256sum docker-compose.yaml)" == "$compose_checksum" ]]
docker-compose exec -T -e WORLD_RELEASE=confirmed-production-checkout -e WORLD_PRODUCTION_UPGRADE=confirmed-production-checkout \
    php php /web/yii2/yii release/world-update 0 </dev/null >/dev/null 2>&1
echo '[yard] world migration complete, profile retained'
yard_task apply 'YARD_APPLIED 14 4 18'
docker-compose exec -T php sh < deploy/php-drain.sh
yard_task verify 'YARD_VERIFIED 41 0 0 151 23 45 450'
healthy
restore_writers
trap - EXIT
python3 -B deploy/postgresql/environment.py verify-live "$expected_sha" >/dev/null </dev/null
echo "[yard] confirmed production $expected_sha"
