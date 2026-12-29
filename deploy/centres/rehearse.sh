#!/usr/bin/env bash
# Run only in the isolated PHP fixture, from yii2/tests/release after the domain suite.
set -Eeuo pipefail
cd "$(dirname "$0")"
cat rehearsal.php
tail -n +2 equipment.php
tail -n +2 scenarios.php
tail -n +2 migration.php
