#!/usr/bin/env bash
# Test releases reuse a verified installation; changed installers retain the full path.
set -Eeuo pipefail
cd /var/code/ablaki
[[ "$(pwd -P)" = /var/code/ablaki ]]
[[ "$(git symbolic-ref --quiet --short HEAD)" = test ]]
[[ -f .env && ! -L .env && -w .env ]]
profile_mode=${1:-changed}
profile_author=${2:-fedornabilkin}
[[ "$profile_mode" = changed || "$profile_mode" = preserve || "$profile_mode" = publish ]]
[[ "$profile_author" =~ ^[A-Za-z0-9_.@-]{1,150}$ ]]
deploy_root=/opt/ablaki-backend-test
exec 9>"$deploy_root/world-setup.lock"
flock -n 9
umask 077
pending="$deploy_root/world-activation.pending"
marker="$deploy_root/world-installation.sha256"
profile_marker="$deploy_root/world-profile.sha256"
worker=ablaki-world-worker-test
world=false
[[ ! -f yii2/common/modules/world/Module.php ]] || world=true
inputs=$(git ls-files -z -- 'yii2/console/*migrations/*.php' 'yii2/console/controllers/*SetupController.php' 'yii2/common/modules/*/commands/*SetupController.php' 'yii2/common/modules/world/models/domain/*Setup.php' 'yii2/common/modules/world/models/domain/*Catalog.php' 'yii2/common/modules/world/models/domain/WorldSeeder.php' 'yii2/common/modules/world/models/domain/TestWorldDefaults.php' 'yii2/common/modules/world/models/domain/DefaultTreasuryPolicy.php' 'yii2/common/modules/world/models/migration/*.php' 'yii2/common/modules/world/data/*.php' 'yii2/common/modules/craft/data/*' 'yii2/common/modules/world/modules/craft/data/*' 'yii2/common/modules/world/models/domain/WorldFlags.php' 'yii2/common/modules/world/models/RegistryConfiguration.php' 'yii2/common/modules/world/modules/craft/models/domain/Storage*.php' 'yii2/common/modules/world/modules/economy/models/domain/Wallet*.php' 'yii2/common/config/*.php' 'yii2/console/config/*.php' 'yii2/composer.lock' | sort -z | xargs -0 sha256sum)
fingerprint=$(printf '%s\n' "$inputs" | sha256sum | cut -d' ' -f1)
previous=$fingerprint
if [[ -n "${TEST_PREVIOUS_LOCK:-}" ]]; then
  [[ "$TEST_PREVIOUS_LOCK" =~ ^[0-9a-f]{64}$ ]]
  previous=$(printf '%s\n' "$inputs" | sed "s|^[0-9a-f]*  yii2/composer.lock$|$TEST_PREVIOUS_LOCK  yii2/composer.lock|" | sha256sum | cut -d' ' -f1)
