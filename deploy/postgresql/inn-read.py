"""Read-only checks on the release host. Never forward raw logs, rows or exception text."""
import json
import os
import re
import subprocess
import sys

def worker(target):
    container = 'ablaki-world-worker-' + target
    running = subprocess.check_output(['docker','inspect','-f','{{.State.Running}}',container],timeout=6).strip()
    stream = subprocess.check_output(['docker','logs','--since','5m','--tail','300',container],
                                     stderr=subprocess.STDOUT, timeout=8)
    cycles = failed = 0
    for line in stream.splitlines():
        try:
            row = json.loads(line.decode('utf8'))
        except (ValueError, UnicodeError):
            continue
        if isinstance(row,dict) and all(type(row.get(k)) is int for k in ('dispatched','completed','failed')):
            cycles += 1
            failed += row['failed']
    return dict(worker_running=int(running==b'true'), worker_cycles_5m=cycles, worker_failures_5m=failed)

def audit(target):
    if target not in ('test','production'):
        raise ValueError()
    live = target == 'production'
    base = '/var/www/api.ablakin.ru' if live else '/var/code/ablaki'
    if os.getcwd() != base:
        raise ValueError()
    sys.path.insert(0, 'deploy/postgresql')
    from inventory import run, psql, PRIMARY, TEST
    branch = 'master' if live else 'test'
    if run(['git','-c','safe.directory='+base,'symbolic-ref','--short','HEAD']) != branch:
        raise ValueError()
    if live:
        value = psql(PRIMARY,'ablaki_production',SQL)
    else:
        from test_cluster import context, env, verify_cluster
        value = psql(TEST,env(verify_cluster(context()))['POSTGRES_DB'],SQL)
    data = json.loads(value)
    if data.get('pg16') != 1 or data.get('readonly') != 1:
        raise ValueError()
    try:
        data.update(worker(target))
    except Exception:
        data['worker_unknown'] = 1
    if any(not re.fullmatch('[a-z][a-z0-9_]{0,85}', k) or (v is not None and (type(v) is not int or v<0)) for k,v in data.items()):
        raise ValueError()
    print('INN_SUMMARY ' + json.dumps(data, sort_keys=True, separators=(',',':')))

try:
    audit(sys.argv[1])
except Exception:
    raise SystemExit('Read-only snapshot unavailable')
