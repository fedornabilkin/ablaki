"""One-off operator command. Only status markers leave the test server."""
import json
import os
import re
import shutil
import subprocess
import sys
import traceback
from pathlib import Path
import switch_test as s
import rehearse16 as u
from test_cluster import ROOT, CONTROL, NETWORK, TEST, WRITERS, context, inspect, env, run, routes, need, verify_cluster, psql

def check():
    u.mark('preflight')
    need(context() is None and run(['git','rev-parse','HEAD']) == s.SHA, 'Wrong checkout')
    need(CONTROL.is_dir() and not CONTROL.is_symlink() and (CONTROL.stat().st_mode & 0o077)==0,'Unsafe control')
    db=verify_cluster(None)
    routes(db)
    e=u.preflight(db)
    need(psql(TEST,e['POSTGRES_DB'],'SHOW server_version_num;')=='110016','Wrong source version')
    peers=json.loads(u.docker('network','inspect', NETWORK))[0]['Containers']
    addrs=','.join(x['IPv4Address'].split('/')[0] for x in peers.values())
    need(re.fullmatch('[0-9.,]+',addrs),'Invalid network configuration')
    external=psql(TEST,e['POSTGRES_DB'],"""SELECT count(*) FROM pg_stat_activity
         WHERE backend_type='client backend' AND pid<>pg_backend_pid()
         AND (client_addr IS NULL OR NOT (host(client_addr)=any(string_to_array('%s',','))));""" % addrs)
    need(external=='0','Outside client')
    need(all(env(inspect(name)).get('PG_DB_HOST')=='postgres' for name in WRITERS),'Wrong host')
    need(not (CONTROL/'admit16').exists(),'Decision already exists')
    old=u.docker('volume','inspect','--format','{{.Name}}',s.SOURCE)
    need(old==s.SOURCE,'Unexpected source volume')
    u.mark('checked11 free{}MiB'.format(shutil.disk_usage(CONTROL).free // u.MIB))

def main():
    os.umask(0o077)
    need(sys.argv[1:]==['--approved-test-window',s.SHA],'Explicit approval required')
    check()
    job = Path(__file__).with_name('switch_test.py')
    rc=subprocess.call(['python3','-B',str(job),'--approved-test-window',s.SHA],stdin=subprocess.DEVNULL)
    if rc and (CONTROL/'admit16').is_file():
        u.mark('retry-start16')
        rc=subprocess.call(['python3','-B',str(job),'--finish-16',s.SHA],stdin=subprocess.DEVNULL)
    if rc:
        u.mark('failed-switch')
        return rc
    token=context()
    need(token and (CONTROL/'admit16').read_text().strip()==token,'Admission mismatch')
    db=verify_cluster(token)
    routes(db)
    u.verify_files(CONTROL/('backup-'+token))
    need(not u.docker('ps','-q','--filter','volume='+s.SOURCE),'Source active')
    u.docker('volume','inspect',s.SOURCE)
    need(psql(TEST,env(db)['POSTGRES_DB'],"SELECT current_setting('server_version_num'),current_setting('data_checksums');")
         =='160016|on','Unexpected target version')
    u.mark('verified16')
    return 0

if __name__=='__main__':
    try:
        sys.exit(main())
    except Exception as exc:
        frames=traceback.extract_tb(exc.__traceback__)
        u.mark('failed '+type(exc).__name__+' '+'-'.join(str(f.lineno) for f in frames))
        raise SystemExit(1)