fi
cli_report=$(mktemp -d)
trap 'rm -rf -- "$cli_report"' EXIT
cli() {
  local status source sqlstate migration
  if docker-compose run --rm --no-deps -T --entrypoint php -e WORLD_INSTALL=confirmed-world-install -e WORLD_TEST_SETUP=confirmed-test-checkout -e WORLD_TEST_MODE=1 php /web/yii2/yii "$@" </dev/null >"$cli_report/out" 2>"$cli_report/err"; then
    status=0
  else
    status=$?
  fi
  cat "$cli_report/out"
  cat "$cli_report/err" >&2
  if (( status != 0 )) && [[ ${readiness_probe:-false} != true ]]; then
    # Keep SQL, row values and exception messages out of public check annotations.
    source=$(grep -hEo '(common|console)/[a-zA-Z0-9_/-]+\.php[:(][0-9]+' "$cli_report/err" "$cli_report/out" | head -1 || true)
    sqlstate=$(grep -hEo 'SQLSTATE\[[0-9A-Z]{5}\]' "$cli_report/err" "$cli_report/out" | head -1 || true)
    migration=$(sed -nE 's/^\*\*\* applying (m[0-9]{6}_[0-9]{6}_[a-z0-9_]+)$/\1/p' "$cli_report/out" | tail -1)
    printf '::error title=Test world command::%s exited %s %s %s %s\n' "$1" "$status" "$source" "$sqlstate" "$migration" >&2
  fi
  return "$status"
}
stop_worker() {
  if docker container inspect "$worker" >/dev/null 2>&1; then
    [[ "$(docker inspect -f '{{index .Config.Labels "ablaki.world.worker"}}' "$worker")" = test ]]
    docker stop --time 60 "$worker"
    docker rm "$worker"
  fi
}
trap 'status=$?; printf "::error title=Test world readiness::world-open-test.sh line %s (exit %s). Installation checkpoints retained.\n" "$LINENO" "$status" >&2' ERR
setup=true
resume_checked=false
# This interrupted test install reported the completed account backfill,
# active storage/wallet and all flags before its CLI failed on exit. Verify
# from fresh processes under the activation lock. Never infer readiness from
# the log or remove the marker until all ordinary checks, including HTTP, pass.
paused=a56229ef1808a1432248efbe44d95f3c8276210f
if [[ "$(git rev-parse HEAD^1)" = "$paused" ]]; then
  git diff --quiet "$paused" HEAD -- . ':!deploy/public-check.sh' ':!deploy/world-open-test.sh' ':!deploy/tests/pipeline.sh'
  if [[ -f "$pending" && ! -L "$pending" ]]; then
    [[ "$world" = true && -f "$deploy_root/postgresql16/active" ]]
    grep -Fxq 'WORLD_SOCKET_WAKE_HOST=world-socket' .env
    for name in WORLD_READ WORLD_WRITE STORAGE_V2 ECONOMY_TICK WORLD_WORKER WORLD_TEST_MODE; do
      grep -Fxq "$name=1" .env
    done
    # The interrupted test release never reached the normal, separate Telegram installer.
    # Check the world first. Only the pinned checkout can run the restartable allowlist here.
    cli release/test-state
    docker-compose run --rm --no-deps -T --entrypoint php -e TELEGRAM_AUTH_INSTALL=confirmed-test-checkout php /web/yii2/yii telegram-auth/install </dev/null
    cli release/migration-status
    cli release/test-state
    resume_checked=true
    printf '[test-release] Pending channel activation verified independently; continuing with profile, worker and service checks\n'
  else
    # A healthy repeat never enters the recovery path.
    [[ ! -e "$pending" && -f "$marker" && "$(cat "$marker")" = "$fingerprint" ]]
  fi
fi
# This test transition adds exactly one nullable field to an already installed world.
# Reject other installer changes and never fall through to a full installation on failure.
camp_upgrade=false
# On an existing test installation only the reviewed additive DDL may run.
space_upgrade=false
if [[ "${3:-}" = 9ff554ea3adae5d236f16f4059ac09f8a7b1fae1 ]]; then
  [[ "$world" = true && -f "$deploy_root/postgresql16/active" && ! -e "$pending" && -f "$marker" && -z "${TEST_PREVIOUS_LOCK:-}" ]]
  grep -Fxq 'WORLD_SOCKET_WAKE_HOST=world-socket' .env
  previous=$(printf '%s\n' "$inputs" | grep -vF '  yii2/console/world-migrations/m270102_181000_world_space_v1.php' | sha256sum | cut -d' ' -f1)
  [[ "$(cat "$marker")" = "$previous" || "$(cat "$marker")" = "$fingerprint" ]]
  [[ "$profile_mode" != publish ]]
  if [[ -f "$profile_marker" ]]; then
    [[ "$(cat "$profile_marker")" = "$(sha256sum yii2/common/modules/world/data/economy/closed-test-v1.json | cut -d' ' -f1)" ]]
  fi
  space_upgrade=true
  cli release/test-space
