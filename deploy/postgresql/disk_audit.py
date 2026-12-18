"""Read-only VDS disk accounting. Emit category counters, never server output or user data."""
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


def sql(statement):
    args=['docker','exec','-i','--user','postgres','-e',
          'PGOPTIONS=-c default_transaction_read_only=on -c statement_timeout=12000 -c lock_timeout=1500',
          primary,'sh','-ec','exec psql -X -w -qAt -v ON_ERROR_STOP=1 -U "${POSTGRES_USER:-postgres}" -d ablaki_production']
    return command(args, 'BEGIN READ ONLY;\n'+statement+';\nCOMMIT;\n', limit=22)



def du(*paths,depth=0):
    out=command(['du','-x','-B1','--max-depth='+str(depth),'--null','--',*paths],limit=150,partial=True)
    return {p:int(v) for part in out.split('\x00') if '\t' in part for v,p in [part.split('\t',1)]}



def dependencies():
    report['types']={}
    for role,root in [('web','/opt/ablaki-frontend/releases'),('source','/var/code/ablaki-front-source'),('backend','/opt/ablaki-backend/releases')]:
        folders=collections.Counter()
        old=[]
        sizes=du(root,depth=5)
        for directory,n in sizes.items():
            f=directory[len(root)+1:]
            if not f: continue
            top=f.split('/')[0]
            if role=='web' and re.fullmatch('[a-f0-9]{40}',top): continue
            if '/' not in f:
                if n>MiB*10: old.append(mb(n))
                continue
            if os.path.basename(f) not in ('node_modules','vendor','.git','runtime','logs','.cache','dist','uploads','assets','.npm','public','build','storage'): continue
            if any(k in f.split('/')[:-1] for k in ['vendor','node_modules','.git','.cache','dist','public','build']): continue
            if n<MiB*5: continue
            key=os.path.basename(f)
            parent=os.path.dirname(directory)
            lock=any(os.path.isfile(os.path.join(parent,k)) for k in ('package-lock.json','yarn.lock','pnpm-lock.yaml','composer.lock'))
            if key=='node_modules' or key=='vendor':
                key+='-lock' if lock else '-unlocked'
            folders[key]+=n
        report['types'][role]={'copies':sorted(old,reverse=True)[:10],'parts':{k:mb(n) for k,n in folders.items()}}
    return 1


if __name__=='__main__':
    os.nice(15)
    collect('dependencies',dependencies)
    report['root']=space('/')
    report['finish']=int(time.time())
    print(json.dumps(report,sort_keys=True))
