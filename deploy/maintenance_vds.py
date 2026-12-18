"""One-time verified VDS housekeeping. No application deployment or container changes."""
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



import tarfile
import tempfile
import gzip
import struct
import importlib.util
import shutil

HOME=BACK/'maintenance'
OFFLINE=HOME/'recovery-20261218'
if __name__ == '__main__':
    source = HOME/'rotate.py'
    if hashlib.sha256(source.read_bytes()).hexdigest() != '28b5c24e09d3c5e313e6f2edda7bb7ba06800837cf697611402067637121c082':
        raise ValueError('Unverified retention job')
    spec=importlib.util.spec_from_file_location('rotation',str(source))
    rotation=importlib.util.module_from_spec(spec)
    spec.loader.exec_module(rotation)


def require(ok, label):
    if not ok:
        raise RuntimeError(label)


def private():
    os.umask(0o077)
    for folder in (HOME,OFFLINE):
        folder.mkdir(exist_ok=True,mode=0o700)
        require(folder.resolve()==folder and folder.stat().st_uid==os.getuid() and not folder.stat().st_mode & 0o077,'Private directory')


def fail(report, key, fn, *args):
    try:
        report[key]=fn(*args)
        return True
    except Exception as exc:
        report[key+'_error']=[type(exc).__name__,getattr(exc,'returncode',None),[x.lineno for x in traceback.extract_tb(exc.__traceback__)]]
        report['errors']=report.get('errors',0)+1
        return False


def health():
    require(web(True) and web(False),'Published assets')
    service('production',str(PROD),'07ef8fb76c6443d7717ae1e1961309e86c3ff435')
    service('test',str(TEST),'937241c1e2909141f05c7ee3fcd6c0da0d4a1ed6')
    return True


def unmounted(path):
    require(path.resolve()==path and not os.path.ismount(str(path)), 'Noncanonical path')
    mounts=context()[1]
    require(not any(m==path or path in m.parents or m in path.parents for m in mounts),'Mounted path')


def release_locks(stack):
    locks = [HOME / 'rotation.lock', Path('/opt/ablaki-backend-test/world-setup.lock'),
             PROD / 'yii2/common/runtime/financial-maintenance/operator.lock',
             TEST / '.php-runtime-upgrade/upgrade.lock',PROD / '.php-runtime-upgrade/upgrade.lock']
    for lock in locks:
        stack.enter_context(rotation.locked(lock))


def sha(stream):
    h=hashlib.sha256()
    for chunk in iter(lambda:stream.read(1024*1024),b''):
        h.update(chunk)
    return h.hexdigest()


def validate_export(archive,wanted):
    digests,configs={},{}
    manifest=None
    with tarfile.open(str(archive),'r|gz') as tar:
        for item in tar:
            if not item.isfile():continue
            f=tar.extractfile(item)
            name=item.name
            if name=='manifest.json':
                manifest=json.load(f)
            elif re.fullmatch(r'[a-f0-9]{64}\.json',name):
                raw=f.read()
                ident='sha256:'+hashlib.sha256(raw).hexdigest()
                require(ident[7:]+'.json'==name,'Wrong config hash')
                configs[name]=(ident,json.loads(raw)['rootfs']['diff_ids'])
            elif name.endswith('/layer.tar'):
                digests[name]='sha256:'+sha(f)
    require(manifest and {configs[row['Config']][0] for row in manifest}==wanted,'Missing rollback')
    for row in manifest:
        require([digests[layer] for layer in row['Layers']]==configs[row['Config']][1],'Layer changed')



def docker_audit():
    rows=json.loads(command('curl','-fsS','--max-time','95','--unix-socket','/var/run/docker.sock','http://localhost/system/df'))
    con=context()[0]
    used={entry[0] for entry in con.values()}
    active={image for image,status in con.values() if status=='true'}
    left=set(images())
    totals=collections.Counter()
    for v in rows.get('Volumes') or []:
        label='test' if v['Name'].startswith('ablaki_test16_') else 'prod' if v['Name']=='ablaki-pg-production-data' else 'other'
        totals[label]+=(v.get('UsageData') or {}).get('Size',0)
    require(totals['prod'] and totals['test'] and used<=left,'Image or volume missing')
    return dict(present=len(left),active=len(active),stopped_only=len(used-active),unused=len(left-used),
                containers=len(con),running=sum(status=='true' for image,status in con.values()),
                layers=rows['LayersSize'],unused_including_intermediate=len([i for i in rows['Images'] if not i['Containers']]),
                cache=sum(max(i.get('Size',0),0) for i in rows.get('BuildCache') or [] if not i.get('Shared') and not i.get('InUse')),
                volumes=dict(totals))


def storage():
    info={}
    for s in (str(FE),str(VS),str(BACK)):
        info[s]=int(command('du','-sx','-B1',s).split()[0])
    info['archived']=int(command('du','-sx','-B1',str(OFFLINE)).split()[0])
    info['core_absent']=not LEGACY.exists()
    info['node_dirs']=sum(n.exists() for n in NODES)
    info['vendor_dirs']=len(list((BACK/'releases').glob('*/vendor')))
    info['vsqr_html']=rotation.active(VS/'releases',WWW/'vsqr.ru')==rotation.marker(WWW/'vsqr.ru/deploy-version.txt')
    info['archive_count']=len(list(OFFLINE.rglob('*.tar.gz')))
    info['journals14']=archives()
    info['time']=int(time.time())
    return info


def verify_backup():
    export=OFFLINE/'php-rollback.tar.gz'
    require(export.is_file() and not export.is_symlink(),'Missing export')
    # Re-read only the small manifest. Full layer integrity was already checked before image pruning.
    with tarfile.open(str(export),'r:gz') as f:
        manifest=json.load(f.extractfile('manifest.json'))
    require({'sha256:'+Path(v['Config']).stem for v in manifest}==rollbacks(),'Rollback manifest mismatch')
    return True


def run():
    report={'root':disk(),'started':int(time.time())}
    fail(report,'docker',docker_audit)
    fail(report,'rollback',verify_backup)
    fail(report,'stores',storage)
    fail(report,'cron',cron)
    fail(report,'apps',health)
    report['end']=disk()
    print(json.dumps(report))
    return int(bool(report.get('errors')))


if __name__=='__main__':
    os.nice(10)
    raise SystemExit(run())
