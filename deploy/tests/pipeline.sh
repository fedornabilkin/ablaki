#!/usr/bin/env bash
# Only temporary fixtures: no SSH, Docker daemon or real database.
set -Eeuo pipefail
source_root=$(cd "$(dirname "$0")/../.." && pwd)
test_root=$(mktemp -d)
trap 'rm -rf -- "$test_root"' EXIT
# Trace the runner without a database. The complete PG16 workflow must cover the
# standalone suites exactly once, including all minimum checks in local isolated runs.
(
  mkdir "$test_root/trace-bin"
  cat > "$test_root/trace-bin/php" <<'TRACE'
#!/usr/bin/env bash
for arg in "$@"; do
  case "$arg" in
    */reset-ci-database.php) ;;
    *.php|*.py) printf '%s\n' "${arg##*/}" ;;
  esac
done
TRACE
  chmod +x "$test_root/trace-bin/php"
  ln -s php "$test_root/trace-bin/python3"
  export PATH="$test_root/trace-bin:$PATH" CORE_CHECKED=false
  export ABL_TEST_DSN='pgsql:host=127.0.0.1;port=5432;dbname=ablakin_ci'
  runner="$source_root/deploy/backend-checks.sh"
  bash "$runner" isolated > "$test_root/standalone"
  bash "$runner" minimum > "$test_root/minimum"
  test -z "$(comm -23 <(sort "$test_root/minimum") <(sort "$test_root/standalone"))"
  bash "$runner" database >> "$test_root/standalone"
  workflow="$source_root/.github/workflows/backend.yml"
  full="$source_root/.github/workflows/backend-full.yml"
  for path in "$workflow" "$full"; do
    [[ "$(awk '$1 == "image:" && $2 ~ /^postgres:/ {print $2}' "$path")" = postgres:16 ]]
  done
  grep -Fq 'run: bash deploy/backend-checks.sh core' "$workflow"
  grep -Fq 'run: bash deploy/backend-checks.sh "${{ matrix.suite }}"' "$full"
  groups=$(sed -n 's/^ *suite: \[\(.*\)\]$/\1/p' "$full" | tr ',' ' ')
  [[ -n "$groups" ]]
  for group in core $groups; do bash "$runner" "$group"; done > "$test_root/pg16"
  diff -u <(sort -u "$test_root/standalone") <(sort "$test_root/pg16")
  [[ "$(grep -Fxc 'release-api.py' "$test_root/pg16")" = 1 ]]
)
printf 'PASS complete PostgreSQL 16 suite selection without duplicate runs\n'
# Model two gateway containers. A healthy shared route alone cannot prove the replacement works.
(
  cd "$test_root"
  cat > rotate.sh <<'FIXTURE'
set -Eeuo pipefail
target=production; image=gateway; sha=new; api=api; origin=site; socket_url=site
network=net; php_id=php
sleep() { :; }
docker-compose() { :; }
docker() {
  echo "$*" >> commands
  case "$1" in
    inspect) echo production ;;
    image) echo new ;;
    container) test -f "$3" ;;
    rename) mv "$2" "$3" ;;
    run) echo new > gateway ;;
    exec) [[ "$SCENARIO" = ready || "${!#}" != http://127.0.0.1:5275 ]] ;;
    stop|start) : ;;
    rm) rm -- "${!#}" ;;
    *) exit 1 ;;
  esac
}
FIXTURE
  sed -n '/^name=\$image$/,$p' "$source_root/deploy/world-socket.sh" >> rotate.sh
  for scenario in ready unavailable; do
    : > commands
    echo old > gateway
    status=0
    SCENARIO="$scenario" bash rotate.sh > socket-output 2>&1 || status=$?
    if [[ "$scenario" = ready ]]; then
      [[ "$status" = 0 && "$(cat gateway)" = new ]]
      awk '/127.0.0.1:5275/ {probe=NR} /^stop / {stopped=NR} END {exit !(probe && stopped > probe)}' commands
    else
      [[ "$status" != 0 && "$(cat gateway)" = old ]]
      ! grep -q '^stop ' commands
    fi
  done
)
printf 'PASS WebSocket readiness before retiring the old gateway and rollback\n'
# Real Git regression: a historical CRLF blob with newer eol=lf attributes
# remains dirty after stash. The target blob must be staged before fast-forward.
(
  mkdir "$test_root/compose-eol"
  cd "$test_root/compose-eol"
  git init -q
  git config user.name Fixture
  git config user.email fixture@example.invalid
  git config core.autocrlf false
  printf 'version: "3"\r\nservices: {}\r\n' > docker-compose.yaml
  git add docker-compose.yaml
  git commit -qm original
  printf 'docker-compose.yaml text eol=lf\n' > .gitattributes
  git add .gitattributes
  git commit -qm attributes
  old=$(git rev-parse HEAD)
  printf 'version: "3"\nservices: {}\n' > docker-compose.yaml
  git add docker-compose.yaml
  git commit -qm normalized
  target=$(git rev-parse HEAD)
  git checkout -q "$old"
  printf 'version: "3"\r\nservices: {}\r\n# operator config\r\n' > docker-compose.yaml
  cp docker-compose.yaml ../operator-compose.yaml
  git stash push -qm preserve -- docker-compose.yaml
  git checkout "$target" -- docker-compose.yaml
  git merge --ff-only "$target" >/dev/null
  git reset HEAD -- docker-compose.yaml >/dev/null
  cp ../operator-compose.yaml docker-compose.yaml
  [[ "$(git rev-parse HEAD)" = "$target" ]]
  git diff --cached --quiet
  cmp docker-compose.yaml ../operator-compose.yaml
)
printf 'PASS production Compose CRLF preservation with real Git\n'
# Exercise the real deploy wrapper with a stale CRLF index, operator edits and
# a branch switch. Only make is stubbed; Git must preserve the edits in stash.
(
  mkdir -p "$test_root/branch-eol" "$test_root/eol-bin"
  cd "$test_root/branch-eol"
  git init -q
  git config user.name Fixture
  git config user.email fixture@example.invalid
  git config core.autocrlf false
  printf 'original\r\n' > file.php
  git add file.php
  git commit -qm original
  printf '*.php text eol=lf\n' > .gitattributes
  git add .gitattributes
  git commit -qm attributes
  git branch feature
  git checkout -qb test
  printf 'original\n' > file.php
  git add file.php
  git commit -qm normalized
  target=$(git rev-parse HEAD)
  git clone -q --bare . ../eol-origin
  git remote add origin ../eol-origin
  git checkout -q feature
  printf 'original\noperator edit\n' > file.php
  printf 'LOCAL=preserved\n' > .env
  printf '#!/usr/bin/env bash\n[[ "$*" = up ]]\n' > "$test_root/eol-bin/make"
  chmod +x "$test_root/eol-bin/make"
  # Git for Windows prints C:/ paths while Bash pwd uses /c/. Keep the fixture
  # comparable to the Linux server without changing any Git operations.
  if command -v cygpath >/dev/null; then
    export REAL_EOL_GIT
    REAL_EOL_GIT=$(command -v git)
    cat > "$test_root/eol-bin/git" <<'GIT_PATH'
#!/usr/bin/env bash
if [[ "${*: -2}" = 'rev-parse --show-toplevel' ]]; then
  cygpath -u "$("$REAL_EOL_GIT" "$@")"
else
  exec "$REAL_EOL_GIT" "$@"
fi
GIT_PATH
    chmod +x "$test_root/eol-bin/git"
  fi
  PATH="$test_root/eol-bin:$PATH" bash "$source_root/deploy/backend-deploy.sh" "$PWD" test test "$target" > ../eol-deploy.log 2>&1 || { cat ../eol-deploy.log; exit 1; }
  [[ "$(git symbolic-ref --short HEAD)" = test && "$(git rev-parse HEAD)" = "$target" ]]
  git diff --quiet
  git diff --cached --quiet
  git stash show -p | grep -q 'operator edit'
  [[ "$(cat .env)" = LOCAL=preserved ]]
)
printf 'PASS branch switch with CRLF normalization and preserved edits\n'
mkdir -p "$test_root/bin"
export TEST_LOG TEST_REPO TEST_FAIL TEST_BRANCH
cat > "$test_root/bin/git" <<'MOCK'
#!/usr/bin/env bash
set -eu
[[ "$1" = -c && "$2" = "safe.directory=$TEST_REPO" ]]
while [[ "$1" = -c ]]; do shift 2; done
printf 'git %s\n' "$*" >> "$TEST_LOG"
case "$1 $2" in
  'check-ref-format --branch') [[ "$TEST_FAIL" != invalid_branch ]] ;;
  'rev-parse --show-toplevel') printf '%s\n' "$TEST_REPO" ;;
  'rev-parse FETCH_HEAD'|'rev-parse HEAD')
    if [[ "$TEST_FAIL" = unchecked_commit ]]; then printf '%040d\n' 2; else printf '%040d\n' 1; fi
    ;;
  'status --porcelain')
    [[ "$TEST_FAIL" != dirty ]] || printf ' M local.php\n'
    ;;
  'stash push') ;;
  'diff --quiet') ;;
  'fetch --prune') ;;
  'show-ref --verify') exit 1 ;;
  'checkout -b') printf '%s\n' "$3" > "$TEST_REPO/current-branch" ;;
  'checkout master') printf '%s\n' "$2" > "$TEST_REPO/current-branch" ;;
  'checkout feature/test') printf '%s\n' "$2" > "$TEST_REPO/current-branch" ;;
  'symbolic-ref --quiet')
    if [[ -f "$TEST_REPO/current-branch" ]]; then cat "$TEST_REPO/current-branch"; else printf '%s\n' "$TEST_BRANCH"; fi
    ;;
  'pull --ff-only')
    expected_branch="$TEST_BRANCH"
    [[ ! -f "$TEST_REPO/current-branch" ]] || expected_branch="$(cat "$TEST_REPO/current-branch")"
    [[ "$TEST_FAIL" != checked_commit ]] || expected_branch=$(printf '%040d' 1)
    [[ "$3" = origin && "$4" = "$expected_branch" ]]
    [[ "$(umask)" = 0022 ]]
    [[ "$TEST_FAIL" != pull ]] || exit 23
    printf 'updated code\n' > "$TEST_REPO/code.txt"
    ;;
  *) echo "Unexpected Git command: $*" >&2; exit 1 ;;
