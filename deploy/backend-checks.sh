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
economy_suites=(world-unified-budget world-rating user-activity)
npc_suites=(world-npc-funding world-npc-production-stock)

run_core() {
    python3 ../deploy/unit-tests.py
    python3 ../deploy/tests/api-http.py
    python3 -B ../deploy/tests/release-api.py
    run_suites "${minimum_suites[@]}"
}

run_economy() {
    run_suites world-test-credits target-database
    # The race fixture follows the target database checks in the same schema.
    php tests/release/world-economy-race.php
    run_suites "${economy_suites[@]}"
}

case "${1:?Choose unit, api, release-api, minimum, core, isolated, regression, database, database-economy or database-npc}" in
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
    run_suites "${regression_suites[@]}" world-telegram-reward "${economy_suites[@]}" world-npc-funding
    ;;
  regression)
    run_suites "${regression_suites[@]}" world-telegram-reward
    ;;
  database-economy)
    [[ -n "${ABL_TEST_DSN:-}" ]]
    run_economy
    ;;
  database-npc)
    [[ -n "${ABL_TEST_DSN:-}" ]]
    run_suites "${npc_suites[@]}"
    ;;
  database)
    # Standalone entry point retains every database check, including the release API.
    [[ -n "${ABL_TEST_DSN:-}" ]]
    run_economy
    run_suites world-telegram-reward "${npc_suites[@]}"
    python3 -B ../deploy/tests/release-api.py --database
    ;;
  *) exit 2 ;;
esac
