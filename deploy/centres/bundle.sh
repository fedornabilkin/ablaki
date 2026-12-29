#!/usr/bin/env bash
set -Eeuo pipefail
cd "$(dirname "$0")"
echo '<?php'
echo 'use yii\db\Query; use common\modules\world\models\domain\{TerritoryCentre,PlacementProvisioner};'
tail -n +2 inspect.php
echo "\$sql=<<<'SQL'"
cat counts.sql
echo 'SQL;'
tail -n +2 verify.php