esac
MOCK
cat > "$test_root/bin/make" <<'MOCK'
#!/usr/bin/env bash
set -eu
printf 'make %s\n' "$*" >> "$TEST_LOG"
[[ "$*" = up ]]
[[ -f "$TEST_REPO/code.txt" ]] || { echo 'make ran before git pull' >&2; exit 1; }
[[ "$TEST_FAIL" != make ]] || exit 31
MOCK
cat > "$test_root/bin/docker" <<'MOCK'
#!/usr/bin/env bash
set -eu
printf 'docker %s\n' "$*" >> "$TEST_LOG"
grep -Fxq 'make up' "$TEST_LOG" || { echo 'Docker ran before make up' >&2; exit 1; }
echo 'The deploy wrapper must not call Docker directly' >&2
exit 1
MOCK
chmod +x "$test_root/bin/"*
export PATH="$test_root/bin:$PATH"

for scenario in production test dirty pull make wrong_branch invalid_branch production_branch checked_commit unchecked_commit; do
  TEST_FAIL=$scenario
  TEST_REPO="$test_root/$scenario"
  mkdir -p "$TEST_REPO/.git" "$TEST_REPO/yii2/vendor"
  TEST_REPO=$(cd "$TEST_REPO" && pwd -P)
  TEST_LOG="$TEST_REPO/commands.log"
  TEST_BRANCH=master
  target=production
  branch=master
  if [[ "$scenario" = test ]]; then target=test; branch=feature/test; TEST_BRANCH=$branch; fi
  if [[ "$scenario" = wrong_branch ]]; then TEST_BRANCH=another; fi
  if [[ "$scenario" = production_branch ]]; then branch=feature/test; fi
  printf '# Local configuration\nDB_FIXTURE=preserved\n' > "$TEST_REPO/.env"
  cp "$TEST_REPO/.env" "$TEST_REPO/env-before"
  printf 'existing vendor\n' > "$TEST_REPO/yii2/vendor/autoload.php"
  : > "$TEST_LOG"
  status=0
  expected_sha=''
  [[ "$scenario" != checked_commit && "$scenario" != unchecked_commit ]] || expected_sha=$(printf '%040d' 1)
  bash "$source_root/deploy/backend-deploy.sh" "$TEST_REPO" "$branch" "$target" "$expected_sha" > "$TEST_REPO/output.log" 2>&1 || status=$?
  case "$scenario" in
    production|test|dirty|checked_commit)
      [[ "$status" = 0 ]] || { cat "$TEST_REPO/output.log"; exit 1; }
      grep -Fxq "git pull --ff-only origin ${expected_sha:-$branch}" "$TEST_LOG"
      grep -Fxq 'make up' "$TEST_LOG"
      if [[ "$scenario" = dirty ]]; then grep -Eq '^git stash push -m deploy: production/master ' "$TEST_LOG"; fi
      ! grep -q '^docker' "$TEST_LOG"
      ;;
    pull)
      [[ "$status" = 23 ]]
      ! grep -q '^make\|^docker' "$TEST_LOG"
      ;;
    make)
      [[ "$status" = 31 ]]
      ! grep -q '^docker' "$TEST_LOG"
      ;;
    invalid_branch|production_branch|unchecked_commit)
      [[ "$status" != 0 ]]
      ! grep -q '^git pull\|^make\|^docker' "$TEST_LOG"
      ;;
    wrong_branch)
      [[ "$status" = 0 ]] || { cat "$TEST_REPO/output.log"; exit 1; }
      grep -Fxq "git pull --ff-only origin $branch" "$TEST_LOG"
      grep -Fxq 'make up' "$TEST_LOG"
      ;;
  esac
  cmp "$TEST_REPO/.env" "$TEST_REPO/env-before"
  [[ "$(cat "$TEST_REPO/yii2/vendor/autoload.php")" = 'existing vendor' ]]
  ! grep -Eq 'stop |down |build |force-recreate|up --detach postgres|getenv|check-platform|reset|pg_dump|pg_restore' "$TEST_LOG"
  printf 'PASS deployment scenario: %s\n' "$scenario"
done

