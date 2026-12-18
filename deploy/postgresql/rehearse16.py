"""Test VDS only. A repeatable, isolated restore. No source DDL or application switchover."""
import hashlib
import json
import os
import re
import secrets
import shutil
import subprocess as sp
import select
import traceback
import time
from pathlib import Path
from test_cluster import (CONTROL, IMAGE, LABEL, ROOT, SOURCE, TEST, override,
                          context, env, inspect, need, psql, routes, run, verify_cluster, volume)

START = time.monotonic()
MIB = 1024 ** 2
OPTIONS = r"""
SET TIME ZONE 'UTC';
SET datestyle='ISO';
SET extra_float_digits=0;
SET lock_timeout='3s';
SET statement_timeout='90s';
"""
# Count duplicate rows as well. Hash the entire row, including nulls, in deterministic order.
MANIFEST = r"""
SELECT format('SELECT %L, count(*), md5(string_agg(h, '''' ORDER BY h COLLATE "C")) FROM
   (SELECT md5(t::text) h FROM ONLY %I.%I t) r', 'table:'||c.relname,n.nspname,c.relname)
FROM pg_class c JOIN pg_namespace n ON n.oid=c.relnamespace
WHERE n.nspname='public' AND c.relkind='r' ORDER BY c.relname::text COLLATE "C"
\gexec
SELECT 'columns',count(*),md5(string_agg(concat_ws('/',table_name,column_name,
 is_nullable,data_type,udt_name,character_maximum_length,numeric_precision,numeric_scale),
 ';' ORDER BY table_name::text COLLATE "C",ordinal_position))
FROM information_schema.columns WHERE table_schema='public';
SELECT 'indexes',count(*),count(*) FILTER(WHERE indisvalid AND indisready)
FROM pg_index i JOIN pg_class c ON c.oid=i.indrelid WHERE c.relnamespace='public'::regnamespace;
SELECT 'owners',count(*) FILTER(WHERE pg_get_userbyid(relowner)<>current_user), count(*)
FROM pg_class WHERE relnamespace='public'::regnamespace AND relkind IN ('r','S');
SELECT 'constraints',contype,count(*),count(*) FILTER(WHERE convalidated)
FROM pg_constraint WHERE connamespace='public'::regnamespace GROUP BY contype ORDER BY contype;
"""
SEQUENCES = r"""
SELECT format('SELECT %L,last_value,is_called FROM %I.%I','seq:'||c.relname,n.nspname,c.relname)
FROM pg_class c JOIN pg_namespace n ON n.oid=c.relnamespace
WHERE n.nspname='public' AND c.relkind='S' ORDER BY c.relname::text COLLATE "C"
\gexec
"""


def mark(stage):
    print('status={} {}s'.format(stage, int(time.monotonic()-START)), flush=True)


def docker(*args):
    return run(['docker', *args], timeout=180)


def source_retired(token):
    """Missing PG11 is valid only for the specific admitted cluster that retired it."""
    marker = CONTROL / 'retired11'
    need(not marker.is_symlink() and (CONTROL / 'admit16').read_text().strip() == token,
         'Invalid retirement context')
    present = SOURCE in docker('volume', 'ls', '-q').splitlines()
    if marker.exists():
        need(marker.is_file() and marker.read_text().strip() == token and not present,
             'Retired volume recreated or mismatched retirement')
        return True
    need(present and not docker('ps', '-aq', '--filter', 'volume=' + SOURCE),
         'PG11 missing without retirement or attached')
    return False


def sqlcmd(container, user, database):
    return ['docker','exec','-i','--user','postgres',container,
            'psql','-X','-qAtw','-v','ON_ERROR_STOP=1','-U',user,'-d',database]


def check_space(size):
    free = shutil.disk_usage(CONTROL).free
    need(free > 3*size + 600*MIB, 'Not enough free space for backup, restore and WAL')