fi
estate_upgrade=false
if [[ "${3:-}" = 0e57ef2e15a9a05cc70c3e8ef40f28b0b36b70b1 ]]; then
  [[ "$world" = true && -f "$deploy_root/postgresql16/active" && ! -e "$pending" && -f "$marker" && -z "${TEST_PREVIOUS_LOCK:-}" ]]
  grep -Fxq 'WORLD_SOCKET_WAKE_HOST=world-socket' .env
  previous=$(printf '%s\n' "$inputs" | grep -vF '  yii2/console/world-migrations/m270102_030000_estate_receipts.php' | sha256sum | cut -d' ' -f1)
  [[ "$(cat "$marker")" = "$previous" || "$(cat "$marker")" = "$fingerprint" ]]
  estate_upgrade=true
  cli release/test-estate
fi
aid_upgrade=false
if [[ "${3:-}" = d13eb5bd756ced89070bb2e81b6b680cef4bc5fa ]]; then
  [[ "$world" = true && -f "$deploy_root/postgresql16/active" && ! -e "$pending" && -f "$marker" && -z "${TEST_PREVIOUS_LOCK:-}" ]]
  grep -Fxq 'WORLD_SOCKET_WAKE_HOST=world-socket' .env
  previous=$(printf '%s\n' "$inputs" | grep -vF '  yii2/console/world-migrations/m270102_020000_district_aid.php' | sha256sum | cut -d' ' -f1)
  [[ "$(cat "$marker")" = "$previous" || "$(cat "$marker")" = "$fingerprint" ]]
  aid_upgrade=true
  cli release/test-aid
fi
freight_upgrade=false
if [[ "${3:-}" = 4628a60aefd25ee4610fdfd96525026e0af0ba48 ]]; then
  [[ "$world" = true && -f "$deploy_root/postgresql16/active" && ! -e "$pending" && -f "$marker" && -z "${TEST_PREVIOUS_LOCK:-}" ]]
  grep -Fxq 'WORLD_SOCKET_WAKE_HOST=world-socket' .env
  previous=$(printf '%s\n' "$inputs" | grep -vF '  yii2/console/world-migrations/m270102_010000_district_freight.php' | sha256sum | cut -d' ' -f1)
  [[ "$(cat "$marker")" = "$previous" || "$(cat "$marker")" = "$fingerprint" ]]
  freight_upgrade=true
  cli release/test-freight
fi
cargo_upgrade=false
if [[ "${3:-}" = 1ff58bc02234932b7fa45ec820a526bfce24b868 ]]; then
  [[ "$world" = true && -f "$deploy_root/postgresql16/active" && ! -e "$pending" && -f "$marker" && -z "${TEST_PREVIOUS_LOCK:-}" ]]
  grep -Fxq 'WORLD_SOCKET_WAKE_HOST=world-socket' .env
  previous=$(printf '%s\n' "$inputs" | grep -vF '  yii2/console/world-migrations/m270101_210000_drying_cargo.php' | sha256sum | cut -d' ' -f1)
  [[ "$(cat "$marker")" = "$previous" || "$(cat "$marker")" = "$fingerprint" ]]
  cargo_upgrade=true
  cli release/test-cargo
fi
reserve_upgrade=false
if [[ "${3:-}" = d76229d2c95cf61970142fc309eb07bc3cf1691f ]]; then
  [[ "$world" = true && -f "$deploy_root/postgresql16/active" && ! -e "$pending" && -f "$marker" && -z "${TEST_PREVIOUS_LOCK:-}" ]]
  grep -Fxq 'WORLD_SOCKET_WAKE_HOST=world-socket' .env
  previous=$(printf '%s\n' "$inputs" | grep -vF '  yii2/console/world-migrations/m270101_200000_canteen_reserve.php' | sha256sum | cut -d' ' -f1)
  [[ "$(cat "$marker")" = "$previous" || "$(cat "$marker")" = "$fingerprint" ]]
  reserve_upgrade=true
  cli release/test-reserve
fi
pantry_upgrade=false
if [[ "${3:-}" = a8f896afc3fbf9f197ee2610e72d8d6c8858d08e ]]; then
  [[ "$world" = true && -f "$deploy_root/postgresql16/active" && ! -e "$pending" && -f "$marker" && -z "${TEST_PREVIOUS_LOCK:-}" ]]
  grep -Fxq 'WORLD_SOCKET_WAKE_HOST=world-socket' .env
  previous=$(printf '%s\n' "$inputs" | grep -vF '  yii2/console/world-migrations/m270101_180000_paid_root_units.php' | grep -vF '  yii2/console/world-migrations/m270101_190000_dry_pantry.php' | sha256sum | cut -d' ' -f1)
  [[ "$(cat "$marker")" = "$previous" || "$(cat "$marker")" = "$fingerprint" ]]
  pantry_upgrade=true
  cli release/test-pantry
