"""Read-only sizing. No config values, file names or private records leave the host."""
import datetime,json,os,re,shutil,subprocess,collections
from pathlib import Path
def run(*cmd):
    return subprocess.check_output(cmd,stderr=subprocess.DEVNULL,timeout=70).decode().strip()
def report(k,v):
    print('VDS46',k,json.dumps(v,sort_keys=True,separators=(',',':')),flush=True)
def docker(*a):return run('docker',*a)
def inspect(kind,ids,form,extra=[]):
    rows=[]
    for start in range(0,len(ids),30):
        lines=docker(kind,'inspect',*extra,'-f',form,*ids[start:start+30])
        rows.extend(line.split('|') for line in lines.splitlines())
    return rows
def fs():
    out={}
    for k,p in [('prod','/var/www/api.ablakin.ru'),('test','/var/code/ablaki'),('docker',docker('info','-f','{{.DockerRootDir}}')),('tmp','/tmp')]:
        try:
            usage=shutil.disk_usage(p)
            out[k]=[os.stat(p).st_dev,usage.total,usage.free,os.statvfs(p).f_favail]
        except OSError:out[k]=None
    for k,name in [('pg_prod','ablaki-pg-production'),('pg_test','ablaki_postgres_1')]:
        out[k]=[int(x)*1024 for x in docker('exec','--user','postgres',name,'sh','-ec','df -Pk "$PGDATA" | tail -1').split()[1:4]]
    out['availableKiB']=int(re.search(r'MemAvailable:\s+(\d+)',Path('/proc/meminfo').read_text())[1])
    return out
def main():
    report('fs',fs())
    report('revisions',[run('git','-C',p,'-c','safe.directory='+p,'rev-parse','HEAD') for p in ['/var/www/api.ablakin.ru','/var/code/ablaki']])
    groups=collections.Counter()
    allids=docker('ps','-aq','--no-trunc').split()
    form='{{.Name}}|{{.Image}}|{{.State.Status}}|{{index .Config.Labels "com.docker.compose.project"}}|{{index .Config.Labels "com.docker.compose.service"}}|{{index .Config.Labels "com.docker.compose.oneoff"}}|{{range .Mounts}}{{.Type}},{{end}}|{{.SizeRw}}|{{.State.ExitCode}}'
    apps=set()
    for name,img,status,project,service,once,mounts,size,exitcode in inspect('container',allids,form,['--size']):
        if project in ('ablaki','apiablakinru') or name.startswith(('/ablaki-','/ablaki_','/apiablakinru_')):
            apps.add(img)
            name=re.sub('[a-f0-9]{10,}', 'hash',name[1:])
            name=name if re.fullmatch('(ablaki|apiablakinru)[a-z0-9_-]{1,65}',name) else 'custom'
            if project not in ('ablaki','apiablakinru'):project='other'
            if service not in ('php','nginx','composer','postgres','redis'):service='other'
            key=(name,project,service,once,status,img[7:19],mounts.count('bind'),mounts.count('volume'),exitcode)
            groups[key]+=1
            groups[key+('rw',)]+=int(size or '0')
        else:groups[('other',status)]+=1
    for k,num in groups.items():
        if k[-1]!='rw':report('container',list(k)+[num,groups[k+('rw',)]])
    used=set(docker('ps','-aq','--no-trunc').split())
    byimage=set(x[0] for x in inspect('container',sorted(used),'{{.Image}}'))
    imageids=sorted(set(docker('image','ls','-q','--no-trunc').split()))
    counts=collections.Counter()
    report('image_count',len(imageids))
    form='{{.Id}}|{{.Size}}|{{json .RepoTags}}|{{if .Config}}{{.Config.WorkingDir}}|{{json .Config.Entrypoint}}{{else}}|null{{end}}|{{len .RootFS.Layers}}'
    for ident,size,tags,wd,entry,nlayers in inspect('image',imageids,form):
        tags=json.loads(tags) or []
        safe=[s for s in tags if re.fullmatch(r'(?:ablaki|apiablakinru|postgres|nginx|php|composer)[a-z0-9_.:-]{1,65}',s)]
        socket=wd=='/opt/ablaki-realtime' and json.loads(entry)==['/usr/local/bin/node','world-socket.mjs']
        if ident in apps or safe:
            report('image',[ident[7:19],int(size),safe,len(tags),ident in byimage,int(socket),int(nlayers)])
        else:counts[('socket' if socket else 'untagged' if not tags else 'other')+('_used' if ident in byimage else '_free')]+=1
    report('unclassified',counts)
    names=docker('volume','ls','-q').split()
    report('volumes',[len(names),len([n for n in names if n.startswith('ablaki-yard-z-pg16-')])])
    for row in docker('system','df').splitlines()[1:]:
        if re.fullmatch('[a-zA-Z0-9% .()_-]+',row):report('space',' '.join(row.split()))
    for label,p in [('test','/var/code/ablaki'),('prod','/var/www/api.ablakin.ru'),('releases','/opt/ablaki-frontend'),('releases-test','/opt/ablaki-frontend-test'),('pg16','/opt/ablaki-backend/postgresql')]:
        try:report('dir_kib',[label,int(run('nice','-n','17','du','-skx',p).split()[0])])
        except Exception:pass
    for row in docker('system','df','-v').splitlines():
        a=row.split()
        if len(a)==3 and a[1].isdigit() and re.fullmatch('[0-9.]+[kMGT]?B',a[2]) and a[0].startswith(('ablaki','apiablakinru')):
            label=re.sub('[a-f0-9]{8,}','hash',a[0])
            if re.fullmatch('[a-z0-9_-]{1,80}',label):report('volume',[label,a[1],a[2]])
