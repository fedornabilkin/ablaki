#!/usr/bin/env bash
# Called under production-release.sh's operator.lock, after the checked fast-forward.
set -Eeuo pipefail
trap 'printf "[postgresql] Stopped at script line %s (exit %s).\n" "$LINENO" "$?" >&2' ERR
umask 077
sha=${1:?checked release SHA required}
repo=/var/www/api.ablakin.ru
state=/opt/ablaki-backend/postgresql
pg=ablaki-pg-production
volume=ablaki-pg-production-data
label=ru.ablaki.pg-production
db=ablaki_production
cfg=/web/yii2/common/config
cd "$repo"
[[ "$(pwd -P)" = "$repo" && "$(git -c safe.directory="$repo" rev-parse HEAD)" = "$sha" ]]
mkdir -p "$state"
exec 7>"$state/lock"
flock -w 15 7
die() { echo "$*" >&2; exit 1; }
php=''
for id in $(docker-compose ps -q php); do
    oneoff=$(docker inspect -f '{{index .Config.Labels "com.docker.compose.oneoff"}}' "$id")
    [[ "$oneoff" != True && "$oneoff" != true ]] || continue
    [[ -z "$php" ]] || die 'Ambiguous PHP service.'
    php=$id
done
[[ -n "$php" ]] || die 'PHP service missing.'
nginx=$(docker-compose ps -q nginx)
networks() {
    # docker inspect appends a newline after the newline emitted by println.
    docker inspect -f '{{range $name, $value := .NetworkSettings.Networks}}{{println $name}}{{end}}' "$1" | sed '/^$/d'
}
mapfile -t shared < <(comm -12 <(networks "$php" | sort) <(networks "$nginx" | sort))
if (( ${#shared[@]} == 1 )); then
    network=${shared[0]}
else
    project=$(docker inspect -f '{{index .Config.Labels "com.docker.compose.project"}}' "$php")
    network=''
    for candidate in "${shared[@]}"; do
        owner=$(docker network inspect -f '{{index .Labels "com.docker.compose.project"}}/{{index .Labels "com.docker.compose.network"}}' "$candidate")
        [[ "$owner" = "$project/default" ]] || continue
        [[ -z "$network" ]] || die 'Multiple production Compose default networks.'
        network=$candidate
    done
    [[ -n "$network" ]] || die "No production Compose network among: ${shared[*]}"
fi
has_volume() { docker volume inspect "$volume" >/dev/null 2>&1; }
has_route() { docker exec "$php" test -s "$cfg/postgresql-production.json"; }
if has_route || [[ -e "$state/enrolled" ]]; then
    has_volume && [[ -s "$state/owner" && -s "$state/app" && -s "$state/id" ]] || die 'Existing production storage or credentials missing; restore before continuing.'
fi
for key in owner app id; do
    if [[ ! -s "$state/$key" ]]; then
        ! has_volume || die 'Refusing to replace credentials for an existing volume.'
        openssl rand -hex 32 > "$state/$key.tmp"
        mv "$state/$key.tmp" "$state/$key"
    fi
done
marker=$(cat "$state/id")
if has_volume; then
    [[ "$(docker volume inspect -f "{{index .Labels \"$label\"}}" "$volume")" = "$marker" ]] || die 'Unrelated PostgreSQL volume.'
else
    docker volume create --label "$label=$marker" "$volume" >/dev/null
fi
if docker container inspect "$pg" >/dev/null 2>&1; then
    [[ "$(docker inspect -f "{{index .Config.Labels \"$label\"}}" "$pg")" = "$marker" ]] || die 'Unrelated PostgreSQL container.'
    [[ "$(docker inspect -f '{{range .Mounts}}{{if eq .Destination "/var/lib/postgresql/data"}}{{.Name}}{{end}}{{end}}' "$pg")" = "$volume" ]]
    [[ "$(docker inspect -f '{{.State.Running}}' "$pg")" = true ]] || docker start "$pg" >/dev/null
else
    docker image inspect postgres:11 >/dev/null 2>&1 || docker pull postgres:11
    docker run -d --name "$pg" --network "$network" --restart unless-stopped --label "$label=$marker" \
        -v "$volume:/var/lib/postgresql/data" -e PGDATA=/var/lib/postgresql/data/pgdata \
        -v "$state/owner:/run/secrets/pg-owner:ro" -e POSTGRES_PASSWORD_FILE=/run/secrets/pg-owner \
        -e POSTGRES_DB="$db" postgres:11 >/dev/null
fi
networks "$pg" | grep -Fxq "$network"
touch "$state/enrolled"
for i in {1..90}; do
    if docker exec "$pg" pg_isready -q -h 127.0.0.1 -d "$db"; then break; fi
    sleep 1
done
sql=(docker exec -i --user postgres "$pg" psql -X -qAt -v ON_ERROR_STOP=1 -U postgres -d "$db")
receipt() {
    local exists
    exists=$("${sql[@]}" -c "SELECT to_regclass('ablaki_cutover.receipt') IS NOT NULL") || return 1
    if [[ "$exists" = f ]]; then echo absent; return; fi
    [[ "$exists" = t ]] || return 1
    "${sql[@]}" -c "SELECT 'complete' FROM ablaki_cutover.receipt WHERE id=1 AND completed IS NOT NULL AND table_count>0"
}
result=$(receipt)
if [[ -f "$state/active" && "$result" != complete ]]; then
    die 'Previously activated target lost its receipt; refusing to reimport.'
fi
worker=ablaki-world-worker-production
socket=ablaki-world-socket-production
resume_services() {
    docker exec "$php" service cron start
    docker start "$worker" >/dev/null
    if docker container inspect "$socket" >/dev/null 2>&1; then docker start "$socket" >/dev/null; fi
}
if has_route; then
    [[ "$result" = complete ]] || die 'Live PostgreSQL is missing its receipt; refusing to reimport.'
    if [[ -e "$state/resume" ]]; then
        docker exec "$php" rm -f "$cfg/postgresql-cutover.pending"
        resume_services
        rm "$state/resume"
    fi
    touch "$state/active"
    "${sql[@]}" -c 'SELECT release_sha, table_count, row_count, completed FROM ablaki_cutover.receipt WHERE id=1'
    echo '[postgresql] Already active. Import skipped.'
    exit 0
fi
[[ "$result" = absent || "$result" = complete ]] || die 'Invalid cutover receipt.'
app_password=$(cat "$state/app")
[[ "$app_password" =~ ^[a-f0-9]{64}$ ]]
# Only the database-specific app role is exposed to Yii.
if [[ $("${sql[@]}" -c "SELECT count(*) FROM pg_roles WHERE rolname='ablaki_app'") = 0 ]]; then
    printf "CREATE ROLE ablaki_app LOGIN PASSWORD '%s';\n" "$app_password" | "${sql[@]}" >/dev/null
fi
"${sql[@]}" -c 'REVOKE CREATE ON SCHEMA public FROM PUBLIC; GRANT USAGE, CREATE ON SCHEMA public TO ablaki_app; GRANT CREATE ON DATABASE ablaki_production TO ablaki_app'
"${sql[@]}" -c 'CREATE SCHEMA IF NOT EXISTS ablaki_types; CREATE EXTENSION IF NOT EXISTS citext WITH SCHEMA ablaki_types; GRANT USAGE ON SCHEMA ablaki_types TO ablaki_app; ALTER DATABASE ablaki_production SET search_path = public, ablaki_types'
printf '{"password":"%s"}\n' "$app_password" | docker exec -i "$php" sh -ec \
    'umask 077; cat > "$1/postgresql-production.tmp"; chown root:www-data "$1/postgresql-production.tmp"; chmod 640 "$1/postgresql-production.tmp"' sh "$cfg"
[[ "$(docker inspect -f '{{index .Config.Labels "ablaki.world.worker"}}' "$worker")" = production ]]
if docker container inspect "$socket" >/dev/null 2>&1; then
    [[ "$(docker inspect -f '{{index .Config.Labels "ablaki.world.socket"}}' "$socket")" = production ]]
fi
# A hard interruption keeps all new application entry points fenced, across reboots.
# Restore MariaDB traffic after a clean failure only if PG confirms nothing committed.
recover() {
    local rc=$?
    if (( rc != 0 )) && ! has_route && [[ "$(receipt)" = absent ]]; then
        docker exec "$php" rm -f "$cfg/postgresql-cutover.pending" && resume_services && rm -f "$state/resume"
    fi
    exit "$rc"
}
touch "$state/resume"
trap recover EXIT
docker exec "$php" touch "$cfg/postgresql-cutover.pending"
docker stop --time 180 "$worker" >/dev/null
if docker container inspect "$socket" >/dev/null 2>&1; then docker stop --time 30 "$socket" >/dev/null; fi
docker exec "$php" service cron stop
docker exec -i "$php" sh < deploy/php-drain.sh
if [[ "$result" = absent ]]; then
    { cat deploy/postgresql/copy.php; tail -n +2 deploy/postgresql/run.php; } |
        docker exec -i --user www-data -e "CUTOVER_SHA=$sha" "$php" php -d display_errors=0
fi
[[ "$(receipt)" = complete ]]
touch "$state/active"
docker exec "$php" mv "$cfg/postgresql-production.tmp" "$cfg/postgresql-production.json"
docker exec "$php" rm "$cfg/postgresql-cutover.pending"
resume_services
rm "$state/resume"
trap - EXIT
"${sql[@]}" -c 'SELECT release_sha, table_count, row_count, completed FROM ablaki_cutover.receipt WHERE id=1'
echo '[postgresql] Production switched to PostgreSQL.'