fi
haul_upgrade=false
if [[ "${3:-}" = 3bd6921d01bc230b02d2142bd928f01f995c5bed ]]; then
  [[ "$world" = true && -f "$deploy_root/postgresql16/active" && ! -e "$pending" && -f "$marker" && -z "${TEST_PREVIOUS_LOCK:-}" ]]
  grep -Fxq 'WORLD_SOCKET_WAKE_HOST=world-socket' .env
  previous=$(printf '%s\n' "$inputs" | grep -vF '  yii2/console/world-migrations/m270101_170000_canteen_trip.php' | sha256sum | cut -d' ' -f1)
  [[ "$(cat "$marker")" = "$previous" || "$(cat "$marker")" = "$fingerprint" ]]
  haul_upgrade=true
  cli release/test-canteen-trip
fi
canteen_upgrade=false
if [[ "${3:-}" = 72c0357e495054cdb282310f5351f68e5ed42aea ]]; then
  [[ "$world" = true && -f "$deploy_root/postgresql16/active" && ! -e "$pending" && -f "$marker" && -z "${TEST_PREVIOUS_LOCK:-}" ]]
  grep -Fxq 'WORLD_SOCKET_WAKE_HOST=world-socket' .env
  previous=$(printf '%s\n' "$inputs" | grep -vF '  yii2/console/world-migrations/m270101_160000_canteen_lots.php' | sha256sum | cut -d' ' -f1)
  [[ "$(cat "$marker")" = "$previous" || "$(cat "$marker")" = "$fingerprint" ]]
  canteen_upgrade=true
  cli release/test-canteen-lots
fi
walkpath_upgrade=false
if [[ "${3:-}" = 8de748fdd322b1299f8961a028df1b8796ca98e4 ]]; then
  [[ "$world" = true && -f "$deploy_root/postgresql16/active" && ! -e "$pending" && -f "$marker" && -z "${TEST_PREVIOUS_LOCK:-}" ]]
  grep -Fxq 'WORLD_SOCKET_WAKE_HOST=world-socket' .env
  previous=$(printf '%s\n' "$inputs" | grep -vF '  yii2/console/world-migrations/m261231_120000_walk_path.php' | sha256sum | cut -d' ' -f1)
  [[ "$(cat "$marker")" = "$previous" || "$(cat "$marker")" = "$fingerprint" ]]
  walkpath_upgrade=true
  cli release/test-walk-path
fi
discard_upgrade=false
if [[ "${3:-}" = 50314e2961d5b53a2b30988a7e319fe76e749962 ]]; then
  [[ "$world" = true && -f "$deploy_root/postgresql16/active" && ! -e "$pending" && -f "$marker" && -z "${TEST_PREVIOUS_LOCK:-}" ]]
  grep -Fxq 'WORLD_SOCKET_WAKE_HOST=world-socket' .env
  previous=$(printf '%s\n' "$inputs" | grep -vF '  yii2/console/world-migrations/m261230_191000_voluntary_discard.php' | sha256sum | cut -d' ' -f1)
  [[ "$(cat "$marker")" = "$previous" || "$(cat "$marker")" = "$fingerprint" ]]
  discard_upgrade=true
  cli release/test-discard
fi
if [[ "${3:-}" = 249897ff20f1f0cbff928d3edce3347629126ee8 ]]; then
  [[ "$world" = true && -f "$deploy_root/postgresql16/active" && ! -e "$pending" && -f "$marker" && -z "${TEST_PREVIOUS_LOCK:-}" ]]
  grep -Fxq 'WORLD_SOCKET_WAKE_HOST=world-socket' .env
  previous=$(printf '%s\n' "$inputs" | grep -vF '  yii2/console/world-migrations/m261229_080000_camp_survey.php' | sha256sum | cut -d' ' -f1)
  [[ "$(cat "$marker")" = "$previous" || "$(cat "$marker")" = "$fingerprint" ]]
  camp_upgrade=true
  cli release/test-camp-survey
