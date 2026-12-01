#!/usr/bin/env bash
# Only temporary fixtures: no SSH, Docker daemon or real database.
set -Eeuo pipefail
source_root=$(cd "$(dirname "$0")/../.." && pwd)
test_root=$(mktemp -d)
trap 'rm -rf -- "$test_root"' EXIT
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
  ls-files) printf '.installer\0' ;;
  rev-parse) printf '%040d\n' 1 ;;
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
  *'release/test-state')
    [[ "$TEST_WORLD_FAIL" != state ]] || exit 2
    echo '{"ready":true,"schema":44,"profile":5}' ;;
  *'release/test-install')
    [[ -e "$TEST_DEPLOY_ROOT/world-activation.pending" ]]
    if [[ "$TEST_WORLD_FAIL" = setup ]]; then
      echo 'Exception SQLSTATE[23502] fixture-private-row in /web/yii2/console/migrations/fixture.php:12' >&2
      exit 23
    fi ;;
  *'release/test-profile '*) [[ "$TEST_WORLD_FAIL" != profile ]] || exit 25 ;;
  *'release/test-npc '*) [[ "$TEST_WORLD_FAIL" != npc ]] || exit 26 ;;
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
for scenario in cold warm resume changed profile_changed setup handlers worker label lock state profile npc http; do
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
  sha256sum "$TEST_REPO/yii2/common/modules/world/data/economy/closed-test-v1.json" | cut -d' ' -f1 > "$TEST_DEPLOY_ROOT/world-profile.sha256"
  case "$scenario" in
    cold|setup|handlers|worker|profile) rm "$TEST_DEPLOY_ROOT/world-installation.sha256" ;;
    resume) touch "$TEST_DEPLOY_ROOT/world-activation.pending" ;;
    changed) printf 'installer v2\n' > "$TEST_REPO/.installer" ;;
    profile_changed) echo previous > "$TEST_DEPLOY_ROOT/world-profile.sha256" ;;
  esac
  sed -e "s@/var/code/ablaki@$TEST_REPO@g" -e "s@/opt/ablaki-backend-test@$TEST_DEPLOY_ROOT@g" \
    "$source_root/deploy/world-open-test.sh" > "$TEST_REPO/activate.sh"
  status=0
  bash "$TEST_REPO/activate.sh" > "$TEST_REPO/output.log" 2>&1 || status=$?
  case "$scenario" in
    cold|warm|resume|changed|profile_changed)
      [[ "$status" = 0 ]] || { cat "$TEST_REPO/output.log"; exit 1; }
      [[ ! -e "$TEST_DEPLOY_ROOT/world-activation.pending" ]]
      grep -q 'READY ' "$TEST_REPO/output.log"
      if [[ "$scenario" = warm || "$scenario" = profile_changed ]]; then
        cmp "$TEST_REPO/.env" "$TEST_REPO/env-before"
        ! grep -Eq 'release/test-install|compose stop|release/test-worker|docker stop' "$TEST_LOG"
      else
        grep -q 'release/test-install' "$TEST_LOG"
        grep -Fxq 'compose up -d --no-deps php nginx' "$TEST_LOG"
      fi
      if [[ "$scenario" = profile_changed ]]; then grep -q 'release/test-profile 1 fedornabilkin' "$TEST_LOG"; else grep -q 'release/test-profile 0 fedornabilkin' "$TEST_LOG"; fi
      grep -q 'release/test-npc fedornabilkin' "$TEST_LOG"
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
  run) if [[ "$TEST_FAIL" = runtime_warm ]]; then echo 8.3.36; else echo 7.3.2; fi ;;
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
  exec) [[ "$TEST_FAIL" != runtime_start ]] || exit 43 ;;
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
for scenario in runtime_warm runtime_build runtime_install runtime_start runtime_production runtime_test runtime_multiple; do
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
  [[ "$scenario" != runtime_test ]] || target=test
  status=0
  bash "$source_root/deploy/php-runtime-upgrade.sh" "$TEST_REPO" "$target" > "$TEST_REPO/output.log" 2>&1 || status=$?
  case "$scenario" in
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
# Preparation fixtures exercise shell sequencing without contacting a server.
mkdir -p "$test_root/production-bin"
cat > "$test_root/production-bin/git" <<'MOCK'
#!/usr/bin/env bash
set -eu
while [[ "$1" = -c ]]; do shift 2; done
printf 'git %s\n' "$*" >> "$TEST_LOG"
case "$1" in
  symbolic-ref) echo master ;;
  status)
    [[ "$TEST_FAIL" != prep_dirty ]] || echo ' M file.php'
    [[ "$TEST_FAIL" != prep_local_compose && "$TEST_FAIL" != nginx_success ]] || echo ' M docker-compose.yaml'
    ;;
  rev-parse)
    if [[ "$TEST_FAIL" = nginx_unchecked ]]; then printf '%040d\n' 2; else printf '%040d\n' 1; fi
    ;;
  fetch|merge-base) ;;
  merge)
    if [[ "$TEST_FAIL" = prep_local_compose ]]; then printf 'repository config\n' > docker-compose.yaml; fi
    ;;
  stash|checkout|reset) ;;
  diff)
    if [[ "$2" = --name-only ]]; then
      echo docker/nginx/add/php.conf
      echo yii2/tests/release/world-economy-runtime.php
      [[ "$TEST_FAIL" != nginx_application ]] || echo yii2/api/controllers/WorldController.php
    fi
    [[ "$TEST_FAIL" != prep_runtime_changed ]]
    ;;
  *) exit 1 ;;