def preflight(source):
    e = env(source)
    db, user = e['POSTGRES_DB'], e['POSTGRES_USER']
    need(all(re.fullmatch(r'[A-Za-z_][A-Za-z_0-9]*',x) for x in (user,db)) and
         user != 'postgres' and db not in ('postgres','ablaki_production'), 'Unsupported test identity')
    need(e['POSTGRES_PASSWORD'] and not re.search(r'[\r\n]', e['POSTGRES_PASSWORD']), 'Invalid credential')
    data = psql(TEST,db,"""SELECT pg_database_size(current_database()),pg_encoding_to_char(encoding),
        datcollate,datctype,pg_get_userbyid(datdba)=current_user, datacl IS NULL,
        (SELECT count(*) FROM pg_database WHERE NOT datistemplate AND datname NOT IN ('postgres',current_database())),
        (SELECT count(*) FROM pg_roles WHERE rolname !~ '^pg_' AND rolname<>current_user),
        (SELECT count(*) FROM pg_namespace WHERE nspname !~ '^pg_' AND nspname NOT IN ('information_schema','public')),
        (SELECT count(*) FROM pg_tablespace WHERE spcname NOT IN ('pg_default','pg_global')),
        (SELECT count(*) FROM pg_extension WHERE extname<>'plpgsql'),
        (SELECT count(*) FROM pg_largeobject_metadata),
        (SELECT count(*) FROM pg_prepared_xacts),
        (SELECT count(*) FROM pg_replication_slots),
        (SELECT count(*) FROM pg_db_role_setting),
        (SELECT count(*) FROM pg_class WHERE relnamespace='public'::regnamespace
            AND (relkind IN ('p','f','m') OR relpersistence<>'p' OR relrowsecurity OR relacl IS NOT NULL)),
        (SELECT count(*) FROM pg_default_acl)
        FROM pg_database WHERE datname=current_database();""").split('|')
    need(data[1:]==['UTF8','en_US.utf8','en_US.utf8','t','t']+['0']*11, 'Source outside tested profile')
    need(docker('image','inspect','--format','{{.Id}}',IMAGE).startswith('sha256:'), 'Missing verified image')
    check_space(int(data[0]))
    return e


def digest(path):
    h = hashlib.sha256()
    with path.open('rb') as f:
        for chunk in iter(lambda: f.read(MIB), b''):
            h.update(chunk)
    return h.hexdigest()


def capture(source, work, frozen=False):
    """The exported snapshot stays open through both pg_dump and row checks."""
    mark('snapshot')
    e = preflight(source)
    db, user = e['POSTGRES_DB'], e['POSTGRES_USER']
    path = work / 'app.dump'
    cmd = sqlcmd(TEST,user,db)
    with sp.Popen(cmd, stdin=sp.PIPE, stdout=sp.PIPE, stderr=sp.DEVNULL, universal_newlines=True) as hold:
        try:
            hold.stdin.write("BEGIN ISOLATION LEVEL REPEATABLE READ READ ONLY;\nSELECT pg_export_snapshot();\n")
            hold.stdin.flush()
            need(select.select([hold.stdout], [], [], 12)[0], 'Timeout exporting snapshot')
            snap = hold.stdout.readline().strip()
            need(re.fullmatch('[0-9A-Fa-f-]+',snap), 'Could not export snapshot')
            # Only the PG16 client is attached to the source network namespace.
            mark('dump')
            with path.open('xb') as f:
                cmd16 = ['docker','run','--rm','-i','--network','container:'+TEST,'--entrypoint','sh',
                         IMAGE,'-ec','IFS= read -r PGPASSWORD; export PGPASSWORD; exec pg_dump "$@"',
                         'dump','-w','-h','127.0.0.1','-U',user,'-d',db,'-Fc','-Z1','--snapshot='+snap]
                result = sp.run(cmd16,input=(e['POSTGRES_PASSWORD']+'\n').encode(),stdout=f,stderr=sp.PIPE,timeout=140)
                need(result.returncode == 0 and f.tell() > 0, 'Dump failed')
            mark('source-rows')
            sql = "BEGIN ISOLATION LEVEL REPEATABLE READ READ ONLY;\nSET TRANSACTION SNAPSHOT '{}';\n".format(snap)
            matrix = run(cmd,sql+OPTIONS+MANIFEST+(SEQUENCES if frozen else '')+'COMMIT;\n', timeout=125)
            need('table:migration|' in matrix and 'table:world_node|' in matrix, 'Missing installation')
        finally:
            hold.stdin.close()
            try:
                hold.wait(timeout=10)
            except sp.TimeoutExpired:
                hold.kill()
    with (work / 'roles.sql').open('xb') as f:
        sp.run(['docker','exec','--user','postgres',TEST,'pg_dumpall','-w','-U',user,'--roles-only'],
               check=True,stdout=f,stderr=sp.DEVNULL,timeout=30)
    (work / 'manifest').write_text(matrix)
    checks = {name:digest(work/name) for name in ('app.dump','manifest','roles.sql')}
    (work / 'sha256.json').write_text(json.dumps(checks))
    return checks, matrix