fi
if [[ ! -e "$pending" && -f "$marker" && ( "$(cat "$marker")" = "$fingerprint" || "$(cat "$marker")" = "$previous" ) ]] && readiness_probe=true cli release/test-state; then
  setup=false
  printf '[test-release] Installation already current; no seed, backfill or application stop\n'
fi
if [[ ( "$space_upgrade" = true || "$haul_upgrade" = true || "$pantry_upgrade" = true || "$estate_upgrade" = true || "$aid_upgrade" = true || "$freight_upgrade" = true || "$cargo_upgrade" = true || "$reserve_upgrade" = true ) && "$setup" != false ]]; then
  echo '::error::Incremental upgrade requires a healthy test installation'
  exit 1
fi
if [[ "$canteen_upgrade" = true && "$setup" != false ]]; then
  echo '::error::Canteen upgrade requires a healthy test installation'
  exit 1
fi
if [[ "$walkpath_upgrade" = true && "$setup" != false ]]; then
  echo '::error::Walk upgrade requires a healthy test installation'
  exit 1
fi
if [[ "$discard_upgrade" = true && "$setup" != false ]]; then
  echo '::error::Ground upgrade requires a healthy test installation'
  exit 1
fi
if [[ "$camp_upgrade" = true && "$setup" != false ]]; then
  echo '::error::Updated camp maps require a healthy installation' >&2
  exit 1
fi
if [[ -n "${TEST_PREVIOUS_LOCK:-}" ]]; then
  # A dependency patch cannot trigger reinstallation, stop writers or change the environment.
  [[ "$setup" = false ]] && grep -Fxq 'WORLD_SOCKET_WAKE_HOST=world-socket' .env || {
    echo '::error::Live test installation or socket configuration needs attention' >&2
    exit 1
  }
fi
# Add missing camp rights once, only on the already migrated test world. Never reinstall on failure.
if [[ "${3:-}" = 77b52ce99250788378fa0e6d3d866a777ebf740f ]]; then
  [[ "$setup" = false && "$world" = true && -f "$deploy_root/postgresql16/active" && ! -e "$pending" && -z "${TEST_PREVIOUS_LOCK:-}" ]]
  grep -Fxq 'WORLD_SOCKET_WAKE_HOST=world-socket' .env
  cli release/test-survey-grants apply
fi
# Only the pre-existing, migrated test world. Retrying adds only missing cells.
if [[ "${3:-}" = f1422d3928c968ad36e9bca19d9778d001150f68 ]]; then
  [[ "$setup" = false && "$world" = true && -f "$deploy_root/postgresql16/active" && ! -e "$pending" && -z "${TEST_PREVIOUS_LOCK:-}" ]]
  grep -Fxq 'WORLD_SOCKET_WAKE_HOST=world-socket' .env
  cli release/test-interiors apply
fi
# A terrain-only release must never take test offline or run a fresh installer.
refresh_terrain=false
if [[ "${3:-}" = a2df5940e49fa96c23c44a438613c0fbff7d59be ]]; then
  [[ "$setup" = false && "$world" = true && ! -e "$pending" && -f "$deploy_root/postgresql16/active" ]]
  grep -Fxq 'WORLD_SOCKET_WAKE_HOST=world-socket' .env
  refresh_terrain=true
fi
socket_env_changed=false
if ! grep -Fxq 'WORLD_SOCKET_WAKE_HOST=world-socket' .env; then
  sed -i '/^WORLD_SOCKET_WAKE_HOST=/d' .env
  printf '\nWORLD_SOCKET_WAKE_HOST=world-socket\n' >> .env
  socket_env_changed=true
fi
if [[ "$setup" = true && "$resume_checked" = false ]]; then
  touch "$pending"
  stop_worker
  docker-compose stop -t 60 nginx php
  for name in WORLD_READ WORLD_WRITE STORAGE_V2 ECONOMY_TICK WORLD_WORKER WORLD_TEST_MODE; do
    sed -i "/^${name}=/d" .env
    printf '\n%s=1\n' "$name" >> .env
  done
  cli release/test-install