esac
MOCK
cat > "$test_root/production-bin/docker-compose" <<'MOCK'
#!/usr/bin/env bash
printf 'compose %s\n' "$*" >> "$TEST_LOG"
case "$*" in
  'ps -q php')
    printf 'abc123\n'
    [[ "$TEST_FAIL" != rating_success ]] || printf 'def456\n'
    ;;
  'exec -T nginx nginx -t') [[ "$TEST_FAIL" != nginx_invalid ]] ;;
  'exec -T nginx nginx -s reload') [[ "$TEST_FAIL" != nginx_reload_failed ]] ;;
  *) exit 1 ;;
esac
MOCK
cat > "$test_root/production-bin/docker" <<'MOCK'
#!/usr/bin/env bash
set -eu
printf 'docker %s\n' "$*" >> "$TEST_LOG"
case "$1" in
  inspect)
    case "$3" in
      '{{index .Config.Labels "com.docker.compose.oneoff"}}') if [[ "$4" = def456 ]]; then echo True; else echo False; fi ;;
      '{{index .Config.Labels "ablaki.world.worker"}}') echo production ;;
      *) echo true ;;
    esac
    ;;
  container) exit 0 ;;
  stop|start) ;;
  kill) [[ "$*" = 'kill --signal=USR2 abc123' ]] ;;
  exec)
    if [[ "$*" = *WORLD_RATING_PRECISION* ]]; then
      cat >/dev/null
      [[ -f "$TEST_REPO/yii2/common/runtime/financial-maintenance/paused" ]]
      grep -Fxq 'flock -x -w 180 9' "$TEST_LOG"
      [[ "$TEST_FAIL" != rating_failed ]] || exit 24
      echo '{}' > "$TEST_REPO/yii2/common/runtime/financial-maintenance/rating-precision-verified.json"
    elif [[ "$*" = *memory_limit* ]]; then
      cat >/dev/null
      [[ -f "$TEST_REPO/yii2/common/runtime/financial-maintenance/paused" ]]
      grep -Fxq 'flock -x -w 180 9' "$TEST_LOG"
      [[ "$(grep -Fc 'docker exec -i abc123 sh' "$TEST_LOG")" = 2 ]]
      [[ "$TEST_FAIL" != prep_conversion_failed ]] || exit 24
      echo '{}' > "$TEST_REPO/yii2/common/runtime/financial-maintenance/verified.json"
    fi
    ;;
  *) exit 1 ;;
