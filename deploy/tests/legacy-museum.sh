#!/usr/bin/env bash
# End-to-end test on a private Docker network with disposable accounts and no published ports.
set -Eeuo pipefail
deploy=$(cd "$(dirname "$0")/.." && pwd)
tmp=$(mktemp -d)
id="ablaki-museum-test-$$"
db="$id-db"
web="$id-host"
cleanup() {
  docker rm -f -v "$web" "$db" >/dev/null 2>&1 || true
  docker network rm "$id" >/dev/null 2>&1 || true
  rm -rf -- "$tmp"
}
trap cleanup EXIT
mkdir "$tmp/test" "$tmp/bin"
cat > "$tmp/Dockerfile" <<'EOF'
FROM nginx:stable-bookworm
RUN apt-get update && DEBIAN_FRONTEND=noninteractive apt-get install -y --no-install-recommends python3 mariadb-client cron
EOF
docker build -q -t ablaki-legacy-museum-fixture "$tmp" >/dev/null
docker network create --internal "$id" >/dev/null
docker run -d --name "$db" --network "$id" --network-alias legacy-db \
  -e MYSQL_ROOT_PASSWORD=fixture -e MYSQL_ROOT_HOST=% mariadb:10.1.48 >/dev/null
docker run -d --name "$web" --network "$id" ablaki-legacy-museum-fixture >/dev/null
sql() { docker exec -i "$db" mysql -uroot -pfixture "$@"; }
for ((i=0; i<90; i++)); do
  if sql -e 'SELECT 1' >/dev/null 2>&1; then break; fi
  sleep 1
