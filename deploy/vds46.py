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

import hashlib,fcntl,stat,sys,time
def require(ok):
    if not ok: raise ValueError('release guard')
def digest(path):
    h=hashlib.sha256()
    with path.open('rb') as f:
        for b in iter(lambda:f.read(131072),b''): h.update(b)
    return h.hexdigest()
def regular(p):
    return not p.is_symlink() and p.is_file() and p.stat().st_nlink==1 and not os.path.ismount(str(p))
def folder(p):
    return not p.is_symlink() and p.is_dir() and not os.path.ismount(str(p)) and p.resolve()==p
def sha(p):
    require(regular(p) and p.stat().st_size<=41)
    s=p.read_text().strip()
    require(re.fullmatch('[a-f0-9]{40}',s))
    return s
def fingerprint(a):
    return hashlib.sha256(json.dumps(a,sort_keys=True).encode()).hexdigest().translate(str.maketrans('0123456789','ghijklmnop'))
def current():
    for repo,want in [('/var/www/api.ablakin.ru','f96bb72d6c600f32ca772ed0eb6e4dcf3579de4c'),('/var/code/ablaki','27cf59a2230bdf9b16a6eca831bf8648b49f1695')]:
        require(run('git','-C',repo,'-c','safe.directory='+repo,'rev-parse','HEAD')==want)
    active=['apiablakinru_php_1','apiablakinru_nginx_1','ablaki-pg-production','ablaki_php_1','ablaki_nginx_1','ablaki_postgres_1']
    active+=['ablaki-world-'+kind+'-'+env for kind in ('worker','socket') for env in ('production','test')]
    slots=inspect('container',active,'{{.Id}}|{{.Image}}|{{.State.Running}}')
    require(len(slots)==10 and all(x[2]=='true' for x in slots))
    require(sha(Path('/var/code/ablaki-front/deploy-version.txt'))=='d25d515a8fbb79e093b47a8bb7578520d13bc35b')
    require(sha(Path('/var/www/ablakin.ru/deploy-version.txt'))=='806ce0644655de73fb1f4ef9cc8243a9c1c71265')
    return slots
def removable_images():
    keep=['ablaki-world-socket-test','ablaki-world-socket-production']
    used=set(docker('ps','-aq','--no-trunc').split())
    attached=set(r[0] for r in inspect('container',sorted(used),'{{.Image}}'))
    ids=sorted(set(docker('image','ls','-q','--no-trunc').split()))
    rows=inspect('image',ids,'{{.Id}}|{{json .RootFS.Layers}}|{{if .Config}}{{.Config.WorkingDir}}|{{json .Config.Entrypoint}}{{else}}|null{{end}}|{{json .RepoTags}}|{{json .RepoDigests}}')
    layers={r[0]:json.loads(r[1]) for r in rows}
    bases={docker('inspect','-f','{{.Image}}',n):n for n in keep}
    for i,n in bases.items():
        require(docker('image','inspect','-f','{{.Id}}',n+':latest')==i and i in attached)
    selected=[]
    for i,l,wd,ent,tags,digests in rows:
        if i in attached or json.loads(tags) or json.loads(digests):continue
        if wd!='/opt/ablaki-realtime' or json.loads(ent)!=['/usr/local/bin/node','world-socket.mjs']:continue
        if i[7:19] not in ('424319518e09','a17604f59f08','e7b86924dc06','eb512ae8da56','f5d83386fa65','fc4b8fe29fb2'):continue
        if not any(len(layers[i])==len(layers[b]) and layers[i][:-3]==layers[b][:-3] for b in bases):continue
        selected.append(i)
    return sorted(selected)
