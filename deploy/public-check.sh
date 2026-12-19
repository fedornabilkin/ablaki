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