fi
# The space transition checks live state above and below. Do not invoke
# installers for achievements, profiles or NPC infrastructure on this release.
if [[ "$world" = true && "$space_upgrade" = false ]]; then
  profile_hash=$(sha256sum yii2/common/modules/world/data/economy/closed-test-v1.json | cut -d' ' -f1)
  apply=0
  if [[ "$profile_mode" = publish || ( "$profile_mode" = changed && -f "$profile_marker" && "$(cat "$profile_marker")" != "$profile_hash" ) ]]; then apply=1; fi
  cli release/test-profile "$apply" "$profile_author"
  cli release/test-npc "$profile_author"
  if [[ "$refresh_terrain" = true ]]; then cli release/test-terrain; fi
  # Only the release following the verified, read-only country funding preflight.
  if [[ "$setup" = false && "${3:-}" = fa12accdf9504c4a7c6bf6d94a09a8114e40f961 ]]; then
    cli release/test-country-capital
  fi
  printf '%s\n' "$profile_hash" > "$profile_marker.new"
  mv -- "$profile_marker.new" "$profile_marker"
fi
if [[ "$setup" = true || "$socket_env_changed" = true ]]; then
  docker-compose up -d --no-deps php nginx
fi
if [[ "$setup" = true && "$world" = true ]]; then cli release/test-worker 200; fi
if [[ "$world" = true ]]; then
  loop_hash=$(sha256sum yii2/console/world-worker-loop.sh | cut -d' ' -f1)
  php_id=''
  for candidate in $(docker-compose ps -q php); do
    oneoff=$(docker inspect -f '{{index .Config.Labels "com.docker.compose.oneoff"}}' "$candidate")
    [[ "$oneoff" != True && "$oneoff" != true ]] || continue
    [[ -z "$php_id" ]]
    php_id=$candidate
  done
  [[ -n "$php_id" ]]
  image=$(docker inspect -f '{{.Image}}' "$php_id")
  expected="$image|true|$loop_hash"
  actual=''
  if docker container inspect "$worker" >/dev/null 2>&1; then
    [[ "$(docker inspect -f '{{index .Config.Labels "ablaki.world.worker"}}' "$worker")" = test ]]
    actual=$(docker inspect -f '{{.Image}}|{{.State.Running}}|{{index .Config.Labels "ablaki.world.worker.loop"}}' "$worker")
  fi
  if [[ "$actual" != "$expected" || "$socket_env_changed" = true ]]; then
    stop_worker
    docker-compose run -d --no-deps --name "$worker" --label ablaki.world.worker=test --label "ablaki.world.worker.loop=$loop_hash" --entrypoint /bin/sh php /web/yii2/console/world-worker-loop.sh
    docker update --restart unless-stopped "$worker" >/dev/null
  fi
  [[ "$(docker inspect -f '{{.State.Running}}' "$worker")" = true ]]
fi
cli release/test-state > "$deploy_root/world-release-state.json.new"
mv -- "$deploy_root/world-release-state.json.new" "$deploy_root/world-release-state.json"
port=$(docker-compose port nginx 80)
port=${port##*:}
[[ "$port" =~ ^[0-9]+$ ]]
api="http://127.0.0.1:$port"
curl --fail --silent --show-error --connect-timeout 2 --max-time 5 "$api/v1/stat" -o "$deploy_root/api-smoke.json"
grep -q '"users"' "$deploy_root/api-smoke.json"
status=$(curl --silent --show-error --connect-timeout 2 --max-time 5 --request POST --header 'Content-Type: application/json' --data '{}' --output "$deploy_root/login-smoke.json" --write-out '%{http_code}' "$api/login")
[[ "$status" = 401 ]]
printf '%s\n' "$fingerprint" > "$marker.new"
mv -- "$marker.new" "$marker"
rm -f -- "$pending"
trap - ERR
printf '[test-release] READY %s; API/login, schema, profile and worker checked\n' "$(git rev-parse HEAD)"
cat "$deploy_root/world-release-state.json"
