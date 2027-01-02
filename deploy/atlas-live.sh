#!/usr/bin/env bash
# Pinned releases only. Production is invoked from production-release.sh with its operator lock held.
set -Eeuo pipefail
umask 022
target=$1
sha=$2
base=$3
stage=$4
change=${5:-atlas}
# The economy switch also serves the prior application during checkout, with no data upgrade.
if [[ "$change" = economy ]]; then
  [[ "$target" = production && "$base" = a46f1fd5124f1e36d0af498cc82df9cd4d30221e ]]
  change=paths
  paths_base="$base"
else
  paths_base=f96bb72d6c600f32ca772ed0eb6e4dcf3579de4c
fi
[[ "$change" = atlas || "$change" = discard || "$change" = paths ]]
[[ "$sha" =~ ^[0-9a-f]{40}$ && "$base" =~ ^[0-9a-f]{40}$ && -d "$stage" ]]
case "$target" in
  production)
    repo=/var/www/api.ablakin.ru; branch=master; port=2180
    [[ -e /proc/self/fd/8 ]]
    if [[ "$change" = paths ]]; then
      [[ "$base" = "$paths_base" ]]
    elif [[ "$change" = discard ]]; then
      [[ "$base" = 1df11327ba03bb9350bbb328ad7abcf474d4bedd ]]
    else
      [[ "$base" = c4d3c1ea0d43e4a4c0a04cdf67d7b00217a253a5 ]]
    fi ;;
  test)
    repo=/var/code/ablaki; branch=test; port=3180
    [[ "$sha" = "$base" && "$change" = atlas ]] ;; # rehearse with the published test code only
  *) exit 2 ;;
esac
cd "$repo"
git() { command git -c safe.directory="$repo" "$@"; }
[[ "$(pwd -P)" = "$repo" && "$(git symbolic-ref --short HEAD)" = "$branch" ]]
[[ "$(git rev-parse HEAD)" = "$base" || "$(git rev-parse HEAD)" = "$sha" ]]
git diff --quiet HEAD -- docker/nginx yii2/common/modules/world yii2/console/controllers yii2/console/world-migrations
conf=docker/nginx/add/php.conf
[[ -w docker/nginx/add && -f "$conf" && ! -L "$conf" && "$(grep -c 'fastcgi_pass php:9000;' "$conf")" = 1 ]]
worker=ablaki-world-worker-$target
[[ "$(docker inspect -f '{{index .Config.Labels "ablaki.world.worker"}}|{{.State.Running}}' "$worker")" = "$target|true" ]]
side=ablaki-atlas-$target-${sha:0:12}
[[ -z "$(docker ps -aq --filter name="^/$side$")" ]]
[[ $(awk '/MemAvailable:/{print $2}' /proc/meminfo) -gt 122880 ]]
origin=http://127.0.0.1:$port
healthy() { curl --fail --silent --max-time 10 "$origin/v1/world/chronicle" | python3 -c 'import json,sys; assert type(json.load(sys.stdin)["items"]) is list'; }
healthy
docker-compose exec -T php service cron status </dev/null >/dev/null
mounts=()
dirs=(common/modules/world console/controllers console/world-migrations)
if [[ "$change" = paths ]]; then
  dirs+=(common/services console/migrations api/config/main.php api/controllers backend/controllers backend/views)
fi
for dir in "${dirs[@]}"; do
  mounts+=(-v "$stage/yii2/$dir:/web/yii2/$dir:ro")
