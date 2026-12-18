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


def scrub(name):
    name=re.sub(r'[0-9a-f]{24,}',lambda m:m.group(0)[:8]+'..',name)
    if '@' in name or re.search(r'(?i)/(\.env|id_rsa|id_ed25519)|\.(key|pem|pfx|p12)$',name):
        return '[private]'
    return re.sub(r'[^\w./() +_-]','_',name)[:160]


def safe_paths():
    sections=['/opt/ablaki-frontend','/opt/vsqr-frontend','/opt/pcm-helper-frontend','/opt/ablaki-backend','/opt/ablaki-backend-test',
              '/var/code/ablaki-front-source','/var/www/api.ablakin.ru','/var/code/ablaki','/var/log','/var/cache/apt']
    value=command(['du','-ax','-B1','--threshold=1048576','--null','--',*sections],limit=150,partial=True)
    bydir=collections.defaultdict(list)
    files=collections.defaultdict(list)
    metrics=collections.Counter()
    for part in value.split('\x00'):
        if '\t' not in part: continue
        b,name=part.split('\t',1)
        b=int(b)
        group=next((key for key in sections if name.startswith(key+'/')),None)
        if not group or '/journal/' in name or '/runtime/debug/' in name: continue
        rel=name[len(group)+1:]
        try: st=os.lstat(name)
        except OSError: continue
        parts=rel.split('/')
        if stat.S_ISREG(st.st_mode):
            if b>=2*MiB:
                files[group].append([b,scrub(rel),int(st.st_mtime)])
        elif stat.S_ISDIR(st.st_mode) and b>4*MiB:
            if parts[-1] in ['node_modules','vendor'] and 'node_modules' not in parts[:-1] and 'vendor' not in parts[:-1]:
                key=group+'/'+parts[-1]
                lock=any(os.path.isfile(os.path.join(os.path.dirname(name),n)) for n in ('package-lock.json','composer.lock','yarn.lock','pnpm-lock.yaml'))
                metrics[key+('/locked' if lock else '/no-lock')]+=b
            if group.startswith('/opt') and len(parts)>=2 and len(parts)<=4 and (parts[0]=='releases' or parts[0]=='incoming'):
                if re.fullmatch('[a-f0-9]{40}',parts[1]) and 'frontend' in group:
                    continue
                bydir[group].append([b,scrub(rel),int(st.st_mtime)])
    report['bydir']={k:sorted(v,reverse=True)[:22] for k,v in bydir.items()}
    report['deps']=metrics
    report['files']={k:sorted(v,reverse=True)[:15] for k,v in files.items()}


def mounts():
    stats={}
    refs=['/opt/vsqr-frontend/releases','/opt/ablaki-backend/releases','/opt/ablaki-backend/incoming',
          '/opt/ablaki-frontend/releases','/var/code/ablaki-front-source']
    containers=command(['docker','ps','-aq']).split()
    mounts=command(['docker','container','inspect','--format','{{json .Mounts}}',*containers])
    src=set(os.path.realpath(v['Source']) for row in mounts.splitlines() for v in json.loads(row)
            if v.get('Type')=='bind' and v.get('Source'))
    for p in refs:
        stats[p]=sum(os.path.commonpath([p,q]) in (p,q) for q in src)
    report['mounts']=stats
    versions={}
    for root,web in [('/opt/vsqr-frontend','/var/www/vsqr.ru'),('/opt/ablaki-frontend','/var/www/ablakin.ru'),
                     ('/opt/pcm-helper-frontend','/var/www/pcmhelper.ru')]:
        current=marker(Path(root)/'releases/.current')
        versions[root]=int(bool(current and current==marker(Path(web)/'deploy-version.txt') and os.path.realpath(web)==web))
    report['live']=versions


if __name__=='__main__':
    os.nice(15)
    report['root']=space('/')
    collect('scan',safe_paths)
    collect('inspect',mounts)
    report['finish']=int(time.time())
    print(json.dumps(report,separators=(',',':'),sort_keys=True))
