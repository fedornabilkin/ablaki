import os,sys,subprocess,re,json
from pathlib import Path
assert Path.cwd()==Path('/var/code/ablaki')
sys.path.insert(0,'deploy/postgresql')
from inventory import TEST,psql,run,yii
def mark(x):print('status='+x,flush=True)
mark('service')
"""Fail closed on a missing or misrouted database in the VDS test checkout (Python 3.6+)."""
import json
import re
import sys
from pathlib import Path

from inventory import TEST, run, psql, yii

ROOT = Path('/var/code/ablaki')
CONTROL = Path('/opt/ablaki-backend-test/postgresql16')
ACTIVE = CONTROL / 'active'
OVERRIDE = ROOT / 'docker-compose.override.yml'
SOURCE = 'ablaki_postgresdata'
IMAGE = 'postgres@sha256:dd2bf3ce2dc83a81674cf7f217fcfd8a5009a4b325dda5b843bfee82a06cff6f'
LABEL = 'ru.ablaki.test.pg16'
NETWORK = 'ablaki_default'
PHP, WORKER, SOCKET = 'ablaki_php_1', 'ablaki-world-worker-test', 'ablaki-world-socket-test'
WRITERS = (PHP, WORKER, SOCKET)


def need(ok, what):
    if not ok:
        raise RuntimeError(what)


def inspect(name):
    return json.loads(run(['docker', 'inspect', name]))[0]


def env(container):
    return dict(v.split('=', 1) for v in container['Config']['Env'])


def volume(token):
    need(re.fullmatch('[a-f0-9]{32}', token), 'Invalid test volume marker')
    return 'ablaki_test16_' + token


def override(token):
    # Compose 1.24 replaces the existing mount by its container destination.
    # Run postgres directly so even an accidentally empty mount cannot run initdb.
    return """version: "3"
services:
  postgres:
    image: {image}
    user: postgres
    entrypoint: ["sh", "-ec", "test x$$(cat /data/postgres/pgdata/PG_VERSION) = x16 && exec postgres"]
    volumes:
      - test16:/data/postgres
    environment:
      PGDATA: /data/postgres/pgdata
volumes:
  test16:
    external:
      name: {volume}
""".format(image=IMAGE, volume=volume(token))


def context():
    need(Path.cwd().resolve() == ROOT and run(['git','symbolic-ref','--quiet','--short','HEAD']) == 'test',
         'Not the test checkout')
    need(not (ROOT / 'docker-compose.override.yaml').exists() and not (ROOT / 'docker-compose.yml').exists()
         and not OVERRIDE.is_symlink() and not ACTIVE.is_symlink(), 'Unexpected Compose override or marker')
    if ACTIVE.exists():
        token = ACTIVE.read_text().strip()
        need(OVERRIDE.read_text() == override(token), 'Test override mismatch')
        return token
    need(not OVERRIDE.exists(), 'Unmarked test override')
    return None


def verify_cluster(token):
    db = inspect(TEST)
    settings = env(db)
    labels = db['Config']['Labels']
    need(db['State']['Running'] and labels.get('com.docker.compose.project') == 'ablaki'
         and labels.get('com.docker.compose.service') == 'postgres'
         and set(db['NetworkSettings']['Networks']) == {NETWORK}, 'Unexpected test service')
    mount = [m.get('Name') for m in db['Mounts'] if m['Destination'] == '/data/postgres']
    need(mount == [volume(token) if token else SOURCE], 'Wrong test PostgreSQL volume')
    if token:
        meta = json.loads(run(['docker','volume','inspect',volume(token)]))[0]
        need(meta['Labels'].get(LABEL) == token and db['Image'] == inspect(IMAGE)['Id'], 'Wrong owner or image')
    path = '/data/postgres/pgdata' if token else '/data/postgres'
    name, role = settings['POSTGRES_DB'], settings['POSTGRES_USER']
    need(name not in ('postgres', 'ablaki_production') and role != 'ablaki_app' and settings['PGDATA'] == path,
         'Unexpected test database')
    row = psql(TEST, name, """SELECT current_setting('server_version_num')::int/10000,
        current_setting('data_directory'),pg_is_in_recovery(),to_regclass('public.migration') is not null,
        to_regclass('public.world_node') is not null, to_regclass('ablaki_cutover.receipt') is null;""")
    need(row == '{}|{}|f|t|t|t'.format(16 if token else 11,path), 'Test server version or installation mismatch')
    return db


def routes(db):
    e = env(db)
    ip = db['NetworkSettings']['Networks'][NETWORK]['IPAddress']
    for container in WRITERS:
        for app in (['api','backend','frontend','console'] if container == PHP else ['console']):
            info = yii(container,app)['database']
            need((info['db'],info['role'],info['addr'].split('/')[0],info['port']) ==
                 (e['POSTGRES_DB'],e['POSTGRES_USER'],ip,5432), 'Test database route mismatch')


mark('context')
token=context()
mark('verify')
db=verify_cluster(token)
mark('sockets')
routes(db)
net=json.loads(run(['docker','network','inspect',NETWORK]))[0]['Containers']
addr=','.join(x['IPv4Address'].split('/')[0] for x in net.values())
assert re.fullmatch('[0-9.,]+',addr)
stats=psql(TEST,env(db)['POSTGRES_DB'],"""select count(*), count(*) filter(where host(client_addr) = any(string_to_array('%s',','))),
count(*) filter(where backend_type='client backend' and not (host(client_addr)=any(string_to_array('%s',',')))),
count(*) filter(where state='active'),count(*) filter(where xact_start is not null)
from pg_stat_activity where backend_type='client backend' and pid<>pg_backend_pid();
select count(*) from pg_class where relkind IN ('v','S') and relnamespace='public'::regnamespace and relacl is not null;
select count(*) from pg_user where usename=current_user and usesuper;
select count(*) from pg_class where relkind='r' and relnamespace='public'::regnamespace and relacl is not null;
select count(*) from pg_class where relkind='r' and relnamespace='public'::regnamespace and relrowsecurity;
select count(*) from pg_namespace where nspname='public' and nspowner=(select oid from pg_roles where rolname=current_user);
select count(*) from pg_settings where name='TimeZone' and setting in ('UTC','Etc/UTC');
select pg_size_pretty(pg_database_size(current_database()));
"""%(addr,addr))
assert re.fullmatch('[0-9| \nMB]+',stats)
mark('verified app routes '+stats.replace('\n','-')+' ports'+str(len(db['HostConfig']['PortBindings']))+' restart '+str(int(all(not inspect(c)['HostConfig']['AutoRemove'] for c in WRITERS))))