esac
MOCK
cat > "$test_root/production-bin/flock" <<'MOCK'
#!/usr/bin/env bash
printf 'flock %s\n' "$*" >> "$TEST_LOG"
[[ "$*" != '-x -w 180 9' || "$TEST_FAIL" != prep_drain_failed ]]
MOCK
cat > "$test_root/production-bin/curl" <<'MOCK'
#!/usr/bin/env bash
printf 'read smoke\n' >> "$TEST_LOG"
MOCK
chmod +x "$test_root/production-bin/"*
export PATH="$test_root/production-bin:$PATH"
for scenario in prep_success prep_local_compose prep_dirty prep_runtime_changed prep_conversion_failed prep_drain_failed nginx_success nginx_invalid nginx_reload_failed nginx_unchecked nginx_application; do
  TEST_FAIL=$scenario
  TEST_REPO="$test_root/$scenario"
  TEST_LOG="$test_root/$scenario.log"
  : > "$TEST_LOG"
  mkdir -p "$TEST_REPO/.php-runtime-upgrade" "$TEST_REPO/docker/php" "$TEST_REPO/docker/composer" "$TEST_REPO/yii2/common/services/user" "$TEST_REPO/yii2/common/config" "$TEST_REPO/deploy"
  TEST_REPO=$(cd "$TEST_REPO" && pwd -P)
  for file in docker/php/Dockerfile docker/php/runtime.ini docker/php/security-fpm.conf docker/php/entrypoint.sh docker/composer/Dockerfile docker/composer/entrypoint.sh yii2/composer.json yii2/composer.lock yii2/common/services/user/FinancialMaintenanceBootstrap.php deploy/world-production-prepare.php; do
    printf 'fixture\n' > "$TEST_REPO/$file"
  done
  echo FinancialMaintenanceBootstrap > "$TEST_REPO/yii2/common/config/main.php"
  printf 'operator production config\n' > "$TEST_REPO/docker-compose.yaml"
  (cd "$TEST_REPO"; sha256sum docker/php/Dockerfile docker/php/runtime.ini docker/php/security-fpm.conf docker/php/entrypoint.sh docker/composer/Dockerfile docker/composer/entrypoint.sh yii2/composer.json yii2/composer.lock | sha256sum | cut -d' ' -f1) > "$TEST_REPO/.php-runtime-upgrade/active"
  printf 'drain fixture\n' > "$TEST_REPO/php-drain.sh"
  control="$TEST_REPO/yii2/common/runtime/financial-maintenance"
  if [[ "$scenario" = nginx_* ]]; then
    mkdir -p "$control"
    echo previously-activated > "$control/completed"
    printf 'printf "normal deploy\\n" >> "$TEST_LOG"\n' > "$TEST_REPO/backend-deploy.sh"
  fi
  sed -e "s@repo=/var/www/api.ablakin.ru@repo=$TEST_REPO@" -e "s@deploy_root=/opt/ablaki-backend@deploy_root=$TEST_REPO@" "$source_root/deploy/world-production-upgrade.sh" > "$TEST_REPO/runner.sh"
  status=0
  bash "$TEST_REPO/runner.sh" "$(printf '%040d' 1)" > "$TEST_REPO/output.log" 2>&1 || status=$?
  control="$TEST_REPO/yii2/common/runtime/financial-maintenance"
  case "$scenario" in
    nginx_success)
      [[ "$status" = 0 ]] || { cat "$TEST_REPO/output.log"; exit 1; }
      grep -Fxq 'compose exec -T nginx nginx -t' "$TEST_LOG"
      grep -Fxq 'compose exec -T nginx nginx -s reload' "$TEST_LOG"
      ! grep -q 'normal deploy\|^docker \|^flock \|git stash' "$TEST_LOG"
      [[ "$(cat "$TEST_REPO/docker-compose.yaml")" = 'operator production config' ]]
      ;;
    nginx_invalid|nginx_reload_failed|nginx_unchecked)
      [[ "$status" != 0 ]]
      ! grep -q 'normal deploy\|^docker \|^flock ' "$TEST_LOG"
      [[ "$scenario" = nginx_reload_failed ]] || ! grep -q 'nginx -s reload' "$TEST_LOG"
      [[ "$scenario" != nginx_unchecked ]] || ! grep -q '^git merge\|^compose ' "$TEST_LOG"
      ;;
    nginx_application)
      [[ "$status" = 0 ]]
      grep -Fxq 'normal deploy' "$TEST_LOG"
      ! grep -q '^compose ' "$TEST_LOG"
      ;;
    prep_success|prep_local_compose)
      [[ "$status" = 0 && -f "$control/completed" && ! -f "$control/paused" ]] || { cat "$TEST_REPO/output.log"; exit 1; }
      grep -Fxq 'flock -u 9' "$TEST_LOG"
      grep -Fxq 'read smoke' "$TEST_LOG"
      [[ "$(cat "$TEST_REPO/docker-compose.yaml")" = 'operator production config' ]]
      ;;
    prep_dirty|prep_runtime_changed)
      [[ "$status" != 0 && ! -e "$control/paused" ]]
      ! grep -q '^docker ' "$TEST_LOG"
      ;;
    prep_conversion_failed|prep_drain_failed)
      [[ "$status" != 0 && -f "$control/paused" && ! -f "$control/completed" ]]
      ! grep -q 'cron start\|flock -u 9' "$TEST_LOG"
      ;;
  esac
  if [[ "$scenario" = nginx_* ]]; then
    [[ ! -e "$control/paused" && "$(cat "$control/completed")" = previously-activated ]]
  fi
  ! grep -Eq '^docker (stop|restart|rm|run)|^make |reset|mysqldump|pg_restore' "$TEST_LOG"
  printf 'PASS production preparation: %s\n' "$scenario"
