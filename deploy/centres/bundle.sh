#!/usr/bin/env bash
# No write implementation, files on host, identity values or detailed plans.
set -Eeuo pipefail
cd "$(dirname "$0")"
cat TerritoryCentre.php
echo 'use Yii;'
sed '1,/^final class TerritoryUpgrade/{ /^final class TerritoryUpgrade/!d; }' TerritoryUpgrade.php
tail -n +2 inspect.php
echo "\$sql=<<<'SQL'"
cat counts.sql
echo 'SQL;'
tail -n +2 report.php
