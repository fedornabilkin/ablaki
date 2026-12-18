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


def db():
    rs=sql("""SELECT current_setting('server_version_num'),pg_database_size(current_database()),
       (SELECT sum(pg_database_size(datname)) FROM pg_database),
       (SELECT count(*) FROM pg_database WHERE NOT datistemplate AND datname NOT IN ('postgres',current_database())),
       pg_size_bytes(current_setting('max_wal_size')),pg_size_bytes(current_setting('min_wal_size')),
       (current_setting('wal_level')='logical')::int,(current_setting('archive_mode')='on')::int,
       (SELECT count(*) FROM pg_replication_slots), (SELECT count(*) FROM pg_tablespace WHERE spcname NOT IN ('pg_default','pg_global')),
       pg_is_in_recovery()::int,(SELECT count(*) FROM pg_prepared_xacts),
       (SELECT count(*) FROM pg_stat_activity WHERE xact_start < now()-interval '10 minutes'),
       (SELECT count(*) FROM pg_largeobject_metadata),
       (SELECT count(*) FROM pg_extension WHERE extname<>'plpgsql');
       SELECT count(*),sum(pg_table_size(oid)),sum(pg_indexes_size(oid)),max(pg_table_size(oid)),
       max(pg_indexes_size(oid)),sum(pg_total_relation_size(oid)),
       count(*) FILTER(WHERE NOT relhasindex),count(*) FILTER(WHERE relpersistence='u')
       FROM pg_class WHERE relkind IN ('r','m') AND relnamespace='public'::regnamespace;
       SELECT count(*) FROM pg_class c WHERE c.relkind='r' AND c.relnamespace='public'::regnamespace
       AND c.relreplident<>'f' AND NOT EXISTS (SELECT 1 FROM pg_index i WHERE i.indrelid=c.oid AND (indisprimary OR indisreplident) AND indisvalid)""")
    vals=[int(x) for x in rs.replace('\n','|').split('|')]
    keys='version db cluster extraDB maxWAL minWAL logical archive slots custom_ts recovery prepared old_tx lo ext tables data indexes maxdata maxidx public_total no_idx unlogged no_replica_key'.split()
    return {k:(mb(v) if k in 'db cluster maxWAL minWAL data indexes maxdata maxidx public_total'.split() else v) for k,v in zip(keys,vals)}


def du(*paths,depth=0):
    out=command(['du','-x','-B1','--max-depth='+str(depth),'--null','--',*paths],limit=150,partial=True)
    return {p:int(v) for part in out.split('\x00') if '\t' in part for v,p in [part.split('\t',1)]}


def group(d,paths):
    return {p:mb(d[p]) for p in paths.split() if p in d}


def root_dirs():
    d=du('/',depth=4)
    roots='/ /usr /usr/local /usr/lib /usr/share /var /var/tmp /var/www /var/backups /var/cache /var/cache/apt /var/cache/apt/archives /var/log /var/log/journal /var/log/nginx /var/log/mysql /var/log/postgresql /var/lib /var/lib/apt /var/lib/mysql /var/lib/postgresql /var/lib/docker /var/lib/docker/containers /var/lib/docker/overlay2 /var/lib/docker/volumes /var/lib/docker/buildkit /var/lib/docker/image /var/lib/snapd /var/lib/containerd /var/crash /root /root/.cache /root/.npm /root/.composer /home /boot /etc /opt /srv /tmp /backup /backups /var/backup /var/www/api.ablakin.ru /var/www/ablaki.ru /var/www/ablakin.ru /var/code /var/code/ablaki /opt/ablaki-backend /opt/ablaki-backend-test /opt/ablaki-backend-test/postgresql16 /opt/ablaki-backend/postgresql /var/www/api.ablakin.ru/yii2 /var/www/ablaki.ru/.git /var/www/api.ablakin.ru/.git /var/code/ablaki/.git /var/code/ablaki/yii2 /root/backups /root/backup /var/archives /var/lib/redis /var/lib/systemd /var/spool /snap /data /mnt /media'
    for parent in ['/','/var','/var/lib','/var/www','/opt','/home','/root','/var/log','/var/backups','/var/code','/srv','/usr','/opt/ablaki-backend','/opt/ablaki-backend-test']:
        unknown=sorted((mb(n) for path,n in d.items() if os.path.dirname(path)==parent and path!=parent and path not in roots.split() and n>20*MiB),reverse=True)
        if unknown:
            report['other'+parent]=unknown[:8]
    return group(d,roots)


