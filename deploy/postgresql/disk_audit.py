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



def marker(p):
    if not os.path.isfile(p) or os.path.islink(p): return None
    with open(p,'r') as f:
        t=f.read(60).strip()
    return t if re.fullmatch('[a-f0-9]{40}',t) else None


def releases(root):
    sizes=du(root,depth=2)
    result={'total':mb(sizes.get(root,0))}
    for kind in ['releases','incoming']:
        path=root+'/'+kind
        if not os.path.isdir(path): continue
        active=marker(root+'/releases/.current')
        result['active']=int(bool(active and os.path.isdir(root+'/releases/'+active)))
        versions=[]
        for entry in os.scandir(path):
            if entry.is_dir(follow_symlinks=False) and re.fullmatch('[a-f0-9]{40}',entry.name):
                ready=root+'/releases/'+entry.name+'.ready'
                ready_time=os.stat(ready).st_mtime if os.path.isfile(ready) else 0
                t=max(ready_time,entry.stat().st_mtime)
                versions.append((t,entry.name,sizes.get(entry.path,0),ready_time))
        versions.sort(reverse=True)
        result[kind]=[mb(sizes.get(path,0)),len(versions),mb(sum(n for t,k,n,r in versions))]
        # Protect the current marker, latest five directories, and the most recent five ready releases.
        protect={active}|{k for t,k,n,r in versions[:5]}|{k for t,k,n,r in sorted(versions,key=lambda v:v[3],reverse=True)[:5]}
        for days in [1,7,14,30,60]:
            old=[(k,n,r) for t,k,n,r in versions if k not in protect and t<time.time()-86400*days]
            result[kind+str(days)]=[len(old),mb(sum(n for k,n,r in old)),mb(sum(n for k,n,r in old if r))]
    return result


def debug():
    path='/var/code/ablaki/yii2/console/runtime/debug'
    times=[]
    for parent,folders,files in os.walk(path):
        for f in files:
            try: st=os.lstat(os.path.join(parent,f))
            except OSError: continue
            if stat.S_ISREG(st.st_mode):
                times.append((time.time()-st.st_mtime,st.st_blocks*512,f.endswith('.data')))
    return {str(age):[len([t for t,b,d in times if t>age]),mb(sum(b for t,b,d in times if t>age)),
                      mb(sum(b for t,b,d in times if t>age and d))] for age in [0,600,3600,86400,7*86400,30*86400]}


def main():
    report['started']=int(time.time())
    report['root']=space('/')
    for base in ['ablaki-frontend','ablaki-frontend-test','ablaki-backend','ablaki-backend-test']:
        collect(base,releases,'/opt/'+base)
    collect('debug',debug)
    d=du('/var/code/ablaki-front-source',depth=1)
    report['front']={os.path.basename(k):mb(n) for k,n in d.items() if os.path.basename(k) in ['.git','node_modules','dist','.cache','build','.npm']}
    collect('lsn',lambda:int(sql("SELECT pg_wal_lsn_diff(pg_current_wal_lsn(),'0/0')")))
    report['finish']=int(time.time())
    print(json.dumps(report,sort_keys=True))


if __name__=='__main__':
    os.nice(15)
    main()
