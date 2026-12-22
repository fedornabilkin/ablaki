#!/usr/bin/env bash
# Run inside the disposable postgres:16 test container after world-economy-gameplay.php.
# Always create a new destination. Never overwrite or drop an existing database.
set -Eeuo pipefail
export PGHOST=127.0.0.1 PGPORT=5432 PGUSER=ablakin_ci PGDATABASE=ablakin_ci
export PGPASSWORD=ci-only-password
unset PGSERVICE PGSERVICEFILE PGOPTIONS
source_db=ablakin_ci
copy=ablakin_restore_$$
psql_ro() {
    PGOPTIONS='-c default_transaction_read_only=on' psql -X -qAt -v ON_ERROR_STOP=1 -d "$1" -c "$2"
}
test "$(psql_ro "$source_db" "SELECT current_database(), current_user, current_setting('server_version_num')::int/10000")" = 'ablakin_ci|ablakin_ci|16'
test "$(psql_ro "$source_db" "SELECT count(*) FROM world_node WHERE code='gameplay-world'")" = 1
manifest() {
    local table
    for table in persone economy_account economy_transfer world_membership world_goal_claim craft_inventory game_job game_command; do
        printf '%s ' "$table"
        psql_ro "$1" "SELECT row_to_json(t)::text FROM $table t ORDER BY id" | sha256sum
    done
    printf 'world_player_day '
    psql_ro "$1" 'SELECT row_to_json(t)::text FROM world_player_day t ORDER BY world_id, user_id, local_day, kind' | sha256sum
}
before=$(manifest "$source_db")
createdb --template=template0 "$copy"
started=$SECONDS
pg_dump --no-owner --no-acl -Fc "$source_db" | pg_restore --no-owner --no-acl --exit-on-error --single-transaction -d "$copy"
elapsed=$((SECONDS-started))
test "$before" = "$(manifest "$copy")"
test "$before" = "$(manifest "$source_db")"
printf 'PASS PostgreSQL 16 isolated dump and restore in %ss, nine table digests match. Destination %s lives only in the disposable container.\n' "$elapsed" "$copy"
