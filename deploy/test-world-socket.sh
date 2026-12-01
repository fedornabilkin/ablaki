#!/usr/bin/env bash
set -Eeuo pipefail

cd /var/code/ablaki
[[ "$(pwd -P)" = /var/code/ablaki && "$(git symbolic-ref --quiet --short HEAD)" = test ]]
[[ "$1" =~ ^[0-9a-f]{40}$ && "$(git rev-parse HEAD)" = "$1" ]]
exec 9>/opt/ablaki-backend-test/world-socket.lock
flock -w 30 9

# Use the live PHP image, settings and checkout of this specific test installation.
php_id=''
for candidate in $(docker-compose ps -q php); do
  oneoff=$(docker inspect -f '{{index .Config.Labels "com.docker.compose.oneoff"}}' "$candidate")
  [[ "$oneoff" != True && "$oneoff" != true ]] || continue
  [[ -z "$php_id" ]]
  php_id=$candidate
done
[[ -n "$php_id" ]]
nginx_id=$(docker-compose ps -q nginx)
[[ -n "$nginx_id" ]]
network=''
for name in $(docker inspect -f '{{range $name, $value := .NetworkSettings.Networks}}{{println $name}}{{end}}' "$php_id"); do
  if docker inspect -f '{{range $name, $value := .NetworkSettings.Networks}}{{println $name}}{{end}}' "$nginx_id" | grep -Fxq "$name"; then
    [[ -z "$network" ]]
    network=$name
  fi
done
[[ -n "$network" ]]
base_image=$(docker inspect -f '{{.Config.Image}}' "$php_id")
[[ "$(docker image inspect -f '{{.Id}}' "$base_image")" = "$(docker inspect -f '{{.Image}}' "$php_id")" ]]
image=ablaki-world-socket-test
origin=http://94.250.251.94:3181
docker build --build-arg "PHP_IMAGE=$base_image" -t "$image" realtime
name=ablaki-world-socket-test
previous="$name-previous"
owns_socket() { [[ "$(docker inspect -f '{{index .Config.Labels "ablaki.world.socket"}}' "$1")" = test ]]; }
rollback() {
  if docker container inspect "$previous" >/dev/null 2>&1; then
    owns_socket "$previous" || return 1
    if docker container inspect "$name" >/dev/null 2>&1; then
      owns_socket "$name" || return 1
      docker rm -f "$name" >/dev/null
    fi
    docker rename "$previous" "$name"
    docker start "$name" >/dev/null
  fi
}
# Recover an interrupted rotation before starting another release.
rollback
trap 'rc=$?; if (( rc != 0 )); then rollback; fi' EXIT
# The gateway keeps a long-lived Yii process, so restart it when the application SHA changes.
if docker container inspect "$name" >/dev/null 2>&1; then
  owns_socket "$name"
  if [[ "$(docker inspect -f '{{index .Config.Labels "ablaki.source"}}|{{.Image}}|{{.State.Running}}' "$name")" != "$1|$(docker image inspect -f '{{.Id}}' "$image")|true" ]]; then
    docker rename "$name" "$previous"
    docker stop --time 10 "$previous"
  fi
fi
if ! docker container inspect "$name" >/dev/null 2>&1; then
  docker run -d --name "$name" --label ablaki.world.socket=test --label "ablaki.source=$1" \
    --restart unless-stopped --network "$network" --network-alias world-socket \
    --env-file .env --volumes-from "$php_id":ro \
    --mount "type=bind,src=$PWD/yii2/api/runtime,dst=/web/yii2/api/runtime" \
    --mount "type=bind,src=$PWD/yii2/console/runtime,dst=/web/yii2/console/runtime" \
    -e WORLD_SOCKET_LISTEN_HOST=0.0.0.0 -e "WORLD_SOCKET_ORIGINS=$origin" \
    -e WORLD_SOCKET_YII=/web/yii2/yii "$image" >/dev/null
fi
docker-compose exec -T nginx nginx -t
docker-compose exec -T nginx nginx -s reload
for attempt in {1..5}; do
  if docker exec "$name" node check-chronicle.mjs http://nginx "$origin"; then
    if docker container inspect "$previous" >/dev/null 2>&1; then
      owns_socket "$previous"
      docker rm "$previous" >/dev/null
    fi
    exit 0
  fi
  sleep 2
done
echo 'The test nginx did not return a guest WebSocket chronicle.' >&2
exit 1
