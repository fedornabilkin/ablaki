"""One-time TEST ONLY. Requires an agreed maintenance window. Never called by CI or a normal deploy."""
import fcntl
import json
import os
import secrets
import signal
import sys
import time
import traceback

import rehearse16 as restore
from rehearse16 import docker, mark
from test_cluster import (ACTIVE, CONTROL, LABEL, NETWORK, OVERRIDE, PHP, SOCKET, SOURCE, TEST,
                          WORKER, context, env, inspect, need, override, psql, routes, run, verify_cluster)

SHA = '937241c1e2909141f05c7ee3fcd6c0da0d4a1ed6'
NGINX = 'ablaki_nginx_1'
SERVICES = (NGINX, SOCKET, WORKER, PHP)


def wait_pg(name, e):
    for _ in range(45):
        try:
            docker('exec', name, 'pg_isready','-t','1','-h','127.0.0.1',
                   '-U',e['POSTGRES_USER'],'-d',e['POSTGRES_DB'])
            return
        except RuntimeError:
            time.sleep(1)
    raise RuntimeError('Database not ready')


def stopped_snapshot(source, work, token):
    """Reuse the stopped source's exact image and volume with no ports and no app network."""
    name = 'pg11-offline-'+token
    e = env(source)
    need(not inspect(TEST)['State']['Running'], 'Source is still running')
    need(not docker('ps','-q','--filter','volume='+SOURCE), 'Source has other clients')
    try:
        docker('run','--rm','-d','--name',name,'--label',LABEL+'='+token,'--network','none',
               '--volumes-from',TEST,'--user','postgres','-e','PGDATA=/data/postgres',
               '-e','POSTGRES_USER='+e['POSTGRES_USER'],'-e','POSTGRES_DB='+e['POSTGRES_DB'],
               '--entrypoint','postgres',source['Image'],'-c','default_transaction_read_only=on')
        wait_pg(name,e)
        restore.TEST=name
        restore.capture(source,work,True)
        restore.verify_files(work)
    finally:
        restore.TEST=TEST
        if name in docker('ps','-a','--format','{{.Names}}').splitlines():
            need(inspect(name)['Config']['Labels'].get(LABEL)==token, 'Unexpected source container')
            docker('stop','--time','45',name)
        need(not docker('ps','-q','--filter','volume='+SOURCE), 'Source still mounted')


def close_target(name, e):
    restore.application_probe(name,e)
    # Only loopback and local Unix sockets until the final check. No published-port writers.
    docker('exec','--user','postgres',name,'sh','-ec',
           """cd "$PGDATA"
test ! -e pg_hba.before_test_switch
cp -p pg_hba.conf pg_hba.before_test_switch
printf '%s\\n' 'local all all trust' 'host all all 127.0.0.1/32 scram-sha-256' > pg_hba.conf""")


def open_target(e):
    docker('exec','--user','postgres',TEST,'sh','-ec',
           'cd "$PGDATA"; if test -f pg_hba.before_test_switch; then mv pg_hba.before_test_switch pg_hba.conf; fi')
    need(psql(TEST,e['POSTGRES_DB'],'SELECT pg_reload_conf();')=='t','Could not open target')


def service():
    run(['docker-compose','up','-d','--no-deps','postgres'],timeout=90)


def resume():
    for name in (PHP,WORKER,SOCKET,NGINX):
        if not inspect(name)['State']['Running']:
            docker('start',name)


def rollback(token, e):
    mark('rollback-before-write')
    if ACTIVE.exists():
        need(ACTIVE.read_text().strip()==token,'Changed active marker')
        ACTIVE.unlink()
    if OVERRIDE.exists():
        need(OVERRIDE.read_text()==override(token),'Unrelated override')
        OVERRIDE.unlink()
    need(context() is None,'Bad source context')
    docker('volume','inspect',SOURCE)
    need(not docker('ps','-q','--filter','volume='+SOURCE) or
         docker('ps','--format','{{.Names}}','--filter','volume='+SOURCE)==TEST,'Unexpected source owner')
    # Leave an unchanged 11 alone, especially when draining the writers failed.
    if TEST in docker('ps','-a','--format','{{.Names}}').splitlines() and any(
            m.get('Name') == SOURCE and m['Destination'] == '/data/postgres' for m in inspect(TEST)['Mounts']):
        if not inspect(TEST)['State']['Running']:
            docker('start',TEST)
    else:
        service()
    wait_pg(TEST,e)
    verify_cluster(None)
    resume()
    routes(verify_cluster(None))
    mark('resumed-PG11')


def abort_before_commit(signum, frame):
    raise RuntimeError('Test maintenance deadline reached')


