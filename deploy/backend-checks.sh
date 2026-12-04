#!/usr/bin/env bash
# Shared CI entry points; every database suite uses only its allowlisted fixture.
set -Eeuo pipefail
cd "$(dirname "$0")/../yii2"
case "${1:?Choose unit, api, release-api, isolated, database or mariadb}" in
  unit)
    python3 ../deploy/unit-tests.py
    ;;
  api)
    unset ABL_TEST_DSN TELEGRAM_TEST_DSN
    python3 ../deploy/tests/api-http.py
    for suite in api-route-catalog auth-response telegram-auth frontend-api-routing world-domain-regression; do
      php "tests/release/$suite.php"
    done
    ;;
  release-api)
    shift
    python3 -B ../deploy/tests/release-api.py "$@"
    ;;
  isolated)
    if [[ "${CORE_CHECKED:-false}" != true ]]; then
      python3 ../deploy/unit-tests.py
      python3 ../deploy/tests/api-http.py
      python3 -B ../deploy/tests/release-api.py
    fi
    unset ABL_TEST_DSN
    suites=(frontend-lists game-overview five-game forum-gift forum-install topic68-economy worker-barrier-test world-economy-gameplay user-activity user-cleanup world-domain-regression world-rating world-telegram-reward world-npc-funding world-unified-budget)
    if [[ "${CORE_CHECKED:-false}" != true ]]; then
      suites+=(api-route-catalog world-player-read auth-response telegram-auth daily-reward exchange-refund frontend-api-routing classic-craft-install world-economy-profile world-development-route)
    fi
    for suite in "${suites[@]}"; do php "tests/release/$suite.php"; done
    ;;
  database|mariadb)
    [[ -n "${ABL_TEST_DSN:-}" ]]
    if [[ "$1" = mariadb ]]; then php tests/release/world-test-credits.php; fi
    php tests/release/target-database.php
    php tests/release/world-economy-race.php
    php tests/release/reset-ci-database.php
    php tests/release/world-unified-budget.php
    php tests/release/reset-ci-database.php
    php tests/release/world-telegram-reward.php
    php tests/release/reset-ci-database.php
    php tests/release/world-npc-funding.php
    php tests/release/reset-ci-database.php
    php tests/release/world-rating.php
    php tests/release/reset-ci-database.php
    php tests/release/world-npc-production-stock.php
    php tests/release/user-activity.php
    python3 -B ../deploy/tests/release-api.py --database
    ;;
  *) exit 2 ;;
esac
