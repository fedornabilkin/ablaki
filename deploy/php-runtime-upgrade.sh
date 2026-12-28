#!/usr/bin/env bash
# A runtime change is explicit and resumable; ordinary code releases reuse the image.
set -Eeuo pipefail
repo=${1:?Repository path is required}
target=${2:?Deployment environment is required}
[[ "$target" = test || "$target" = production ]]
[[ "$repo" = /* && "$repo" != / && -d "$repo/.git" ]]
cd "$repo"
repo=$(pwd -P)
required=8.3.36
state="$repo/.php-runtime-upgrade"
mkdir -p "$state"
exec 8>"$state/upgrade.lock"
flock -n 8
inputs=$(sha256sum docker/php/Dockerfile docker/php/runtime.ini docker/php/security-fpm.conf docker/php/entrypoint.sh docker/composer/Dockerfile docker/composer/entrypoint.sh yii2/composer.json yii2/composer.lock)
fingerprint=$(printf '%s\n' "$inputs" | sha256sum | cut -d' ' -f1)
service_container() {
  local ids candidate oneoff selected=''
  ids=$(docker-compose ps -q "$1") || return
  for candidate in $ids; do
    oneoff=$(docker inspect -f '{{index .Config.Labels "com.docker.compose.oneoff"}}' "$candidate") || return
    [[ "$oneoff" != True && "$oneoff" != true ]] || continue
    [[ -z "$selected" ]] || { printf 'Multiple primary containers for service %s\n' "$1" >&2; return 1; }
    selected=$candidate
  done
  printf '%s\n' "$selected"
}
php_id=$(service_container php)
old_image=''; old_ref=''; old_running=false; nginx_running=false; worker_running=false
if [[ -n "$php_id" ]]; then
  old_image=$(docker inspect -f '{{.Image}}' "$php_id")
  old_ref=$(docker inspect -f '{{.Config.Image}}' "$php_id")
  old_running=$(docker inspect -f '{{.State.Running}}' "$php_id")
  [[ -n "$old_ref" && "$old_ref" != sha256:* ]]
  version=$(docker run --rm --network none --entrypoint php "$old_image" -r 'echo PHP_VERSION;')
  if [[ "$version" = "$required" && -f "$state/active" && "$(cat "$state/active")" = "$fingerprint" && -f yii2/vendor/autoload.php ]]; then
    printf '[php-runtime] PHP %s and locked dependencies are already active\n' "$version"
    exit 0
  fi
fi
nginx_id=$(service_container nginx)
if [[ -n "$nginx_id" ]]; then nginx_running=$(docker inspect -f '{{.State.Running}}' "$nginx_id"); fi
worker='ablaki-world-worker-test'
if [[ "$target" = test ]] && docker container inspect "$worker" >/dev/null 2>&1; then
  [[ "$(docker inspect -f '{{index .Config.Labels "ablaki.world.worker"}}' "$worker")" = test ]]
  worker_running=$(docker inspect -f '{{.State.Running}}' "$worker")
fi
live=false
previous_lock=${3:-}
previous_manifest=${4:-}
if [[ "$target" = test ]]; then previous_lock=${TEST_PREVIOUS_LOCK:-}; fi
if [[ -n "$previous_lock" ]]; then
  # A dependency-only update must reuse the running PHP image and all other inputs.
  [[ "$previous_lock" =~ ^[0-9a-f]{64}$ && "$old_running" = true && "$nginx_running" = true && "$version" = "$required" ]]
  previous_inputs=$inputs
  if [[ "$target" = production && -n "$previous_manifest" ]]; then
    [[ "$previous_manifest" =~ ^[0-9a-f]{64}$ ]]
    previous_inputs=$(printf '%s\n' "$inputs" | sed "s|^[0-9a-f]*  yii2/composer\.json$|$previous_manifest  yii2/composer.json|")
  fi
  previous=$(printf '%s\n' "$previous_inputs" | sed "s|^[0-9a-f]*  yii2/composer.lock$|$previous_lock  yii2/composer.lock|" | sha256sum | cut -d' ' -f1)
  [[ -f "$state/active" && "$(cat "$state/active")" = "$previous" && -f yii2/vendor/autoload.php ]] || {
    echo '::error::The active PHP runtime does not match the previous release' >&2
    exit 1
  }
  live=true
elif [[ "$target" = production && -f /opt/ablaki-backend/postgresql/active16 ]]; then
  echo '::error::A running production site requires a live runtime upgrade' >&2
  exit 1
else
  docker-compose build --pull php composer
fi
backup="$state/$(date -u '+%Y%m%dT%H%M%SZ')-$$"
[[ "$backup" = "$repo/.php-runtime-upgrade/"* && ! -e "$backup" ]]
mkdir -p "$backup"
printf '%s\n' "$old_image" > "$backup/image-id"
printf '%s\n' "$old_ref" > "$backup/image-reference"
[[ ! -L yii2/vendor ]]
writers_stopped=false; vendor_moved=false; exchanged=false
rollback() {
  code=$?
  trap - ERR
  set +e
  printf '::error::PHP runtime upgrade failed; restoring the previous image and vendor\n' >&2
  if [[ "$exchanged" = true ]]; then
    python3 -B deploy/exchange-vendor.py "$backup/staged-vendor" || printf '::error::Cannot restore previous vendor\n' >&2
  fi
  if [[ "$writers_stopped" = true ]]; then
    docker-compose stop -t 60 php
    [[ ! -e yii2/vendor ]] || mv -- yii2/vendor "$backup/failed-vendor"
    [[ "$vendor_moved" != true ]] || mv -- "$backup/vendor" yii2/vendor
    if [[ -n "$old_image" && -n "$old_ref" && "$old_ref" != sha256:* ]]; then docker tag "$old_image" "$old_ref"; fi
    [[ "$old_running" != true ]] || docker-compose up -d --no-deps php
    [[ "$nginx_running" != true ]] || docker-compose up -d --no-deps nginx
    [[ "$worker_running" != true ]] || docker start "$worker"
  fi
  printf 'Runtime rollback assets retained at %s\n' "$backup" >&2
  exit "$code"
}
trap rollback ERR
# The operator may have umask 077. Preserve the running app's read permissions
# on the vendor copy without relaxing the parent backup or any other files.
(
  umask 022
  mkdir "$backup/staged-vendor"
  if [[ "$live" = true ]]; then cp -R yii2/vendor/. "$backup/staged-vendor/"; fi
)
staged_mount="$backup/staged-vendor:/web/yii2/vendor"
options=(install --no-interaction --prefer-dist --no-progress --optimize-autoloader)
if [[ "$target" = production ]]; then options+=(--no-dev); fi
# Prepare the complete vendor in a private mount while the old application runs.
docker-compose run --rm --no-deps -T -v "$staged_mount" -e COMPOSER_ALLOW_SUPERUSER=1 --entrypoint composer php "${options[@]}"
docker-compose run --rm --no-deps -T -v "$staged_mount" --entrypoint composer php check-platform-reqs
docker-compose run --rm --no-deps -T -v "$staged_mount" --entrypoint php php -r 'require "/web/yii2/vendor/autoload.php"; if (PHP_VERSION !== "8.3.36" || ini_get("session.upload_progress.enabled") !== "0") exit(1); foreach (["pdo_pgsql","intl","gd","mbstring","zip"] as $extension) if (!extension_loaded($extension)) exit(1);'
if [[ "$live" = true ]]; then
  verify_yii='require "vendor/autoload.php"; require "vendor/yiisoft/yii2/Yii.php"; foreach (json_decode(file_get_contents("composer.lock"), true)["packages"] as $p) if ($p["name"] === "yiisoft/yii2") exit(Yii::getVersion() === ltrim($p["version"], "v") ? 0 : 1); exit(1);'
  if [[ "$target" = production && -n "$previous_manifest" ]]; then
    verify_yii='require_once "vendor/autoload.php"; if (!class_exists("yii\\symfonymailer\\Mailer") || class_exists("Swift_Mailer") || version_compare(Composer\InstalledVersions::getVersion("egulias/email-validator"), "4.0.6", "<")) exit(1); '$verify_yii
  fi
  docker-compose run --rm --no-deps -T --user www-data -v "$staged_mount" --entrypoint php php -r "$verify_yii"
  if [[ "$target" = production ]]; then
    docker-compose run --rm --no-deps -T -v "$staged_mount" --entrypoint php php /web/yii2/yii release/migration-status >/dev/null
  else
    docker-compose run --rm --no-deps -T -v "$staged_mount" --entrypoint php \
      -e WORLD_INSTALL=confirmed-world-install -e WORLD_TEST_SETUP=confirmed-test-checkout -e WORLD_TEST_MODE=1 \
      php /web/yii2/yii release/test-state >/dev/null
  fi
  python3 -B deploy/exchange-vendor.py "$backup/staged-vendor"
  exchanged=true
  docker-compose exec -T --user www-data php php -r "$verify_yii"
  port=$(docker-compose port nginx 80)
  curl --fail --silent --show-error --max-time 10 "http://127.0.0.1:${port##*:}/v1/stat" |
    python3 -c 'import json,sys; data=json.load(sys.stdin); sys.exit(0 if isinstance(data,dict) and "users" in data else 1)'
  printf '%s\n' "$fingerprint" > "$state/active.new"
  mv -- "$state/active.new" "$state/active"
  trap - ERR
  printf '[php-runtime] Live vendor update verified. Previous vendor retained at %s/staged-vendor\n' "$backup"
  exit 0
fi
writers_stopped=true
if [[ "$worker_running" = true ]]; then docker stop --time 60 "$worker"; fi
docker-compose stop -t 60 nginx php composer
if [[ -d yii2/vendor ]]; then mv -- yii2/vendor "$backup/vendor"; vendor_moved=true; fi
mv -- "$backup/staged-vendor" yii2/vendor
if [[ "$target" = test && "$repo" = /var/code/ablaki && -f /opt/ablaki-backend-test/world-activation.pending ]]; then
  printf '[php-runtime] Keeping application writers stopped until world activation resumes\n'
else
  docker-compose up -d --no-deps php
  docker-compose exec -T php php -r 'exit(PHP_VERSION === "8.3.36" ? 0 : 1);'
  ready=false
  for attempt in {1..60}; do
    if docker-compose exec -T php php -r '$socket = @fsockopen("127.0.0.1", 9000); if (!$socket) exit(1); fclose($socket);'; then ready=true; break; fi
    sleep 2
  done
  [[ "$ready" = true ]]
fi
printf '%s\n' "$fingerprint" > "$state/active.new"
mv -- "$state/active.new" "$state/active"
trap - ERR
printf '[php-runtime] PHP %s installed; previous image/vendor retained at %s\n' "$required" "$backup"
# The established deploy wrapper opens nginx; test activation recreates its worker.
