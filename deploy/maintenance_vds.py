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


def clean_core():
    if not LEGACY.exists():
        return 0
    unmounted(LEGACY)
    base=LEGACY.parent.parent
    args=['git','--no-optional-locks','-c','core.fsmonitor=false','-C',str(base)]
    require(command(*args,'rev-parse','--show-toplevel').decode()==str(base),'Wrong checkout')
    require(sp.run(args+['ls-files','--error-unmatch','--','code/core'],stderr=sp.DEVNULL,stdout=sp.DEVNULL).returncode==1,'Tracked file')
    with os.fdopen(os.open(str(LEGACY),os.O_RDONLY|os.O_NOFOLLOW|os.O_NONBLOCK),'rb',buffering=0) as f:
        fcntl.flock(f,fcntl.LOCK_EX|fcntl.LOCK_NB)
        ident=f.read(18)
        meta=os.fstat(f.fileno())
        require(stat.S_ISREG(meta.st_mode) and meta.st_nlink==1 and meta.st_size==635846656 and
                meta.st_blocks*512==549748736 and int(meta.st_mtime)==1673037657,'Changed file')
        require(ident[:4]==b'\x7fELF' and ident[4] in (1,2) and ident[5] in (1,2)
                and struct.unpack('<H' if ident[5]==1 else '>H',ident[16:18])[0]==4,'Not a dump')
        owners=command('/bin/fuser',str(LEGACY)).split()
        require(owners==[str(os.getpid()).encode()] and meta==LEGACY.lstat(),'File open or replaced')
        LEGACY.unlink()
        return meta.st_blocks*512


def sha(stream):
    h=hashlib.sha256()
    for chunk in iter(lambda:stream.read(1024*1024),b''):
        h.update(chunk)
    return h.hexdigest()


def export(out, args):
    with open(str(out),'xb') as f:
        with sp.Popen(args,stdin=sp.DEVNULL,stdout=sp.PIPE,stderr=sp.DEVNULL) as producer:
            compressed=sp.run(['gzip','-1','-n','-c'],stdin=producer.stdout,stdout=f,stderr=sp.DEVNULL,timeout=390)
            producer.stdout.close()
            require(producer.wait(timeout=60)==0 and compressed.returncode==0,'Bad archive')
        f.flush()
        os.fsync(f.fileno())
    command('gzip','-t',str(out))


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


def preserve():
    ids=rollbacks()
    require(len(ids)==2 and all(re.fullmatch('sha256:[a-f0-9]{64}',v) for v in ids),'Rollback IDs')
    archive=OFFLINE/'php-rollback.tar.gz'
    if archive.exists():
        require(archive.resolve()==archive,'Symlink')
        command('gzip','-t',str(archive))
        validate_export(archive,ids)
    else:
        require(disk()['avail']>2300*1048576,'Disk full')
        with tempfile.TemporaryDirectory(dir=str(OFFLINE)) as tmp:
            out=Path(tmp)/'export.gz'
            export(out,['docker','image','save',*sorted(ids)])
            validate_export(out,ids)
            os.link(str(out),str(archive))
    return archive.stat().st_blocks*512


def protected(con):
    return {image for image,state in con.values()}


def remove_images(r):
    with contextlib.ExitStack() as stack:
        release_locks(stack)
        original=context()[0]
        used=protected(original)
        before=set(images())
        require(used<=before and len(used)>=9,'Unknown live images')
        r['before_count']=len(before)
        r['active']=len({image for image,state in original.values() if state=='true'})
        r['held']=len(used)
        r['before_archive']=disk()['avail']
        r['rollback_bytes']=preserve()
        r['before_docker']=disk()['avail']
        require(rollbacks().isdisjoint(used) and original==context()[0] and set(images())==before,'Concurrent changes')
        # Docker prunes only unused images. --force skips its interactive prompt.
        # Neither command deletes containers, networks or volumes.
        docker('image','prune','--all','--force')
        r['after_images']=disk()['avail']
        require(original==context()[0] and used<=set(images()),'Container changed')
        docker('builder','prune','--all','--force')
        after=set(images())
        r['removed']=len(before-after)
        r['remaining']=len(after)
        r['unused']=len(after-used)
        r['after_cache']=disk()['avail']
        require(original==context()[0] and used<=after,'Container changed')
        return True


def run():
    report={'root':disk(),'started':int(time.time())}
    private()
    if fail(report,'healthy',health):
        fail(report,'core',clean_core)
        fail(report,'images',remove_images,report)
        fail(report,'after',health)
    report['end']=disk()
    print(json.dumps(report))
    return int(bool(report.get('errors')))


if __name__=='__main__':
    os.nice(10)
    raise SystemExit(run())
