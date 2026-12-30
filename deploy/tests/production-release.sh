#!/usr/bin/env bash
# Real Git fixtures and command stubs only. Never connects to a deployment host.
set -Eeuo pipefail
source_root=$(cd "$(dirname "$0")/../.." && pwd)
fixture=$(mktemp -d)
fixture=$(cd "$fixture" && pwd -P)
trap 'rm -rf -- "$fixture"' EXIT
mkdir -p "$fixture/bin"
if ! command -v flock >/dev/null; then
  printf '#!/usr/bin/env bash\nexit 0\n' > "$fixture/bin/flock"
fi
cat > "$fixture/bin/docker-compose" <<'MOCK'
#!/usr/bin/env bash
printf 'compose %s\n' "$*" >> "$FIXTURE_LOG"
if [[ "$*" = *release/world-update* && "$FIXTURE_SCENARIO" = world_failure ]]; then exit 5; fi
if [[ "$*" = *release/world-update* ]]; then
  [[ "$*" = *WORLD_PRODUCTION_UPGRADE=confirmed-production-checkout* ]] || exit 6
fi
MOCK
cat > "$fixture/bin/docker" <<'MOCK'
#!/usr/bin/env bash
printf 'docker %s\n' "$*" >> "$FIXTURE_LOG"
if [[ "$*" = 'container inspect ablaki-world-socket-production' && "$FIXTURE_SCENARIO" = world_no_socket ]]; then exit 1; fi
if [[ "$*" = *ablaki.world.socket* && "$FIXTURE_SCENARIO" = world_foreign_socket ]]; then echo test; exit 0; fi
if [[ "$*" = *Config.Labels* ]]; then echo production; elif [[ "$*" = *State.Running* ]]; then echo true; fi
MOCK
cat > "$fixture/bin/curl" <<'MOCK'
#!/usr/bin/env bash
printf 'curl %s\n' "$*" >> "$FIXTURE_LOG"
MOCK
cat > "$fixture/bin/make" <<'MOCK'
#!/usr/bin/env bash
printf 'make %s\n' "$*" >> "$FIXTURE_LOG"
MOCK
chmod +x "$fixture/bin/"*
export PATH="$fixture/bin:$PATH"
for scenario in discard discard_extra discard_error tooling proxy app patch mixed_patch unknown_patch world world_profile world_failure world_correction world_drain_resume world_drain_changed world_no_socket world_foreign_socket stale_pending runtime_mode runtime_content paused missing changed_base changed_compose unchecked; do
  repo="$fixture/$scenario"
  git init -q --bare "$repo-origin"
  git init -q -b master "$repo"
  cd "$repo"
  git config user.name Fixture; git config user.email fixture@example.invalid
  git config core.autocrlf false
  mkdir -p deploy docker/nginx yii2/common/runtime/financial-maintenance yii2/api/runtime yii2/console/world-migrations yii2/common/modules/world/data/economy
  echo drain > deploy/php-drain.sh
  printf '*\n!.gitignore\n' > yii2/api/runtime/.gitignore
  chmod 755 yii2/api/runtime/.gitignore
  printf 'services: {}\n' > docker-compose.yaml
  printf 'echo runtime >> "$FIXTURE_LOG"\n' > deploy/php-runtime-upgrade.sh
  if [[ "$scenario" == discard* ]]; then
    mkdir -p deploy/postgresql yii2/console/controllers
    echo '# git fixture' > deploy/postgresql/environment.py
    echo 'cli' > yii2/console/controllers/ReleaseController.php
    echo 'unchanged' > yii2/common/modules/world/app.php
    cat > deploy/atlas-live.sh <<'LIVE'