done
file=0; serving=0; stopped=0; started=0
reload() {
  docker-compose exec -T nginx nginx -t </dev/null &&
  docker-compose exec -T nginx nginx -s reload </dev/null
}
back() {
  if (( file )); then
    cmp -s "$conf" "$stage/route" || return 1
    cp -p "$stage/main" "$conf.atlas-$sha" && mv "$conf.atlas-$sha" "$conf" || return 1
    file=0
  fi
  if (( serving )); then
    reload && sleep 2 && healthy || return 1
    serving=0
  fi
}
cleanup() {
  local rc=$?
  trap - EXIT
  if (( stopped )); then docker start "$worker" >/dev/null || rc=1; fi
  if ! back; then echo 'ATLAS keep ready pool, check API upstream'; exit 1; fi
  if (( started )); then
    docker stop --time 60 "$side" >/dev/null && docker rm "$side" >/dev/null || rc=1
  fi
  exit "$rc"
}
trap cleanup EXIT
trap 'echo "ATLAS stopped line $LINENO"' ERR
docker-compose run -d --no-deps --name "$side" "${mounts[@]}" --entrypoint php-fpm php -F </dev/null >/dev/null
started=1
ip=$(docker inspect -f '{{range .NetworkSettings.Networks}}{{.IPAddress}}{{end}}' "$side")
[[ "$ip" =~ ^[0-9]+\.[0-9]+\.[0-9]+\.[0-9]+$ ]]
src=common/modules/world/models/domain/AtlasRollout.php
if [[ "$change" = discard ]]; then src=console/controllers/DiscardUpgrade.php; fi
if [[ "$change" = paths ]]; then src=common/modules/world/models/domain/WorldPresence.php; fi
digest=$(sha256sum "$stage/yii2/$src" | cut -d' ' -f1)
[[ "$(docker exec "$side" sha256sum "/web/yii2/$src" | cut -d' ' -f1)" = "$digest" ]]
docker exec "$side" php -r 'if(PHP_VERSION!=="8.3.36" || !@fsockopen("127.0.0.1",9000)) exit(1);'
atlas() {
  local mode=$1 counts=${2:-} result
  [[ "$target" = production ]]
  result=$(docker exec -e "ATLAS_RELEASE_APPROVAL=production-$mode-$sha" -e "ATLAS_RELEASE_SHA=$sha" \
      -e "ATLAS_RELEASE_SOURCE=$digest" "$side" php /web/yii2/yii release/atlas "$mode" "$counts" 2>/dev/null) || return 1
  printf '%s' "$result" | python3 -c '
import json,re,sys
d=json.load(sys.stdin)
assert d and all(re.fullmatch("[a-z][a-z0-9_]+",k) and type(v)==int and v>=0 for k,v in d.items())
print("ATLAS "+sys.argv[1]+" "+json.dumps(d),flush=True)
if sys.argv[1]=="preview":
    assert not d["short_maps"] and not d["other_owner"]
    assert (d["camps"],d["strips"],d["real_maps"])==(5,73,41)
    assert (d["new_level6"],d["real_updates"],d["parent_updates"]) in [(178,82,73),(0,0,0)]
if sys.argv[1]=="verify":
    assert d["level7_verified"]==d["level7_owned"]==5475' "$mode"
}
# The per-row proof stays in process memory on the host. Return no player rows or hashes.
paid_proof() {
  docker exec --user postgres -e PGOPTIONS=-cdefault_transaction_read_only=on ablaki-pg-production \
    psql -XwAtq -v ON_ERROR_STOP=1 -d ablaki_production \
    -c "SELECT count(*),md5(string_agg(jsonb_build_array(id,parent_id,x,y,state,price,operation_id,created_at)::text,',' ORDER BY id)) FROM world_map_cell WHERE price>0 AND state='open'" 2>/dev/null
}
if [[ "$change" = discard ]]; then
  [[ "$target" = production ]]
  prepare() {
    docker exec -e "CITY_PACKAGE_SHA=$sha" -e "CITY_SCHEMA_APPROVAL=production-discard-$sha" "$side" \
      php /web/yii2/yii release/prepare-discard 2>/dev/null | python3 -c '
import json,sys
d=json.load(sys.stdin)
assert d.get("discard_schema") is True and type(d.get("applied")) is bool
if sys.argv[1]=="verify": assert not d["applied"]
print("DISCARD schema ready, applied="+str(d["applied"]),flush=True)' "$1"
  }
  prepare apply
  prepare verify
