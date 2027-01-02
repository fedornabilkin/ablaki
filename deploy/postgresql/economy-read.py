"""Package fixed read-only checks. No workflow inputs or runner credentials in the payload."""
import json
import os
import re
import shutil
import subprocess
import sys
from pathlib import Path


def run(args, stdin=''):
    return subprocess.run(args, input=stdin.encode(), stdout=subprocess.PIPE,
                          stderr=subprocess.DEVNULL, check=True, timeout=20).stdout.decode().strip()


def read(sql):
    base = '/var/www/api.ablakin.ru'
    expected = '249e80e4a20011b9bdd30e0aee03747d5696376f'
    git = ['git', '-c', 'safe.directory=' + base]
    print('CHECK revision',flush=True)
    if (sys.argv != ['-', 'production'] or os.getcwd() != base or
            run(git + ['symbolic-ref', '--short', 'HEAD']) != 'master' or
            run(git + ['rev-parse', 'HEAD']) != expected):
        raise ValueError()
    db = 'ablaki-pg-production'
    sql_client = 'exec psql -X -w -qAt -v ON_ERROR_STOP=1 -U "${POSTGRES_USER:-postgres}" -d ablaki_production'
    print('CHECK read_only',flush=True)
    result = run(['docker', 'exec', '-i', '--user', 'postgres', '-e',
                  'PGOPTIONS=-c default_transaction_read_only=on -c lock_timeout=1000 -c statement_timeout=8000',
                  db, 'sh', '-ec', sql_client], sql)
    print('CHECK parse',flush=True)
    counters = json.loads(result)
    if counters['read_only'] != 1 or counters['pg_major'] != 16 or counters['primary_server'] != 1:
        raise ValueError()
    print('CHECK disk',flush=True)
    counters['app_free_bytes'] = shutil.disk_usage(base).free
    free = run(['docker', 'exec', '--user', 'postgres', db, 'sh', '-ec', 'df -Pk "$PGDATA" | tail -1'])
    counters['pg_free_bytes'] = int(free.split()[3]) * 1024
    ctl = 'yii2/common/runtime/financial-maintenance/'
    counters['not_paused'] = int(not any(os.path.lexists(ctl+n) for n in ('paused', 'world-release.pending')))
    print('CHECK services',flush=True)
    for kind in ('worker', 'socket'):
        name = 'ablaki-world-' + kind + '-production'
        counters[kind + '_running'] = int(run(['docker', 'inspect', '-f', '{{.State.Running}}', name]) == 'true')
    counters['cron_running'] = int(subprocess.run(
        ['docker-compose','exec','-T','php','service','cron','status'],stdin=subprocess.DEVNULL,
        stdout=subprocess.DEVNULL,stderr=subprocess.DEVNULL,timeout=12).returncode == 0)
    # Roll up the loop's own fixed JSON output locally. Never export log lines.
    stream=subprocess.run(['docker','logs','--since','2027-01-02T12:32:32Z','--tail','4000',
        'ablaki-world-worker-production'],stdout=subprocess.PIPE,stderr=subprocess.STDOUT,
        check=True,timeout=12).stdout
    loops=failed=done=0
    for line in stream.splitlines():
        try:
            event=json.loads(line)
        except (UnicodeError,ValueError):
            continue
        if isinstance(event,dict) and all(type(event.get(k)) is int for k in ('completed','failed','dispatched')):
            loops+=1
            done+=event['completed']
            failed+=event['failed']
    counters.update(loops=loops,loop_completed=done,loop_failed=failed)
    print('CHECK validate',flush=True)
    if (run(git + ['rev-parse', 'HEAD']) != expected or not isinstance(counters, dict) or
            not all(re.fullmatch('[a-z0-9_]{1,32}', k) and type(n) is int and 0 <= n < 10**18
                    for k, n in counters.items())):
        raise ValueError()
    print('ECONOMY_AGGREGATES', expected, json.dumps(counters, separators=(',', ':'), sort_keys=True))


if __name__ == '__main__':
    if len(sys.argv) == 1 and sys.argv[0] != '-':
        print(Path(__file__).read_text().split("if __name__ ==", 1)[0])
        print("read(" + repr(Path(__file__).with_name('economy-counts.sql').read_text()) + ")")
    else:
        raise SystemExit(1)
