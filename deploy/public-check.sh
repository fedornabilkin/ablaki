#!/usr/bin/env bash
# Only public, read-only endpoints. Do not log player data.
set -Eeuo pipefail
case "${1:?target required}" in
  production) site=https://ablakin.ru; api=https://api.ablakin.ru ;;
  test) site=http://94.250.251.94:3181; api=http://94.250.251.94:3180 ;;
  *) exit 2 ;;
esac
curl -fsSL --max-time 12 "$site/" | grep -i '<html' >/dev/null
curl -fsS --max-time 12 "$api/v1/stat" | python3 -c 'import json,sys; assert "users" in json.load(sys.stdin)'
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