elif [[ "$target" = production && "$change" = atlas ]]; then
  before=$(paid_proof)
  [[ "$before" =~ ^45[|][0-9a-f]{32}$ ]]
  atlas prepare
  atlas preview
fi
# Probe FastCGI directly before sending a single user request to this pool.
python3 - "$ip" <<'PY'
import json,socket,struct,sys
params={'SCRIPT_FILENAME':'/web/yii2/api/web/index.php','SCRIPT_NAME':'/index.php',
 'REQUEST_METHOD':'GET','REQUEST_URI':'/v1/world/chronicle','SERVER_PROTOCOL':'HTTP/1.1',
 'SERVER_PORT':'80','HTTP_HOST':'localhost','REMOTE_ADDR':'127.0.0.1','SERVER_NAME':'localhost','QUERY_STRING':''}
def frame(t,data=b''):
    return struct.pack('!BBHHBB',1,t,1,len(data),0,0)+data
with socket.create_connection((sys.argv[1],9000),timeout=10) as sock:
    request=b''.join(bytes([len(k),len(v)])+k.encode()+v.encode() for k,v in params.items())
    sock.sendall(frame(1,struct.pack('!HB5x',1,0))+frame(4,request)+frame(4)+frame(5))
    reader=sock.makefile('rb')
    output=b''
    while len(output)<2000000:
        _,kind,_,size,padding,_=struct.unpack('!BBHHBB',reader.read(8))
        data=reader.read(size)
        reader.read(padding)
        if kind==3: break
        if kind==6: output+=data
    assert type(json.loads(output.split(b'\r\n\r\n',1)[1])['items']) is list
PY
echo 'ATLAS staged FastCGI ready'
cp -p "$conf" "$stage/main"
sed "s/fastcgi_pass php:9000;/fastcgi_pass $ip:9000;/" "$stage/main" >"$stage/route"
[[ ! -e "$conf.atlas-$sha" && ! -L "$conf.atlas-$sha" ]]
cp "$stage/route" "$conf.atlas-$sha"
mv "$conf.atlas-$sha" "$conf"
file=1; serving=1
reload
sleep 2
healthy
# This is the app container's Nginx only. The system proxy is not involved.
docker-compose exec -T php sh < "$stage/deploy/php-drain.sh"
healthy
echo 'ATLAS old requests drained'
if [[ "$target" = production ]]; then
  # The worker exits between batches. Cron has no world tick, runs in a single
  # unchanged scheduler and invokes a fresh PHP process at each scheduled minute.
  stopped=1
  docker stop --time 180 "$worker" >/dev/null
  [[ "$(docker inspect -f '{{.State.ExitCode}}' "$worker")" = 0 ]]
  git merge --ff-only "$sha" >/dev/null
  [[ "$(git rev-parse HEAD)" = "$sha" ]]
  if [[ "$change" != paths ]]; then
    docker start "$worker" >/dev/null
    stopped=0
  fi
  docker-compose exec -T php sh < "$stage/deploy/php-drain.sh"
  if [[ "$change" = discard ]]; then
    prepare verify
  elif [[ "$change" = atlas ]]; then
    atlas prepare
    atlas preview
    if ! atlas apply 5/73/178/82; then atlas verify; fi
    atlas verify
    atlas preview-interiors
    if ! atlas apply-interiors 18/18/432/0; then atlas verify-interiors; fi
    atlas verify-interiors
    atlas verify
    [[ "$(paid_proof)" = "$before" ]]
    echo "ATLAS all 45 original paid cells matched"
  fi
fi
back
if [[ "$change" = paths ]]; then
  # Old readers no longer accept new HTTP requests. Only now let the
  # updated worker create segmented journeys or process new build events.
  docker start "$worker" >/dev/null
  stopped=0
fi
git diff --quiet HEAD -- "$conf"
docker-compose exec -T php service cron status </dev/null >/dev/null
[[ "$(docker inspect -f '{{.State.Running}}' "$worker")" = true ]]
healthy
echo 'ATLAS main pool healthy, one scheduler and worker'
