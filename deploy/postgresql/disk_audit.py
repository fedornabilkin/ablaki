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



def details():
    target={}
    # Include only ordinary infrastructure directory labels. Do not output filenames.
    for path in ['/','/opt','/opt/ablaki-backend','/opt/ablaki-backend-test','/var/code','/var/www','/usr']:
        if path=='/':
            paths=[s.path for s in os.scandir('/') if s.is_dir(follow_symlinks=False) and s.name not in
                   'dev sys proc lost+found usr var opt root etc home boot tmp srv media mnt snap run'.split()]
            if not paths:
                continue
            sizes=du(*paths)
        else:
            sizes=du(path,depth=1)
        for label,n in sizes.items():
            if label==path or n<16*MiB or not re.fullmatch(r'/[A-Za-z0-9._/-]{1,65}',label):
                continue
            target[label]=mb(n)
    return target


def capacity():
    # Allow only the system's existing noninteractive permissions for read-only directory totals.
    out=command(['sudo','-n','du','-x','-B1','--max-depth=1','--','/var/lib/docker','/root','/var/lib/mysql','/var/log','/var/lib/postgresql'],partial=True,limit=140)
    return {p:mb(int(n)) for line in out.splitlines() if '\t' in line for n,p in [line.split('\t',1)]
            if p in ['/root','/root/.cache','/root/.npm','/root/backups','/var/lib/mysql','/var/lib/postgresql',
                     '/var/log','/var/log/journal'] or re.fullmatch(r'/var/lib/docker(/[a-z0-9]+)?',p)}


def backup_files():
    out={}
    for path in ['/opt','/var/code','/var/www/ablaki.ru','/var/www/api.ablakin.ru','/var/www/ablakin.ru']:
        totals=collections.defaultdict(list)
        for parent,folders,files in os.walk(path):
            folders[:]=[d for d in folders if d not in ('.git','vendor','node_modules','assets','web','cache','runtime') and not re.fullmatch(r'[0-9a-f]{24,}',d)]
            for f in files:
                p=os.path.join(parent,f)
                try:
                    st=os.lstat(p)
                except OSError:
                    continue
                if st.st_blocks*512 < 2*MiB or not stat.S_ISREG(st.st_mode):
                    continue
                if not re.search(r'\.(?:gz|sql|tar|tgz|xz|zst|zip|dump|bak|backup|bz2|rdb)(?:\.[0-9]+)?$',f,re.I):
                    continue
                group=path
                if path in ['/var/code','/opt'] and parent!=path:
                    item=parent[len(path)+1:].split('/')[0]
                    if re.fullmatch('[A-Za-z0-9_.-]{1,32}',item):
                        group+='/'+item
                totals[group].append((st.st_mtime,st.st_blocks*512))
        for group,items in totals.items():
            out[group]=[len(items),mb(sum(n for t,n in items)),mb(max(items)[1]),int((time.time()-max(items)[0])/86400),
                        mb(sum(n for t,n in items if time.time()-t>30*86400))]
    return out


def mysql_visible():
    return int(os.access('/var/lib/mysql',os.R_OK | os.X_OK))


def runtime_sizes():
    out={}
    for role,root in [('prod','/var/www/api.ablakin.ru'),('test','/var/code/ablaki')]:
        path=root+'/.php-runtime-upgrade'
        if os.path.isdir(path):
            entries=sorted([(di.name,di.path) for di in os.scandir(path) if di.is_dir(follow_symlinks=False) and re.fullmatch(r'[0-9]{8}T[0-9]{6}Z-[0-9]+',di.name)],reverse=True)
            sizes=du(path,depth=1)
            out[role+'php_old']=[mb(sizes.get(p,0)) for d,p in entries][:12]
        for app in ['api','backend','console','frontend','common']:
            directory=root+'/yii2/'+app+'/runtime'
            if not os.path.isdir(directory):
                continue
            totals=collections.Counter()
            for parent,folders,files in os.walk(directory):
                for f in files:
                    try:
                        st=os.lstat(os.path.join(parent,f))
                    except OSError:
                        continue
                    if not stat.S_ISREG(st.st_mode): continue
                    size=st.st_blocks*512
                    age=(time.time()-st.st_mtime)/86400
                    if re.search(r'\.log\.[0-9]+(\.gz)?$',f):
                        totals['logs_rotated']+=size
                        if age>7: totals['logs_rotated_7d']+=size
                        if age>30: totals['logs_rotated_30d']+=size
                    elif f.endswith('.log'):
                        totals['current_logs']+=size
                    elif '/debug' in parent:
                        totals['debug']+=size
                    elif '/cache' in parent:
                        totals['cache']+=size
                    else:
                        totals['other']+=size
            out[role+'_'+app]={k:mb(v) for k,v in totals.items() if v>MiB}
    return out


