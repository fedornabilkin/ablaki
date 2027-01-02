#!/usr/bin/env bash
# Isolated Git origins, actual release and old-pool scripts, stubbed infrastructure.
set -Eeuo pipefail
source_root=$(cd "$(dirname "$0")/../.." && pwd)
tmp=$(mktemp -d)
trap 'rm -rf -- "$tmp"' EXIT
export TMPDIR=$tmp TRACE="$tmp/trace" PATH="$tmp/bin:$PATH"
mkdir -p "$tmp/bin"
cat > "$tmp/bin/docker-compose" <<'MOCK'
#!/bin/bash
set -eu
echo "compose $*" >> "$TRACE"
if [[ "$*" = *'tar -xf'* ]]; then
  tar tf - > "$TMPDIR/bundle"
  grep -q 'deploy/economy/check.php$' "$TMPDIR/bundle"
  echo "schema ${!#}" >> "$TRACE"
  [[ "$SCENARIO" != bad_schema ]]
elif [[ "$1" = run ]]; then
  [[ "$*" = *api/config/main.php:ro* && "$*" = *common/services:ro* ]]
  [[ "$SCENARIO" != bad_pool ]]
elif [[ "$*" == *'php sh' ]]; then
  cat >/dev/null
  [[ "$SCENARIO" != failed_drain ]]
fi
MOCK
cat > "$tmp/bin/docker" <<'MOCK'
#!/bin/bash
echo "docker $*" >> "$TRACE"
case "$*" in
  *'df -Pk'*) echo 'dev 1000000 1 1999999 1% /' ;;
  *'Labels'*) echo 'production|true' ;;
  *'State.Running'*) echo true ;;
  *'ExitCode'*) echo 0 ;;
  *'IPAddress'*) echo 127.0.0.2 ;;
  *sha256sum*) sha256sum yii2/common/modules/world/models/domain/WorldPresence.php ;;
esac
MOCK
cat > "$tmp/bin/python3" <<'MOCK'
#!/bin/bash
if [[ "$*" == '- 127.0.0.2' ]]; then cat >/dev/null; exit 0; fi
exec /usr/bin/python3 "$@"
MOCK
cat > "$tmp/bin/curl" <<'MOCK'
#!/bin/sh
echo '{"items":[]}'
MOCK
printf '#!/bin/sh\necho "fs 1999999 1 1999998 1%% /"\n' > "$tmp/bin/df"
printf '#!/bin/sh\nexit 0\n' > "$tmp/bin/sleep"
chmod +x "$tmp/bin/"*
git init -q -b master "$tmp/repo"
cd "$tmp/repo"
git config user.name Fixture
git config user.email fixture@example.invalid
mkdir -p deploy/postgresql docker/nginx/add yii2/{console/{controllers,world-migrations,migrations},common/{modules/world/models/domain,services},api/{controllers,config},backend/{controllers,views}}
for dir in yii2/{console/{controllers,world-migrations,migrations},common/services,api/controllers,backend/{controllers,views}}; do
  echo old > "$dir/file.php"
done
echo 'old' > yii2/common/modules/world/models/domain/WorldPresence.php
echo old > yii2/api/config/main.php
echo 'fastcgi_pass php:9000;' > docker/nginx/add/php.conf
echo 'services: {}' > docker-compose.yaml
echo '# fixture' > deploy/postgresql/environment.py
echo drain > deploy/php-drain.sh
git add .; git commit -qm base
base=$(git rev-parse HEAD)
mkdir -p deploy/economy docs/reports
echo checked > deploy/economy/check.php
echo catalog > docs/reports/2027-01-02-economy-schema.sql
echo migration > yii2/console/world-migrations/m270101_160000_canteen_lots.php
echo new > yii2/common/modules/world/models/domain/WorldPresence.php
git add .; git commit -qm application
app=$(git rev-parse HEAD)
sed "s/a46f1fd5124f1e36d0af498cc82df9cd4d30221e/$base/g;s|/var/www/api.ablakin.ru|$tmp/repo|g;s/-gt 122880/-gt 0/" "$source_root/deploy/atlas-live.sh" > deploy/atlas-live.sh
git add .; git commit -qm reviewed
reviewed=$(git rev-parse HEAD)
sed "s/a46f1fd5124f1e36d0af498cc82df9cd4d30221e/$base/g;s/^economy_game=.*/economy_game=$reviewed/;s|/var/www/api.ablakin.ru|$tmp/repo|g;s/-gt 122880/-gt 0/" "$source_root/deploy/production-release.sh" > "$tmp/run"
git commit --allow-empty -qm ready
candidate=$(git rev-parse HEAD)
git branch feature/83-economy-production
git clone --bare -q . "$tmp/origin"
git remote add origin "$tmp/origin"
git switch -q -C master "$base"
control=yii2/common/runtime/financial-maintenance
mkdir -p "$control"
for name in completed world-activation-verified.json rating-precision-verified.json; do echo 1 > "$control/$name"; done
run() {
  local mode=$1; shift
  SCENARIO="$mode" bash "$tmp/run" "$candidate" "$base" "$@" > "$tmp/out" 2>&1 || { cat "$tmp/out"; return 1; }
}
unchanged() {
  [[ "$(git rev-parse HEAD)" = "$base" && ! -e "$control/paused" && ! -e "$control/world-release.pending" ]]
  grep -Fq 'fastcgi_pass php:9000;' docker/nginx/add/php.conf
}
reject() { if run "$@" > "$tmp/denied"; then echo "Unexpected success $*"; exit 1; fi; unchanged; }
cat > "$tmp/bin/date" <<'CLOCK'
#!/bin/bash
if [[ "$*" = +%s ]]; then echo "${CLOCK:-1798892200}"; else exec /bin/date "$@"; fi
CLOCK
chmod +x "$tmp/bin/date"
waiver=owner-20270102-$candidate
reject absent
reject wrong_sha owner-20270102-$base
CLOCK=1798923600 reject expired "$waiver"
reject bad_schema "$waiver"
[[ ! -e "$control/economy-$candidate" ]]
run prepare "$waiver"
unchanged
run replay "$waiver"
unchanged
[[ "$(cat "$control/economy-$candidate")" = "$waiver" ]]
reject bad_schema
reject bad_pool
reject failed_drain
run activate
run resume
[[ "$(git rev-parse HEAD)" = "$candidate" ]]
[[ "$(grep -c '^schema apply$' "$TRACE")" = 3 ]]
! grep -Eq 'world-update|service cron stop|release/atlas|prepare-discard' "$TRACE" || exit 1
grep -q '^docker start ablaki-world-worker-production' "$TRACE"
echo 'PASS January stages, replay, failures before activation, old pool and final smoke'
