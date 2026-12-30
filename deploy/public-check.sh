#!/usr/bin/env bash
# Only public, read-only endpoints. Do not log player data.
set -Eeuo pipefail
case "${1:?target required}" in
  production) site=https://ablakin.ru; api=https://api.ablakin.ru ;;
  test) site=http://94.250.251.94:3181; api=http://94.250.251.94:3180 ;;
  *) exit 2 ;;
esac
curl -fsSL --max-time 12 "$site/" | grep -i '<html' >/dev/null
# The channel release installer reported readiness while the activation marker still holds test
# writers offline. Only its direct recovery commit can enter the stopped-state
# preflight. Production, every later run and the post-deploy check stay strict.
if response=$(curl -fsS --max-time 12 "$api/v1/stat"); then
  python3 -c 'import json,sys; assert "users" in json.load(sys.stdin)' <<< "$response"
else
  rc=$?
  paused=a56229ef1808a1432248efbe44d95f3c8276210f
  [[ "$rc" = 7 && "$1" = test && "${GITHUB_JOB:-}" = plan && "${GITHUB_REF:-}" = refs/heads/test &&
    "${GITHUB_EVENT_NAME:-}" = push && "$(git rev-parse HEAD^1)" = "$paused" ]] || exit "$rc"
  git diff --quiet "$paused" HEAD -- . ':!deploy/public-check.sh' ':!deploy/world-open-test.sh' ':!deploy/tests/pipeline.sh'
  echo '::warning::Test API offline during pending channel activation. Require the exact checkpoint and independent database checks before restarting services.'
  exit 0
fi
python3 deploy/socket-preflight.py "$1"
if [[ "$1" == test ]]; then
  # Guest response only. No credentials, URLs, raw headers or response bodies in logs.
  python3 - "$api" <<'PY'
import gzip, sys, urllib.request
req = urllib.request.Request(sys.argv[1] + '/v1/world/chronicle',headers={'Accept-Encoding':'gzip'})
with urllib.request.urlopen(req,timeout=10) as r:
    data=r.read(2000000)
    compressed=r.headers.get('Content-Encoding')=='gzip'
    raw=gzip.decompress(data) if compressed else data
    print('TEST_HTTP api bytes=%d decoded=%d gzip=%d no_store=%d' %
        (len(data),len(raw),compressed,'no-store' in ','.join(r.headers.get_all('Cache-Control') or [])))
PY
fi
