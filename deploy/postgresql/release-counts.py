"""Only run on the release host. Geometry and rows never enter the runner."""
import datetime
import json
import os
import re
import shutil
import subprocess
import sys


def run(cmd, stdin=''):
    return subprocess.run(cmd, input=stdin.encode(), stdout=subprocess.PIPE,
                          stderr=subprocess.DEVNULL, timeout=30, check=True).stdout.decode().strip()


def summary(target):
    if target not in ('production','test'):
        raise ValueError()
    live = target == 'production'
    base = '/var/www/api.ablakin.ru' if live else '/var/code/ablaki'
    git = ['git','-c','safe.directory='+base]
    print('RELEASE_STAGE base',flush=True)
    if os.getcwd() != base or run(git+['symbolic-ref','--short','HEAD']) != ('master' if live else 'test'):
        raise ValueError()
    print('RELEASE_STAGE revision',flush=True)
    sha = run(git+['rev-parse','HEAD'])
    if sha != ('f96bb72d6c600f32ca772ed0eb6e4dcf3579de4c' if live else '27cf59a2230bdf9b16a6eca831bf8648b49f1695'):
        raise ValueError()
    pg = 'ablaki-pg-production' if live else 'ablaki_postgres_1'
    shell = 'db=ablaki_production; ' if live else 'db="${POSTGRES_DB:?}"; test "$db" != ablaki_production; test "$db" != postgres; '
    shell += 'exec psql -X -w -qAt -v ON_ERROR_STOP=1 -U "${POSTGRES_USER:-postgres}" -d "$db"'
    print('RELEASE_STAGE schema',flush=True)
    output = run(['docker','exec','-i','--user','postgres','-e',
                  'PGOPTIONS=-c default_transaction_read_only=on -c lock_timeout=1000 -c statement_timeout=8000',
                  pg,'sh','-ec',shell], SQL)
    print('RELEASE_STAGE shape',flush=True)
    services = run(['docker-compose','ps','-q','php']).splitlines()
    candidates = [x for x in services if re.fullmatch('[0-9a-f]{12,64}',x) and run(
        ['docker','inspect','-f','{{index .Config.Labels "com.docker.compose.oneoff"}}',x]).lower()!='true']
    if len(candidates)!=1:
        raise ValueError()
    print('RELEASE_STAGE service',flush=True)
    checked = run(['docker','exec','-i',candidates[0],'php','-n','-d','display_errors=0',
                   '-d','log_errors=0','-r',VALIDATOR.encode('utf8')],output+'\n')
    print('RELEASE_STAGE parsed',flush=True)
    counts = json.loads(checked)
    print('RELEASE_STAGE space',flush=True)
    counts['checkout_free_bytes'] = shutil.disk_usage(base).free
    # Metadata only. A creation timestamp does not validate a backup or its contents.
    try:
        free = run(['docker','exec','--user','postgres',pg,'sh','-ec','df -Pk "$PGDATA" | tail -1'])
        counts['pg_free_bytes'] = int(free.split()[3])*1024
    except Exception:
        counts['pg_free_unknown']=1
    if live:
        volumes = run(['docker','volume','ls','--filter','name=ablaki-yard-z-pg16-', '--format','{{.Name}}']).splitlines()
        names = [s for s in volumes if re.fullmatch('ablaki-yard-z-pg16-[a-f0-9]{40}',s)]
        counts['known_yard_volumes']=len(names)
        if 0<len(names)<=8:
            try:
                stamp=max(run(['docker','volume','inspect','--format','{{.CreatedAt}}',x])[:19] for x in names)
                counts['latest_yard_volume_created_utc']=int(datetime.datetime.strptime(stamp,'%Y-%m-%dT%H:%M:%S').replace(tzinfo=datetime.timezone.utc).timestamp())
            except Exception:
                counts['yard_age_unknown']=1
    print('RELEASE_STAGE allowlist',flush=True)
    if any(not re.fullmatch('[a-z][a-z0-9_]{0,85}', k) or type(v) is not int or v<0 for k,v in counts.items()):
        raise ValueError()
    if counts['pg16']!=1 or counts['read_only']!=1 or counts['active_world_rows']!=1:
        raise ValueError()
    print('RELEASE_COUNTS '+sha+' '+json.dumps(counts,sort_keys=True,separators=(',',':')))

try:
    summary(sys.argv[1])
except subprocess.CalledProcessError as error:
    print('RELEASE_STAGE unavailable',error.returncode,flush=True)
    raise SystemExit(1)
except Exception:
    raise SystemExit('Read-only counters unavailable')
