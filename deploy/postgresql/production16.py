"""One-time production maintenance. Execute from the live release root on the VDS."""
import fcntl
import hashlib
import http.client
import json
import secrets
import select
import signal
import os
import re
import shutil
import subprocess as sp
import sys
import time
import traceback
from pathlib import Path

ROOT = Path('/var/www/api.ablakin.ru')
STATE = Path('/opt/ablaki-backend/postgresql')
DB = 'ablaki_production'
PRIMARY = 'ablaki-pg-production'
PHP = 'apiablakinru_php_1'
WORKER = 'ablaki-world-worker-production'
SOCKET = 'ablaki-world-socket-production'
NGINX = 'apiablakinru_nginx_1'
IMAGE = 'postgres@sha256:dd2bf3ce2dc83a81674cf7f217fcfd8a5009a4b325dda5b843bfee82a06cff6f'
NET = 'apiablakinru_default'
SHA = '309bd71b0dd64b9cdf309cf172d4acad1ad3e5cb'
LABEL = 'ru.ablaki.pg-production'
START = time.monotonic()
report = {'root':'production', 'times':{}}
BACKUPS = STATE/'pg16'
NETWORK_SERVICES = (NGINX,PHP,WORKER,SOCKET)
SOURCE = PRIMARY+'-data'
V16 = PRIMARY+'-16-data'
ACTIVE = STATE/'active16'
OWNER = STATE/'owner'
PGDATA = '/var/lib/postgresql/data/pgdata'
RECEIPT = '868d8aff5bdfc404f716141291f13ebaf09d942e'
sys.path.insert(0,str(ROOT / 'deploy/postgresql'))


def check(ok):
    if not ok:
        raise RuntimeError('Check failed')


def space():
    return shutil.disk_usage(str(STATE)).free // 2**20


def phase(name):
    report['phase'] = name
    report['times'][name] = round(time.monotonic()-START,1)


def info(name):
    return json.loads(iv.run(['docker','inspect',name]))[0]




OPTIONS = r"""
SET TIME ZONE 'UTC';
SET datestyle='ISO';
SET extra_float_digits=0;
SET lock_timeout='3s';
SET statement_timeout='150s';
"""
# Count duplicate rows as well. Hash the entire row, including nulls, in deterministic order.
MANIFEST = r"""
SELECT format('SELECT %L, count(*), md5(string_agg(h, '''' ORDER BY h COLLATE "C")) FROM
   (SELECT md5(t::text) h FROM ONLY %I.%I t) r', 'table:'||n.nspname||'.'||c.relname,n.nspname,c.relname)
FROM pg_class c JOIN pg_namespace n ON n.oid=c.relnamespace
WHERE n.nspname IN ('public','ablaki_cutover') AND c.relkind='r' ORDER BY n.nspname::text COLLATE "C",c.relname::text COLLATE "C"
\gexec
SELECT 'columns',count(*),md5(string_agg(concat_ws('/',table_name,column_name,
 is_nullable,data_type,udt_name,character_maximum_length,numeric_precision,numeric_scale),
 ';' ORDER BY table_schema::text COLLATE "C",table_name::text COLLATE "C",ordinal_position))
FROM information_schema.columns WHERE table_schema IN ('public','ablaki_cutover');
SELECT 'indexes',count(*),count(*) FILTER(WHERE indisvalid AND indisready)
FROM pg_index i JOIN pg_class c ON c.oid=i.indrelid WHERE c.relnamespace IN ('public'::regnamespace,'ablaki_cutover'::regnamespace);
SELECT 'owners',count(*) FILTER(WHERE pg_get_userbyid(relowner)<>current_user), count(*)
FROM pg_class WHERE relnamespace IN ('public'::regnamespace,'ablaki_cutover'::regnamespace) AND relkind IN ('r','S');
SELECT 'constraints',contype,count(*),count(*) FILTER(WHERE convalidated)
FROM pg_constraint WHERE connamespace IN ('public'::regnamespace,'ablaki_cutover'::regnamespace) GROUP BY contype ORDER BY contype;
SELECT 'settings',count(*),md5(string_agg(concat_ws('/',coalesce(datname::text,''),coalesce(rolname::text,''),setconfig::text),'|' ORDER BY setconfig::text COLLATE "C"))
FROM pg_db_role_setting LEFT JOIN pg_database ON setdatabase=pg_database.oid LEFT JOIN pg_roles ON setrole=pg_roles.oid;
SELECT 'views',count(*) FROM pg_class WHERE relnamespace='public'::regnamespace AND relkind='v';
SELECT 'grants',nspname,has_schema_privilege('ablaki_app',nspname,'USAGE'),has_schema_privilege('ablaki_app',nspname,'CREATE')
FROM pg_namespace WHERE nspname IN ('public','ablaki_types','ablaki_cutover') ORDER BY nspname::text COLLATE "C";
"""
SEQUENCES = r"""
SELECT format('SELECT %L,last_value,is_called FROM %I.%I','seq:'||c.relname,n.nspname,c.relname)
FROM pg_class c JOIN pg_namespace n ON n.oid=c.relnamespace
WHERE n.nspname IN ('public','ablaki_cutover') AND c.relkind='S' ORDER BY c.relname::text COLLATE "C"
\gexec
"""




def token():
    value = (STATE/'id').read_text().strip()
    check(re.fullmatch('[a-f0-9]{64}',value))
    return value