done

# The targeted rating repair pauses writers, retains the serving containers,
# and leaves a resumable pause on any failed migration.
for scenario in rating_success rating_failed rating_resume rating_finished rating_wrong_release; do
  TEST_FAIL=$scenario
  TEST_REPO="$test_root/$scenario"
  mkdir -p "$TEST_REPO/deploy" "$TEST_REPO/yii2/common/runtime/financial-maintenance"
  TEST_REPO=$(cd "$TEST_REPO" && pwd -P)
  TEST_LOG="$TEST_REPO/commands.log"
  : > "$TEST_LOG"
  control="$TEST_REPO/yii2/common/runtime/financial-maintenance"
  touch "$control/completed" "$control/writers.lock"
  echo 'operator config' > "$TEST_REPO/docker-compose.yaml"
  echo 'fixture' > "$TEST_REPO/deploy/php-drain.sh"
  echo 'fixture' > "$TEST_REPO/deploy/world-rating-precision.php"
  if [[ "$scenario" = rating_resume || "$scenario" = rating_finished || "$scenario" = rating_wrong_release ]]; then
    printf '%040d\n' 1 > "$control/rating-precision.pending"
    if [[ "$scenario" = rating_finished ]]; then echo '{}' > "$control/rating-precision-verified.json"; else touch "$control/paused"; fi
    [[ "$scenario" != rating_wrong_release ]] || printf '%040d\n' 2 > "$control/rating-precision.pending"
  fi
  sed "s@repo=/var/www/api.ablakin.ru@repo=$TEST_REPO@" "$source_root/deploy/world-rating-precision.sh" > "$TEST_REPO/runner.sh"
  status=0
  bash "$TEST_REPO/runner.sh" "$(printf '%040d' 1)" > "$TEST_REPO/output.log" 2>&1 || status=$?
  case "$scenario" in
    rating_success|rating_resume)
      [[ "$status" = 0 && ! -e "$control/paused" && ! -e "$control/rating-precision.pending" ]] || { cat "$TEST_REPO/output.log"; exit 1; }
      grep -Fxq 'docker stop --time 180 ablaki-world-worker-production' "$TEST_LOG"
      grep -Fxq 'docker start ablaki-world-worker-production' "$TEST_LOG"
      grep -Fxq 'flock -u 9' "$TEST_LOG"
      ;;
    rating_failed|rating_wrong_release)
      [[ "$status" != 0 && -f "$control/paused" && -f "$control/rating-precision.pending" ]]
      ! grep -q 'cron start\|flock -u 9\|docker start ' "$TEST_LOG"
      ;;
    rating_finished)
      [[ "$status" = 0 && ! -e "$control/paused" && ! -e "$control/rating-precision.pending" ]]
      ! grep -q '^docker ' "$TEST_LOG"
      ;;
  esac
  [[ "$(cat "$TEST_REPO/docker-compose.yaml")" = 'operator config' ]]
  ! grep -Eq '^make |^compose up|^docker (restart|rm)|migrate/up' "$TEST_LOG"
  printf 'PASS targeted rating release: %s\n' "$scenario"
done
