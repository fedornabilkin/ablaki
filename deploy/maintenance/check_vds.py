"""Read-only checks after VDS housekeeping."""
import hashlib
import json
import os
from pathlib import Path
import re
import subprocess as sp
import time
import traceback


def command(*args, **kwargs):
    return sp.check_output(args, stderr=sp.PIPE, timeout=110, **kwargs).strip()


def disk():
    stat = os.statvfs('/')
    return dict(total=stat.f_blocks * stat.f_frsize, used=(stat.f_blocks - stat.f_bfree) * stat.f_frsize,
                avail=stat.f_bavail * stat.f_frsize, reserved=(stat.f_bfree - stat.f_bavail) * stat.f_frsize)


def service(target, repo, commit):
    command('python3', '-B', 'deploy/tests/deployed_release_api.py', target, commit, cwd=repo)
    return True


def web(prod):
    base = Path('/opt/ablaki-frontend' if prod else '/opt/ablaki-frontend-test') / 'releases'
    root = Path('/var/www/ablakin.ru' if prod else '/var/code/ablaki-front')
    current = (base / '.current').read_text().strip()
    if not re.fullmatch('[a-f0-9]{40}',current):
        return False
    url = 'https://ablakin.ru' if prod else 'http://127.0.0.1:3181'
    def fetch(uri):
        opts = ['--resolve','ablakin.ru:443:127.0.0.1'] if prod else []
        return command('curl', '-fsS', '--max-time', '10', '--noproxy', '*', *opts, url+uri)
    if current.encode() != fetch('/deploy-version.txt') or (root / 'deploy-version.txt').read_text().strip() != current:
        return False
    js = re.search(rb'src="(/assets/[A-Za-z0-9._/-]+\.js)"',fetch('/')).group(1).decode()
    if '..' in js:
        return False
    return (base / current / js[1:]).read_bytes().strip() == fetch(js) == (root / js[1:]).read_bytes().strip()


def pg():
    result = command('docker','exec','-i','--user','postgres','-e',
                     'PGOPTIONS=-c default_transaction_read_only=on -c statement_timeout=12000 -c lock_timeout=1500',
                     'ablaki-pg-production','sh','-ec',
                     'exec psql -X -w -qAt -v ON_ERROR_STOP=1 -U "${POSTGRES_USER:-postgres}" -d ablaki_production',
                     input=b"""BEGIN READ ONLY;
                     SELECT current_setting('server_version_num'),pg_database_size(current_database()),
                     (SELECT sum(pg_database_size(datname)) FROM pg_database),
                     (SELECT count(*) FROM pg_replication_slots),pg_size_bytes(current_setting('max_wal_size'));
                     COMMIT;""")
    return [int(x) for x in result.split(b'|')]


def cron():
    command('systemctl', 'is-active', '--quiet', 'cron')
    path = Path('/opt/ablaki-backend/maintenance/rotate.py')
    line = b'37 4 * * * /usr/bin/ionice -c3 /usr/bin/python3 -IB /opt/ablaki-backend/maintenance/rotate.py --apply >/dev/null'
    return [command('crontab', '-l').splitlines().count(line),
            hashlib.sha256(path.read_bytes()).hexdigest() == '28b5c24e09d3c5e313e6f2edda7bb7ba06800837cf697611402067637121c082',
            json.loads(command('/usr/bin/python3','-IB',str(path)).decode())]


def archives():
    return sum(f.stat().st_blocks * 512 for f in Path('/var/log/journal').glob('*/*@*.journal')
               if time.time()-f.stat().st_mtime>14*86400)


def retained():
    command('docker','volume','inspect','--format','{{.Name}}','ablaki_postgresdata')
    command('docker','volume','inspect','--format','{{.Name}}','ablaki-pg-production-data')
    for base in ['/var/code/ablaki','/var/www/api.ablakin.ru']:
        versions=sorted(Path(base).glob('.php-runtime-upgrade/20*'))
        if len(versions)!=1 or not (versions[0]/'vendor/autoload.php').is_file():
            return False
        image=(versions[0]/'image-id').read_text().strip()
        if not re.fullmatch('sha256:[a-f0-9]{64}',image):
            return False
        if command('docker','image','inspect','--format','{{.Id}}',image).decode()!=image:
            return False
    return True


def accounting():
    v = json.loads(command('curl','-fsS','--max-time','90','--unix-socket','/var/run/docker.sock','http://localhost/system/df').decode())
    protected = {f.read_text().strip() for base in ['/var/code/ablaki','/var/www/api.ablakin.ru']
                 for f in Path(base).glob('.php-runtime-upgrade/*/image-id')}
    loose = [i for i in v['Images'] if not i.get('Containers') and i['Id'] not in protected
             and not i.get('RepoTags') and not i.get('RepoDigests')]
    volumes = {d['Name']:d['UsageData'] for d in v['Volumes'] if d['Name'] in ['ablaki_postgresdata','ablaki-pg-production-data']
               or d['Name'].startswith('ablaki_test16_')}
    bc = v.get('BuildCache') or []
    return {'free_images':len(loose),'free_unique':sum(i['Size']-i['SharedSize'] for i in loose),
            'postgres_volumes':sorted([m['RefCount'],m['Size']] for m in volumes.values()),
            'build_idle':sum(x['Size'] for x in bc if not x.get('InUse') and not x.get('Shared')),
            'journal_cron':Path('/etc/cron.d/ablaki-journal').is_file(),
            'large_folder_count':len(list(Path('/opt/ablaki-frontend/releases').glob('pre-automation-*/code/node_modules'))),
            'lock_files':sum(f.is_file() for f in [Path('/var/code/ablaki-front-source/code/package-lock.json')] +
                             list(Path('/opt/ablaki-frontend/releases').glob('pre-automation-*/project/package-lock.json')))}


def verify():
    r={'root':disk(), 'start':int(time.time())}
    def record(label, fun, *args):
        try:
            r[label]=fun(*args)
        except Exception as exc:
            r[label+'_failed']=[type(exc).__name__, getattr(exc,'returncode',None),[x.lineno for x in traceback.extract_tb(exc.__traceback__)]]
    record('accounting',accounting)
    record('front_prod',web,True)
    record('front_test',web,False)
    record('pg',pg)
    record('retained',retained)
    record('cron',cron)
    record('journals14',archives)
    r['disk']=disk()
    r['end']=int(time.time())
    print(json.dumps(r))
    return int(any(not r.get(k) for k in ('accounting','front_prod','front_test','pg','cron','retained')))


if __name__ == '__main__':
    raise SystemExit(verify())
