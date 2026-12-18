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


def export(out, args):
    with open(str(out),'xb') as f:
        with sp.Popen(args,stdin=sp.DEVNULL,stdout=sp.PIPE,stderr=sp.DEVNULL) as producer:
            compressed=sp.run(['gzip','-1','-n','-c'],stdin=producer.stdout,stdout=f,stderr=sp.DEVNULL,timeout=390)
            producer.stdout.close()
            require(producer.wait(timeout=60)==0 and compressed.returncode==0,'Bad archive')
        f.flush()
        os.fsync(f.fileno())
    command('gzip','-t',str(out))


def node_size(target, cutoff, stats):
    # Old npm versions can hardlink several bins inside the same node_modules.
    # Require the entire set of linked names to be inside this exact disposable tree.
    rotation.directory(target)
    dev = target.parent.stat().st_dev
    if not shutil.rmtree.avoids_symlink_attacks:
        raise RuntimeError('fd-safe rmtree required')
    with open('/proc/self/mountinfo') as stream:
        for line in stream:
            mount = line.split()[4]
            if mount == str(target) or mount.startswith(str(target) + '/'):
                raise ValueError('Nested mount')
    links, expected = collections.Counter(), {}
    def visit(path):
        st = path.lstat()
        if st.st_dev != dev or st.st_mtime >= cutoff:
            raise RuntimeError('Recent or mounted')
        size = st.st_blocks * 512
        if stat.S_ISDIR(st.st_mode):
            if not os.access(str(path), os.W_OK | os.X_OK):
                raise PermissionError('Unwritable')
            return size + sum(visit(p) for p in path.iterdir())
        if stat.S_ISLNK(st.st_mode):
            return size
        if not stat.S_ISREG(st.st_mode):
            stats['special'] += 1
            raise ValueError('Special file')
        if st.st_nlink > 1:
            links[st.st_ino] += 1
            expected[st.st_ino] = st.st_nlink
            if links[st.st_ino] > 1:
                return 0
        return size
    size = visit(target)
    stats['linked'] += len(links)
    if dict(links) != expected:
        stats['external'] += sum(1 for k,v in expected.items() if links[k] != v)
        raise ValueError('Linked outside dependencies')
    return size



DAY=86400
OLDSITE=VS/'releases/pre-automation-20260905T104831Z'
VSROOT=WWW/'vsqr.ru'


def sha_file(path):
    with path.open('rb') as f:
        return sha(f)


def check_idle(path):
    unmounted(path)
    state=sp.run(['lsof','-nP','-t','+D',str(path)],stdout=sp.PIPE,stderr=sp.PIPE,timeout=140)
    require(state.returncode==1 and not state.stdout and b'cannot' not in state.stderr
            and b'WARNING' not in state.stderr,'Busy folder')


def compare(tree, package):
    command('gzip','--test',str(package))
    command('tar','--compare','--gzip','--file',str(package),'--directory',str(tree.parent),'--',tree.name)


def permitted(tree):
    return tree in NODES or tree==OLDSITE or (tree.name=='vendor' and tree.parent.parent==BACK/'releases'
           and re.fullmatch(r'f6971008[0-9a-f]{32}\.[a-zA-Z0-9]{8}',tree.parent.name))


def archive_dir(tree,apply,seen):
    require(permitted(tree),'Unknown legacy folder')
    if not tree.exists():return {'absent':True}
    cutoff=time.time()-60*DAY
    stats=collections.Counter()
    size=node_size(tree,cutoff,stats)
    require(size>100*1048576,'Unexpected size')
    check_idle(tree)
    report={'source':size,'internal_links':stats['linked']}
    if not apply:
        return report
    require(disk()['avail']>size+1073741824,'Insufficient space')
    # Preserve the exact relative path, including the enclosing release, under a private recovery directory.
    saved=OFFLINE/str(tree.relative_to('/'))
    saved.parent.mkdir(parents=True,exist_ok=True,mode=0o700)
    require(saved.parent.resolve()==saved.parent,'Unsafe archive root')
    archive=saved.with_name(saved.name+'.tar.gz')
    require(not archive.is_symlink(),'Unexpected symlink')
    if not archive.exists():
        with tempfile.TemporaryDirectory(dir=str(OFFLINE)) as tmp:
            out=Path(tmp)/'tree.tar.gz'
            export(out,['tar','--sort=name','--numeric-owner','--format=gnu','-cf','-','-C',str(tree.parent),'--',tree.name])
            digest=sha_file(out)
            if out.stat().st_blocks*512>size*0.90:
                report['no_gain']=True
                return report
            if digest in seen:
                require(sha_file(seen[digest])==digest,'Archive changed')
                os.link(str(seen[digest]),str(archive))
            else:
                os.link(str(out),str(archive))
    digest=sha_file(archive)
    compare(tree,archive)
    require(node_size(tree,cutoff,collections.Counter())==size,'Tree changed')
    check_idle(tree)
    # Recreate the stream, including its complete file list, to detect additions as well as modifications.
    with sp.Popen(['tar','--sort=name','--numeric-owner','--format=gnu','-cf','-','-C',str(tree.parent),'--',tree.name],
                  stdout=sp.PIPE,stderr=sp.DEVNULL) as reader:
        current=sha(reader.stdout)
        require(reader.wait(timeout=90)==0,'Archive read error')
    with gzip.open(str(archive),'rb') as f:
        require(current==sha(f),'Incomplete archive')
    with archive.with_name(archive.name+'.sha256').open('w') as f:
        f.write(digest+'  '+archive.name+'\n')
        f.flush()
        os.fsync(f.fileno())
    report['stored']=archive.stat().st_blocks*512 if digest not in seen else 0
    seen[digest]=archive
    require(tree.resolve()==tree and permitted(tree),'Path changed')
    shutil.rmtree(str(tree))
    report['removed']=not tree.exists()
    return report


