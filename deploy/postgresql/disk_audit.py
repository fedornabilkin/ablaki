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



def footprint(base):
    out={}
    d=du(base,depth=3)
    for path,b in d.items():
        if b<15*MiB or path==base: continue
        rel=path[len(base)+1:]
        names=rel.split('/')
        if re.fullmatch('[a-f0-9]{40}',names[0]): continue
        if names[0].startswith('pre-automation-'):
            names[0]='pre-automation'
        if len(names)>2 and names[-1] not in ['node_modules','vendor','.git','runtime','assets','project','public','uploads','dist','.cache','cache']: continue
        if not all(re.fullmatch('[a-zA-Z0-9._-]{1,34}',name) for name in names): continue
        out['/'.join(names)]=mb(b)
    out['total']=mb(d.get(base,0))
    out['direct_files']=mb(sum(e.stat().st_blocks*512 for e in os.scandir(base) if e.is_file(follow_symlinks=False)))
    return out


def deployed():
    result={}
    for role,root in [('prod','/var/www/ablakin.ru'),('test','/var/code/ablaki-front')]:
        path='/opt/ablaki-frontend'+('-test' if role=='test' else '')+'/releases'
        sha=marker(path+'/.current')
        result[role]=int(bool(sha and sha==marker(root+'/deploy-version.txt')==marker(path+'/'+sha+'/deploy-version.txt')))
    return result


def mounts():
    result=[]
    live=command(['docker','ps','--format','{{.Names}}']).splitlines()
    sources=command(['docker','inspect','--format','{{range .Mounts}}{{println .Source}}{{end}}',*live]).splitlines()
    for path in ['/var/code/ablaki-front-source','/opt/ablaki-backend/releases','/opt/ablaki-frontend/releases']:
        result.append(sum(1 for s in sources if s and (s==path or s.startswith(path+'/') or path.startswith(s+'/'))))
    return result


def main():
    report['started']=int(time.time())
    for path in ['/var/code/ablaki-front-source','/opt/ablaki-backend/releases','/opt/ablaki-frontend/releases']:
        collect(path,footprint,path)
    collect('deployed',deployed)
    collect('bind_count',mounts)
    report['root']=space('/')
    collect('lsn',lambda:int(sql("SELECT pg_wal_lsn_diff(pg_current_wal_lsn(),'0/0')")))
    report['finish']=int(time.time())
    print(json.dumps(report,sort_keys=True))


if __name__=='__main__':
    os.nice(15)
    main()
