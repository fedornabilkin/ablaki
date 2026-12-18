"""Read-only VDS disk accounting. No secrets or file contents in report."""
import collections
import datetime
import glob
import json
import os
import re
import stat
import subprocess as sp
import time
import traceback

MiB = 1048576
primary = 'ablaki-pg-production'
test = 'ablaki_postgres_1'
report = {}
start = time.monotonic()


def command(args, data=None, limit=90, partial=False):
    p = sp.run(args, input=data, stdout=sp.PIPE, stderr=sp.DEVNULL, timeout=limit, universal_newlines=True)
    if p.returncode:
        if not partial:
            raise RuntimeError('exit {}'.format(p.returncode))
        report['partial_du'] = 1
    return p.stdout.strip()


def collect(key, fn, *args):
    try:
        report[key] = fn(*args)
    except Exception as exc:
        report[key+'-error'] = traceback.extract_tb(exc.__traceback__)[-2].lineno


def mb(b):
    return round(b/MiB,2)


def space(path):
    v=os.statvfs(path)
    return dict(total=mb(v.f_blocks*v.f_frsize), used=mb((v.f_blocks-v.f_bfree)*v.f_frsize),
                avail=mb(v.f_bavail*v.f_frsize), reserved=mb((v.f_bfree-v.f_bavail)*v.f_frsize),
                inode_free_pct=round(100*v.f_favail/max(1,v.f_files),1),
                same_root=int(os.stat(path).st_dev==os.stat('/').st_dev))

def du(*paths,depth=0):
    out=command(['du','-x','-B1','--max-depth='+str(depth),'--null','--',*paths],limit=150,partial=True)
    return {p:int(v) for part in out.split('\x00') if '\t' in part for v,p in [part.split('\t',1)]}


from pathlib import Path
day = 86400
now = time.time()
sha = re.compile('[a-f0-9]{40}')


def marker(file):
    if file.is_file() and not file.is_symlink() and file.stat().st_size <= 64:
        text = file.read_bytes().strip()
        if re.fullmatch(b'[a-f0-9]{40}',text):
            return text.decode()


def webstats(base, sizes):
    root, incoming = base / 'releases', base / 'incoming'
    current = marker(root / '.current')
    if not root.is_dir():
        return {}
    active = bool(current and (root / current).is_dir())
    versions = {}
    out = collections.Counter()
    for folder in root.iterdir():
        if folder.is_symlink() or not folder.is_dir():
            continue
        if not sha.fullmatch(folder.name):
            out['special'] += sizes.get(str(folder),0)
            continue
        flag = root / (folder.name + '.ready')
        if marker(flag)!=folder.name or marker(folder/'deploy-version.txt')!=folder.name:
            out['unverified'] += sizes.get(str(folder),0)
            continue
        versions[folder.name]=(folder.stat().st_mtime, flag.stat().st_mtime)
    keep={current}
    for col in (0,1):
        times=sorted([x[col] for x in versions.values()],reverse=True)
        if times:
            keep.update(k for k,v in versions.items() if v[col]>=times[:5][-1])
    out.update(ready=len(versions), active=int(active and current in versions))
    for k,times in versions.items():
        p=incoming/k
        if k not in keep and max(times)<now-14*day and active and current in versions:
            out['older_count']+=1
            out['older_bytes']+=sizes.get(str(root/k),0)
            if p.is_dir() and not p.is_symlink() and p.stat().st_mtime<now-14*day:
                out['incoming_old']+=sizes.get(str(p),0)
    return dict(out)


def folders():
    d=du('/',depth=8)
    base=['/', '/opt', '/var', '/var/code', '/var/lib','/var/www','/var/log','/var/cache','/var/lib/apt',
          '/var/cache/apt','/var/code/ablaki-front-source','/var/code/ablaki-front-source/code']
    apps=['/var/www/api.ablakin.ru','/var/code/ablaki']
    front=['/opt/'+n for n in ('ablaki-frontend','ablaki-frontend-test','vsqr-frontend','pcm-helper-frontend')]
    for repo in apps:
        base.extend([repo,repo+'/yii2'])
        for a in ('api','backend','console','frontend','common'):
            base.extend([repo+'/yii2/'+a,repo+'/yii2/'+a+'/runtime',repo+'/yii2/'+a+'/web'])
    base.extend(front+['/opt/ablaki-backend','/opt/ablaki-backend-test'])
    info={}
    for path,b in d.items():
        if path=='/' or (os.path.dirname(path) in base and b>MiB and re.fullmatch(r'/[A-Za-z0-9./_-]{1,112}',path)):
            info[path]=b
    report['dirs']=info
    report['web']={x:webstats(Path(x),d) for x in front}
    deps=collections.Counter()
    for p,b in d.items():
        if b>10*MiB and p.startswith(('/opt/', '/var/code/ablaki-front-source/')) and os.path.basename(p) in ('node_modules','vendor','.git','dist','.cache','build'):
            key=p.split('/')[2] if p.startswith('/opt') else 'old-source'
            label=key+'/'+os.path.basename(p)
            if p.endswith(('node_modules','vendor')):
                lock=any(os.path.isfile(os.path.join(os.path.dirname(p),name)) for name in ['composer.lock','package-lock.json','yarn.lock','pnpm-lock.yaml'])
                label+='-with-lock' if lock else '-no-lock'
            deps[label]+=b
    report['deps']=deps
    return {p:int(os.access(p,os.R_OK|os.X_OK)) for p in ['/var/lib/docker','/var/lib/mysql','/root','/var/log/journal','/var/www','/opt']}