# Test release activation uses command fixtures, never a real database or Docker.
mkdir -p "$test_root/world-bin"
export TEST_DEPLOY_ROOT TEST_WORLD_FAIL TEST_WORKER_HASH
cat > "$test_root/world-bin/git" <<'MOCK'
#!/usr/bin/env bash
set -eu
case "$1" in
  symbolic-ref) echo test ;;
  ls-files)
    printf '.installer\0'
    if [[ -f yii2/console/world-migrations/m270101_170000_canteen_trip.php ]]; then printf 'yii2/console/world-migrations/m270101_170000_canteen_trip.php\0'; fi
    if [[ -f yii2/console/world-migrations/m270101_180000_paid_root_units.php ]]; then printf 'yii2/console/world-migrations/m270101_180000_paid_root_units.php\0'; fi
    if [[ -f yii2/console/world-migrations/m270101_190000_dry_pantry.php ]]; then printf 'yii2/console/world-migrations/m270101_190000_dry_pantry.php\0'; fi
    if [[ -f yii2/console/world-migrations/m270101_200000_canteen_reserve.php ]]; then printf 'yii2/console/world-migrations/m270101_200000_canteen_reserve.php\0'; fi
    if [[ -f yii2/console/world-migrations/m270102_181000_world_space_v1.php ]]; then printf 'yii2/console/world-migrations/m270102_181000_world_space_v1.php\0'; fi
    if [[ -f yii2/console/world-migrations/m270102_030000_estate_receipts.php ]]; then printf 'yii2/console/world-migrations/m270102_030000_estate_receipts.php\0'; fi
    if [[ -f yii2/console/world-migrations/m270102_020000_district_aid.php ]]; then printf 'yii2/console/world-migrations/m270102_020000_district_aid.php\0'; fi
    if [[ -f yii2/console/world-migrations/m270102_010000_district_freight.php ]]; then printf 'yii2/console/world-migrations/m270102_010000_district_freight.php\0'; fi
    if [[ -f yii2/console/world-migrations/m270101_210000_drying_cargo.php ]]; then printf 'yii2/console/world-migrations/m270101_210000_drying_cargo.php\0'; fi
    if [[ -f yii2/console/world-migrations/m270101_160000_canteen_lots.php ]]; then printf 'yii2/console/world-migrations/m270101_160000_canteen_lots.php\0'; fi
    if [[ -f yii2/console/world-migrations/m261231_120000_walk_path.php ]]; then printf 'yii2/console/world-migrations/m261231_120000_walk_path.php\0'; fi
    if [[ -f yii2/console/world-migrations/m261230_191000_voluntary_discard.php ]]; then printf 'yii2/console/world-migrations/m261230_191000_voluntary_discard.php\0'; fi
    if [[ -f yii2/console/world-migrations/m261229_080000_camp_survey.php ]]; then printf 'yii2/console/world-migrations/m261229_080000_camp_survey.php\0'; fi
    if [[ -f yii2/composer.lock ]]; then printf 'yii2/composer.lock\0'; fi ;;
  rev-parse)
    if [[ "$TEST_WORLD_FAIL" = catalog_* && "$2" = HEAD^1 ]]; then echo a56229ef1808a1432248efbe44d95f3c8276210f; else printf '%040d\n' 1; fi ;;
  diff) [[ "$TEST_WORLD_FAIL" != catalog_changed ]] ;;
  *) exit 1 ;;
esac
MOCK
cat > "$test_root/world-bin/flock" <<'MOCK'
#!/usr/bin/env bash
[[ "$*" = '-n 9' && "$TEST_WORLD_FAIL" != lock ]]
MOCK
cat > "$test_root/world-bin/docker" <<'MOCK'
#!/usr/bin/env bash
set -eu
printf 'docker %s\n' "$*" >> "$TEST_LOG"
case "$1 $2" in
  'container inspect') [[ -f "$TEST_REPO/worker" ]] ;;
  'inspect -f')
    case "$3" in
      *com.docker.compose.oneoff*) echo False ;;
      '{{.Image}}') echo sha256:fixture ;;
      *'|{{.State.Running}}|'*) echo "sha256:fixture|true|$TEST_WORKER_HASH" ;;
      '{{.State.Running}}') [[ "$TEST_WORLD_FAIL" != worker ]] && echo true || echo false ;;
      *) [[ "$TEST_WORLD_FAIL" != label ]] && echo test || echo unrelated ;;
    esac ;;
  'stop --time'|'update --restart') ;;
  'rm ablaki-world-worker-test') rm -f "$TEST_REPO/worker" ;;
  *) echo "Unexpected Docker command: $*" >&2; exit 1 ;;
esac
MOCK
cat > "$test_root/world-bin/docker-compose" <<'MOCK'
#!/usr/bin/env bash
set -eu
printf 'compose %s\n' "$*" >> "$TEST_LOG"
case "$*" in
  *'telegram-auth/install')
    [[ "$*" == *'-e TELEGRAM_AUTH_INSTALL=confirmed-test-checkout '* && "$TEST_WORLD_FAIL" != catalog_telegram_error ]] ;;
  *'release/migration-status') [[ "$TEST_WORLD_FAIL" != catalog_pending ]] ;;
  *'release/test-survey-grants apply') [[ "$TEST_WORLD_FAIL" != grants_failed ]] ;;
  *'release/test-canteen-trip') [[ "$TEST_WORLD_FAIL" != haul_error ]] ;;
  *'release/test-pantry') [[ "$TEST_WORLD_FAIL" != pantry_error ]] ;;
  *'release/test-reserve') [[ "$TEST_WORLD_FAIL" != reserve_error ]] ;;
  *'release/test-space') [[ "$TEST_WORLD_FAIL" != space_error ]] ;;
  *'release/test-estate') [[ "$TEST_WORLD_FAIL" != estate_error ]] ;;
  *'release/test-aid') [[ "$TEST_WORLD_FAIL" != aid_error ]] ;;
  *'release/test-freight') [[ "$TEST_WORLD_FAIL" != freight_error ]] ;;
  *'release/test-cargo') [[ "$TEST_WORLD_FAIL" != cargo_error ]] ;;
  *'release/test-canteen-lots') [[ "$TEST_WORLD_FAIL" != canteen_error ]] ;;
  *'release/test-walk-path') [[ "$TEST_WORLD_FAIL" != walkpath_error ]] ;;
  *'release/test-discard') [[ "$TEST_WORLD_FAIL" != discard_error ]] ;;
  *'release/test-camp-survey') [[ "$TEST_WORLD_FAIL" != survey_error ]] ;;
  *'release/test-state')
    [[ "$TEST_WORLD_FAIL" != state && "$TEST_WORLD_FAIL" != space_unready && "$TEST_WORLD_FAIL" != estate_unready && "$TEST_WORLD_FAIL" != aid_unready && "$TEST_WORLD_FAIL" != freight_unready && "$TEST_WORLD_FAIL" != cargo_unready && "$TEST_WORLD_FAIL" != reserve_unready && "$TEST_WORLD_FAIL" != pantry_unready && "$TEST_WORLD_FAIL" != haul_unready && "$TEST_WORLD_FAIL" != canteen_unready && "$TEST_WORLD_FAIL" != walkpath_unready && "$TEST_WORLD_FAIL" != discard_unready && "$TEST_WORLD_FAIL" != survey_unready && "$TEST_WORLD_FAIL" != grants_unready && "$TEST_WORLD_FAIL" != catalog_unready ]] || exit 2
    echo '{"ready":true,"schema":44,"profile":5}' ;;
  *'release/test-install')
    [[ -e "$TEST_DEPLOY_ROOT/world-activation.pending" ]]
    if [[ "$TEST_WORLD_FAIL" = setup ]]; then
      echo 'Exception SQLSTATE[23502] fixture-private-row in /web/yii2/console/migrations/fixture.php:12' >&2
      exit 23
    fi ;;
  *'release/test-profile '*) [[ "$TEST_WORLD_FAIL" != profile ]] || exit 25 ;;
  *'release/test-npc '*) [[ "$TEST_WORLD_FAIL" != npc ]] || exit 26 ;;
  *'release/test-country-capital') ;;
  *'release/test-terrain') [[ "$TEST_WORLD_FAIL" = relief ]] ;;
  *'release/test-worker 200') [[ "$TEST_WORLD_FAIL" != handlers ]] || exit 24 ;;
  'stop -t 60 nginx php'|'up -d --no-deps php nginx') ;;
  'ps -q php') echo php-id ;;
  'port nginx 80') echo 0.0.0.0:3180 ;;
  'run -d --no-deps --name ablaki-world-worker-test '*) touch "$TEST_REPO/worker" ;;
  *) echo "Unexpected Compose command: $*" >&2; exit 1 ;;