def db_state():
    result=sql("""SELECT current_setting('wal_level'), coalesce(string_agg(extname, ','),'none') FROM pg_extension WHERE extname<>'plpgsql';
        SELECT c.relname,pg_total_relation_size(c.oid),st.n_tup_upd,st.n_tup_del
        FROM pg_class c JOIN pg_stat_all_tables st ON st.relid=c.oid WHERE c.relkind='r' AND c.relnamespace='public'::regnamespace
        AND c.relreplident<>'f' AND NOT EXISTS (SELECT 1 FROM pg_index i WHERE i.indrelid=c.oid AND (indisprimary OR indisreplident) AND indisvalid) LIMIT 3;
        SELECT 'age',extract(epoch FROM now()-pg_postmaster_start_time())::int,
        pg_wal_lsn_diff(pg_current_wal_lsn(),'0/0'),(SELECT max(pg_relation_size(indexrelid)) FROM pg_index)""")
    need=re.fullmatch('[a-zA-Z0-9_,. |\n-]+',result)
    return result.splitlines() if need else []

def docker_accounting():
    d=json.loads(command(['curl','-fsS','--max-time','110','--unix-socket','/var/run/docker.sock','http://localhost/system/df'],limit=120))
    images,containers,vols=[d.get(k) or [] for k in ('Images','Containers','Volumes')]
    protected=set()
    for path in ['/var/www/api.ablakin.ru','/var/code/ablaki']:
        for f in glob.glob(path+'/.php-runtime-upgrade/*/image-id'):
            if os.path.isfile(f) and not os.path.islink(f):
                with open(f,'r') as fd:
                    ident=fd.read(100).strip()
                if re.fullmatch('sha256:[a-f0-9]{64}',ident):
                    protected.add(ident)
    tags=collections.Counter()
    count=collections.Counter()
    for i in images:
        names=','.join(i.get('RepoTags') or [])
        if i.get('Containers'): continue
        category='rollback' if i['Id'] in protected else 'dangling' if not names or names=='<none>:<none>' else 'pg' if 'postgres' in names else 'ablaki' if 'ablaki' in names else 'other'
        count[category]+=1
        tags[category]+=max(0,i['Size']-max(0,i.get('SharedSize',0)))
    out={'unused_unique':{k:[count[k],mb(n)] for k,n in tags.items()}}
    for v in vols:
        n=v['Name']
        key='test11' if n=='ablaki_postgresdata' else 'prod11' if n=='ablaki-pg-production-data' else 'test16' if n.startswith('ablaki_test16_') else 'old_compose' if n=='apiablakinru_postgresdata' else 'other'
        usage=v.get('UsageData') or {}
        out.setdefault('vol-'+key,[]).append([usage.get('RefCount'),mb(usage.get('Size',0))])
    out['volume_total']=mb(sum((v.get('UsageData') or {}).get('Size',0) for v in vols))
    driver=collections.Counter()
    for name in command(['docker','ps','-a','--format','{{.Names}}']).splitlines():
        info=command(['docker','inspect','--format','{{.HostConfig.LogConfig.Type}}|{{.LogPath}}',name])
        typ,p=info.split('|')
        if typ in ['json-file','local','journald','none','syslog']:
            driver[typ]+=1
        if p and not os.access(p,os.R_OK): driver['inaccessible']+=1
    out['logging']=dict(driver)
    return out



def journal():
    sizes=collections.Counter()
    for folder,_,names in os.walk('/var/log/journal'):
        for name in names:
            if not ('@' in name and name.endswith('.journal')): continue
            st=os.stat(os.path.join(folder,name))
            for age in [0,7,14,21,30,45,60]:
                if (time.time()-st.st_mtime)>86400*age:
                    sizes[str(age)]+=st.st_blocks*512
    return {k:mb(v) for k,v in sizes.items()}


def main():
    report['started']=int(time.time())
    report['root']=space('/')
    collect('db',db_state)
    collect('mysql',mysql_visible)
    collect('journals',journal)
    collect('details',details)
    collect('files',backup_files)
    collect('php',runtime_sizes)
    collect('apt',lambda:{name:mb(os.stat('/var/cache/apt/'+name).st_blocks*512) for name in ['pkgcache.bin','srcpkgcache.bin'] if os.path.isfile('/var/cache/apt/'+name)})
    collect('docker',docker_accounting)
    collect('system',capacity)
    report['finish']=int(time.time())
    collect('lsn_finish',lambda:int(sql("SELECT pg_wal_lsn_diff(pg_current_wal_lsn(),'0/0')")))
    print(json.dumps(report,sort_keys=True))


if __name__=='__main__':
    os.nice(15)
    main()
