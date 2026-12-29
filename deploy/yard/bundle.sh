#!/usr/bin/env bash
# Stage the pinned candidate's planner even when the checkout still runs the old API.
set -Eeuo pipefail
cd "$(dirname "$0")"
echo '<?php'
sed -e '1d' -e 's/^namespace \(.*\);$/namespace \1 {/' ../../yii2/common/modules/world/models/domain/TerritoryCentre.php
echo '}'
for source in equipment YardState YardJournal WriterGate YardBatch execute; do
  echo 'namespace {'
  sed -e '1d' -e '/^require_once __DIR__/d' "$source.php"
  echo '}'
done
