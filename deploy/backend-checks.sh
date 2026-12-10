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
minimum_suites=(
    api-route-catalog world-player-read auth-response telegram-auth daily-reward exchange-refund
    frontend-api-routing classic-craft-install world-economy-profile world-construction-pacing world-development-route
)
regression_suites=(
    frontend-lists game-overview five-game forum-gift forum-install topic68-economy
    worker-barrier-test world-economy-gameplay user-cleanup world-domain-regression
)
# These also support standalone local fixtures. In CI only the database matrix runs them.
shared_suites=(world-unified-budget world-telegram-reward world-npc-funding world-rating user-activity)

run_core() {
    python3 ../deploy/unit-tests.py
    python3 ../deploy/tests/api-http.py
    python3 -B ../deploy/tests/release-api.py
    run_suites "${minimum_suites[@]}"
}

case "${1:?Choose unit, api, release-api, minimum, core, isolated, regression, database or database-suites}" in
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
    run_suites "${minimum_suites[@]}"
    ;;
  core)
    run_core
    ;;
  isolated)
    if [[ "${CORE_CHECKED:-false}" != true ]]; then run_core; fi
    run_suites "${regression_suites[@]}" "${shared_suites[@]}"
    ;;
  regression)
    run_suites "${regression_suites[@]}"
    ;;
  database|database-suites)
    [[ -n "${ABL_TEST_DSN:-}" ]]
    run_suites world-test-credits
    php tests/release/reset-ci-database.php
    php tests/release/target-database.php
    php tests/release/world-economy-race.php
    run_suites "${shared_suites[@]}" world-npc-production-stock
    if [[ "$1" == database ]]; then
      python3 -B ../deploy/tests/release-api.py --database
    fi
    ;;
  *) exit 2 ;;
esac