def ages(path):
    now=time.time()
    totals=collections.Counter()
    for directory, _, names in os.walk(path):
        for name in names:
            try:
                st=os.lstat(os.path.join(directory,name))
                if not stat.S_ISREG(st.st_mode):
                    continue
            except OSError:
                continue
            days=(now-st.st_mtime)/86400
            if '/journal/' in directory or name.endswith(('.journal','.journal~')):
                category='arch_journal' if '@' in name or name.endswith('~') else 'journal'
            elif re.search(r'\.\d+(\.gz)?$|\.(?:gz|xz|bz2|old|zst)$',name):
                category='rotated'
            elif name.endswith('.deb'):
                category='deb'
            else:
                category='other'
            for cut in [0,7,30,90]:
                if days>=cut:
                    totals[category+str(cut)] += st.st_blocks*512
    return {k:mb(v) for k,v in totals.items()}


def files():
    totals=collections.Counter()
    for path in ['/','/var','/var/www','/root','/home','/opt','/srv','/var/backups','/var/backup','/backup','/backups','/root/backup','/root/backups','/tmp']:
        if not os.path.isdir(path):
            continue
        try:
            entries=list(os.scandir(path))
        except OSError:
            continue
        for f in entries:
            if not f.is_file(follow_symlinks=False):
                continue
            st=f.stat()
            kind='archive' if re.search(r'\.(?:gz|sql|tgz|zip|xz|zst|dump|tar|bz2|bak|backup)$',f.name) else 'swap' if 'swap' in f.name else 'other'
            totals[path+'-'+kind]+=st.st_blocks*512
    return {k:mb(v) for k,v in totals.items() if v>MiB}


def deleted_files():
    seen={}
    for path in glob.glob('/proc/[0-9]*/fd/*'):
        try:
            st=os.stat(path)
            if not st.st_nlink and stat.S_ISREG(st.st_mode) and st.st_dev==os.stat('/').st_dev:
                seen[(st.st_dev,st.st_ino)]=st.st_blocks*512
        except OSError:
            continue
    return mb(sum(seen.values()))


def nbytes(items):
    return mb(sum(v.get('Size',0) or 0 for v in items))


def system_df():
    d=json.loads(command(['curl','-fsS','--max-time','110','--unix-socket','/var/run/docker.sock','http://localhost/system/df'],limit=120))
    images,containers,vols,build=[d.get(k) or [] for k in ('Images','Containers','Volumes','BuildCache')]
    dangling=[i for i in images if not i['Containers'] and not any('<none>' not in t for t in (i.get('RepoTags') or []))]
    def unique(items):
        return mb(sum(max(0,i['Size']-max(0,i.get('SharedSize',0))) for i in items))
    cache=[v for v in build if not v.get('Shared') and not v.get('InUse')]
    misc=[v for v in vols if (v.get('UsageData') or {}).get('RefCount')==0]
    meta=dict(images=len(images),layers=mb(d['LayersSize']),unusedimages=sum(not i['Containers'] for i in images),
              unusedunique=unique([i for i in images if not i['Containers']]),dangling=len(dangling),dangling_unique=unique(dangling),
              totalcontainers=len(containers), stoppedrw=mb(sum(i.get('SizeRw',0) or 0 for i in containers if i.get('State')=='exited')),
              rw=mb(sum(i.get('SizeRw',0) or 0 for i in containers)),volumes=len(vols),unusedvol=len(misc),
              unusedvolsize=mb(sum(v['UsageData']['Size'] for v in misc)),build_records=len(build),build_all=nbytes(build),
              build_private=nbytes([v for v in build if not v.get('Shared')]),build_unshared_idle=nbytes(cache))
    for day in [1,3,7,14,30,60]:
        cutoff=(datetime.datetime.utcnow()-datetime.timedelta(days=day)).isoformat()[:19]
        meta['cache'+str(day)]=nbytes([v for v in cache if (v.get('LastUsedAt') or v.get('CreatedAt') or 'z')[:19]<cutoff])
        meta['dangling'+str(day)]=unique([v for v in dangling if v['Created'] < time.time()-day*86400])
    return meta


