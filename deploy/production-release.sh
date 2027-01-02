#!/usr/bin/env bash
# Ordinary releases never initialize the world or replay financial conversions.
set -Eeuo pipefail
trap 'printf "::error::Production release stopped at line %s (exit %s).\n" "$LINENO" "$?" >&2' ERR
expected_sha=${1:?Checked SHA required}
base=${2:-}
# Owner decision, 31 Dec 2026 16:59 MSK. Waives only the off-host copy
# for this pair. The distinct receipt records approval time, never a backup.
proof=${3:-}
economy=owner-20270102-$expected_sha
exception=owner-20261231-$expected_sha
[[ $# -le 2 || ( $# -eq 3 && ( "$proof" =~ ^[1-9][0-9]{9}$ || "$proof" = "$exception" || "$proof" = "$economy" ) ) ]]
[[ "$expected_sha" =~ ^[a-f0-9]{40}$ && ( -z "$base" || "$base" =~ ^[a-f0-9]{40}$ ) ]]
repo=/var/www/api.ablakin.ru
cd "$repo"
[[ "$(pwd -P)" = "$repo" && ! -L "$repo" ]]
git() { command git -c safe.directory="$repo" "$@"; }
[[ "$(git symbolic-ref --short HEAD)" = master ]]
control="$repo/yii2/common/runtime/financial-maintenance"
[[ -s "$control/completed" && -s "$control/world-activation-verified.json" && -s "$control/rating-precision-verified.json" ]]
[[ ! -L "$control" && ! -L "$control/paused" && ! -L "$control/world-release.pending" && ! -e "$control/rating-precision.pending" && ! -e "$control/world-activation.pending" ]]
if [[ -e "$control/paused" || -e "$control/world-release.pending" ]]; then
  [[ -f "$control/world-release.pending" && "$(cat "$control/world-release.pending")" =~ ^[a-f0-9]{40}$ ]]
fi
exec 8>"$control/operator.lock"
flock -n 8
git diff --cached --quiet
# The PHP entrypoint normalizes runtime permissions. Restore only Git's mode
# for these tracked sentinels, and only when their canonical content is unchanged.
for sentinel in yii2/api/runtime/.gitignore yii2/backend/runtime/.gitignore yii2/frontend/runtime/.gitignore; do
  [[ -f "$sentinel" && ! -L "$sentinel" ]] || continue
  if ! git diff --quiet -- "$sentinel"; then
    [[ "$(git hash-object --path="$sentinel" "$sentinel")" = "$(git rev-parse "HEAD:$sentinel")" ]]
    mode=$(git ls-files -s -- "$sentinel" | cut -d' ' -f1)
    case "$mode" in 100644) chmod 644 "$sentinel" ;; 100755) chmod 755 "$sentinel" ;; *) exit 1 ;; esac
    printf '[production-release] Restored unchanged runtime sentinel mode: %s\n' "$sentinel"
  fi
done
changes=$(git status --porcelain --untracked-files=no)
[[ -z "$changes" || "$changes" = ' M docker-compose.yaml' ]]
if [[ "$proof" = "$economy" ]]; then
  git fetch origin feature/83-economy-production
elif [[ "$proof" = "$exception" ]]; then
  git fetch origin feature/46-owner-release
elif [[ -n "$proof" ]]; then
  git fetch origin feature/44-small-stages
else
  git fetch origin master
fi
[[ "$(git rev-parse FETCH_HEAD)" = "$expected_sha" ]]
actual=$(git rev-parse HEAD)
git merge-base --is-ancestor "$actual" "$expected_sha"
if [[ -e "$control/world-release.pending" ]]; then
  # Resume the same release, or a checked fast-forward correction of the exact
  # interrupted checkout. Unrelated/stale maintenance markers remain blocked.
  pending_sha=$(cat "$control/world-release.pending")
  if [[ "$pending_sha" != "$expected_sha" && "$pending_sha" != "$actual" ]]; then
    # A drain can fail before checkout. Only the release runner and its fixture
    # may change while resuming that exact application from its old checkout.
    git merge-base --is-ancestor "$actual" "$pending_sha"
    git merge-base --is-ancestor "$pending_sha" "$expected_sha"
    git diff --quiet "$pending_sha" "$expected_sha" -- . \
      ':(exclude)deploy/production-release.sh' ':(exclude)deploy/tests/production-release.sh'
  fi