def files():
    totals=collections.Counter()
    for p in Path('/').iterdir():
        if p.is_symlink() or not p.is_file(): continue
        totals['swap' if 'swap' in p.name else 'other']+=p.stat().st_blocks*512
    for folder in ['/var/cache/apt','/var/log','/var/code/ablaki/yii2/console/runtime/debug',
                   '/var/code/ablaki/yii2','/var/www/api.ablakin.ru/yii2']:
        for parent,dirs,names in os.walk(folder):
            if folder.endswith('yii2') and '/runtime/logs' not in parent:
                dirs[:]=[d for d in dirs if d not in ('vendor','assets','web','debug','cache','.git')]
                continue
            for name in names:
                try:
                    st=os.lstat(os.path.join(parent,name))
                except OSError:
                    continue
                if not stat.S_ISREG(st.st_mode): continue
                b=st.st_blocks*512
                age=(now-st.st_mtime)/day
                if folder=='/var/log':
                    if '/journal/' in parent:
                        if '@' in name and name.endswith('.journal'):
                            totals['archive']+=b
                            if age>14: totals['archive14']+=b
                            if age>30: totals['archive30']+=b
                        continue
                    if re.search(r'\.[0-9]+(?:\.gz)?$|\.gz$|\.old$|\.xz$',name):
                        totals['logrot']+=b
                        if age>30: totals['logrot30']+=b
                elif folder.endswith('debug'):
                    totals['debug']+=b
                    if age>1: totals['debug1']+=b
                    if age>1/24: totals['debug_hour']+=b
                elif folder.endswith('apt'):
                    if name in ('pkgcache.bin','srcpkgcache.bin'): totals['aptbin']+=b
                    if name.endswith('.deb'): totals['deb']+=b
                elif re.fullmatch(r'app\.log\.[1-9]\d*(?:\.gz)?',name):
                    label='yii_test' if folder.startswith('/var/code') else 'yii_prod'
                    totals[label]+=b
                    if age>30: totals[label+'30']+=b
    return totals

def docker():
    result=collections.Counter()
    raw=command(['curl','-fsS','--max-time','130','--unix-socket','/var/run/docker.sock','http://localhost/system/df'],limit=140)
    data=json.loads(raw)
    result['layers']=data['LayersSize']
    result['images']=len(data['Images'])
    protected=set()
    for folder in ['/var/code/ablaki','/var/www/api.ablakin.ru']:
        for f in Path(folder).glob('.php-runtime-upgrade/*/image-id'):
            if not f.is_symlink() and f.is_file() and f.stat().st_size<100:
                protected.add(f.read_text().strip())
    for i in data['Images']:
        if i.get('Containers'): continue
        tags=','.join(i.get('RepoTags') or [])
        category='rollback' if i['Id'] in protected else 'postgres' if 'postgres' in tags else 'untagged' if not tags and not i.get('RepoDigests') else 'app' if 'ablaki' in tags else 'other'
        result[category+'_count']+=1
        result[category+'_unique']+=max(0,i['Size']-max(0,i.get('SharedSize',0)))
    for c in data['Containers']:
        result['writes']+=max(0,c.get('SizeRw') or 0)
        if c.get('State')=='exited':
            result['stopped']+=max(0,c.get('SizeRw') or 0)
    for v in data['Volumes']:
        n=v['Name']
        size=max(0,(v.get('UsageData') or {}).get('Size',0))
        result['volumes']+=size
        result['prod11' if n=='ablaki-pg-production-data' else 'test16' if n.startswith('ablaki_test16_') else 'other_vol']+=size
    for v in data.get('BuildCache') or []:
        if v.get('Shared') or v.get('InUse'):continue
        result['cache']+=max(0,v.get('Size') or 0)
        for days in [7,14,30]:
            t=datetime.datetime.utcnow()-datetime.timedelta(days=days)
            if (v.get('LastUsedAt') or v.get('CreatedAt') or 'z')[:19]<t.isoformat()[:19]:
                result['cache'+str(days)]+=max(0,v.get('Size') or 0)
    for name in command(['docker','ps','-a','--format','{{.Names}}']).splitlines():
        p=command(['docker','inspect','--format','{{.LogPath}}',name])
        if not p or not os.access(p,os.R_OK): result['restricted_logs']+=1
        else: result['visible_logs']+=os.stat(p).st_blocks*512
        result['containers']+=1
    return result


def unlisted():
    result=collections.Counter()
    for area in ['/opt/vsqr-frontend','/opt/ablaki-backend','/opt/ablaki-frontend','/var/code/ablaki-front-source']:
        label=os.path.basename(area)
        for base,_,names in os.walk(area):
            if not base.startswith(area+'/releases/') and not base.startswith(area+'/code/'): continue
            for name in names:
                try:
                    st=os.lstat(os.path.join(base,name))
                except OSError:
                    continue
                if not stat.S_ISREG(st.st_mode):continue
                if '/node_modules/' in base+'/' or '/vendor/' in base+'/':
                    if now-st.st_mtime>day*90:result[label+'-deps90']+=st.st_blocks*512
                elif name.endswith(('.tgz','.tar.gz','.zip','.bz2','.tar','.sql','.dump','.rar')):
                    result[label+'-archives']+=st.st_blocks*512
    return result


if __name__=='__main__':
    os.nice(15)
    report['time']=int(now)
    report['root']=space('/')
    collect('readable',folders)
    collect('files',files)
    collect('docker',docker)
    collect('extra',unlisted)
    report['end']=space('/')
    report['finish']=int(time.time())
    print(json.dumps(report,separators=(',',':'),sort_keys=True))