def volumes():
    base=command(['docker','info','--format','{{.DockerRootDir}}'])
    report['docker_drive']=space(base)
    totals=collections.Counter()
    alive=set(command(['docker','ps','--format','{{.Names}}']).splitlines())
    report['test_running']=int(test in alive)
    prodvol='ablaki-pg-production-data'
    known={'ablaki_postgresdata':'test11',prodvol:'prod11','apiablakinru_postgresdata':'old_compose'}
    name=command(['docker','inspect','--format','{{range .Mounts}}{{if eq .Destination "/var/lib/postgresql/data"}}{{.Name}}{{end}}{{end}}',primary])
    report['production_expected_mount']=int(name==prodvol)
    if test in alive:
        vol=command(['docker','inspect','--format','{{range .Mounts}}{{if eq .Destination "/data/postgres"}}{{.Name}}{{end}}{{end}}',test])
        known[vol]='test16'
    sizes=du(base+'/volumes',depth=1)
    for path,b in sizes.items():
        if path==base+'/volumes': continue
        category=known.get(os.path.basename(path),'other')
        totals[category]+=b
    return {k:mb(v) for k,v in totals.items()}


def logs():
    totals=collections.Counter()
    names=command(['docker','ps','-a','--format','{{.Names}}']).splitlines()
    for name in names:
        data=command(['docker','inspect','--format','{{.LogPath}}|{{.HostConfig.LogConfig.Type}}|{{index .HostConfig.LogConfig.Config "max-size"}}',name])
        path,typ,maximum=data.split('|')
        if typ!='json-file' or not path:
            continue
        n=0
        for f in glob.glob(path+'*'):
            try:
                n+=os.stat(f).st_blocks*512
            except OSError:
                continue
        if not maximum:
            totals['uncapped']+=n
        typ='worker' if 'worker' in name else 'socket' if 'socket' in name else 'pg' if 'postgres' in name or name==primary else 'php' if 'php' in name else 'nginx' if 'nginx' in name else 'other'
        category='prod' if 'production' in name or 'apiablakinru' in name else 'test' if 'test' in name or name.startswith('ablaki_') else 'other'
        totals[category+'_'+typ]+=n
    return {k:mb(v) for k,v in totals.items()}


def apps():
    totals=collections.Counter()
    for label,base in [('prod','/var/www/api.ablakin.ru'),('test','/var/code/ablaki')]:
        paths=[base+'/'+s for s in ['.git','yii2/vendor','yii2/api/runtime','yii2/backend/runtime','yii2/console/runtime','yii2/frontend/runtime','yii2/common/runtime','yii2/api/web/assets','yii2/backend/web/assets','yii2/frontend/web/assets','.php-runtime-upgrade']]
        for path,n in du(*[p for p in paths if os.path.isdir(p)]).items():
            totals[label+path[len(base):]]+=n
    return {k:mb(v) for k,v in totals.items()}


def basic():
    report['started']=int(time.time())
    report['root']=space('/')
    for label,path in [('opt','/opt'),('apps','/var/www'),('rootfs','/var/lib/docker')]:
        if os.path.isdir(path):
            report[label+'_samefs']=int(os.stat(path).st_dev==os.stat('/').st_dev)
    report['privileged_stats']=int(os.geteuid()==0)
    collect('db',db)
    collect('WAL',lambda:mb(int(sql('SELECT sum(size) FROM pg_ls_waldir()'))))
    collect('lsn',lambda:int(sql("SELECT pg_wal_lsn_diff(pg_current_wal_lsn(),'0/0')")))
    collect('volumes',volumes)
    collect('dirs',root_dirs)
    collect('files',files)
    collect('logs',ages,'/var/log')
    collect('apt',ages,'/var/cache/apt/archives')
    collect('deleted',deleted_files)
    collect('apps',apps)
    collect('docker_logs',logs)
    collect('docker',system_df)
    report['finish']=int(time.time())
    report['remaining']=space('/')['avail']
    print(json.dumps(report,sort_keys=True))


if __name__=='__main__':
    os.nice(15)
    basic()
