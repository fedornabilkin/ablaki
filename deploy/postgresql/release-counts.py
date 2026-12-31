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
    candidate='f1de7bdf5746662333763286960b2245a254ea68'
    hotfix='96a1d4f44f02d4670df4aa2877bc7685fbf800a1'
    if not live or sha not in ('f96bb72d6c600f32ca772ed0eb6e4dcf3579de4c',candidate,hotfix):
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
    if sha==hotfix:
        fk = """SELECT count(*) FROM pg_constraint WHERE contype='f' AND convalidated
                AND conrelid='game_job'::regclass AND confrelid='"user"'::regclass
                AND pg_get_constraintdef(oid) LIKE 'FOREIGN KEY (owner_user_id) REFERENCES "user"(id)%';"""
        counts['job_owner_fk']=int(run(['docker','exec','-i','--user','postgres','-e',
            'PGOPTIONS=-c default_transaction_read_only=on -c lock_timeout=1000 -c statement_timeout=8000',
            pg,'sh','-ec',shell], fk))
        for unit in ['Locks','CommandTransaction']:
            src='yii2/common/modules/world/support/'+unit+'.php'
            digest=run(['docker','exec',candidates[0],'sha256sum','/web/'+src]).split()[0]
            import hashlib
            raw=subprocess.check_output(git+['show',sha+':'+src],stderr=subprocess.DEVNULL,timeout=8)
            if hashlib.sha256(raw).hexdigest()!=digest: raise ValueError()
        counts['locks_match']=1
    run(['docker','exec',candidates[0],'service','cron','status'])
    counts['cron_up']=1
    for kind in ('worker','socket'):
        name='ablaki-world-'+kind+'-production'
        counts[kind+'_up']=int(run(['docker','inspect','-f','{{.State.Running}}',name])=='true')
    counts['socket_current']=int(run(['docker','inspect','-f','{{index .Config.Labels "ablaki.source"}}',name])==sha)
    ctl='yii2/common/runtime/financial-maintenance/'
    counts['not_paused']=int(not any(os.path.lexists(ctl+n) for n in ('paused','world-release.pending')))
    with open(ctl+'schema-'+candidate) as f:
        matched=re.fullmatch('owner-20261231-'+candidate+':([0-9]{10})',f.read().strip())
    if not matched:raise ValueError()
    counts['approval_age_s']=int(datetime.datetime.now().timestamp())-int(matched[1])
    counts['schema_ok']=int(all(counts[k]==v for k,v in [('walk_applied',1),('walk_shape',1),('channel_applied',1),('channel_tables',4),('older_pending',0),('channel_enabled',0)]))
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
    print('RELEASE_COUNTS '+sha+' '+json.dumps(counts,sort_keys=True,separators=(',',':')),flush=True)
    if not all(counts[k] for k in ('not_paused','worker_up','socket_up','schema_ok')):raise ValueError()
    if sha in (candidate,hotfix) and not counts['socket_current']:raise ValueError()


try:
    summary(sys.argv[1])
except subprocess.CalledProcessError as error:
    print('RELEASE_STAGE unavailable',error.returncode,flush=True)
    raise SystemExit(1)
except Exception:
    raise SystemExit('Read-only counters unavailable')