esac
MOCK
cat > "$test_root/world-bin/curl" <<'MOCK'
#!/usr/bin/env bash
set -eu
if [[ "${TEST_FAIL:-}" = live_* ]]; then
  if [[ "$TEST_FAIL" = live_prod_html ]]; then echo '<html>Error</html>'; else echo '{"users":1}'; fi
  exit 0
fi
[[ "$TEST_WORLD_FAIL" != http ]] || exit 22
output=''
write=false
while [[ $# -gt 0 ]]; do
  case "$1" in
    -o|--output) output=$2; shift ;;
    --write-out) write=true; shift ;;
  esac
  shift
done
[[ -z "$output" ]] || printf '{"users":1}\n' > "$output"
[[ "$write" != true ]] || printf 401
MOCK
chmod +x "$test_root/world-bin/"*
export PATH="$test_root/world-bin:$PATH"
for scenario in cold warm grants_ok grants_unready grants_changed grants_failed space_ok space_changed space_error space_unready estate_ok estate_changed estate_error estate_unready aid_ok aid_changed aid_error aid_unready freight_ok freight_changed freight_error freight_unready cargo_ok cargo_changed cargo_error cargo_unready reserve_ok reserve_changed reserve_error reserve_unready pantry_ok pantry_changed pantry_error pantry_unready haul_ok haul_changed haul_error haul_unready canteen_ok canteen_changed canteen_error canteen_unready walkpath_ok walkpath_changed walkpath_error walkpath_unready discard_ok discard_changed discard_error discard_unready survey_ok survey_changed survey_error survey_unready relief relief_cold resume catalog_verified catalog_unready catalog_pending catalog_telegram_error catalog_changed changed profile_changed setup handlers worker label lock state profile npc http vendor_patch vendor_changed; do
  TEST_WORLD_FAIL=$scenario
  TEST_REPO="$test_root/world-$scenario/repo"
  TEST_DEPLOY_ROOT="$test_root/world-$scenario/deploy"
  mkdir -p "$TEST_REPO/yii2/console" "$TEST_REPO/yii2/common/modules/world/data/economy" "$TEST_DEPLOY_ROOT"
  TEST_REPO=$(cd "$TEST_REPO" && pwd -P)
  TEST_DEPLOY_ROOT=$(cd "$TEST_DEPLOY_ROOT" && pwd -P)
  printf 'installer v1\n' > "$TEST_REPO/.installer"
  printf '# Preserved settings\nDB_FIXTURE=preserved\nWORLD_READ=1\nWORLD_SOCKET_WAKE_HOST=world-socket\n' > "$TEST_REPO/.env"
  cp "$TEST_REPO/.env" "$TEST_REPO/env-before"
  cp "$source_root/yii2/console/world-worker-loop.sh" "$TEST_REPO/yii2/console/"
  touch "$TEST_REPO/yii2/common/modules/world/Module.php" "$TEST_REPO/worker"
  printf 'profile\n' > "$TEST_REPO/yii2/common/modules/world/data/economy/closed-test-v1.json"
  TEST_WORKER_HASH=$(sha256sum "$TEST_REPO/yii2/console/world-worker-loop.sh" | cut -d' ' -f1)
  TEST_LOG="$TEST_REPO/commands.log"
  : > "$TEST_LOG"
  (cd "$TEST_REPO"; sha256sum .installer | sha256sum | cut -d' ' -f1) > "$TEST_DEPLOY_ROOT/world-installation.sha256"
  unset TEST_PREVIOUS_LOCK
  if [[ "$scenario" = vendor_* ]]; then
    echo old > "$TEST_REPO/yii2/composer.lock"
    TEST_PREVIOUS_LOCK=$(sha256sum "$TEST_REPO/yii2/composer.lock" | cut -d' ' -f1)
    export TEST_PREVIOUS_LOCK
    (cd "$TEST_REPO"; sha256sum .installer yii2/composer.lock | sha256sum | cut -d' ' -f1) > "$TEST_DEPLOY_ROOT/world-installation.sha256"
    echo updated > "$TEST_REPO/yii2/composer.lock"
    if [[ "$scenario" = vendor_changed ]]; then echo changed > "$TEST_REPO/.installer"; fi
  fi
  sha256sum "$TEST_REPO/yii2/common/modules/world/data/economy/closed-test-v1.json" | cut -d' ' -f1 > "$TEST_DEPLOY_ROOT/world-profile.sha256"
  case "$scenario" in
    cold|setup|handlers|worker|profile) rm "$TEST_DEPLOY_ROOT/world-installation.sha256" ;;
    pantry_*)
      mkdir -p "$TEST_DEPLOY_ROOT/postgresql16" "$TEST_REPO/yii2/console/world-migrations"
      touch "$TEST_DEPLOY_ROOT/postgresql16/active" "$TEST_REPO/yii2/console/world-migrations/m270101_180000_paid_root_units.php" "$TEST_REPO/yii2/console/world-migrations/m270101_190000_dry_pantry.php"
      if [[ "$scenario" = pantry_changed ]]; then echo changed >> "$TEST_REPO/.installer"; fi ;;
    reserve_*)
      mkdir -p "$TEST_DEPLOY_ROOT/postgresql16" "$TEST_REPO/yii2/console/world-migrations"
      touch "$TEST_DEPLOY_ROOT/postgresql16/active" "$TEST_REPO/yii2/console/world-migrations/m270101_200000_canteen_reserve.php"
      if [[ "$scenario" = reserve_changed ]]; then echo changed >> "$TEST_REPO/.installer"; fi ;;
    space_*)
      mkdir -p "$TEST_DEPLOY_ROOT/postgresql16" "$TEST_REPO/yii2/console/world-migrations"
      touch "$TEST_DEPLOY_ROOT/postgresql16/active" "$TEST_REPO/yii2/console/world-migrations/m270102_181000_world_space_v1.php"
      if [[ "$scenario" = space_changed ]]; then echo changed >> "$TEST_REPO/.installer"; fi ;;
    estate_*)
      mkdir -p "$TEST_DEPLOY_ROOT/postgresql16" "$TEST_REPO/yii2/console/world-migrations"
      touch "$TEST_DEPLOY_ROOT/postgresql16/active" "$TEST_REPO/yii2/console/world-migrations/m270102_030000_estate_receipts.php"
      if [[ "$scenario" = estate_changed ]]; then echo changed >> "$TEST_REPO/.installer"; fi ;;
    aid_*)
      mkdir -p "$TEST_DEPLOY_ROOT/postgresql16" "$TEST_REPO/yii2/console/world-migrations"
      touch "$TEST_DEPLOY_ROOT/postgresql16/active" "$TEST_REPO/yii2/console/world-migrations/m270102_020000_district_aid.php"
      if [[ "$scenario" = aid_changed ]]; then echo changed >> "$TEST_REPO/.installer"; fi ;;
    freight_*)
      mkdir -p "$TEST_DEPLOY_ROOT/postgresql16" "$TEST_REPO/yii2/console/world-migrations"
      touch "$TEST_DEPLOY_ROOT/postgresql16/active" "$TEST_REPO/yii2/console/world-migrations/m270102_010000_district_freight.php"
      if [[ "$scenario" = freight_changed ]]; then echo changed >> "$TEST_REPO/.installer"; fi ;;
    cargo_*)
      mkdir -p "$TEST_DEPLOY_ROOT/postgresql16" "$TEST_REPO/yii2/console/world-migrations"
      touch "$TEST_DEPLOY_ROOT/postgresql16/active" "$TEST_REPO/yii2/console/world-migrations/m270101_210000_drying_cargo.php"
      if [[ "$scenario" = cargo_changed ]]; then echo changed >> "$TEST_REPO/.installer"; fi ;;
    haul_*)
      mkdir -p "$TEST_DEPLOY_ROOT/postgresql16" "$TEST_REPO/yii2/console/world-migrations"
      touch "$TEST_DEPLOY_ROOT/postgresql16/active" "$TEST_REPO/yii2/console/world-migrations/m270101_170000_canteen_trip.php"
      if [[ "$scenario" = haul_changed ]]; then echo changed >> "$TEST_REPO/.installer"; fi ;;
    canteen_*)
      mkdir -p "$TEST_DEPLOY_ROOT/postgresql16" "$TEST_REPO/yii2/console/world-migrations"
      touch "$TEST_DEPLOY_ROOT/postgresql16/active" "$TEST_REPO/yii2/console/world-migrations/m270101_160000_canteen_lots.php"
      if [[ "$scenario" = canteen_changed ]]; then echo changed >> "$TEST_REPO/.installer"; fi ;;
    walkpath_*)
      mkdir -p "$TEST_DEPLOY_ROOT/postgresql16" "$TEST_REPO/yii2/console/world-migrations"
      touch "$TEST_DEPLOY_ROOT/postgresql16/active" "$TEST_REPO/yii2/console/world-migrations/m261231_120000_walk_path.php"
      if [[ "$scenario" = walkpath_changed ]]; then echo changed >> "$TEST_REPO/.installer"; fi ;;
    discard_*)
      mkdir -p "$TEST_DEPLOY_ROOT/postgresql16" "$TEST_REPO/yii2/console/world-migrations"
      touch "$TEST_DEPLOY_ROOT/postgresql16/active" "$TEST_REPO/yii2/console/world-migrations/m261230_191000_voluntary_discard.php"
      if [[ "$scenario" = discard_changed ]]; then echo changed >> "$TEST_REPO/.installer"; fi ;;
    survey_*)
      mkdir -p "$TEST_DEPLOY_ROOT/postgresql16" "$TEST_REPO/yii2/console/world-migrations"
      touch "$TEST_DEPLOY_ROOT/postgresql16/active" "$TEST_REPO/yii2/console/world-migrations/m261229_080000_camp_survey.php"
      if [[ "$scenario" = survey_changed ]]; then echo changed >> "$TEST_REPO/.installer"; fi ;;
    grants_*|relief|relief_cold)
      mkdir -p "$TEST_DEPLOY_ROOT/postgresql16"; touch "$TEST_DEPLOY_ROOT/postgresql16/active"
      if [[ "$scenario" = relief_cold || "$scenario" = grants_changed ]]; then echo changed >> "$TEST_REPO/.installer"; fi ;;
    catalog_*)
      mkdir -p "$TEST_DEPLOY_ROOT/postgresql16"
      touch "$TEST_DEPLOY_ROOT/postgresql16/active" "$TEST_DEPLOY_ROOT/world-activation.pending"
      printf 'WORLD_WRITE=1\nSTORAGE_V2=1\nECONOMY_TICK=1\nWORLD_WORKER=1\nWORLD_TEST_MODE=1\n' >> "$TEST_REPO/.env" ;;
    resume) touch "$TEST_DEPLOY_ROOT/world-activation.pending" ;;
    changed) printf 'installer v2\n' > "$TEST_REPO/.installer" ;;
    profile_changed) echo previous > "$TEST_DEPLOY_ROOT/world-profile.sha256" ;;
  esac
  sed -e "s@/var/code/ablaki@$TEST_REPO@g" -e "s@/opt/ablaki-backend-test@$TEST_DEPLOY_ROOT@g" \
    "$source_root/deploy/world-open-test.sh" > "$TEST_REPO/activate.sh"
  status=0
  base=''
  if [[ "$scenario" = grants_* ]]; then base=77b52ce99250788378fa0e6d3d866a777ebf740f; fi
  if [[ "$scenario" = haul_* ]]; then base=3bd6921d01bc230b02d2142bd928f01f995c5bed; fi
  if [[ "$scenario" = pantry_* ]]; then base=a8f896afc3fbf9f197ee2610e72d8d6c8858d08e; fi
  if [[ "$scenario" = reserve_* ]]; then base=d76229d2c95cf61970142fc309eb07bc3cf1691f; fi
  if [[ "$scenario" = space_* ]]; then base=9ff554ea3adae5d236f16f4059ac09f8a7b1fae1; fi
  if [[ "$scenario" = estate_* ]]; then base=0e57ef2e15a9a05cc70c3e8ef40f28b0b36b70b1; fi
  if [[ "$scenario" = aid_* ]]; then base=d13eb5bd756ced89070bb2e81b6b680cef4bc5fa; fi
  if [[ "$scenario" = freight_* ]]; then base=4628a60aefd25ee4610fdfd96525026e0af0ba48; fi
  if [[ "$scenario" = cargo_* ]]; then base=1ff58bc02234932b7fa45ec820a526bfce24b868; fi
  if [[ "$scenario" = canteen_* ]]; then base=72c0357e495054cdb282310f5351f68e5ed42aea; fi
  if [[ "$scenario" = walkpath_* ]]; then base=8de748fdd322b1299f8961a028df1b8796ca98e4; fi
  if [[ "$scenario" = discard_* ]]; then base=50314e2961d5b53a2b30988a7e319fe76e749962; fi
  if [[ "$scenario" = survey_* ]]; then base=249897ff20f1f0cbff928d3edce3347629126ee8; fi
  if [[ "$scenario" = relief* ]]; then base=a2df5940e49fa96c23c44a438613c0fbff7d59be; fi
  if [[ "$scenario" = warm || "$scenario" = cold ]]; then base=fa12accdf9504c4a7c6bf6d94a09a8114e40f961; fi
  bash "$TEST_REPO/activate.sh" changed fedornabilkin "$base" > "$TEST_REPO/output.log" 2>&1 || status=$?
  unset TEST_PREVIOUS_LOCK
  if [[ "$scenario" != catalog_* ]] && grep -q 'telegram-auth/install' "$TEST_LOG"; then exit 1; fi
  if [[ "$scenario" != grants_* ]] && grep -q 'release/test-survey-grants' "$TEST_LOG"; then exit 1; fi
  case "$scenario" in
    grants_*)
      if [[ "$scenario" = grants_ok ]]; then
        [[ "$status" = 0 ]]
        grep -q 'READY ' "$TEST_REPO/output.log"
      else
        [[ "$status" != 0 && ! -e "$TEST_DEPLOY_ROOT/world-activation.pending" ]]
      fi
      if [[ "$scenario" = grants_ok || "$scenario" = grants_failed ]]; then
        [[ "$(grep -c 'release/test-survey-grants apply' "$TEST_LOG")" = 1 ]]
      elif grep -q 'release/test-survey-grants' "$TEST_LOG"; then exit 1; fi
      cmp "$TEST_REPO/.env" "$TEST_REPO/env-before"
      if grep -Eq 'release/test-install|compose stop|docker stop|release/test-terrain|release/test-camp-survey' "$TEST_LOG"; then exit 1; fi ;;
    pantry_*)
      if [[ "$scenario" = pantry_ok ]]; then
        [[ "$status" = 0 ]]
        grep -q 'READY ' "$TEST_REPO/output.log"
      else
        [[ "$status" != 0 && ! -e "$TEST_DEPLOY_ROOT/world-activation.pending" ]]
      fi
      if [[ "$scenario" = pantry_changed ]]; then
        ! grep -q 'release/test-pantry' "$TEST_LOG"
      else
        [[ "$(grep -c 'release/test-pantry' "$TEST_LOG")" = 1 ]]
      fi
      cmp "$TEST_REPO/.env" "$TEST_REPO/env-before"
      ! grep -Eq 'release/test-install|compose stop|docker stop|release/test-terrain|release/test-worker' "$TEST_LOG" ;;
    reserve_*)
      if [[ "$scenario" = reserve_ok ]]; then
        [[ "$status" = 0 ]]
        grep -q 'READY ' "$TEST_REPO/output.log"
      else
        [[ "$status" != 0 && ! -e "$TEST_DEPLOY_ROOT/world-activation.pending" ]]
      fi
      if [[ "$scenario" = reserve_changed ]]; then
        ! grep -q 'release/test-reserve' "$TEST_LOG"
      else
        [[ "$(grep -c 'release/test-reserve' "$TEST_LOG")" = 1 ]]
      fi
      cmp "$TEST_REPO/.env" "$TEST_REPO/env-before"
      ! grep -Eq 'release/test-install|compose stop|docker stop|release/test-terrain|release/test-worker' "$TEST_LOG" ;;
    space_*)
      ! grep -Eq 'release/test-profile|release/test-npc' "$TEST_LOG"
      if [[ "$scenario" = space_ok ]]; then
        [[ "$status" = 0 ]]
        grep -q 'READY ' "$TEST_REPO/output.log"
      else
        [[ "$status" != 0 && ! -e "$TEST_DEPLOY_ROOT/world-activation.pending" ]]
      fi
      if [[ "$scenario" = space_changed ]]; then
        ! grep -q 'release/test-space' "$TEST_LOG"
      else
        [[ "$(grep -c 'release/test-space' "$TEST_LOG")" = 1 ]]
      fi
      cmp "$TEST_REPO/.env" "$TEST_REPO/env-before"
      ! grep -Eq 'release/test-install|compose stop|docker stop|release/test-terrain|release/test-worker' "$TEST_LOG" ;;
    estate_*)
      if [[ "$scenario" = estate_ok ]]; then
        [[ "$status" = 0 ]]
        grep -q 'READY ' "$TEST_REPO/output.log"
      else
        [[ "$status" != 0 && ! -e "$TEST_DEPLOY_ROOT/world-activation.pending" ]]
      fi
      if [[ "$scenario" = estate_changed ]]; then
        ! grep -q 'release/test-estate' "$TEST_LOG"
      else
        [[ "$(grep -c 'release/test-estate' "$TEST_LOG")" = 1 ]]
      fi
      cmp "$TEST_REPO/.env" "$TEST_REPO/env-before"
      ! grep -Eq 'release/test-install|compose stop|docker stop|release/test-terrain|release/test-worker' "$TEST_LOG" ;;
    aid_*)
      if [[ "$scenario" = aid_ok ]]; then
        [[ "$status" = 0 ]]
        grep -q 'READY ' "$TEST_REPO/output.log"
      else
        [[ "$status" != 0 && ! -e "$TEST_DEPLOY_ROOT/world-activation.pending" ]]
      fi
      if [[ "$scenario" = aid_changed ]]; then
        ! grep -q 'release/test-aid' "$TEST_LOG"
      else
        [[ "$(grep -c 'release/test-aid' "$TEST_LOG")" = 1 ]]
      fi
      cmp "$TEST_REPO/.env" "$TEST_REPO/env-before"
      ! grep -Eq 'release/test-install|compose stop|docker stop|release/test-terrain|release/test-worker' "$TEST_LOG" ;;
    freight_*)
      if [[ "$scenario" = freight_ok ]]; then
        [[ "$status" = 0 ]]
        grep -q 'READY ' "$TEST_REPO/output.log"
      else
        [[ "$status" != 0 && ! -e "$TEST_DEPLOY_ROOT/world-activation.pending" ]]
      fi
      if [[ "$scenario" = freight_changed ]]; then
        ! grep -q 'release/test-freight' "$TEST_LOG"
      else
        [[ "$(grep -c 'release/test-freight' "$TEST_LOG")" = 1 ]]
      fi
      cmp "$TEST_REPO/.env" "$TEST_REPO/env-before"
      ! grep -Eq 'release/test-install|compose stop|docker stop|release/test-terrain|release/test-worker' "$TEST_LOG" ;;
    cargo_*)
      if [[ "$scenario" = cargo_ok ]]; then
        [[ "$status" = 0 ]]
        grep -q 'READY ' "$TEST_REPO/output.log"
      else
        [[ "$status" != 0 && ! -e "$TEST_DEPLOY_ROOT/world-activation.pending" ]]
      fi
      if [[ "$scenario" = cargo_changed ]]; then
        ! grep -q 'release/test-cargo' "$TEST_LOG"
      else
        [[ "$(grep -c 'release/test-cargo' "$TEST_LOG")" = 1 ]]
      fi
      cmp "$TEST_REPO/.env" "$TEST_REPO/env-before"
      ! grep -Eq 'release/test-install|compose stop|docker stop|release/test-terrain|release/test-worker' "$TEST_LOG" ;;
    haul_*)
      if [[ "$scenario" = haul_ok ]]; then
        [[ "$status" = 0 ]]
        grep -q 'READY ' "$TEST_REPO/output.log"
      else
        [[ "$status" != 0 && ! -e "$TEST_DEPLOY_ROOT/world-activation.pending" ]]
      fi
      if [[ "$scenario" = haul_changed ]]; then
        ! grep -q 'release/test-canteen-trip' "$TEST_LOG"
      else
        [[ "$(grep -c 'release/test-canteen-trip' "$TEST_LOG")" = 1 ]]
      fi
      cmp "$TEST_REPO/.env" "$TEST_REPO/env-before"
      ! grep -Eq 'release/test-install|compose stop|docker stop|release/test-terrain|release/test-worker' "$TEST_LOG" ;;
    canteen_*)
      if [[ "$scenario" = canteen_ok ]]; then
        [[ "$status" = 0 ]]
        grep -q 'READY ' "$TEST_REPO/output.log"
      else
        [[ "$status" != 0 && ! -e "$TEST_DEPLOY_ROOT/world-activation.pending" ]]
      fi
      if [[ "$scenario" = canteen_changed ]]; then
        ! grep -q 'release/test-canteen-lots' "$TEST_LOG"
      else
        [[ "$(grep -c 'release/test-canteen-lots' "$TEST_LOG")" = 1 ]]
      fi
      cmp "$TEST_REPO/.env" "$TEST_REPO/env-before"
      ! grep -Eq 'release/test-install|compose stop|docker stop|release/test-terrain|release/test-worker' "$TEST_LOG" ;;
    walkpath_*)
      if [[ "$scenario" = walkpath_ok ]]; then
        [[ "$status" = 0 ]]
        grep -q 'READY ' "$TEST_REPO/output.log"
      else
        [[ "$status" != 0 && ! -e "$TEST_DEPLOY_ROOT/world-activation.pending" ]]
      fi
      if [[ "$scenario" = walkpath_changed ]]; then
        ! grep -q 'release/test-walk-path' "$TEST_LOG"
      else
        [[ "$(grep -c 'release/test-walk-path' "$TEST_LOG")" = 1 ]]
      fi
      cmp "$TEST_REPO/.env" "$TEST_REPO/env-before"
      ! grep -Eq 'release/test-install|compose stop|docker stop|release/test-terrain|release/test-worker' "$TEST_LOG" ;;
    discard_*)
      if [[ "$scenario" = discard_ok ]]; then
        [[ "$status" = 0 ]]
        grep -q 'READY ' "$TEST_REPO/output.log"
      else
        [[ "$status" != 0 && ! -e "$TEST_DEPLOY_ROOT/world-activation.pending" ]]
      fi
      if [[ "$scenario" = discard_changed ]]; then
        ! grep -q 'release/test-discard' "$TEST_LOG"
      else
        [[ "$(grep -c 'release/test-discard' "$TEST_LOG")" = 1 ]]
      fi
      cmp "$TEST_REPO/.env" "$TEST_REPO/env-before"
      ! grep -Eq 'release/test-install|compose stop|docker stop|release/test-terrain|release/test-worker' "$TEST_LOG" ;;
    survey_*)
      if [[ "$scenario" = survey_ok ]]; then
        [[ "$status" = 0 ]]
        grep -q 'READY ' "$TEST_REPO/output.log"
      else
        [[ "$status" != 0 && ! -e "$TEST_DEPLOY_ROOT/world-activation.pending" ]]
      fi
      if [[ "$scenario" = survey_changed ]]; then
        ! grep -q 'release/test-camp-survey' "$TEST_LOG"
      else
        [[ "$(grep -c 'release/test-camp-survey' "$TEST_LOG")" = 1 ]]
      fi
      cmp "$TEST_REPO/.env" "$TEST_REPO/env-before"
      ! grep -Eq 'release/test-install|compose stop|docker stop|release/test-terrain|release/test-worker' "$TEST_LOG" ;;
    vendor_changed)
      [[ "$status" != 0 ]]
      ! grep -Eq 'release/test-install|compose stop|docker stop' "$TEST_LOG"
      ;;
    relief)
      [[ "$status" = 0 && "$(grep -c 'release/test-terrain' "$TEST_LOG")" = 1 ]]
      ! grep -Eq 'release/test-install|compose stop|docker stop' "$TEST_LOG"
      grep -q 'READY ' "$TEST_REPO/output.log" ;;
    relief_cold)
      [[ "$status" != 0 ]]
      ! grep -Eq 'release/test-terrain|release/test-install|compose stop|docker stop' "$TEST_LOG" ;;
    catalog_verified)
      [[ "$status" = 0 && ! -e "$TEST_DEPLOY_ROOT/world-activation.pending" ]]
      grep -q 'release/migration-status' "$TEST_LOG"
      [[ "$(grep -c 'telegram-auth/install' "$TEST_LOG")" = 1 ]]
      [[ "$(grep -n 'telegram-auth/install' "$TEST_LOG" | cut -d: -f1)" -lt "$(grep -n 'release/migration-status' "$TEST_LOG" | cut -d: -f1)" ]]
      grep -q 'release/test-state' "$TEST_LOG"
      grep -q 'release/test-worker 200' "$TEST_LOG"
      grep -Fxq 'compose up -d --no-deps php nginx' "$TEST_LOG"
      ! grep -Eq 'release/test-install|compose stop' "$TEST_LOG"
      grep -q 'READY ' "$TEST_REPO/output.log" ;;
    catalog_unready|catalog_pending|catalog_telegram_error|catalog_changed)
      [[ "$status" != 0 && -e "$TEST_DEPLOY_ROOT/world-activation.pending" ]]
      ! grep -Eq 'compose up|release/test-install|release/test-worker' "$TEST_LOG" ;;
    cold|warm|resume|changed|profile_changed|vendor_patch)
      [[ "$status" = 0 ]] || { cat "$TEST_REPO/output.log"; exit 1; }
      [[ ! -e "$TEST_DEPLOY_ROOT/world-activation.pending" ]]
      grep -q 'READY ' "$TEST_REPO/output.log"
      if [[ "$scenario" = warm || "$scenario" = profile_changed || "$scenario" = vendor_patch ]]; then
        cmp "$TEST_REPO/.env" "$TEST_REPO/env-before"
        ! grep -Eq 'release/test-install|compose stop|release/test-worker|docker stop' "$TEST_LOG"
      else
        grep -q 'release/test-install' "$TEST_LOG"
        grep -Fxq 'compose up -d --no-deps php nginx' "$TEST_LOG"
      fi
      if [[ "$scenario" = profile_changed ]]; then grep -q 'release/test-profile 1 fedornabilkin' "$TEST_LOG"; else grep -q 'release/test-profile 0 fedornabilkin' "$TEST_LOG"; fi
      grep -q 'release/test-npc fedornabilkin' "$TEST_LOG"
      if [[ "$scenario" = warm ]]; then
        grep -q 'release/test-country-capital' "$TEST_LOG"
      else
        ! grep -q 'release/test-country-capital' "$TEST_LOG"
      fi
      ;;
    *)
      [[ "$status" != 0 ]] || { cat "$TEST_REPO/output.log"; exit 1; }
      ! grep -q 'READY ' "$TEST_REPO/output.log"
      if [[ "$scenario" = setup ]]; then
        grep -Fq '::error title=Test world command::release/test-install exited 23 console/migrations/fixture.php:12 SQLSTATE[23502]' "$TEST_REPO/output.log"
        ! grep -F '::error' "$TEST_REPO/output.log" | grep -q 'fixture-private-row'
      fi
      if [[ "$scenario" = label || "$scenario" = lock ]]; then ! grep -q '^docker stop' "$TEST_LOG"; fi
      if [[ "$scenario" = setup || "$scenario" = handlers || "$scenario" = worker || "$scenario" = profile || "$scenario" = state ]]; then [[ -e "$TEST_DEPLOY_ROOT/world-activation.pending" ]]; fi
      ;;
  esac
  grep -Fxq 'DB_FIXTURE=preserved' "$TEST_REPO/.env"
  ! grep -Eq 'pg_dump|pg_restore|createdb|dropdb|world-verify-test' "$TEST_LOG"
  printf 'PASS test release activation: %s\n' "$scenario"