def verify_files(work):
    checks = json.loads((work/'sha256.json').read_text())
    for name in ('app.dump','manifest','roles.sql'):
        need(digest(work/name) == checks[name], 'Backup checksum mismatch')


def application_probe(name, e):
    """Use a fresh PHP process with a read-only mount and only the clone's loopback."""
    from inventory import YII
    from test_cluster import PHP

    mark('yii16')
    php = inspect(PHP)
    need(env(php)['WORLD_TEST_MODE']=='1', 'Test PHP missing')
    prefix = ['docker','run','--rm','--network','container:'+name,'--volumes-from',PHP+':ro',
              '--env-file',str(ROOT/'.env'),'-e','PG_DB_HOST=127.0.0.1','-e','PG_DB_PORT=5432',
              '-e','PGOPTIONS=-c default_transaction_read_only=on','-e','WORLD_TEST_SETUP=confirmed-test-checkout',
              '--user','www-data','--entrypoint','php',php['Image'],'-d','display_errors=0']
    for app in ('api','backend','frontend','console'):
        info = json.loads(run(prefix+['-r',YII,app],timeout=25))['database']
        need((info['db'],info['role'],info['addr'].split('/')[0],info['port']) ==
             (e['POSTGRES_DB'],e['POSTGRES_USER'],'127.0.0.1',5432), 'Wrong isolated app route')
    legacy = (ROOT / 'yii2/tests/release/fixtures/release-api-legacy.txt').read_text().splitlines()
    additional = sorted(p.stem for p in (ROOT / 'yii2/console/migrations').glob('m*.php')
                        if 'migrations/' + p.name not in legacy)
    state = json.loads(run(prefix+['/web/yii2/yii','release/migration-status',','.join(additional)]))
    need(state['postgresql_major']==16 and state['pending_migrations']==[], 'Unexpected migration status')
    state = json.loads(run(prefix+['/web/yii2/yii','release/test-state']))
    need(state['ready'] and state['npc_ready'] and state['wallet_ready'], 'World not ready on PG16')