def legacy_vendor_folders():
    found=[]
    for parent in sorted((BACK/'releases').iterdir()):
        if not parent.is_dir() or parent.is_symlink():continue
        if parent.name.startswith('f6971008') and (parent/'vendor').is_dir():
            found.append(parent/'vendor')
    return found


def incoming(apply):
    releases=sorted((BACK/'incoming').iterdir())
    entries=[p for p in releases if re.fullmatch(r'(?:f6971008|69fdc65b|dac8bfd5)[a-f0-9]{32}',p.name) and p.is_dir()]
    if not entries:return {}
    present={}
    total=0
    for p in entries:
        f=p/'vendor.tar.gz'
        if not f.exists():continue
        checksum=p/'vendor.tar.gz.sha256'
        require(f.resolve()==f and rotation.regular(f) and rotation.regular(checksum)
                and checksum.stat().st_size<512 and f.stat().st_mtime<time.time()-60*DAY,'Unexpected archive')
        digest=sha_file(f)
        require(digest==checksum.read_text().split()[0],'Bad input checksum')
        command('gzip','--test',str(f))
        total+=f.stat().st_blocks*512
        present.setdefault(digest,[]).append(f)
    # Retain a recoverable full copy of every distinct input. Move only exact duplicates out of staging.
    result={'unique':len(present),'count':sum(map(len,present.values())),'source':total,'removed':0}
    if apply:
        for digest,files in present.items():
            if len(files)<2:continue
            for f in files:
                check_idle(f.parent)
            backup=OFFLINE/'incoming'/digest
            backup.mkdir(parents=True,mode=0o700,exist_ok=True)
            require(backup.resolve()==backup,'Bad path')
            target=backup/'vendor.tar.gz'
            if not target.exists():
                with tempfile.TemporaryDirectory(dir=str(OFFLINE)) as tmp:
                    copy=Path(tmp)/'vendor.tar.gz'
                    shutil.copyfile(str(files[0]),str(copy))
                    require(sha_file(copy)==digest,'Archive mismatch')
                    os.link(str(copy),str(target))
            require(rotation.regular(target) and sha_file(target)==digest,'Bad backup file')
            for f in files:
                record=backup/f.parent.name
                if not record.exists():
                    record.write_text(str(f)+'\n')
                require(f.resolve()==f and sha_file(f)==digest,'Archive modified')
                f.unlink()
                result['removed']+=1
    return result

def oldsite(apply,seen):
    with rotation.locked(VS/'releases/.deploy.lock'):
        current=rotation.active(VS/'releases',VSROOT)
        require(rotation.ready(VS/'releases',current),'Missing live release')
        ready=OLDSITE.with_name(OLDSITE.name+'.ready')
        if ready.exists():
            require(rotation.regular(ready) and ready.read_text().strip()=='pre-automation','Unexpected restore marker')
        ret=archive_dir(OLDSITE,apply,seen)
        if ret.get('removed') and ready.exists():
            saved=OFFLINE/ready.relative_to('/')
            require(not saved.exists(),'Already archived')
            ready.rename(saved)
        require(rotation.active(VS/'releases',VSROOT)==current,'Release changed')
        return ret


def old_releases(apply):
    state=collections.Counter()
    rotation.frontend(VS,VSROOT,int(time.time())-14*DAY,state,apply)
    return state


def operate(report,apply):
    seen={}
    with contextlib.ExitStack() as stack:
        release_locks(stack)
        stack.enter_context(rotation.locked(FE/'releases/.deploy.lock'))
        current=rotation.active(FE/'releases',WWW/'ablakin.ru')
        for n,target in enumerate(NODES):
            fail(report,'node'+str(n),archive_dir,target,apply,seen)
        require(rotation.active(FE/'releases',WWW/'ablakin.ru')==current,'Release changed')
        targets=legacy_vendor_folders()
        report['vendor_dirs']=len(targets)
        report['names']=[[len(p.parent.name),int(bool(permitted(p)))] for p in targets]
        for n,target in enumerate(targets):
            fail(report,'vendor'+str(n),archive_dir,target,apply,seen)
        fail(report,'incoming',incoming,apply)
        fail(report,'oldsite',oldsite,apply,seen)
        fail(report,'releases',old_releases,apply)
    return True


def run():
    report={'root':disk(),'started':int(time.time())}
    private()
    active=sys.argv[1:]==['--compress-reviewed-archives']
    require(active or sys.argv[1:]==['--preview'],'Unknown invocation')
    report['apply']=active
    fail(report,'operation',operate,report,active)
    if active:
        fail(report,'after',health)
    report['end']=disk()
    print(json.dumps(report))
    return int(bool(report.get('errors')))


if __name__=='__main__':
    os.nice(10)
    raise SystemExit(run())
