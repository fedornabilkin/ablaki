#!/usr/bin/env bash
# Stream the read-only projection with its pinned implementation, no host files.
set -Eeuo pipefail
cd "$(dirname "$0")"
cat CountryTransfer.php
tail -n +2 inspect.php