def restore(work, e, token, frozen=False, probe=None):
    """Create a fresh volume. Never run application workers on the copy."""
    mark('restore-volume')
    verify_files(work)
    db, user = e['POSTGRES_DB'],e['POSTGRES_USER']
    name, vol = 'pg16-restore-'+token, volume(token)
    need(vol not in docker('volume','ls','-q').splitlines(), 'Target exists')
    need(docker('volume','create','--label',LABEL+'='+token,vol)==vol,'Volume creation failed')
    password = work/'init.secret'
    try:
        with password.open('x') as out:
            out.write(e['POSTGRES_PASSWORD'])
        mark('init16')
        docker('run','--rm','-d','--name',name,'--network','none','--label',LABEL+'='+token,
               '-v',vol+':/data/postgres','-v',str(password)+':/run/init.secret:ro',
               '-v',str(work/'app.dump')+':/run/app.dump:ro',
               '-e','PGDATA=/data/postgres/pgdata','-e','POSTGRES_USER='+user,'-e','POSTGRES_DB='+db,
               '-e','POSTGRES_PASSWORD_FILE=/run/init.secret','-e','POSTGRES_INITDB_ARGS=--locale=en_US.utf8 --encoding=UTF8 --data-checksums --auth-host=scram-sha-256',
               IMAGE,'postgres','-c','max_wal_size=128MB','-c','min_wal_size=32MB','-c','shared_buffers=32MB')
        for _ in range(75):
            if sp.call(['docker','exec',name,'pg_isready','-h','127.0.0.1','-U',user,'-d',db],
                       stdout=sp.DEVNULL,stderr=sp.DEVNULL)==0:
                break
            time.sleep(1)
        else:
            raise RuntimeError('Initialization failed')
        cmd = sqlcmd(name,user,db)
        version = run(cmd,"SELECT current_setting('server_version_num'),current_setting('data_checksums'),datcollate FROM pg_database WHERE datname=current_database();")
        need(version=='160016|on|en_US.utf8','Wrong target')
        mark('restore-data')
        docker('exec',name,'pg_restore','-w','-U',user,'-d',db,'--exit-on-error','/run/app.dump')
        mark('verify16')
        run(cmd,'ANALYZE;', timeout=75)
        actual = run(cmd,OPTIONS+MANIFEST+(SEQUENCES if frozen else ''), timeout=125)
        expected = (work/'manifest').read_text()
        if actual != expected:
            failed = [x for x in expected.splitlines() if x not in set(actual.splitlines())]
            mark('different '+str(len(failed))+' tables'+str(sum(x.startswith('table:') for x in failed)))
            raise RuntimeError('Restore differs from the exported snapshot')
        sequences = run(cmd,SEQUENCES)
        need('seq:' in sequences,'No sequences restored')
        if not frozen:
            # Compare exactly what the archive captured. Live sequences can advance during a dump.
            mark('sequences')
            listing=docker('exec', name, 'pg_restore','-l','/run/app.dump')
            items=[x for x in listing.splitlines() if ' SEQUENCE SET ' in x]
            settings=run(['docker','exec','-i',name,'pg_restore','-L','/dev/stdin','-f','-','/run/app.dump'],'\n'.join(items)+'\n')
            states=re.findall(r"SELECT pg_catalog\.setval\('public\.([A-Za-z0-9_]+)', (-?\d+), (true|false)\);",settings)
            need(len(states)==len(items) and sorted('seq:'+a+'|'+b+'|'+c[0] for a,b,c in states)==sorted(sequences.splitlines()),'Sequence mismatch')
        if probe:
            probe(name,e)
        need(shutil.disk_usage(CONTROL).free > 500*MIB,'Insufficient space after restore')
        return 'PG16.16 tables{} sequences{} dump{}MiB free{}MiB'.format(
            actual.count('table:'),sequences.count('seq:'),(work/'app.dump').stat().st_size//MIB,shutil.disk_usage(CONTROL).free//MIB)
    finally:
        if password.exists():
            password.unlink()
        if name in docker('ps','-a','--format','{{.Names}}').splitlines():
            need(inspect(name)['Config']['Labels'].get(LABEL)==token, 'Foreign container')
            docker('stop','--time','45',name)
            for _ in range(50):
                if name not in docker('ps','-a','--format','{{.Names}}').splitlines():
                    break
                time.sleep(.2)
            else:
                raise RuntimeError('Timed out waiting for isolated server to exit')


def compose_check(work, token):
    mark('compose')
    path = work / 'preview.yml'
    path.write_text(override(token))
    resolved = run(['docker-compose','-f','docker-compose.yaml','-f',str(path),'config'],cwd=str(ROOT))
    service = re.search(r'^  postgres:\s*\n(.*?)(?=^  [\w.-]+:\s*$|^\S|\Z)', resolved, re.M | re.S)
    need(service is not None, 'Test Compose service missing')
    section = service.group(1)
    need(IMAGE in section and volume(token) in resolved and 'test16:/data/postgres' in section
         and 'postgresdata:/data/postgres' not in section and '/data/postgres/pgdata/PG_VERSION' in section
         and 'PGDATA: /data/postgres/pgdata' in section and 'user: postgres' in section, 'Unsafe Compose merge')


def rehearsal():
    os.umask(0o077)
    need(context() is None,'Test already switched')
    db = verify_cluster(None)
    routes(db)
    CONTROL.mkdir(mode=0o700,exist_ok=True)
    need(not CONTROL.is_symlink() and (CONTROL.stat().st_mode & 0o077)==0,'Unsafe control directory')
    token = secrets.token_hex(16)
    work = CONTROL/('check-'+token)
    work.mkdir(mode=0o700)
    try:
        compose_check(work,token)
        capture(db,work)
        result=restore(work,env(db),token,probe=application_probe)
        routes(verify_cluster(None))
        mark('Yii ready '+result)
    finally:
        # Only the random networkless scratch restore from this invocation is disposable.
        vol=volume(token)
        if vol in docker('volume','ls','-q').splitlines():
            meta=json.loads(docker('volume','inspect',vol))[0]
            need(meta['Labels'].get(LABEL)==token,'Unexpected volume')
            docker('volume','rm',vol)
        shutil.rmtree(str(work))


if __name__ == '__main__':
    try:
        rehearsal()
    except Exception as exc:
        frames = traceback.extract_tb(exc.__traceback__)
        mark('failed ' + type(exc).__name__ + ' ' + '-'.join(str(f.lineno) for f in frames))
        raise SystemExit(1)