def detail():
    target=Path('/opt/ablaki-frontend-test')
    releases=target/'releases'
    try:
        for folder in [target,releases,target/'incoming']:
            if folder.is_dir():
                counts=collections.Counter()
                for p in folder.iterdir():
                    kind=re.sub('[0-9a-f]{40}','sha',p.name)
                    counts[kind if re.fullmatch(r'(sha|releases|incoming|[.]current|[.]deploy[.]lock|sha[.](?:ready|previous))',kind) else 'other']+=1
                report('test_layout',[folder.name,counts])
        current=(releases/'.current').read_text().strip()
        report('test_state',[current=='d25d515a8fbb79e093b47a8bb7578520d13bc35b',os.access(str(releases),os.W_OK)])
        for folder in (releases/current,target/'incoming'/current):
            if folder.is_dir():
                report('dist_structure',[len(list(folder.iterdir())),[p.name for p in folder.iterdir() if p.name in ('assets','index.html','dist','deploy-version.txt','ablakin-fire-logo.png','favicon.svg')]])
    except Exception as e:report('no_access',type(e).__name__)
    form='{{.Id}}|{{json .RootFS.Layers}}|{{.Size}}|{{.Created}}|{{if .Config}}{{.Config.WorkingDir}}|{{json .Config.Entrypoint}}{{else}}|null{{end}}|{{json .RepoTags}}|{{json .RepoDigests}}'
    ids=sorted(set(docker('image','ls','-q','--no-trunc').split()))
    table=inspect('image',ids,form)
    owners={k:docker('inspect','-f','{{.Image}}',n) for k,n in [('test','ablaki_php_1'),('prod','apiablakinru_php_1')]}
    layer={row[0]:json.loads(row[1]) for row in table}
    for ident,layers,size,when,wd,ent,tags,digests in table:
        if wd!='/opt/ablaki-realtime' or json.loads(ent)!=['/usr/local/bin/node','world-socket.mjs']:continue
        bases=[k for k,i in owners.items() if layer[ident][:len(layer[i])]==layer[i]]
        report('gateway',[ident[7:19],bases,int(size),when[:16],bool(json.loads(tags)),bool(json.loads(digests)),len(layer[ident])])
    for n in ['ablaki-production_nginx_1','ablaki-production_composer_1','ablaki_composer_1']:
        try:
            form='{{.State.Status}}|{{.State.FinishedAt}}|{{index .Config.Labels "com.docker.compose.project"}}|{{.HostConfig.RestartPolicy.Name}}|{{range .Mounts}}{{.Source}},{{end}}|{{.LogPath}}|{{.Id}}'
            st,when,project,restart,mounts,logpath,cid=inspect('container',[n],form)[0]
            paths=mounts.strip(',').split(',')
            report('stopped',[n,st,when[:16],project=='ablaki-production',restart,all(x.startswith('/var/www/api.ablakin.ru/') for x in paths),os.access(logpath,os.R_OK),cid[:12],len(docker('diff',n).splitlines())])
        except Exception as e:report('inspect_stop',type(e).__name__)

try:detail()
except Exception as ex:
    import traceback
    report('unavailable',[type(ex).__name__,traceback.extract_tb(ex.__traceback__)[1].lineno])
    raise SystemExit(1)