def sqlcmd(name, db=DB):
    return ['docker','exec','-i','--user','postgres',name,
            'psql','-X','-qAtw','-v','ON_ERROR_STOP=1','-U','postgres','-d',db]


def docker(*args):
    return iv.run(['docker',*args],timeout=150)


def lock():
    handle = (ROOT/'yii2/common/runtime/financial-maintenance/operator.lock').open()
    fcntl.flock(handle,fcntl.LOCK_EX | fcntl.LOCK_NB)
    return handle


def preflight():
    phase('source')
    check(not STATE.is_symlink() and (STATE.stat().st_mode & 0o077)==0)
    check(OWNER.is_file() and not OWNER.is_symlink() and OWNER.stat().st_size>0)
    check(not ACTIVE.exists() and not ACTIVE.is_symlink())
    check(not (STATE.parent/'world-activation.pending').exists())
    check(iv.run(['git','-c','safe.directory='+str(ROOT),'rev-parse','HEAD'])==SHA)
    check(docker('image','inspect','--format','{{.Id}}',IMAGE)==info(iv.TEST)['Image'])
    check(V16 not in docker('volume','ls','-q').splitlines())
    cfg = info(PRIMARY)
    check(cfg['State']['Running'] and cfg['Config']['Labels'][LABEL]==token())
    check(docker('volume','inspect','-f','{{index .Labels "ru.ablaki.pg-production"}}',SOURCE)==token())
    check(docker('ps','-a','--filter','volume='+SOURCE,'--format','{{.Names}}')==PRIMARY)
    check(set(cfg['NetworkSettings']['Networks'])=={NET} and not any(cfg['NetworkSettings']['Ports'].values()))
    check({v['Name'] for v in info(NET)['Containers'].values()}==set(NETWORK_SERVICES+(PRIMARY,)))
    check(all(info(n)['State']['Running'] and not info(n)['HostConfig']['AutoRemove'] for n in NETWORK_SERVICES))
    phase('profile')
    check(iv.psql(PRIMARY,DB,"""SELECT current_setting('server_version_num'),pg_is_in_recovery(),
       pg_get_userbyid(datdba),datcollate,datctype,pg_encoding_to_char(encoding),
       (SELECT count(*) FROM pg_database WHERE NOT datistemplate AND datname NOT IN ('postgres',current_database())),
       (SELECT count(*) FROM pg_roles WHERE rolname !~ '^pg_' AND rolname NOT IN ('postgres','ablaki_app')),
       (SELECT count(*) FROM pg_roles WHERE rolname='ablaki_app' AND rolcanlogin AND NOT
         (rolsuper OR rolcreaterole OR rolcreatedb OR rolreplication OR rolbypassrls) AND rolvaliduntil IS NULL),
       (SELECT count(*) FROM pg_auth_members WHERE member='ablaki_app'::regrole OR roleid='ablaki_app'::regrole),
       (SELECT count(*) FROM pg_namespace WHERE nspname !~ '^pg_' AND nspname NOT IN
           ('information_schema','public','ablaki_cutover','ablaki_types')),
       (SELECT count(*) FROM pg_tablespace WHERE spcname NOT IN ('pg_default','pg_global')),
       (SELECT count(*) FROM pg_extension WHERE extname NOT IN ('plpgsql','citext')),
       (SELECT count(*) FROM pg_largeobject_metadata),(SELECT count(*) FROM pg_prepared_xacts),
       (SELECT count(*) FROM pg_replication_slots),(SELECT count(*) FROM pg_event_trigger),
       (SELECT count(*) FROM pg_class WHERE relnamespace IN ('public'::regnamespace,'ablaki_types'::regnamespace,
           'ablaki_cutover'::regnamespace) AND (relkind NOT IN ('r','i','S','v') OR relpersistence<>'p' OR relrowsecurity))
       FROM pg_database WHERE datname=current_database();""") ==
       '110016|f|postgres|en_US.utf8|en_US.utf8|UTF8|0|0|1'+'|0'*9)
    size = int(iv.psql(PRIMARY,DB,'SELECT pg_database_size(current_database());'))
    report['free_start'] = space()
    check(space()>3*size//2**20+1200)
    phase('live-routes')
    check(iv.dotenv()['authenticated_in_production'])
    check(all(env.env_works(n) for n in (PHP,WORKER,SOCKET)))
    check(iv.psql(PRIMARY,DB,'SELECT release_sha FROM ablaki_cutover.receipt WHERE id=1;')==RECEIPT)
    BACKUPS.mkdir(mode=0o700,exist_ok=True)
    check(not BACKUPS.is_symlink() and (BACKUPS.stat().st_mode & 0o077)==0)
    return cfg


def create_work(prefix):
    path = BACKUPS/(prefix+'-'+time.strftime('%Y%m%dT%H%M%SZ',time.gmtime())+'-'+secrets.token_hex(4))
    path.mkdir(mode=0o700)
    report['backup'] = path.name
    return path


def digest(path):
    h = hashlib.sha256()
    with path.open('rb') as f:
        for chunk in iter(lambda: f.read(1048576), b''):
            h.update(chunk)
    return h.hexdigest()


def save(path, cmd, data=None):
    with path.open('xb') as f:
        sp.run(cmd,input=data,stdout=f,stderr=sp.PIPE,timeout=240,check=True)
        check(f.tell()>0)
        os.fsync(f.fileno())


FILES = ('app.dump','manifest','roles.sql','settings.sql','postgresql.conf','pg_hba.conf',
         'postgresql.auto.conf','pg_ident.conf')


def verify_files(work):
    check(not work.is_symlink() and work.parent==BACKUPS and (work.stat().st_mode & 0o077)==0)
    hashes = json.loads((work/'sha256.json').read_text())
    check(set(hashes)==set(FILES))
    for name in FILES:
        path = work/name
        check(not path.is_symlink() and (path.stat().st_mode & 0o077)==0 and digest(path)==hashes[name])
    report['bytes'] = (work/'app.dump').stat().st_size
    report['sha256'] = hashes['app.dump']


def capture(name,work,frozen):
    phase('config')
    client = ['docker','run','--rm','-i','--network','container:'+name,'--user','postgres','--entrypoint','sh',
              IMAGE,'-ec','IFS= read -r PGPASSWORD; export PGPASSWORD; exec "$@"','pg-client']
    auth = OWNER.read_bytes().strip()+b'\n'
    check(auth.count(b'\n')==1)
    args = ['-w','-h','127.0.0.1','-U','postgres']
    save(work/'roles.sql',client+['pg_dumpall',*args,'--roles-only'],auth)
    for filename in FILES[4:]:
        save(work/filename,['docker','exec','--user','postgres',name,'cat',PGDATA+'/'+filename])
    # Database-specific role settings are included by pg_dump -C. Save the original DDL separately too.
    sql = r"""SELECT format('ALTER %s SET %I TO %L;',
        CASE WHEN setrole=0 THEN 'DATABASE '||quote_ident(datname)
             ELSE 'ROLE '||quote_ident(rolname)||CASE WHEN setdatabase=0 THEN ''
             ELSE ' IN DATABASE '||quote_ident(datname) END END,
        split_part(v,'=',1),substr(v,position('=' in v)+1))
        FROM pg_db_role_setting LEFT JOIN pg_database ON setdatabase=pg_database.oid
        LEFT JOIN pg_roles ON setrole=pg_roles.oid, unnest(setconfig) v;"""
    (work/'settings.sql').write_text(iv.psql(name,DB,sql)+'\n')
    phase('snapshot')
    cmd = sqlcmd(name)
    with sp.Popen(cmd, stdin=sp.PIPE, stdout=sp.PIPE, stderr=sp.DEVNULL, universal_newlines=True) as hold:
        try:
            hold.stdin.write("BEGIN ISOLATION LEVEL REPEATABLE READ READ ONLY;\nSELECT pg_export_snapshot();\n")
            hold.stdin.flush()
            check(select.select([hold.stdout], [], [], 12)[0])
            snap = hold.stdout.readline().strip()
            check(re.fullmatch('[0-9A-Fa-f-]+',snap))
            phase('dump')
            save(work/'app.dump',client+['pg_dump',*args,'-d',DB,'-C','-Fc','-Z1','--snapshot='+snap],auth)
            phase('source-rows')
            sql = "BEGIN ISOLATION LEVEL REPEATABLE READ READ ONLY;\nSET TRANSACTION SNAPSHOT '{}';\n".format(snap)
            matrix = iv.run(cmd,sql+OPTIONS+MANIFEST+(SEQUENCES if frozen else '')+'COMMIT;\n',timeout=215)
            check(all('table:'+t+'|' in matrix for t in ('public.migration','public.world_node','ablaki_cutover.receipt')))
        finally:
            hold.stdin.close()
            try:
                hold.wait(timeout=10)
            except sp.TimeoutExpired:
                hold.kill()
    (work/'manifest').write_text(matrix)
    phase('checksums')
    with (work/'sha256.json').open('x') as out:
        json.dump({key:digest(work/key) for key in FILES},out)
        out.flush()
        os.fsync(out.fileno())
    verify_files(work)
    report['tables'] = matrix.count('table:')
    report['rows'] = sum(int(s.split('|')[1]) for s in matrix.splitlines() if s.startswith('table:'))
    phase('backed-up')


def backup():
    with lock():
        preflight()
        capture(PRIMARY,create_work('online11'),False)
        report['free_end'] = space()


WORLD = r"""
chdir('/web/yii2');
define('YII_DEBUG',false); define('YII_ENV','prod');
require 'vendor/autoload.php'; require 'vendor/yiisoft/yii2/Yii.php'; require 'common/config/bootstrap.php';
require 'console/config/bootstrap.php';
$config=yii\helpers\ArrayHelper::merge(require 'common/config/main.php',getLocalConfig('common/config/main-local.php'),
    require 'console/config/main.php',getLocalConfig('console/config/main-local.php'));
$app=new yii\console\Application(productionDatabaseConfig($config));
$db=$app->db;
if ($db->createCommand('SHOW transaction_read_only')->queryScalar()!=='off') exit(2);
$transaction=$db->beginTransaction();
try {
    $db->createCommand('CREATE TEMPORARY TABLE test_pg16_heartbeat (id integer primary key) ON COMMIT DROP')->execute();
    $db->createCommand('INSERT INTO test_pg16_heartbeat VALUES(16)')->execute();
    $got=(int)$db->createCommand('SELECT id FROM test_pg16_heartbeat')->queryScalar();
} finally {
    $transaction->rollBack();
}
if ($got!==16 || !$db->createCommand("SELECT to_regclass('pg_temp.test_pg16_heartbeat') IS NULL")->queryScalar()) exit(5);
$db->createCommand('SET default_transaction_read_only=on')->execute();
$id=\common\modules\world\models\Registry::worldId();
if (!$id) exit(3);
$query=new \common\modules\world\models\domain\WorldQuery($db, new \common\modules\world\models\domain\WorldAccessPolicy(0));
$root=$query->snapshot($id);
if ($root['id']!==$id || !is_array($root['children']) || !$root['children_loaded'] || !is_array($root['map']['cells'])) exit(4);
echo 'checked';
"""

def pgready(name):
    for _ in range(50):
        if sp.call(['docker','exec',name,'pg_isready','-t','1','-h','127.0.0.1','-U','postgres','-d','postgres'],
                   stdout=sp.DEVNULL,stderr=sp.DEVNULL)==0:
            return
        time.sleep(1)
    raise RuntimeError('Database not ready')


def role(name,work):
    # The source has a single non-admin role. Use the existing application secret via stdin,
    # never the old MD5 verifier or executable superuser SQL from the roles archive.
    pw, = [v.split('=',1)[1] for v in info(PHP)['Config']['Env'] if v.startswith('PG_DB_PASSWORD=')]
    check(pw and not re.search(r'[\r\n\x00]',pw))
    settings = [v for v in (work/'roles.sql').read_text().splitlines() if v.startswith('ALTER ROLE ablaki_app SET ')]
    check(all(re.fullmatch(r'ALTER ROLE ablaki_app SET search_path TO [a-z_, "$]+;',v) for v in settings))
    cmd = """SET log_min_error_statement=panic; SET log_statement='none'; SET standard_conforming_strings=on;
        SET password_encryption='scram-sha-256';
        CREATE ROLE ablaki_app LOGIN PASSWORD '{}';
        """.format(pw.replace("'","''"))
    iv.run(sqlcmd(name,'postgres'),cmd+'\n'.join(settings))
    check(iv.psql(name,'postgres',"""SELECT count(*) FROM pg_authid WHERE rolname IN ('postgres','ablaki_app')
          AND rolpassword LIKE 'SCRAM-SHA-256$%';""")=='2')


def stop_stage(name,nonce):
    if name not in env.existing_names():
        return
    cfg = info(name)
    check(cfg['Config']['Labels'].get('ru.ablaki.pg-stage')==nonce and
          cfg['HostConfig']['NetworkMode']=='none')
    if cfg['State']['Running']:
        docker('stop','-t','45',name)
    code = info(name)['State']['ExitCode']
    docker('rm',name)
    check(code==0)


def isolated_probe(name):
    phase('application-probe')
    prefix = ['docker','run','--rm','--network','container:'+name,'--volumes-from',PHP+':ro',
              '--env-file',str(ROOT/'.env'),'-e','PG_DB_HOST=127.0.0.1','-e','PG_DB_PORT=5432',
              '--user','www-data','--entrypoint','php',info(PHP)['Image'],'-d','display_errors=0']
    for app in ('api','backend','frontend','console'):
        db = json.loads(iv.run(prefix+['-r',iv.YII,app],timeout=25))['database']
        check((db['db'],db['role'],db['addr'].split('/')[0],db['port'])==(DB,'ablaki_app','127.0.0.1',5432))
    check(iv.run(prefix+['-r',WORLD],timeout=25)=='checked')
    report['app_probe']=True


def verify_rows(name,work,frozen):
    phase('check-rows')
    expected = (work/'manifest').read_text()
    actual = iv.run(sqlcmd(name),OPTIONS+MANIFEST+(SEQUENCES if frozen else ''),timeout=215)
    if actual!=expected:
        changed = [s.split('|')[0] for s in expected.splitlines() if s not in set(actual.splitlines())]
        report['differences'] = [len(changed),changed[:15]]
        raise RuntimeError('Restore mismatch')
    report['tables'] = actual.count('table:')
    report['rows'] = sum(int(s.split('|')[1]) for s in actual.splitlines() if s.startswith('table:'))
    phase('check-sequences')
    sequences = iv.run(sqlcmd(name),SEQUENCES)
    report['seq'] = sequences.count('seq:')
    check(report['seq']>0)
    if not frozen:
        listing=docker('exec', name, 'pg_restore','-l','/run/app.dump')
        items=[x for x in listing.splitlines() if ' SEQUENCE SET ' in x]
        settings=iv.run(['docker','exec','-i',name,'pg_restore','-L','/dev/stdin','-f','-','/run/app.dump'],'\n'.join(items)+'\n')
        states=re.findall(r"SELECT pg_catalog\.setval\('public\.([A-Za-z0-9_]+)', (-?\d+), (true|false)\);",settings)
        check(len(states)==len(items) and sorted('seq:'+a+'|'+b+'|'+c[0] for a,b,c in states)==sorted(sequences.splitlines()))

def validate16(name):
    check(iv.psql(name,DB,"""SELECT current_setting('server_version_num'),current_setting('data_checksums'),
        pg_is_in_recovery(),pg_get_userbyid(datdba),datcollate,datctype,pg_encoding_to_char(encoding),
        (SELECT release_sha FROM ablaki_cutover.receipt WHERE id=1),
        (SELECT count(*) FROM pg_extension WHERE extname='citext' AND extnamespace='ablaki_types'::regnamespace),
        (SELECT count(*) FROM pg_hba_file_rules WHERE error IS NOT NULL OR (type<>'local' AND auth_method<>'scram-sha-256'))
        FROM pg_database WHERE datname=current_database();""")==
        '160016|on|f|postgres|en_US.utf8|en_US.utf8|UTF8|'+RECEIPT+'|1|0')


def restore(work,frozen=False,nonce=None):
    phase('check-files')
    verify_files(work)
    phase('init16')
    nonce = nonce or secrets.token_hex(12)
    name = 'ablaki-restore-'+nonce
    vol = V16 if frozen else 'ablaki-rehearsal-'+nonce
    check(vol not in docker('volume','ls','-q').splitlines() and name not in env.existing_names())
    check(docker('volume','create','--label',LABEL+'='+token(),'--label','ru.ablaki.pg-stage='+nonce,vol)==vol)
    try:
        docker('run','-d','--name',name,'--network','none','--label','ru.ablaki.pg-stage='+nonce,
               '-v',vol+':/var/lib/postgresql/data','-v',str(OWNER)+':/run/secrets/pg-owner:ro',
               '-v',str(work/'app.dump')+':/run/app.dump:ro',
               '-e','PGDATA='+PGDATA,'-e','POSTGRES_PASSWORD_FILE=/run/secrets/pg-owner',
               '-e','POSTGRES_INITDB_ARGS=--locale=en_US.utf8 --encoding=UTF8 --data-checksums --auth-host=scram-sha-256',
               IMAGE,'postgres','-c','max_wal_size=512MB','-c','min_wal_size=80MB','-c','shared_buffers=64MB')
        pgready(name)
        phase('role')
        role(name,work)
        phase('restore')
        cmd = ['docker','exec',name,'pg_restore','-w','-U','postgres','-d','postgres','--exit-on-error','--create','/run/app.dump']
        result = sp.run(cmd,stdout=sp.DEVNULL,stderr=sp.PIPE,timeout=385)
        if result.returncode:
            report['restore_error']=[k for k in ('permission denied','does not exist','already exists','encoding',
                'invalid','could not','extension','constraint','search_path','syntax','duplicate','collation',
                'out of memory','No space left','COPY','CREATE TABLE','INDEX','schema','function','operator')
                if k.encode() in result.stderr]
            check(False)
        phase('analyze')
        iv.run(sqlcmd(name),'ANALYZE;',timeout=135)
        validate16(name)
        verify_rows(name,work,frozen)
        isolated_probe(name)
        report['free_full'] = space()
        check(space()>1500)
        phase('restored')
    finally:
        stop_stage(name,nonce)
        if not frozen:
            check(docker('volume','inspect','-f','{{index .Labels "ru.ablaki.pg-stage"}}',vol)==nonce)
            check(not docker('ps','-aq','--filter','volume='+vol))
            docker('volume','rm',vol)
    return nonce


def rehearsal():
    with lock():
        preflight()
        work = BACKUPS/sys.argv[2]
        check(re.fullmatch(r'online11-[0-9]{8}T[0-9]{6}Z-[a-f0-9]{8}',sys.argv[2]))
        report['backup']=work.name
        restore(work)
        check(iv.dotenv()['authenticated_in_production'])
        report['free_end']=space()
        phase('verified')
        (work/'rehearsal.json').write_text(json.dumps(report))


def drain(original):
    require = env.require
    docker('exec',PHP,'service','cron','stop')
    # Drain incoming traffic and the current worker batch first. Stop the in-container cron last.
    docker('stop','--time','60',NGINX,WORKER)
    require(all(info(n)['State']['ExitCode']!=137 for n in (NGINX,WORKER)), 'Drain timed out')
    phase('web-drained')
    # Node as PID 1 inherits PHP-FPM's SIGQUIT. The gateway exits on bridge exit.
    # Disconnect the in-container CLI only after requests and active DB writes have drained.
    ws=info(SOCKET)
    require(ws['Config']['Labels'].get('ablaki.world.socket')=='production','Unknown gateway')
    ip=ws['NetworkSettings']['Networks'][NET]['IPAddress']
    for _ in range(20):
        if iv.psql(PRIMARY,DB,"SELECT count(*) FROM pg_stat_activity WHERE client_addr=inet '%s' AND xact_start IS NOT NULL;" % ip)=='0':
            break
        time.sleep(1)
    else:
        raise RuntimeError('Gateway transaction still busy')
    docker('exec','-d',SOCKET,'sh','-ec',r"""
        sleep 2
        for file in /proc/[0-9]*/comm; do
            [ "$(cat "$file" 2>/dev/null)" = php ] || continue
            pid=${file%/comm}
            tr '\000' ' ' < "$pid/cmdline" | grep -q 'yii realtime/serve' || continue
            kill -TERM "${pid##*/}"
        done""")
    docker('stop','--signal','SIGTERM','--time','14',SOCKET)
    require(not info(SOCKET)['State']['Running'] and info(SOCKET)['State']['ExitCode']!=137, 'Gateway failed to drain')
    phase('gateway-drained')
    for _ in range(25):
        if 'php' not in docker('exec',PHP,'sh','-c','cat /proc/[0-9]*/comm').splitlines():
            break
        time.sleep(1)
    else:
        raise RuntimeError('CLI still running')
    docker('stop','--time','45',PHP)
    check(info(PHP)['State']['ExitCode']!=137)
    clients=iv.psql(PRIMARY,DB,"""SELECT count(*) FROM pg_stat_activity
        WHERE backend_type='client backend' AND pid<>pg_backend_pid();""")
    require(clients=='0' and info(PRIMARY)['Id']==original['Id'], 'Additional writers')
    docker('stop','--time','60',PRIMARY)
    require(info(PRIMARY)['State']['ExitCode']==0,'Unexpected PostgreSQL shutdown')

    phase('source-stopped')


def stopped_capture(original, work, nonce):
    # No public interface and no app network. Only a read-only server on the exact PG11 data.
    name = 'ablaki-offline-'+nonce
    check(not info(PRIMARY)['State']['Running'] and info(PRIMARY)['Id']==original['Id'])
    check(not docker('ps','-q','--filter','volume='+SOURCE))
    try:
        docker('run','-d','--name',name,'--label','ru.ablaki.pg-stage='+nonce,'--network','none',
               '--volumes-from',PRIMARY,'--user','postgres','-e','PGDATA='+PGDATA,
               '--entrypoint','postgres',original['Image'],'-c','default_transaction_read_only=on')
        pgready(name)
        capture(name,work,True)
    finally:
        stop_stage(name,nonce)
    check(not docker('ps','-q','--filter','volume='+SOURCE))


def activate(original,work,nonce):
    phase('change-primary')
    check(info(PRIMARY)['Id']==original['Id'] and not info(PRIMARY)['State']['Running'])
    check(not any(info(n)['State']['Running'] for n in NETWORK_SERVICES))
    check(not docker('ps','-q','--filter','volume='+SOURCE))
    check(docker('volume','inspect','-f','{{index .Labels "ru.ablaki.pg-stage"}}',V16)==nonce)
    docker('update','--restart=no',PRIMARY)
    retired=PRIMARY+'-11-retired'
    docker('rename',PRIMARY,retired)
    env.start_existing(V16,16,IMAGE,token())
    pgready(PRIMARY)
    validate16(PRIMARY)
    isolated_probe(PRIMARY)
    check(not docker('ps','-q','--filter','volume='+SOURCE))
    check(info(retired)['Id']==original['Id'])
    check(not any(info(n)['State']['Running'] for n in NETWORK_SERVICES))
    phase('admitting')
    # Once active16 exists, even a failed application check must never restart 11.
    marker = work/'admission'
    with marker.open('x') as out:
        out.write(token()+'\n')
        out.flush()
        os.fsync(out.fileno())
    os.link(str(marker),str(ACTIVE))
    directory = os.open(str(STATE),os.O_DIRECTORY)
    try:
        os.fsync(directory)
    finally:
        os.close(directory)
    phase('admitted')


def undo(original,nonce):
    check(not ACTIVE.exists() and not ACTIVE.is_symlink())
    phase('revert-to-11')
    retired=PRIMARY+'-11-retired'
    if PRIMARY in env.existing_names() and info(PRIMARY)['Id']!=original['Id']:
        candidate=info(PRIMARY)
        check(candidate['Config']['Labels'][LABEL]==token() and
              any(m.get('Name')==V16 for m in candidate['Mounts']))
        check(not any(info(n)['State']['Running'] for n in NETWORK_SERVICES))
        docker('stop','-t','40',PRIMARY)
        docker('rm',PRIMARY)
    if retired in env.existing_names():
        check(info(retired)['Id']==original['Id'])
        docker('rename',retired,PRIMARY)
    check(info(PRIMARY)['Id']==original['Id'])
    stop_stage('ablaki-offline-'+nonce,nonce)
    check(not docker('ps','-q','--filter','volume='+SOURCE) or info(PRIMARY)['State']['Running'])
    docker('update','--restart=unless-stopped',PRIMARY)
    if not info(PRIMARY)['State']['Running']:
        docker('start',PRIMARY)
    pgready(PRIMARY)
    check(iv.psql(PRIMARY,DB,"SELECT current_setting('server_version_num');")=='110016')
    phase('returned-to-11')


def resume():
    phase('resume')
    for n in (PHP,WORKER,SOCKET,NGINX):
        if not info(n)['State']['Running']:
            docker('start',n)
        if n==PHP:
            for _ in range(65):
                if sp.call(['docker','exec',PHP,'php','-r',"exit(@fsockopen('127.0.0.1',9000)?0:1);"],
                           stdout=sp.DEVNULL,stderr=sp.DEVNULL)==0:
                    break
                time.sleep(1)
            else:
                raise RuntimeError('FPM did not start')
            docker('exec',PHP,'service','cron','start')
    phase('resumed')


def expired(signum,frame):
    raise RuntimeError('Maintenance deadline reached')


def exclusive(path):
    h = path.open()
    fcntl.flock(h,fcntl.LOCK_EX | fcntl.LOCK_NB)
    return h


def discard_unadmitted(nonce):
    if ACTIVE.exists() or ACTIVE.is_symlink() or V16 not in docker('volume','ls','-q').splitlines():
        return
    check(docker('volume','inspect','-f','{{index .Labels "ru.ablaki.pg-stage"}}',V16)==nonce)
    check(docker('volume','inspect','-f','{{index .Labels "ru.ablaki.pg-production"}}',V16)==token())
    check(not docker('ps','-aq','--filter','volume='+V16))
    check(info(PRIMARY)['State']['Running'] and docker('ps','--filter','volume='+SOURCE,'--format','{{.Names}}')==PRIMARY)
    docker('volume','rm',V16)


def preparation():
    # The operation is never a deployment hook. Require an operator-provided window and a measured restore.
    check(len(sys.argv)==5 and sys.argv[2]==SHA and sys.argv[4].isdigit())
    window=int(sys.argv[4])
    check(600<=window<=1800 and hasattr(env,'start_existing'))
    check(re.fullmatch(r'online11-[0-9]{8}T[0-9]{6}Z-[a-f0-9]{8}',sys.argv[3]))
    rehearsal_path=BACKUPS/sys.argv[3]
    control=ROOT/'yii2/common/runtime/financial-maintenance'
    with lock(), exclusive(STATE.parent/'world-socket.lock'), exclusive(ROOT/'.php-runtime-upgrade/upgrade.lock'):
        check(not any((control/f).exists() for f in ('paused','world-release.pending','rating-precision.pending',
                                                     'world-activation.pending')))
        original=preflight()
        check(original['HostConfig']['RestartPolicy']['Name']=='unless-stopped')
        check(PRIMARY+'-11-retired' not in env.existing_names())
        verify_files(rehearsal_path)
        verified=json.loads((rehearsal_path/'rehearsal.json').read_text())
        check(verified['sha256']==report['sha256'] and verified['phase']=='verified' and verified['app_probe'])
        capture_seconds=(rehearsal_path/'sha256.json').stat().st_mtime-(rehearsal_path/'roles.sql').stat().st_mtime
        check(capture_seconds>0 and verified['times']['verified']+capture_seconds+135<window)
        check(time.time()-(rehearsal_path/'rehearsal.json').stat().st_mtime<86400)
        env.finish(SHA)
        smoke()
        report['preparation_seconds']=round(capture_seconds+verified['times']['verified'],1)
        if sys.argv[1]=='--check-window':
            phase('ready')
            return
        check(sys.argv[1]=='--switch')
        work=create_work('final11')
        nonce=secrets.token_hex(12)
        signal.signal(signal.SIGHUP,signal.SIG_IGN)
        signal.signal(signal.SIGALRM,expired)
        phase('begin-window')
        signal.alarm(window-90)
        try:
            drain(original)
            stopped_capture(original,work,nonce)
            restore(work,True,nonce)
            activate(original,work,nonce)
        except BaseException:
            signal.alarm(0)
            report['interrupted_at']=report['phase']
            if not ACTIVE.exists() and not ACTIVE.is_symlink():
                undo(original,nonce)
                resume()
                discard_unadmitted(nonce)
                smoke()
            else:
                resume()
                smoke()
            raise
        finally:
            signal.alarm(0)
        resume()
        report['outage_seconds']=round(report['times']['resumed']-report['times']['begin-window'],1)
        env.finish(SHA)
        smoke()
        verify_files(work)
        phase('production16-verified')
        (work/'result.json').write_text(json.dumps(report))


def request(port,path,expected,body=None):
    con=http.client.HTTPConnection('127.0.0.1',port,timeout=10)
    try:
        con.request('GET' if body is None else 'POST',path,body,
                    headers={'Content-Type':'application/json','Accept':'application/json'})
        response=con.getresponse()
        report.setdefault('http',{})[path]=response.status
        check(response.status==expected)
        return json.loads(response.read().decode('utf-8'))
    finally:
        con.close()

def web(prod):
    base = Path('/opt/ablaki-frontend' if prod else '/opt/ablaki-frontend-test') / 'releases'
    root = Path('/var/www/ablakin.ru' if prod else '/var/code/ablaki-front')
    current = (base / '.current').read_text().strip()
    if not re.fullmatch('[a-f0-9]{40}',current):
        return False
    url = 'https://ablakin.ru' if prod else 'http://127.0.0.1:3181'
    def fetch(uri):
        opts = ['--resolve','ablakin.ru:443:127.0.0.1'] if prod else []
        return sp.check_output(['curl', '-fsS', '--max-time', '10', '--noproxy', '*', *opts, url+uri],timeout=13,stderr=sp.PIPE).strip()
    if current.encode() != fetch('/deploy-version.txt') or (root / 'deploy-version.txt').read_text().strip() != current:
        return False
    js = re.search(rb'src="(/assets/[A-Za-z0-9._/-]+\.js)"',fetch('/')).group(1).decode()
    if '..' in js:
        return False
    return (base / current / js[1:]).read_bytes().strip() == fetch(js) == (root / js[1:]).read_bytes().strip()



def smoke():
    phase('check-live')
    major = iv.psql(PRIMARY,DB,"SELECT current_setting('server_version_num');")
    report['version']=major
    check(major==('160016' if ACTIVE.is_file() else '110016'))
    if ACTIVE.is_file():
        check(ACTIVE.read_text().strip()==token() and not docker('ps','-q','--filter','volume='+SOURCE))
        validate16(PRIMARY)
    check(iv.dotenv()['authenticated_in_production'])
    address=info(PRIMARY)['NetworkSettings']['Networks'][NET]['IPAddress']
    for name, apps in [(PHP,['api','backend','frontend','console']), (WORKER,['console']), (SOCKET,['console'])]:
        check(env.env_works(name))
        for app in apps:
            db=iv.yii(name,app)['database']
            check(db['db']==DB and db['role']=='ablaki_app' and db['cutover_receipt'] and db['addr'].split('/')[0]==address)
    report['routes']=6
    phase('world')
    port=int(iv.run(['docker-compose','port','nginx','80']).rsplit(':',1)[1])
    check('users' in request(port,'/v1/stat',200))
    request(port,'/login',401,'{}')
    square=request(port,'/v1/world/square',200)
    check(square['city_id'] and square['id'])
    program=WORLD[:WORLD.index('if ($db->createCommand')] + WORLD[WORLD.index("$db->createCommand('SET default_transaction_read_only"):]
    check(docker('exec','--user','www-data',PHP,'php','-d','display_errors=0','-r',program)=='checked')
    data=iv.psql(PRIMARY,DB,"""
        SELECT NOT EXISTS(SELECT 1 FROM world_node n LEFT JOIN world_node_closure c
          ON c.ancestor_id=n.id AND c.descendant_id=n.id AND c.distance=0 WHERE c.descendant_id IS NULL),
          NOT EXISTS(SELECT 1 FROM world_node n LEFT JOIN world_node_closure c ON c.ancestor_id=n.parent_id
          AND c.descendant_id=n.id AND c.distance=1 WHERE n.parent_id IS NOT NULL AND c.descendant_id IS NULL);
        """)
    report['tree']=data=='t|t'
    check(report['tree'])
    check('cron' in docker('exec',PHP,'sh','-c','cat /proc/[0-9]*/comm').split())
    phase('release')
    iv.run(['python3','-B','deploy/tests/deployed_release_api.py','production',SHA],timeout=135)
    phase('socket')
    docker('exec',SOCKET,'node','check-chronicle.mjs','https://api.ablakin.ru','https://ablakin.ru','https://ablakin.ru')
    phase('frontend')
    check(web(True))
    report['free_end']=space()
    phase('healthy')

def current16():
    phase('check-cluster')
    check(ACTIVE.is_file() and not ACTIVE.is_symlink() and ACTIVE.read_text().strip()==token())
    check(not BACKUPS.is_symlink() and (BACKUPS.stat().st_mode & 0o077)==0)
    primary=info(PRIMARY)
    retired=info(PRIMARY+'-11-retired')
    check(primary['State']['Running'] and primary['Config']['Labels'][LABEL]==token())
    check(primary['Image']==docker('image','inspect','--format','{{.Id}}',IMAGE))
    check(primary['HostConfig']['RestartPolicy']['Name']=='unless-stopped')
    check(not retired['State']['Running'] and retired['HostConfig']['RestartPolicy']['Name']=='no')
    check(retired['Config']['Labels'][LABEL]==token())
    check(not any(primary['NetworkSettings']['Ports'].values()))
    check(docker('ps','-a','--filter','volume='+V16,'--format','{{.Names}}')==PRIMARY)
    check(docker('ps','-a','--filter','volume='+SOURCE,'--format','{{.Names}}')==PRIMARY+'-11-retired')
    check(not docker('ps','-q','--filter','volume='+SOURCE))
    validate16(PRIMARY)
    status = iv.run(sqlcmd(PRIMARY),"""SELECT current_setting('transaction_read_only'),
        current_setting('default_transaction_read_only'),pg_is_in_recovery(),
        (SELECT count(*) FROM pg_prepared_xacts),
        (SELECT count(*) FROM pg_replication_slots),
        (SELECT count(*) FROM pg_index WHERE NOT indisvalid OR NOT indisready),
        (SELECT count(*) FROM pg_authid WHERE rolname IN ('postgres','ablaki_app')
          AND rolpassword LIKE 'SCRAM-SHA-256$%');""")
    check(status=='off|off|f|0|0|0|2')
    report['source_offline']=True
    report['pg16_writable']=True
    report['pg16_bytes']=int(iv.psql(PRIMARY,DB,'SELECT pg_database_size(current_database());'))
    report['committed_changes']=int(iv.psql(PRIMARY,DB,"""SELECT tup_inserted+tup_updated+tup_deleted
        FROM pg_stat_database WHERE datname=current_database();"""))
    return primary['Id']


def audit16():
    with lock():
        ident=current16()
        smoke()
        check(current16()==ident)
        phase('healthy16')


def backup16():
    # Keep both PG11 archives intact. The only snapshot source here is the admitted primary.
    with lock():
        ident=current16()
        check(space()>3*report['pg16_bytes']//2**20+1200)
        check(iv.run(['git','-c','safe.directory='+str(ROOT),'rev-parse','HEAD'])==SHA)
        check(iv.dotenv()['authenticated_in_production'])
        work=create_work('online16')
        capture(PRIMARY,work,False)
        check(current16()==ident)
        restore(work)
        check(current16()==ident)
        smoke()
        phase('backup16-verified')
        (work/'rehearsal.json').write_text(json.dumps(report))


if __name__ == '__main__':
    os.umask(0o077)
    rc = 1
    try:
        check(Path.cwd().resolve()==ROOT)
        import inventory as iv
        import environment as env
        {'--audit16':audit16,'--backup16':backup16,'--backup':backup,'--rehearse':rehearsal,'--health':smoke,
         '--check-window':preparation,'--switch':preparation}[sys.argv[1]]()
        rc = 0
    except Exception as exc:
        report['error'] = [type(exc).__name__,getattr(exc,'returncode',None),[f.lineno for f in traceback.extract_tb(exc.__traceback__)]]
    print(json.dumps(report))
    sys.exit(rc)
