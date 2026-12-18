"""One-time production maintenance. Execute from the live release root on the VDS."""
import json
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
SHA = '07ef8fb76c6443d7717ae1e1961309e86c3ff435'
LABEL = 'ru.ablaki.pg-production'
report = {'root':'production'}
sys.path.insert(0,str(ROOT / 'deploy/postgresql'))


def check(ok):
    if not ok:
        raise RuntimeError('Check failed')


def space():
    return shutil.disk_usage(str(STATE)).free // 2**20


def phase(name):
    report['phase'] = name


def info(name):
    return json.loads(iv.run(['docker','inspect',name]))[0]


def survey():
    phase('configuration')
    report['free'] = space()
    report['state'] = [oct(STATE.stat().st_mode & 0o777), os.access(str(STATE),os.W_OK)]
    report['sha'] = iv.run(['git','-c','safe.directory='+str(ROOT),'rev-parse','HEAD'])
    report['containers'] = [r for r in iv.containers() if NET in r['networks'] or r['service']=='postgres']
    cfg = info(PRIMARY)
    report['restart'] = cfg['HostConfig']['RestartPolicy']
    report['mounts'] = [[m['Type'],m['Destination'],m['RW']] for m in cfg['Mounts']]
    report['pg16'] = iv.probe(iv.run,['docker','image','inspect','--format','{{.Id}}',IMAGE])
    report['network'] = sorted([c['Name'] for c in info(NET)['Containers'].values()])
    for k,q in [
        ('cluster',"SELECT current_user,current_setting('server_version'),current_setting('wal_level'),current_setting('data_checksums'),current_setting('archive_mode'),pg_is_in_recovery(),pg_database_size(current_database())"),
        ('db',"SELECT datname,pg_get_userbyid(datdba),datcollate,datctype,pg_encoding_to_char(encoding),datacl FROM pg_database WHERE NOT datistemplate"),
        ('roles',"SELECT rolname,rolsuper,rolcreaterole,rolcreatedb,rolcanlogin,rolreplication,rolbypassrls,rolvaliduntil IS NULL,rolpassword like 'md5%' FROM pg_authid WHERE rolname !~ '^pg_'"),
        ('schemas',"SELECT nspname,pg_get_userbyid(nspowner),nspacl FROM pg_namespace WHERE nspname !~ '^pg_' and nspname <> 'information_schema'"),
        ('extras',"SELECT (SELECT count(*) FROM pg_db_role_setting),(SELECT count(*) FROM pg_replication_slots),(SELECT count(*) FROM pg_tablespace WHERE spcname !~ '^pg_'),(SELECT count(*) FROM pg_auth_members),(SELECT count(*) FROM pg_prepared_xacts),(SELECT count(*) FROM pg_largeobject_metadata)"),
        ('tables',"SELECT nspname,pg_get_userbyid(relowner),relkind,relpersistence,count(*) FROM pg_class join pg_namespace on relnamespace=pg_namespace.oid WHERE nspname !~ '^pg_' and nspname <> 'information_schema' group by 1,2,3,4"),
        ('ext',"SELECT extname,extversion,pg_get_userbyid(extowner),extnamespace::regnamespace FROM pg_extension"),
        ('hba',"SELECT type,auth_method,error is null FROM pg_hba_file_rules"),
        ('users',"SELECT datname,usename,state,count(*) FROM pg_stat_activity WHERE backend_type='client backend' group by 1,2,3"),
        ('more',"SELECT (SELECT count(*) FROM pg_default_acl),(SELECT count(*) FROM pg_event_trigger),(SELECT count(*) FROM pg_publication),(SELECT count(*) FROM pg_subscription),(SELECT count(*) FROM pg_class WHERE relrowsecurity),(SELECT count(*) FROM pg_class WHERE relacl IS NOT NULL AND relnamespace='public'::regnamespace)"),
        ('size',"SELECT pg_total_relation_size(oid),reltuples::bigint FROM pg_class WHERE relkind='r' ORDER BY 1 DESC LIMIT 5")
    ]:
        phase(k)
        value = iv.probe(iv.psql,PRIMARY,DB,q+';')
        report[k] = value.splitlines() if isinstance(value,str) else value
    phase('application')
    report['dotenv'] = iv.dotenv().get('authenticated_in_production')
    report['apps'] = {name:env.env_works(name) for name in (PHP,WORKER,SOCKET)}
    report['pg16test'] = [info(r['name'])['Image']==report['pg16'] for r in report['containers'] if r['service']=='postgres']
    phase('ok')


if __name__ == '__main__':
    os.umask(0o077)
    rc = 1
    try:
        check(Path.cwd().resolve()==ROOT)
        import inventory as iv
        import environment as env
        {'--survey':survey}[sys.argv[1]]()
        rc = 0
    except Exception as exc:
        report['error'] = [type(exc).__name__,getattr(exc,'returncode',None),[f.lineno for f in traceback.extract_tb(exc.__traceback__)]]
    print(json.dumps(report))
    sys.exit(rc)
