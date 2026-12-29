#!/usr/bin/env bash
# Manual only. Run in an approved, isolated candidate checkout with the production runtime.
set -Eeuo pipefail
sha=${1:?approved candidate SHA}
mode=${2:?prepare, preview, apply or verify}
counts=${3:-}
[[ "$sha" =~ ^[a-f0-9]{40}$ && "$sha" = "$(git rev-parse HEAD)" ]]
[[ "$mode" =~ ^(prepare|preview|apply|verify|preview-interiors|apply-interiors|verify-interiors)$ && "${ATLAS_RELEASE_APPROVAL:-}" = "production-$mode-$sha" ]]
if [[ "$mode" = apply || "$mode" = apply-interiors ]]; then [[ "$counts" =~ ^[0-9]+(/[0-9]+){3}$ ]]; else [[ -z "$counts" ]]; fi
git diff --quiet HEAD -- yii2 deploy/atlas-stage.sh
src=$(sha256sum yii2/common/modules/world/models/domain/AtlasRollout.php | cut -d' ' -f1)
docker-compose exec -T -e "ATLAS_RELEASE_APPROVAL=$ATLAS_RELEASE_APPROVAL" -e "ATLAS_RELEASE_SHA=$sha" \
  -e "ATLAS_RELEASE_SOURCE=$src" php php /web/yii2/yii release/atlas "$mode" "$counts"
