"""Take a private post-upgrade backup and verify a full isolated restore on the TEST host."""
import os
import json
import shutil
import secrets
import sys
import traceback
from switch_test import SHA
import rehearse16 as u
from test_cluster import (context, TEST, CONTROL, SOURCE, LABEL, env, run, routes,
                          verify_cluster, psql, volume, need)

def backup():
    os.umask(0o077)
    need(sys.argv[1:]==[SHA] and run(['git','rev-parse','HEAD'])==SHA,'Unexpected checkout')
    token=context()
    need(token and (CONTROL/'admit16').read_text().strip()==token,'Missing decision')
    need(not CONTROL.is_symlink() and (CONTROL.stat().st_mode & 0o077)==0,'Unexpected permissions')
    source=verify_cluster(token)
    routes(source)
    need(not u.docker('ps','-q','--filter','volume='+SOURCE),'Source active')
    u.docker('volume','inspect',SOURCE)
    origin=CONTROL/('backup-'+token)
    u.verify_files(origin)
    e=env(source)
    data=psql(TEST,e['POSTGRES_DB'],"""SELECT current_setting('server_version_num'),current_setting('data_checksums'),
        pg_database_size(current_database())/1048576, current_setting('archive_mode');""").split('|')
    need(data[:2]==['160016','on'],'Wrong PostgreSQL')
    u.mark('pg16-db{}MiB-free{}MiB'.format(int(data[2]),shutil.disk_usage(CONTROL).free//u.MIB))
    identity=secrets.token_hex(16)
    tmp=CONTROL/('backup16-'+identity)
    tmp.mkdir(mode=0o700)
    vol=volume(identity)
    try:
        u.capture(source,tmp)
        u.verify_files(tmp)
        summary=u.restore(tmp,e,identity,probe=u.application_probe)
        u.verify_files(tmp)
        (tmp/'restored').write_text(summary+'\n')
    finally:
        if vol in u.docker('volume','ls','-q').splitlines():
            meta=json.loads(u.docker('volume','inspect',vol))[0]
            need(meta['Labels'].get(LABEL)==identity and identity!=token,'Unexpected volume')
            u.docker('volume','rm',vol)
    db=verify_cluster(context())
    need(source['Id']==db['Id'],'Unexpected container change')
    routes(db)
    run(['python3','-B','deploy/tests/deployed_release_api.py','test',SHA],timeout=130)
    u.mark('backup-verified '+summary+' final-free{}MiB'.format(shutil.disk_usage(CONTROL).free//u.MIB))

if __name__=='__main__':
    try:
        backup()
    except Exception as exc:
        frames=traceback.extract_tb(exc.__traceback__)
        u.mark('failed '+type(exc).__name__+' '+'-'.join(str(f.lineno) for f in frames))
        raise SystemExit(1)
