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


import stat
import collections
import shutil
import sys
import fcntl
import contextlib

PROD=Path('/var/www/api.ablakin.ru')
TEST=Path('/var/code/ablaki')
BACK=Path('/opt/ablaki-backend')
FE=Path('/opt/ablaki-frontend')
VS=Path('/opt/vsqr-frontend')
LEGACY=Path('/var/code/ablaki-front-source/code/core')
WWW=Path('/var/www')
LOG=WWW/'plohoneponyal.ru/frontend/runtime/logs'
THUMB=WWW/'undeter.ru/img/entity/Thumbs.db'
NODES=[FE/'releases'/('pre-automation-'+tag)/'code/node_modules' for tag in ('20260905T171611Z','20260905T173034Z')]


def docker(*args):
    return command('docker',*args).decode()


def context():
    cids=docker('ps','-aq','--no-trunc').split()
    if not cids:
        raise RuntimeError('No containers')
    items=docker('container','inspect','--format','{{.Id}} {{.Image}} {{.State.Running}} {{json .Mounts}}',*cids)
    containers, sources={},set()
    for line in items.splitlines():
        ident,image,live,mounts=line.split(' ',3)
        containers[ident]=(image,live)
        sources.update(Path(m['Source']).resolve() for m in json.loads(mounts) if m.get('Type')=='bind' and m.get('Source'))
    return containers,sources


def rollbacks():
    return set(f.read_text().strip() for base in (PROD,TEST)
               for f in base.glob('.php-runtime-upgrade/*/image-id') if f.is_file() and not f.is_symlink())


def images():
    ids=sorted(set(docker('image','ls','--no-trunc','-q').split()))
    return {i['Id']:i for i in json.loads(docker('image','inspect',*ids))}


def tags(i):
    return [t for t in (i.get('RepoTags') or []) if '<none>' not in t]


def describe():
    con,mounts=context()
    rb=rollbacks()
    used=set(i for i,live in con.values())
    live=set(i for i,state in con.values() if state=='true')
    summary=[]
    for ident,i in images().items():
        label=[t if re.fullmatch('[a-zA-Z0-9._:/-]{1,70}',t) else 'other' for t in tags(i)]
        summary.append([ident[7:19],label,'active' if ident in live else 'stopped' if ident in used else 'rollback' if ident in rb else 'unused',len(i.get('RepoDigests') or []),i['Created'][:10],int(i['Size']/1048576)])
    return summary


def details(file):
    if not file.exists():return None
    s=file.lstat()
    return [int(file.resolve()==file),int(os.access(str(file.parent),os.W_OK|os.X_OK)),int(os.access(str(file),os.R_OK)),
            s.st_nlink,s.st_blocks*512,int(s.st_mtime),s.st_size]


def startup():
    r={'root':disk(),'start':int(time.time())}
    def record(label, fun, *args):
        try:
            r[label]=fun(*args)
        except Exception as exc:
            r[label+'_failed']=[type(exc).__name__, getattr(exc,'returncode',None),[x.lineno for x in traceback.extract_tb(exc.__traceback__)]]
    record('images',describe)
    r['tools']={k:bool(shutil.which(k)) for k in ('gzip','tar','xz','zstd','lsof','fuser','docker','crontab')}
    r['docker']=docker('version','--format','{{.Server.Version}}')
    r['files']={str(p):details(p) for p in [LEGACY,LOG/'app.log.1',LOG/'app.log.2',THUMB,VS/'releases/.deploy.lock',VS/'releases/pre-automation-20260905T104831Z',BACK/'releases',BACK/'incoming',*NODES]}
    r['git']=[sp.run(['git','--no-optional-locks','-c','core.fsmonitor=false','-C',str(p),'ls-files','--error-unmatch','--',str(f.relative_to(p))],stdout=sp.DEVNULL,stderr=sp.DEVNULL).returncode for p,f in [(WWW/'undeter.ru',THUMB),(WWW/'plohoneponyal.ru',LOG/'app.log.1')]]
    r['backend']=[[p.name[:8],int(os.access(str(p),os.W_OK)),len(list(p.iterdir())),sorted(x.name for x in p.iterdir() if x.name in ('vendor','vendor.tar.gz','vendor.tar.gz.sha256'))] for area in ('releases','incoming') for p in (BACK/area).iterdir() if p.is_dir()]
    r['journal_before']=archives()
    r['vacuum']=sp.run(['sudo','-n','/bin/journalctl','--vacuum-time=14d'],stderr=sp.DEVNULL,stdout=sp.DEVNULL,timeout=60).returncode
    r['journal_after']=archives()
    record('cron',cron)
    record('webProd',web,True)
    record('webTest',web,False)
    record('prod',service,'production',str(PROD),'07ef8fb76c6443d7717ae1e1961309e86c3ff435')
    record('test',service,'test',str(TEST),'937241c1e2909141f05c7ee3fcd6c0da0d4a1ed6')
    r['end']=disk()
    print(json.dumps(r))


if __name__=='__main__':
    startup()