done

# Real POSIX signals: finish the running batch, then exit without starting another.
# Windows Git Bash does not implement POSIX subprocess signals; CI runs Linux.
if [[ "${OSTYPE:-}" != msys* && "${OSTYPE:-}" != cygwin* ]]; then
  python3 - "$source_root/yii2/console/world-worker-loop.sh" "$test_root" <<'PY'
import os, pathlib, signal, subprocess, sys, time
root = pathlib.Path(sys.argv[2]) / 'signals'
root.mkdir()
php = root / 'php'
php.write_text('#!/bin/sh\necho start >> "$BATCH_LOG"\nsleep 0.3\necho finish >> "$BATCH_LOG"\n')
php.chmod(0o755)
for sig in (signal.SIGTERM, signal.SIGQUIT):
    log = root / str(sig)
    env = dict(os.environ, PATH=str(root) + ':' + os.environ['PATH'], BATCH_LOG=str(log))
    process = subprocess.Popen(['/bin/sh', sys.argv[1]], env=env)
    try:
        deadline = time.monotonic() + 3
        while not log.exists() and time.monotonic() < deadline: time.sleep(0.01)
        assert log.exists(), 'worker did not start'
        process.send_signal(sig)
        assert process.wait(timeout=3) == 0
        assert log.read_text().splitlines() == ['start', 'finish'], 'batch interrupted or repeated'
    finally:
        if process.poll() is None: process.kill(); process.wait()