fi
# An older successful baseline is safe (a superset); a newer baseline than the
# actual checkout could hide unapplied code and must not shorten verification.
if [[ -n "$base" ]]; then git merge-base --is-ancestor "$base" "$actual"; fi
previous_lock=''
if ! git diff --quiet "${base:-$actual}" "$expected_sha" -- yii2/composer.lock; then
  # Only an isolated dependency patch can run with the existing PHP image and writers.
  [[ -n "$base" && ! -e "$control/world-release.pending" ]] || {
    echo '::error::A live dependency update requires a known release and an active world' >&2
    exit 1
  }
  git diff --quiet "$base" "$expected_sha" -- docker docker-compose.yaml Makefile realtime yii2 ':!yii2/composer.lock' ':!yii2/tests' || {
    echo '::error::Release the dependency patch separately from runtime or application changes' >&2
    exit 1
  }
  previous_lock=$(git show "$base:yii2/composer.lock" | sha256sum | cut -d' ' -f1)
fi
if [[ -n "$changes" ]]; then
  # Never stash away the operator's production configuration.
  git diff --quiet "$actual" "$expected_sha" -- docker-compose.yaml
fi
# January 2 economy. This approval is for this application tree only, never a backup.
economy_base=a46f1fd5124f1e36d0af498cc82df9cd4d30221e
economy_game=437fa9baba6143d2c6b2d2fac88c42efc26ba300
first=yii2/console/world-migrations/m270101_160000_canteen_lots.php
if [[ "$proof" = "$economy" ]] || { git cat-file -e "$expected_sha:$first" 2>/dev/null &&
    { ! git cat-file -e "${base:-$actual}:$first" 2>/dev/null || [[ "$actual" = "$economy_base" ]]; }; }; then
  [[ "$base" = "$economy_base" && ( "$actual" = "$base" || "$actual" = "$expected_sha" ) ]]
  [[ -z "$previous_lock" && ! -e "$control/paused" && ! -e "$control/world-release.pending" ]]
  [[ "$(git show -s --format=%P "$expected_sha")" = "$economy_game" ]]
  git diff --quiet "$economy_game" "$expected_sha" -- . ':!deploy/production-release.sh' ':!deploy/tests/economy-release.sh'
  [[ -z "$proof" || ( "$proof" = "$economy" && "$actual" = "$base" ) ]]
  python3 -B deploy/postgresql/environment.py verify-live "$actual"
  [[ "$(df -Pk . | awk 'END{print $4}')" -ge 1048576 ]]
  [[ "$(docker exec ablaki-pg-production df -Pk /var/lib/postgresql/data | awk 'END{print $4}')" -ge 1048576 ]]
  for service in worker socket; do
    [[ "$(docker inspect -f '{{.State.Running}}' "ablaki-world-$service-production")" = true ]]
  done
  docker-compose exec -T php service cron status </dev/null >/dev/null
  [[ $(awk '/MemAvailable:/{print $2}' /proc/meminfo) -gt 122880 ]]
  receipt="$control/economy-$expected_sha"
  [[ ! -L "$receipt" ]]
  economy_schema() {
    git archive "$expected_sha" deploy/economy docs/reports/2027-01-02-economy-schema.sql \
      yii2/console/world-migrations | docker-compose exec -T php sh -ec '
        dir=$(mktemp -d)
        trap '\''rm -rf -- "$dir"'\'' EXIT
        tar -xf - -C "$dir"
        php "$dir/deploy/economy/check.php" "$1"
      ' sh "$1"
  }
  if [[ "$proof" = "$economy" ]]; then
    [[ "$(date +%s)" -lt 1798923600 ]]
    echo "Owner-approved economy release, 2 January. No new backup."
    economy_schema apply
    economy_schema verify
    [[ "$(git rev-parse HEAD)" = "$base" ]]
    if [[ ! -e "$receipt" ]]; then (umask 077; set -C; printf '%s\n' "$economy" > "$receipt"); fi
    [[ "$(cat "$receipt")" = "$economy" ]]
    echo 'Economy schema approved. Application unchanged.'
    exit 0
  fi
  [[ -s "$receipt" && "$(cat "$receipt")" = "$economy" ]]
  economy_schema verify
  if [[ "$actual" = "$base" ]]; then
    stage=$(mktemp -d)
    git archive "$expected_sha" deploy/atlas-live.sh deploy/php-drain.sh | tar -xf - -C "$stage"
    git archive "$base" yii2/common/{modules/world,services} yii2/console/{controllers,world-migrations,migrations} \
      yii2/api/{config/main.php,controllers} yii2/backend/{controllers,views} | tar -xf - -C "$stage"
    compose_checksum=$(sha256sum docker-compose.yaml | cut -d' ' -f1)
    bash "$stage/deploy/atlas-live.sh" production "$expected_sha" "$base" "$stage" economy
    [[ "$(git rev-parse HEAD)" = "$expected_sha" && "$(sha256sum docker-compose.yaml | cut -d' ' -f1)" = "$compose_checksum" ]]
    rm -rf -- "$stage"
  fi
  python3 -B deploy/postgresql/environment.py verify-live "$expected_sha"
  economy_schema verify
  echo "Economy application active at $expected_sha"
  exit 0
