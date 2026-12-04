#!/usr/bin/env bash
# Shared CI entry points; every database suite uses only its allowlisted fixture.
set -Eeuo pipefail
cd "$(dirname "$0")/../yii2"
run_suites() {
    for suite in "$@"; do
        if [[ -n "${ABL_TEST_DSN:-}" ]]; then php tests/release/reset-ci-database.php; fi
        php "tests/release/$suite.php"
    done
}
case "${1:?Choose unit, api, release-api, isolated, minimum or database}" in
  unit)
    python3 ../deploy/unit-tests.py
    ;;
  api)
    python3 ../deploy/tests/api-http.py
    run_suites api-route-catalog auth-response telegram-auth frontend-api-routing world-domain-regression
    ;;
  release-api)
    shift
    python3 -B ../deploy/tests/release-api.py "$@"
    ;;
  minimum)
    run_suites api-route-catalog world-player-read auth-response telegram-auth daily-reward exchange-refund frontend-api-routing classic-craft-install world-economy-profile world-construction-pacing world-development-route
    ;;
  isolated)
    if [[ "${CORE_CHECKED:-false}" != true ]]; then
      python3 ../deploy/unit-tests.py
      python3 ../deploy/tests/api-http.py
      python3 -B ../deploy/tests/release-api.py
    fi
    suites=(frontend-lists game-overview five-game forum-gift forum-install topic68-economy worker-barrier-test world-economy-gameplay user-activity user-cleanup world-domain-regression world-rating world-telegram-reward world-npc-funding world-unified-budget)
    if [[ "${CORE_CHECKED:-false}" != true ]]; then
      suites+=(api-route-catalog world-player-read auth-response telegram-auth daily-reward exchange-refund frontend-api-routing classic-craft-install world-economy-profile world-development-route)
    fi
    run_suites "${suites[@]}"
    ;;
  database)
    [[ -n "${ABL_TEST_DSN:-}" ]]
    run_suites world-test-credits
    php tests/release/reset-ci-database.php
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