print('PASS worker TERM/QUIT finish current batch')
PY
else
  printf 'SKIP POSIX signal checks on Windows; required in Linux CI\n'
fi

export PATH="$test_root/bin:$PATH"
# The runtime transition keeps the old vendor/image until the new FPM is ready.
cat > "$test_root/bin/flock" <<'MOCK'
#!/usr/bin/env bash
exit 0
MOCK
cat > "$test_root/bin/docker" <<'MOCK'
#!/usr/bin/env bash
set -eu
printf 'docker %s\n' "$*" >> "$TEST_LOG"
case "$1" in
  container) [[ "$TEST_FAIL" = runtime_test ]] ;;
  inspect)
    case "$3" in
      '{{.Image}}') echo sha256:previous ;;
      '{{.Config.Image}}') echo fixture_php ;;
      '{{.State.Running}}') echo true ;;
      '{{index .Config.Labels "com.docker.compose.oneoff"}}')
        if [[ "$4" = worker-id ]]; then echo True; else echo False; fi ;;
      *) echo test ;;
    esac ;;
  run) if [[ "$TEST_FAIL" = runtime_warm || "$TEST_FAIL" = live_* ]]; then echo 8.3.36; else echo 7.3.2; fi ;;
  tag|start|stop) ;;
  *) exit 1 ;;