done
sql <<'SQL'
CREATE DATABASE ablaki;
CREATE TABLE ablaki.stories (id INT PRIMARY KEY);
INSERT INTO ablaki.stories VALUES (1);
CREATE TABLE ablaki.private_messages (id INT PRIMARY KEY);
CREATE USER 'archive'@'%' IDENTIFIED BY 'fixture';
GRANT ALL ON ablaki.* TO 'archive'@'%';
CREATE USER 'newsite'@'%' IDENTIFIED BY 'fixture';
GRANT SELECT, INSERT ON ablaki.stories TO 'newsite'@'%';
SQL
docker exec -i "$web" bash -se <<'SETUP'
umask 022
mkdir -p /var/www/ablaki.ru/css
printf '<?php /* legacy fixture */' > /var/www/ablaki.ru/index.php
printf 'archive' > /var/www/ablaki.ru/index.html
printf 'style' > /var/www/ablaki.ru/css/site.css
printf '[client]\nhost=legacy-db\nuser=root\npassword=fixture\n' > /root/admin.cnf
sed 's/user=root/user=archive/' /root/admin.cnf > /root/legacy.cnf
chmod 600 /root/{legacy,admin}.cnf
printf '* * * * * root /var/www/ablaki.ru/job\n* * * * * root /other/job\n' > /etc/cron.d/game
printf '@daily /var/www/ablaki.ru/daily\n' | crontab -
printf '#!/bin/sh\n/var/www/ablaki.ru/report\n' > /etc/cron.daily/oldgame
chmod 755 /etc/cron.daily/oldgame
cat >/etc/nginx/conf.d/game.conf <<'NGINX'
server {
    listen 80; server_name ablaki.ru;
    root /var/www/ablaki.ru;
    location = / { return 200 'archive'; }
    location /forum/read/ { return 200 'story'; }
}
server { listen 8181; server_name ablaki.ru; return 307 https://ablaki.ru$request_uri; }
server { listen 80; server_name ablakin.ru; location / { return 200 'new site'; } }
NGINX
nginx -t && nginx -s reload
SETUP
printf '<?php /* legacy fixture */' > "$tmp/test/index.php"
cat > "$tmp/bin/ssh" <<'SSH'
#!/bin/sh
set -eu
[ "$*" = '-T -o BatchMode=yes -o StrictHostKeyChecking=yes -- fixture if [ "$(id -u)" = 0 ]; then exec python3 -; else exec sudo -n python3 -; fi' ]
exec docker exec -i "$MUSEUM_TEST_HOST" python3 -
SSH
chmod 755 "$tmp/bin/ssh"
export MUSEUM_TEST_HOST="$web" PATH="$tmp/bin:$PATH"
run() { python3 "$deploy/legacy-museum.py" "$1" --source "$tmp/test" --host fixture "${@:2}"; }
run discover > "$tmp/inventory"
python3 - "$tmp" <<'PY'
import json, sys
from pathlib import Path
p=Path(sys.argv[1])
lines=(p/'inventory').read_text().splitlines()
jobs=[s.split()[1] for s in lines if s.startswith('cron ') and 'matches site path' in s]
periodic=[s.split()[1] for s in lines if s.startswith('periodic ') and 'matches site path' in s]
assert len(jobs)==2 and len(periodic)==1
cfg=dict(docroot='/var/www/ablaki.ru',origins=['http://ablaki.ru'],fingerprints=['index.php'],
         database='ablaki',legacy_user='archive',new_site_user='newsite',
         admin_cnf='/root/admin.cnf',legacy_cnf='/root/legacy.cnf',public_tables=['stories'],
         public_pages={'/':'archive','/forum/read/1':'story'}, public_numbered_paths=['/forum/read/{id}'],
         public_asset_dirs=['/css/'],cron_jobs=jobs,periodic_jobs=periodic)
(p/'manifest').write_text(json.dumps(cfg))
PY
args=(--config "$tmp/manifest")
run inspect "${args[@]}"
# Drift in the local copy must abort without disabling a job or altering any grant.
printf 'wrong' >> "$tmp/test/index.php"
if run apply "${args[@]}" --admin-login-tested --inventory-reviewed; then exit 1; fi
docker exec "$web" sh -ec "grep -q '^\*.*ablaki.ru/job' /etc/cron.d/game"
printf '<?php /* legacy fixture */' > "$tmp/test/index.php"
# Shared SQL logins and grants outside the application schema must both fail before edits.
sed 's/"new_site_user": "newsite"/"new_site_user": "archive"/' "$tmp/manifest" > "$tmp/shared"
if run apply --config "$tmp/shared" --admin-login-tested --inventory-reviewed; then exit 1; fi
sql -e "GRANT SELECT ON mysql.user TO 'archive'@'%'"
if run apply "${args[@]}" --admin-login-tested --inventory-reviewed; then exit 1; fi
sql -e "REVOKE SELECT ON mysql.user FROM 'archive'@'%'"
for action in apply apply verify; do
  run "$action" "${args[@]}" --admin-login-tested --inventory-reviewed
done
# Model an interruption immediately after REVOKE. Reapply must restore SELECT and keep the original backup.
sql -e "REVOKE ALL PRIVILEGES, GRANT OPTION FROM 'archive'@'%'"
if run verify "${args[@]}"; then exit 1; fi
run apply "${args[@]}" --admin-login-tested --inventory-reviewed
docker exec -i "$web" bash -se <<'CHECK'
test "$(curl -fsS -H 'Host: ablaki.ru' 'http://127.0.0.1/css/site.css?v=1')" = style
test "$(curl -fsS -H 'Host: ablaki.ru' http://127.0.0.1/forum/read/42)" = story
for request in '-XPOST /' '-XPUT /' '-XGET /forum/read/42?delete=1'; do
  read -r method path <<< "$request"
  test "$(curl -s -o /dev/null -w '%{http_code}' -H 'Host: ablaki.ru' "$method" "http://127.0.0.1$path")" = 403
done
test "$(curl -s -XPOST -o /dev/null -w '%{http_code}' -H 'Host: ablaki.ru' http://127.0.0.1:8181/)" = 403
test "$(curl -s -o /dev/null -w '%{http_code}' -H 'Host: ablaki.ru' http://127.0.0.1:8181/)" = 307
test "$(curl -fsS -XPOST -H 'Host: ablakin.ru' http://127.0.0.1/)" = 'new site'
grep -q '^\*.* /other/job$' /etc/cron.d/game
grep -q '^# ablaki-museum-disabled .* /var/www/ablaki.ru/job$' /etc/cron.d/game
crontab -l | grep -q '^# ablaki-museum-disabled @daily'
test ! -x /etc/cron.daily/oldgame
mariadb --defaults-file=/root/legacy.cnf -e 'SELECT * FROM ablaki.stories'
if mariadb --defaults-file=/root/legacy.cnf -e 'SELECT * FROM ablaki.private_messages'; then exit 1; fi
if mariadb --defaults-file=/root/legacy.cnf -e 'INSERT INTO ablaki.stories VALUES (8)'; then exit 1; fi
mariadb --defaults-file=/root/admin.cnf -unewsite -e 'INSERT INTO ablaki.stories VALUES (2)'
grep -q 'GRANT ALL PRIVILEGES ON' /var/lib/ablaki-legacy-museum/*/original-grants.sql
CHECK
echo 'Legacy museum integration passed'