fi
# Exactly the reviewed channel and route migrations. Never enter the generic pause
# path on a missing receipt, incorrect base, changed migration or failed verification.
walk=yii2/console/world-migrations/m261231_120000_walk_path.php
channel=yii2/console/migrations/m261231_080000_telegram_channel.php
prior=f96bb72d6c600f32ca772ed0eb6e4dcf3579de4c
game=e804fc12431e01fb70e4fa1bfbd7be8278b1d6de
if [[ -n "$proof" ]] || { git cat-file -e "$expected_sha:$walk" 2>/dev/null &&
    { ! git cat-file -e "${base:-$actual}:$walk" 2>/dev/null || [[ "$actual" = "$prior" ]]; }; }; then
  [[ "$base" = "$prior" && ( "$actual" = "$prior" || "$actual" = "$expected_sha" ) ]]
  [[ ! -e "$control/paused" && ! -e "$control/world-release.pending" && -z "$previous_lock" ]]
  git merge-base --is-ancestor "$game" "$expected_sha"
  git diff --quiet "$game" "$expected_sha" -- . ':!.github/workflows/backend.yml' \
    ':!deploy/production-release.sh' ':!deploy/atlas-live.sh' ':!deploy/ReleaseSchema.php' \
    ':!deploy/check-release-schema.php' ':!deploy/tests/staged-release.sh' ':!deploy/tests/staged-schema.php'
  [[ "$(git diff --name-only "$prior" "$expected_sha" -- yii2/console/{migrations,world-migrations})" = "$channel"$'\n'"$walk" ]]
  python3 -B deploy/postgresql/environment.py verify-live "$actual"
  receipt="$control/schema-$expected_sha"
  [[ ! -L "$receipt" ]]
  preparing=$proof
  if [[ -z "$preparing" ]]; then
    [[ -s "$receipt" ]]
    proof=$(cat "$receipt")
  fi
  now=$(date +%s)
  if [[ "$proof" = owner-* ]]; then
    # Only the direct successor of the reviewed candidate, unchanged game,
    # checks and schema. Expire at 00:00 Moscow; never open a rolling window.
    reviewed=1bb1f692e7df22694984e7e453a9f9f5187ab2d2
    [[ "$(git show -s --format=%P "$expected_sha")" = "$reviewed" ]]
    git diff --quiet "$reviewed" "$expected_sha" -- . ':!.github/workflows/backend.yml' \
      ':!deploy/production-release.sh' ':!deploy/tests/staged-release.sh'
    [[ "$now" -lt 1798750800 ]]
    binding="$control/owner-20261231"
    [[ ! -L "$binding" ]]
    if [[ -n "$preparing" ]]; then
      [[ "$proof" = "$exception" && "$actual" = "$prior" ]]
      if [[ ! -e "$binding" ]]; then
        (umask 077; set -C; printf '%s:%s\n' "$exception" "$now" > "$binding")
      fi
      proof=$(cat "$binding")
    fi
    [[ "$proof" = "$exception:"* && "$proof" = "$(cat "$binding")" ]]
    stamp=${proof#*:}
    echo 'Owner-authorized release 20261231. No verified independent backup.'
  else
    stamp=$proof
  fi
  [[ "$stamp" =~ ^[1-9][0-9]{9}$ && "$stamp" -le "$now" && "$stamp" -gt $((now-14400)) ]]
  # Both paths retain the same disk guard.
  [[ "$(df -Pk . | awk 'END{print $4}')" -ge 524288 ]]
  [[ "$(docker exec ablaki-pg-production df -Pk /var/lib/postgresql/data | awk 'END{print $4}')" -ge 524288 ]]
  schema() {
    git archive "$expected_sha" deploy/ReleaseSchema.php deploy/check-release-schema.php \
      yii2/console/{migrations,world-migrations} | docker-compose exec -T php sh -ec '
        dir=$(mktemp -d)
        trap '\''rm -rf -- "$dir"'\'' EXIT
        tar -xf - -C "$dir"
        php "$dir/deploy/check-release-schema.php" "$1"
      ' sh "$1"
  }
  if [[ -n "$preparing" ]]; then
    schema apply
    schema verify
    [[ "$(git rev-parse HEAD)" = "$actual" ]]
    tmp_receipt=$(mktemp "$control/schema-proof.XXXXXXXX")
    printf '%s\n' "$proof" > "$tmp_receipt"
    mv -T "$tmp_receipt" "$receipt"
    echo 'Stage 1 verified. Application unchanged.'
    exit 0
  fi
  schema verify
  # Serve the existing application during the switch. No new event producer
  # or segmented walk may be visible to the old worker.
  stage=$(mktemp -d)
  git archive "$expected_sha" deploy/atlas-live.sh deploy/php-drain.sh | tar -xf - -C "$stage"
  git archive "$actual" yii2/common/{modules/world,services} yii2/console/{controllers,world-migrations,migrations} \
    yii2/api/{config/main.php,controllers} yii2/backend/{controllers,views} | tar -xf - -C "$stage"
  compose_checksum=$(sha256sum docker-compose.yaml | cut -d' ' -f1)
  bash "$stage/deploy/atlas-live.sh" production "$expected_sha" "$base" "$stage" paths
  [[ "$(git rev-parse HEAD)" = "$expected_sha" && "$(sha256sum docker-compose.yaml | cut -d' ' -f1)" = "$compose_checksum" ]]
  python3 -B deploy/postgresql/environment.py verify-live "$expected_sha"
  rm -rf -- "$stage"
  echo 'Stage 2 application active. Continue standard socket and health checks.'
  exit 0
fi
# Exactly one checked additive migration. Never fall back to the pausing installer.
discard=yii2/console/world-migrations/m261230_191000_voluntary_discard.php
city_base=1df11327ba03bb9350bbb328ad7abcf474d4bedd
city_game=05d14dad4661ec2fad9fb16f8add1967f56dfd12
if git cat-file -e "$expected_sha:$discard" 2>/dev/null && ! git cat-file -e "${base:-$actual}:$discard" 2>/dev/null; then
  [[ "$base" = "$city_base" && ( "$actual" = "$base" || "$actual" = "$expected_sha" ) ]]
  [[ ! -e "$control/paused" && ! -e "$control/world-release.pending" && -z "$previous_lock" ]]
  git merge-base --is-ancestor "$city_game" "$expected_sha"
  git diff --quiet "$city_game" "$expected_sha" -- . ':!deploy' ':!docs' ':!yii2/tests' \
    ':!yii2/console/controllers/ReleaseController.php' ':!yii2/console/controllers/DiscardUpgrade.php'
  [[ "$(git diff --name-only "$base" "$expected_sha" -- yii2/console/world-migrations)" = "$discard" ]]
  python3 -B deploy/postgresql/environment.py verify-live "$actual"
  city_compose=$(sha256sum docker-compose.yaml | cut -d' ' -f1)
  stage=$(mktemp -d)
  git archive "$expected_sha" yii2/common/modules/world yii2/console/controllers yii2/console/world-migrations \
    deploy/php-drain.sh deploy/atlas-live.sh | tar -xf - -C "$stage"
  bash "$stage/deploy/atlas-live.sh" production "$expected_sha" "$base" "$stage" discard
  [[ "$(git rev-parse HEAD)" = "$expected_sha" && "$(sha256sum docker-compose.yaml | cut -d' ' -f1)" = "$city_compose" ]]
  python3 -B deploy/postgresql/environment.py verify-live "$expected_sha"
  echo "[production-release] City services verified on $expected_sha"
  exit 0
fi
# A single maintenance window for the 18 occupied L6 centres. Do not initialize the world.
yard_base=13cb7d3d296b602ba2b8d26a9ab79524d148cca4
yard_game=9568e59d1286719365ef10728bdd6f0b49f872e8
if [[ "$base" == "$yard_base" || "$actual" == "$yard_base" ]] && git cat-file -e "$expected_sha:deploy/yard/window.sh" 2>/dev/null; then
  [[ "$base" == "$yard_base" && "$actual" == "$yard_base" ]]
  git merge-base --is-ancestor "$yard_game" "$expected_sha"
  git diff --quiet "$yard_game" "$expected_sha" -- . ':!deploy/production-release.sh' ':!deploy/yard' ':!deploy/tests'
  stage=$(mktemp -d)
  git archive "$expected_sha" deploy/yard yii2/common/modules/world/models/domain/TerritoryCentre.php | tar -xf - -C "$stage"
  source "$stage/deploy/yard/window.sh"
  exit 0
fi
# This exact transition adds two nullable fields. Never fall through to a
# maintenance pause on a stale base, interrupted checkout or unverified backup.
atlas_base=c4d3c1ea0d43e4a4c0a04cdf67d7b00217a253a5
atlas_game=c4c6f64fb7890cafcbbfaf2087114be0e3cf1093
if [[ "$base" = "$atlas_base" || "$actual" = "$atlas_base" ]] && git cat-file -e "$expected_sha:deploy/atlas-live.sh" 2>/dev/null; then
  [[ "$base" = "$atlas_base" && ( "$actual" = "$base" || "$actual" = "$expected_sha" ) ]]
  [[ ! -e "$control/paused" && ! -e "$control/world-release.pending" && -z "$previous_lock" ]]
  git merge-base --is-ancestor "$atlas_game" "$expected_sha"
  git diff --quiet "$atlas_game" "$expected_sha" -- . ':!deploy' ':!docs' ':!yii2/tests' \
    ':!yii2/common/modules/world/models/domain/AtlasRollout.php'
  python3 -B deploy/postgresql/environment.py verify-live "$actual"
  vol=ablaki-atlas-pg16-$atlas_base
  [[ "$(docker volume inspect --format '{{index .Labels "ru.ablaki.atlas"}}' "$vol")" = "$atlas_base" ]]
  image=$(docker inspect -f '{{.Image}}' ablaki-pg-production)
  stamp=$(docker run --rm --network none --user postgres -v "$vol:/var/lib/postgresql/data:ro" --entrypoint sh "$image" \
      -ec 'cd /var/lib/postgresql/data; test -s backup/backup_manifest; cat verified')
  [[ "$stamp" =~ ^[0-9]{10}$ && "$stamp" -le "$(date +%s)" && "$stamp" -gt $(($(date +%s)-14400)) ]]
  atlas_compose=$(sha256sum docker-compose.yaml | cut -d' ' -f1)
  stage=$(mktemp -d)
  git archive "$expected_sha" yii2/common/modules/world yii2/console/controllers yii2/console/world-migrations \
    deploy/php-drain.sh deploy/atlas-live.sh | tar -xf - -C "$stage"
  bash "$stage/deploy/atlas-live.sh" production "$expected_sha" "$base" "$stage"
  [[ "$(git rev-parse HEAD)" = "$expected_sha" && "$(sha256sum docker-compose.yaml | cut -d' ' -f1)" = "$atlas_compose" ]]
  python3 -B deploy/postgresql/environment.py verify-live "$expected_sha"
  echo "[production-release] Atlas verified on $expected_sha"
  exit 0
fi
# Load the reviewed helper before switching the bind-mounted application code.
# The currently running release keeps its working DB connection while PHP and cron reload .env.
if git cat-file -e "$expected_sha:deploy/postgresql/environment.py" 2>/dev/null; then
  git diff --quiet "$actual" "$expected_sha" -- docker-compose.yaml
  (
    stage=$(mktemp -d)
    trap 'rm -f -- "$stage/environment.py" "$stage/inventory.py"; rmdir -- "$stage"' EXIT
    for file in environment.py inventory.py; do git show "$expected_sha:deploy/postgresql/$file" > "$stage/$file"; done
    if [[ -n "$previous_lock" ]]; then
      python3 -B "$stage/environment.py" verify-live "$actual"
    else
      python3 -B "$stage/environment.py" prepare
    fi
  )
fi
compose_checksum=$(sha256sum docker-compose.yaml | cut -d' ' -f1)
runtime=false; proxy=false; world_update=false; publish_profile=0
[[ ! -e "$control/world-release.pending" ]] || world_update=true
[[ -n "$base" ]] || runtime=true
while IFS= read -r path; do
  case "$path" in
    yii2/console/world-migrations/*) world_update=true; runtime=true ;;
    yii2/common/modules/world/data/economy/closed-test-v1.json) world_update=true; publish_profile=1; runtime=true ;;
    deploy/php-runtime-upgrade.sh) runtime=true ;;
    ''|docs/*|agreements/*|AGENTS.md|README.md|Insomnia.json|.gitignore|.github/*|deploy/*|yii2/tests/*) ;;
    docker/nginx/*) proxy=true ;;
    *) runtime=true ;;
  esac
done < <(git diff --no-renames --name-only "${base:-$actual}" "$expected_sha")
if [[ "$world_update" = true ]]; then
  printf '%s\n' "$expected_sha" > "$control/world-release.pending"
  touch "$control/paused"
  chmod 0644 "$control/paused"
  worker=ablaki-world-worker-production
  [[ "$(docker inspect -f '{{index .Config.Labels "ablaki.world.worker"}}' "$worker")" = production ]]
  docker stop --time 180 "$worker"
  # realtime/serve is a long-lived PHP process in a separate container. Its
  # shared writer lease survives draining the PHP-FPM container.
  socket=ablaki-world-socket-production
  if docker container inspect "$socket" >/dev/null 2>&1; then
    [[ "$(docker inspect -f '{{index .Config.Labels "ablaki.world.socket"}}' "$socket")" = production ]]
    docker stop --time 20 "$socket"
  else
    socket=''
  fi
  docker-compose exec -T php service cron stop
  docker-compose exec -T php sh < deploy/php-drain.sh
  [[ -f "$control/writers.lock" && ! -L "$control/writers.lock" ]]
  exec 9<"$control/writers.lock"
  flock -x -w 180 9
fi
git merge --ff-only "$expected_sha"
[[ "$(git rev-parse HEAD)" = "$expected_sha" ]]
if [[ -n "$changes" ]]; then [[ "$(sha256sum docker-compose.yaml | cut -d' ' -f1)" = "$compose_checksum" ]]; fi
if [[ "$world_update" = true ]]; then
  docker-compose exec -T -e WORLD_RELEASE=confirmed-production-checkout -e WORLD_PRODUCTION_UPGRADE=confirmed-production-checkout php php /web/yii2/yii release/world-update "$publish_profile"
fi
if [[ -n "$previous_lock" ]]; then
  bash deploy/php-runtime-upgrade.sh "$repo" production "$previous_lock"
elif [[ "$runtime" = true ]]; then
  bash deploy/php-runtime-upgrade.sh "$repo" production
  make up
fi
if [[ "$proxy" = true ]]; then
  docker-compose exec -T nginx nginx -t
  docker-compose exec -T nginx nginx -s reload
fi
if [[ "$world_update" = true ]]; then
  docker-compose exec -T php sh < deploy/php-drain.sh
  docker start "$worker"
  docker-compose exec -T php service cron start
  [[ "$(docker inspect -f '{{.State.Running}}' "$worker")" = true ]]
  curl --fail --silent --show-error --max-time 30 http://127.0.0.1:2180/v1/stat >/dev/null
  rm -- "$control/paused"
  flock -u 9
  if [[ -n "$socket" ]]; then docker start "$socket"; fi
  rm -- "$control/world-release.pending"
  printf '[production-release] World migrations/profile verified; protected state preserved; operations resumed.\n'
fi
if [[ -z "$previous_lock" && -f deploy/postgresql/environment.py ]]; then
  python3 -B deploy/postgresql/environment.py worker
fi
printf '[production-release] Checked release %s applied without world initialization.\n' "$expected_sha"