set -eu
[[ "$1" = production && "$3" = "$(git rev-parse HEAD)" && "$5" = discard ]]
[[ ! -e yii2/common/runtime/financial-maintenance/paused ]]
[[ "$FIXTURE_SCENARIO" != discard_error ]] || exit 1
git merge --ff-only "$2"
echo staged >> "$FIXTURE_LOG"
LIVE
  fi
  echo previous > yii2/composer.lock
  git add .; git commit -qm published
  base=$(git rev-parse HEAD)
  git remote add origin "$repo-origin"; git push -q -u origin master
  case "$scenario" in
    discard*)
      echo migration > yii2/console/world-migrations/m261230_191000_voluntary_discard.php
      if [[ "$scenario" = discard_extra ]]; then echo unrelated > yii2/console/world-migrations/m261231_extra.php; fi
      ;;
    proxy) echo proxy > docker/nginx/test.conf ;;
    app) echo application > yii2/code.php ;;
    *patch)
      echo new > yii2/composer.lock
      echo 'echo "live $2 $3" >> "$FIXTURE_LOG"' > deploy/php-runtime-upgrade.sh
      if [[ "$scenario" = mixed_patch ]]; then echo changed > yii2/code.php; fi
      ;;
    world|world_failure|world_correction|world_drain_resume|world_drain_changed|world_no_socket|world_foreign_socket) echo migration > yii2/console/world-migrations/m261107_test.php ;;
    world_profile) echo profile > yii2/common/modules/world/data/economy/closed-test-v1.json ;;
    changed_compose) echo changed >> docker-compose.yaml ;;
    runtime_mode) chmod 644 yii2/api/runtime/.gitignore ;;
    *) echo tooling > deploy/tooling.txt ;;
  esac
  git add .; git commit -qm release
  target=$(git rev-parse HEAD); git push -q origin master
  pending_target=$target
  if [[ "$scenario" = world_drain_resume || "$scenario" = world_drain_changed ]]; then
    echo correction > deploy/production-release.sh
    if [[ "$scenario" = world_drain_changed ]]; then echo unrelated > yii2/changed.php; fi
    git add .; git commit -qm correction
    target=$(git rev-parse HEAD); git push -q origin master
  fi
  git reset --hard -q "$base"
  if [[ "$scenario" = runtime_mode || "$scenario" = runtime_content ]]; then chmod 666 yii2/api/runtime/.gitignore; fi
  if [[ "$scenario" = runtime_content ]]; then echo 'operator content' >> yii2/api/runtime/.gitignore; fi
  echo operator >> docker-compose.yaml
  control="$repo/yii2/common/runtime/financial-maintenance"; mkdir -p "$control"
  for file in completed world-activation-verified.json rating-precision-verified.json; do echo done > "$control/$file"; done
  if [[ "$scenario" = world_drain_resume || "$scenario" = world_drain_changed ]]; then
    touch "$control/paused"; printf '%s\n' "$pending_target" > "$control/world-release.pending"
  fi
  [[ "$scenario" != paused ]] || touch "$control/paused"
  if [[ "$scenario" = stale_pending ]]; then touch "$control/paused"; printf '%040d\n' 3 > "$control/world-release.pending"; fi
  [[ "$scenario" != missing ]] || rm "$control/world-activation-verified.json"
  [[ "$scenario" != changed_base ]] || base=$target
  [[ "$scenario" != unknown_patch ]] || base=''
  [[ "$scenario" != unchecked ]] || target=$(printf '%040d' 2)
  export FIXTURE_LOG="$repo/commands.log"
  export FIXTURE_SCENARIO="$scenario"
  [[ "$scenario" != world_correction ]] || export FIXTURE_SCENARIO=world_failure
  touch "$control/writers.lock"
  sed "s@repo=/var/www/api.ablakin.ru@repo=$repo@" "$source_root/deploy/production-release.sh" > "$fixture/runner.sh"
  if [[ "$scenario" == discard* ]]; then
    sed -i -e "s/^city_base=.*/city_base=$base/" -e "s/^city_game=.*/city_game=$target/" "$fixture/runner.sh"
  fi
  status=0
  TMPDIR="$fixture" bash "$fixture/runner.sh" "$target" "$base" > "$fixture/$scenario.log" 2>&1 || status=$?
  case "$scenario" in
    discard*)
      [[ ! -e "$control/paused" && ! -e "$control/world-release.pending" ]]
      if [[ "$scenario" = discard ]]; then
        [[ "$status" = 0 && "$(git rev-parse HEAD)" = "$target" && "$(cat "$FIXTURE_LOG")" = staged ]]
      else
        [[ "$status" != 0 && "$(git rev-parse HEAD)" = "$base" && ! -e "$FIXTURE_LOG" ]]
      fi
      ;;
    tooling|proxy|app|patch|world|world_profile|world_drain_resume|world_no_socket|runtime_mode)
      [[ "$status" = 0 ]] || { cat "$fixture/$scenario.log"; exit 1; }
      [[ "$(git rev-parse HEAD)" = "$target" ]]
      case "$scenario" in
        tooling) [[ ! -f "$FIXTURE_LOG" ]] ;;
        proxy) grep -Fxq 'compose exec -T nginx nginx -s reload' "$FIXTURE_LOG"; ! grep -q runtime "$FIXTURE_LOG" ;;
        app) grep -Fxq runtime "$FIXTURE_LOG"; grep -Fxq 'make up' "$FIXTURE_LOG" ;;
        patch)
          [[ "$(cat "$FIXTURE_LOG")" = "live production $(echo previous | sha256sum | cut -d' ' -f1)" ]]
          [[ ! -e "$control/paused" ]]
          ;;
        runtime_mode) git diff --quiet -- yii2/api/runtime/.gitignore; grep -q 'Restored unchanged runtime sentinel mode' "$fixture/$scenario.log" ;;
        world|world_profile|world_drain_resume|world_no_socket)
          publish=0; [[ "$scenario" != world_profile ]] || publish=1
          grep -Fq "release/world-update $publish" "$FIXTURE_LOG"
          grep -Fq 'docker start ablaki-world-worker-production' "$FIXTURE_LOG"
          if [[ "$scenario" = world_no_socket ]]; then
            ! grep -Fq 'docker start ablaki-world-socket-production' "$FIXTURE_LOG"
          else
            awk '/docker stop --time 20 ablaki-world-socket-production/ { stopped=NR }
                 /release\/world-update/ { migrated=NR }
                 /docker start ablaki-world-socket-production/ { started=NR }
                 END { exit !(stopped && stopped < migrated && migrated < started) }' "$FIXTURE_LOG"
          fi
          [[ ! -e "$control/paused" && ! -e "$control/world-release.pending" ]]
          ;;
      esac
      ;;
    world_foreign_socket)
      [[ "$status" != 0 && -e "$control/paused" && "$(git rev-parse HEAD)" = "$base" ]]
      ! grep -Fq 'docker stop --time 20 ablaki-world-socket-production' "$FIXTURE_LOG"
      ;;
    world_failure|world_correction)
      [[ "$status" != 0 && -e "$control/paused" && "$(cat "$control/world-release.pending")" = "$target" ]]
      ! grep -Fq 'docker start' "$FIXTURE_LOG"
      if [[ "$scenario" = world_correction ]]; then
        echo correction > deploy/correction.txt
        git add deploy/correction.txt; git commit -qm correction
        target=$(git rev-parse HEAD); git push -q origin master
        git reset --hard -q HEAD~1
        echo operator >> docker-compose.yaml
      fi
      # The same checked SHA can resume its own interrupted update.
      export FIXTURE_SCENARIO=world
      bash "$fixture/runner.sh" "$target" "$base" > "$fixture/resume.log" 2>&1 || { cat "$fixture/resume.log"; exit 1; }
      [[ ! -e "$control/paused" && ! -e "$control/world-release.pending" ]]
      ;;
    *) [[ "$status" != 0 && ! -f "$FIXTURE_LOG" ]] ;;
  esac
  [[ "$(cat docker-compose.yaml)" = $'services: {}\noperator' ]]
  if [[ "$scenario" = runtime_content ]]; then grep -Fxq 'operator content' yii2/api/runtime/.gitignore; fi
  printf 'PASS ordinary production release: %s\n' "$scenario"
done