def empty_container():
    n='ablaki-production_nginx_1'
    if not docker('ps','-aq','--filter','name=^/'+n+'$'):return []
    form='{{.Id}}|{{.State.Status}}|{{.State.StartedAt}}|{{index .Config.Labels "com.docker.compose.project"}}|{{index .Config.Labels "com.docker.compose.service"}}|{{.Image}}|{{range .Mounts}}{{.Type}},{{end}}|{{.SizeRw}}'
    i,status,start,proj,svc,img,mts,rw=inspect('container',[n],form,['--size'])[0]
    if i.startswith('5640352e3466') and status=='created' and start.startswith('0001-') and proj=='ablaki-production' and svc=='nginx' and img==docker('inspect','-f','{{.Image}}','apiablakinru_nginx_1') and mts=='bind,bind,bind,' and rw=='0' and not docker('diff',i):return [i]
    return []
def members(p):
    require(folder(p) and folder(p/'assets'))
    req={'index.html','deploy-version.txt','favicon.svg','ablakin-fire-logo.png'}
    names={f.name for f in p.iterdir()}
    require({'index.html','assets','deploy-version.txt'}<=names<=req|{'assets'})
    files=[f for f in p.iterdir() if f.name!='assets']+list((p/'assets').iterdir())
    require(all(regular(f) and re.fullmatch(r'[a-zA-Z0-9_.@-]+\.(?:js|css|webp|png|svg|woff2?|ttf|txt|html|jpg)',f.name) for f in files))
    return files
def bundles():
    base=Path('/opt/ablaki-frontend-test'); r=base/'releases'; inc=base/'incoming'
    require(folder(base) and folder(r) and folder(inc))
    latest=sha(r/'.current')
    require(latest=='d25d515a8fbb79e093b47a8bb7578520d13bc35b')
    keep=[latest]
    for n in range(2):keep.append(sha(r/(keep[-1]+'.previous')))
    for k in keep:require(sha(r/k/'deploy-version.txt')==k and sha(r/(k+'.ready'))==k)
    possible=sorted([p for p in r.iterdir() if re.fullmatch('[a-f0-9]{40}',p.name) and p.name not in keep])
    plan=[]; allowed={
        '0b627d7fb686e7602ad3c07d6c16d00a645952ae1cb70d3081be0687e47d5122',
        '15caa843043e5d866d3a3ae9f091361e62977ff76a55a7f9179b74ce874e855d',
        '29f296ce429f7d2941d9a8fee086fb7077660b675fc91d461e94a6859f6007ce',
        '3cd88a6558add6780ea09bc73c3fee4e550dea0a3b4d171f9b4aac1ef0bc8f9e',
        '539eb8d716098ddafd0f082bd87931b37bb01757d76b9efc96bf890f103444c4',
        '53c89ec3c5eb70461ee94491759a4e005da28d53ab934307be4f572a7616d1f2',
        '59ff8132aa18a83a066e0a644dbb2976de12a454e7b7d4684e7abcbeaa1f02b7',
        '67427616827494c63d483bb3a8b6147ef7f54e391bd2c00de442f3f3e94db97c',
        '7443ca4fd04acacdafc4ebaa38c52cbd5c91df8ff4a0f9712f179be7ca86cb52',
        '77de2c403f6eca0d9282c0820c3c9af85618978781fdf9124fa244338696af90',
        '99763c4a22ed06bb5b2b11b2b289c4d0f3d8180bff9921950495254268efc0f3',
        '99e1124a7fe200333c81c2100d12d52ba730ba00163048e0beaf875dee61b05d',
        'b17d256947f2209c275e013abd8a29acb9bf9ddd4b7659866aff8c7f3542d597',
        'e3beb3664a251315b9f4ef215fe9cd92becd4e02a44b1ea6c1afd2e6ad3fe528'}; skip=collections.Counter(); total=0; hashes=[]
    for p in possible:
        k=p.name; stage='markers'
        try:
            ready=r/(k+'.ready');prev=r/(k+'.previous')
            require(folder(p) and sha(ready)==k and sha(p/'deploy-version.txt')==k)
            require(ready.stat().st_mtime<(r/(latest+'.ready')).stat().st_mtime)
            files=[ready]
            if prev.exists():sha(prev); files.append(prev)
            stage='release'; fs=members(p)
            d=inc/k; stage='incoming'
            require(folder(d))
            names={f.name for f in d.iterdir()}
            mt='frontend-'+k+'.tar.gz.files.sha256'
            for name in names:skip['kind_'+(name if name in ('dist','received.files.sha256','frontend-deploy.sh','frontend-stage.sh') else 'ci' if name==mt else 'unknown')]+=1
            require(names-{'frontend-deploy.sh','frontend-stage.sh'}=={'dist','received.files.sha256',mt})
            stage='manifest'
            require(all(regular(f) for f in d.iterdir() if f.name!='dist'))
            require(digest(d/mt)==digest(d/'received.files.sha256'))
            require(all(digest(d/script) in allowed for script in names if script.endswith('.sh')))
            stage='match'
            bins=members(d/'dist')
            checks=lambda root,entries:''.join(h+'  ./'+n+'\n' for n,h in sorted((str(f.relative_to(root)),digest(f)) for f in entries))
            require(checks(p,fs)==(d/mt).read_text()==checks(d/'dist',bins))
            paths=files+fs+bins+[f for f in d.iterdir() if f.name!='dist']
            size=sum(f.stat().st_blocks*512 for f in paths)
            total+=size
            plan.append((k,paths,[p/'assets',p,d/'dist'/'assets',d/'dist',d]))
            hashes.append((k,digest(d/mt)))
        except (ValueError,OSError):skip[stage]+=1
    report('verified_test',[len(keep),len(possible),len(plan),total,skip])
    return plan,hashes