def switch():
    need(context() is None, 'Override already exists')
    need(run(['git','rev-parse','HEAD']) == SHA, 'Review newer test code before changing the database')
    need(not (CONTROL.parent / 'world-activation.pending').exists(), 'World installer pending')
    need(CONTROL.is_dir() and not CONTROL.is_symlink() and (CONTROL.stat().st_mode & 0o077)==0,
         'Missing private test control directory')
    source = verify_cluster(None)
    routes(source)
    e = restore.preflight(source)
    need(source['Image']==inspect('postgres:11')['Id'], 'Previous image mismatch')
    need(docker('ps','-a','--filter','volume='+SOURCE,'--format','{{.Names}}')==TEST, 'Shared source volume')
    peers = json.loads(docker('network','inspect', NETWORK))[0]['Containers']
    need({c['Name'] for c in peers.values()} == set(SERVICES+(TEST,)), 'Unexpected network peers')
    for name in SERVICES:
        db = inspect(name)
        need(db['State']['Running'] and not db['HostConfig']['AutoRemove'], 'Cannot resume service')
    need(not (CONTROL/'admit16').exists(), 'Previous switchover exists')
    token = secrets.token_hex(16)
    work = CONTROL/('backup-'+token)
    work.mkdir(mode=0o700)
    restore.compose_check(work, token)
    original = inspect(TEST)
    need(source['Id']==original['Id'], 'Source changed since preflight')
    signal.signal(signal.SIGALRM, abort_before_commit)
    mark('begin-maintenance')
    signal.alarm(265)
    try:
        # Drain incoming traffic and the current worker batch first. Stop the in-container cron last.
        docker('stop','--time','60',NGINX,WORKER)
        need(all(inspect(n)['State']['ExitCode']!=137 for n in (NGINX,WORKER)), 'Drain timed out')
        mark('web-drained')
        # Node as PID 1 inherits PHP-FPM's SIGQUIT. The gateway exits on bridge exit.
        # Disconnect the in-container CLI only after requests and active DB writes have drained.
        ws=inspect(SOCKET)
        need(ws['Config']['Labels'].get('ablaki.world.socket')=='test','Unknown gateway')
        ip=ws['NetworkSettings']['Networks'][NETWORK]['IPAddress']
        for _ in range(20):
            if psql(TEST,e['POSTGRES_DB'],"SELECT count(*) FROM pg_stat_activity WHERE client_addr=inet '%s' AND xact_start IS NOT NULL;" % ip)=='0':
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
        need(not inspect(SOCKET)['State']['Running'] and inspect(SOCKET)['State']['ExitCode']!=137, 'Gateway failed to drain')
        mark('gateway-drained')
        need('php' not in docker('exec',PHP,'sh','-c','cat /proc/[0-9]*/comm').splitlines(), 'CLI still running')
        docker('stop','--time','45',PHP)
        clients=psql(TEST,e['POSTGRES_DB'],"""SELECT count(*) FROM pg_stat_activity
            WHERE backend_type='client backend' AND pid<>pg_backend_pid();""")
        need(clients=='0' and inspect(TEST)['Id']==original['Id'], 'Additional writers')
        docker('stop','--time','60',TEST)
        need(inspect(TEST)['State']['ExitCode']==0,'Unexpected PostgreSQL shutdown')
        stopped_snapshot(source, work, token)
        result=restore.restore(work,e,token,True,probe=close_target)
        mark('closed-target '+result)
        with OVERRIDE.open('x') as out:
            out.write(override(token))
        with ACTIVE.open('x') as out:
            out.write(token+'\n')
        need(context()==token,'Switch files missing')
        service()
        wait_pg(TEST,e)
        verify_cluster(token)
        need(not docker('ps','-q','--filter','volume='+SOURCE),'Source still running')
        restore.application_probe(TEST,e)
        need(psql(TEST,e['POSTGRES_DB'],"""SELECT count(*) FROM pg_hba_file_rules
             WHERE error IS NOT NULL OR (type <> 'local' AND address IS DISTINCT FROM '127.0.0.1');""")=='0',
             'Unexpected remote access')
        signal.alarm(0)
        with (CONTROL/'admit16').open('x') as out:
            out.write(token+'\n')
            out.flush()
            os.fsync(out.fileno())
    except BaseException:
        signal.alarm(0)
        rollback(token,e)
        raise
    # From here nothing may automatically send writes back to the old cluster.
    finish(token,e,result)


def finish(token,e,result='retry'):
    need(context()==token and (CONTROL/'admit16').read_text().strip()==token,'Missing cutover decision')
    verify_cluster(token)
    mark('open-pg16')
    open_target(e)
    resume()
    routes(verify_cluster(token))
    mark('online-PG16')
    run(['python3','-B','deploy/tests/deployed_release_api.py','test',SHA],timeout=150)
    docker('exec',SOCKET,'node','check-chronicle.mjs','http://nginx','http://94.250.251.94:3181','http://nginx')
    mark('PG16-checked '+result)


if __name__ == '__main__':
    os.umask(0o077)
    try:
        need(sys.argv[1:] in (['--approved-test-window',SHA], ['--finish-16',SHA]),
             'Explicit window and reviewed release required')
        with (CONTROL.parent/'world-setup.lock').open('a') as lock:
            fcntl.flock(lock, fcntl.LOCK_EX|fcntl.LOCK_NB)
            if sys.argv[1]=='--finish-16':
                token=context()
                need(token and run(['git','rev-parse','HEAD'])==SHA, 'Unexpected test checkout')
                finish(token,env(verify_cluster(token)))
            else:
                switch()
    except Exception as exc:
        frames = traceback.extract_tb(exc.__traceback__)
        mark('failed ' + type(exc).__name__ + ' ' + '-'.join(str(f.lineno) for f in frames))
        raise SystemExit(1)
