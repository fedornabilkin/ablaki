#!/usr/bin/env bash
set -Eeuo pipefail
cd "$(dirname "$0")"
sed '/^# PHP_INPUT/,$d' country-host.sh
echo "docker-compose exec -T -e COUNTRY_OPERATION=ablakia-one-100000-v1 php php -d display_errors=0 <<'COUNTRY_TERMINATOR'"
cat geography/CountryTransfer.php
sed -n '2,/^if (!class_exists/p' geography/inspect.php
tail -n +2 country-commit.php
echo 'COUNTRY_TERMINATOR'
sed '1,/^# PHP_INPUT/d' country-host.sh