esac
MOCK
cat > "$test_root/bin/docker-compose" <<'MOCK'
#!/usr/bin/env bash
set -eu
printf 'compose %s\n' "$*" >> "$TEST_LOG"
case "$1" in
  ps)
    echo "$3-id"
    if [[ "$TEST_FAIL" = runtime_multiple && "$3" = php ]]; then echo worker-id; fi
    ;;
  build) [[ "$TEST_FAIL" != runtime_build ]] || exit 41 ;;
  stop|up) ;;
  exec) [[ "$TEST_FAIL" != runtime_start && "$TEST_FAIL" != live_*rollback ]] || exit 43 ;;
  port) echo 127.0.0.1:3180 ;;
  run)
    if [[ "$*" = *' composer php install '* ]]; then
      args=("$@")
      for ((i=0; i<${#args[@]}; i++)); do
        if [[ "${args[i]}" = -v ]]; then vendor_path=${args[i+1]%:/web/yii2/vendor}; break; fi
      done
      mkdir -p "$vendor_path"
      printf 'new vendor\n' > "$vendor_path/autoload.php"
      [[ "$TEST_FAIL" != runtime_install ]] || exit 42
    fi ;;
  *) exit 1 ;;
esac
MOCK
chmod +x "$test_root/bin/"*
for scenario in runtime_warm runtime_build runtime_install runtime_start runtime_production runtime_test runtime_multiple live_success live_rollback live_mismatch live_prod_success live_prod_rollback live_prod_html; do
  TEST_FAIL=$scenario
  TEST_REPO="$test_root/$scenario"
  mkdir -p "$TEST_REPO/.git" "$TEST_REPO/yii2/vendor" "$TEST_REPO/.php-runtime-upgrade" "$TEST_REPO/docker"
  TEST_REPO=$(cd "$TEST_REPO" && pwd -P)
  TEST_LOG="$TEST_REPO/commands.log"
  cp -R "$source_root/docker/php" "$source_root/docker/composer" "$TEST_REPO/docker/"
  cp "$source_root/yii2/composer.json" "$source_root/yii2/composer.lock" "$TEST_REPO/yii2/"
  printf 'existing vendor\n' > "$TEST_REPO/yii2/vendor/autoload.php"
  printf 'local environment\n' > "$TEST_REPO/.env"
  (
    cd "$TEST_REPO"
    sha256sum docker/php/Dockerfile docker/php/runtime.ini docker/php/security-fpm.conf docker/php/entrypoint.sh docker/composer/Dockerfile docker/composer/entrypoint.sh yii2/composer.json yii2/composer.lock | sha256sum | cut -d' ' -f1 > .php-runtime-upgrade/active
  )
  target=production
  runtime_args=()
  [[ "$scenario" != runtime_test ]] || target=test
  if [[ "$scenario" = live_* ]]; then
    target=test
    chmod 755 "$TEST_REPO/yii2/vendor"
    chmod 644 "$TEST_REPO/yii2/vendor/autoload.php"
    mkdir "$TEST_REPO/deploy"
    cp "$source_root/deploy/exchange-vendor.py" "$TEST_REPO/deploy/"
    TEST_PREVIOUS_LOCK=$(sha256sum "$TEST_REPO/yii2/composer.lock" | cut -d' ' -f1)
    export TEST_PREVIOUS_LOCK
    if [[ "$scenario" = live_prod_* ]]; then
      target=production
      runtime_args=("$TEST_PREVIOUS_LOCK")
      unset TEST_PREVIOUS_LOCK
    fi
    echo updated > "$TEST_REPO/yii2/composer.lock"
    if [[ "$scenario" = live_mismatch ]]; then echo changed >> "$TEST_REPO/docker/php/Dockerfile"; fi
    cp "$TEST_REPO/.php-runtime-upgrade/active" "$TEST_REPO/before"
  fi
  status=0
  (umask 077; bash "$source_root/deploy/php-runtime-upgrade.sh" "$TEST_REPO" "$target" "${runtime_args[@]}") > "$TEST_REPO/output.log" 2>&1 || status=$?
  unset TEST_PREVIOUS_LOCK
  case "$scenario" in
    live_*)
      ! grep -Eq '^compose (build|stop|up)|^docker stop' "$TEST_LOG"
      if [[ "$target" = production ]]; then
        grep -q 'composer php install .*--no-dev' "$TEST_LOG"
        grep -q 'release/migration-status' "$TEST_LOG"
        ! grep -Eq 'WORLD_TEST|release/test-state' "$TEST_LOG"
      fi
      if [[ "$scenario" = live_*success ]]; then
        [[ "$status" = 0 ]] || { cat "$TEST_REPO/output.log"; exit 1; }
        grep -q '^compose run .*--user www-data .*php -r' "$TEST_LOG"
        [[ "$(stat -c %a "$TEST_REPO/yii2/vendor")" = 755 && "$(stat -c %a "$TEST_REPO/yii2/vendor/autoload.php")" = 644 ]]
        [[ "$(cat "$TEST_REPO/yii2/vendor/autoload.php")" = 'new vendor' ]]
        [[ "$(cat "$TEST_REPO"/.php-runtime-upgrade/*/staged-vendor/autoload.php)" = 'existing vendor' ]]
        ! cmp -s "$TEST_REPO/.php-runtime-upgrade/active" "$TEST_REPO/before"
      else
        if [[ "$scenario" = live_*rollback ]]; then [[ "$status" = 43 ]]; else [[ "$status" != 0 ]]; fi
        [[ "$(cat "$TEST_REPO/yii2/vendor/autoload.php")" = 'existing vendor' ]]
        cmp "$TEST_REPO/.php-runtime-upgrade/active" "$TEST_REPO/before"
      fi
      ;;
    runtime_warm)
      [[ "$status" = 0 ]]
      ! grep -q '^compose build\|^compose stop\|^compose run' "$TEST_LOG"
      ;;
    runtime_build)
      [[ "$status" = 41 ]]
      ! grep -q '^compose stop\|^compose run' "$TEST_LOG"
      ;;
    runtime_install)
      [[ "$status" = 42 ]] || { cat "$TEST_REPO/output.log"; exit 1; }
      ! grep -q '^compose stop\|^docker stop' "$TEST_LOG"
      ;;
    runtime_start)
      [[ "$status" = 43 ]] || { cat "$TEST_REPO/output.log"; exit 1; }
      grep -Fxq 'docker tag sha256:previous fixture_php' "$TEST_LOG"
      grep -Fxq 'compose up -d --no-deps nginx' "$TEST_LOG"
      ;;
    *)
      [[ "$status" = 0 ]] || { cat "$TEST_REPO/output.log"; exit 1; }
      [[ "$(cat "$TEST_REPO/yii2/vendor/autoload.php")" = 'new vendor' ]]
      grep -Fxq 'compose stop -t 60 nginx php composer' "$TEST_LOG"
      if [[ "$target" = production ]]; then
        grep -q 'composer php install .*--no-dev' "$TEST_LOG"
      else
        ! grep -q -- '--no-dev' "$TEST_LOG"
        grep -Fxq 'docker stop --time 60 ablaki-world-worker-test' "$TEST_LOG"
      fi
      ;;
  esac
  if [[ "$scenario" = runtime_warm || "$scenario" = runtime_build || "$scenario" = runtime_install || "$scenario" = runtime_start ]]; then
    [[ "$(cat "$TEST_REPO/yii2/vendor/autoload.php")" = 'existing vendor' ]]
  fi
  [[ "$(cat "$TEST_REPO/.env")" = 'local environment' ]]
  ! grep -Eq 'pg_dump|mysqldump|pg_restore|down |reset|stop.*postgres|stop.*mysql' "$TEST_LOG"
  printf 'PASS deployment scenario: %s\n' "$scenario"
done