def preview():
    os.nice(15)
    locks=[]
    for name in ['yii2/common/runtime/financial-maintenance/operator.lock','/opt/ablaki-backend/world-socket.lock','/opt/ablaki-backend-test/world-socket.lock','/opt/ablaki-frontend-test/releases/.deploy.lock']:
        f=open(name,'rb')
        locks.append(f)
        fcntl.flock(f,fcntl.LOCK_EX|fcntl.LOCK_NB)
    slots=current();imgs=removable_images();ct=empty_container()
    plan,hashes=bundles()
    report('plan',[len(imgs),len(ct),len(plan),fingerprint([slots,imgs,ct,hashes])])
    report('fs',fs())
    if len(sys.argv)==1:return
    require(sys.argv[1:]==['apply','fldjokfcgdankpianjbgbhpfakgpahkkkpphfefabhllfjcflhhkjgcdncmackdb'])
    require(fingerprint([slots,imgs,ct,hashes])==sys.argv[2] and (len(imgs),len(ct),len(plan))==(6,1,94))
    require(int(time.time())<1798750800)
    require(current()==slots and removable_images()==imgs and empty_container()==ct)
    # Only enumerated, checksum-matched generated files. Never traverse an
    # unknown entry, a symlink, a volume or a live web root during removal.
    root=Path('/opt/ablaki-frontend-test')
    snapshot=set(docker('volume','ls','-q').split())
    initial=fs()['prod'][2]
    removed=0
    for k,files,dirs in plan:
        require(sha(root/'releases'/'.current')=='d25d515a8fbb79e093b47a8bb7578520d13bc35b')
        require(all(folder(d) and root in d.parents for d in dirs))
        require(all(regular(f) and f.resolve()==f and root in f.parents for f in files))
        for f in files:
            removed+=f.stat().st_blocks*512
            f.unlink()
        for d in dirs:d.rmdir()
    report('old_static_removed',[len(plan),removed])
    for ident in imgs:
        require(ident in removable_images() and re.fullmatch('sha256:[0-9a-f]{64}',ident))
        docker('image','rm','--no-prune',ident)
    report('old_untagged_gateways',len(imgs))
    require(empty_container()==ct)
    docker('container','rm',ct[0])
    report('never_started_empty_nginx',1)
    require(snapshot==set(docker('volume','ls','-q').split()) and current()==slots)
    require(not removable_images() and not empty_container() and not bundles()[0])
    report('freed_bytes',[initial,fs()['prod'][2]])
    report('fs_after',fs())

try:preview()
except Exception as ex:
    import traceback
    report('stop',[type(ex).__name__,[f.lineno for f in traceback.extract_tb(ex.__traceback__) if f.filename=='<stdin>']])
    raise SystemExit(1)
