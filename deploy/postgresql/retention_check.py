import datetime
import hashlib
import json
import os
from pathlib import Path as P
import re
import shutil
import subprocess as sp
import time
import traceback


def run(*a):
    try:
        p = sp.run(a, stdout=sp.PIPE, stderr=sp.PIPE, timeout=100, universal_newlines=True)
        return p.returncode, p.stdout.strip(), p.stderr.strip()
    except Exception:
        return 127, '', ''


def details(path):
    if not path.exists():
        return None
    return [int(os.access(str(path), os.W_OK)), int(path.stat().st_uid == os.getuid()), int((time.time()-path.stat().st_mtime)/86400), int(path.resolve() == path)]


def check(p):
    for k in ('package.json','package-lock.json','yarn.lock','pnpm-lock.yaml','npm-shrinkwrap.json'):
        f = p/k
        if f.is_file():
            b = f.read_bytes()
            yield [k, hashlib.sha1(('blob %s\0'%len(b)).encode()+b).hexdigest(),hashlib.sha256(b).hexdigest()]


def usage():
    return sum(f.stat().st_blocks * 512 for f in P('/var/log/journal').glob('*/*@*.journal') if time.time()-f.stat().st_mtime>14*86400)


def inspect(host):
    host['old'] = usage()
    rc,out,err=run('sudo','-n','/bin/journalctl','--vacuum-time=14d')
    host['vacuum']=[rc,'password' in err, 'not allowed' in err,usage()]
    for base in ['/opt/ablaki-frontend','/opt/ablaki-frontend-test']:
        r=P(base)/'releases'
        i=P(base)/'incoming'
        from collections import Counter
        host[base]=dict(Counter(tuple(sorted(k.name if k.name in ['frontend-deploy.sh','dist','received.files.sha256','frontend-stage.sh','deploy-version.txt'] else re.sub('[a-f0-9]{40}','sha',k.name) if re.fullmatch('frontend-[0-9a-f]{40}[.a-z0-9]+',k.name) else 'unknown' for k in d.iterdir())).__str__() for d in i.iterdir() if d.is_dir() and len(d.name)==40))
        host[base+'-lock']=details(r/'.deploy.lock')
    stats=json.loads(run('curl','-fsS','--max-time','90','--unix-socket','/var/run/docker.sock','http://localhost/system/df')[1])
    protected=set(f.read_text().strip() for base in ['/var/code/ablaki','/var/www/api.ablakin.ru'] for f in P(base).glob('.php-runtime-upgrade/*/image-id'))
    host['images']={}
    for i in stats['Images']:
        if i.get('RepoTags') or i.get('Containers'): continue
        a=json.loads(run('docker','image','inspect',i['Id'])[1])[0]
        env=set(x.split('=')[0] for x in a['Config'].get('Env') or [])
        host['images'][i['Id'][7:19]]=[round((i['Size']-i['SharedSize'])/1048576,2), i['Id'] in protected,len(i.get('RepoDigests') or []),sorted(env.intersection({'PHP_VERSION','PG_MAJOR','NODE_VERSION','NGINX_VERSION','PYTHON_VERSION','GOLANG_VERSION','JAVA_HOME','REDIS_VERSION','RUST_VERSION','MYSQL_MAJOR','YARN_VERSION','MARIADB_MAJOR'})),len(a['RootFS']['Layers'])]
    host['verify']={}
    for base in ['/var/code/ablaki','/var/www/api.ablakin.ru']:
        b=sorted(P(base).glob('.php-runtime-upgrade/20*'))[-1]
        image=(b/'image-id').read_text().strip()
        assert re.fullmatch('sha256:[a-f0-9]{64}',image)
        assert not (b/'vendor').is_symlink() and (b/'vendor').resolve()==b/'vendor'
        rc,out,err=run('docker','run','--rm','--network=none','--read-only','--cap-drop=ALL','--user','65534:65534','--security-opt=no-new-privileges','--mount','type=bind,src='+str(b/'vendor')+',target=/restore/vendor,readonly','--entrypoint','php',image,'-r','require "/restore/vendor/autoload.php"; if (!class_exists("yii\\\\base\\\\Component")) exit(2); echo PHP_VERSION;')
        host['verify'][base]=[rc, bool(re.fullmatch(r'8\.\d+\.\d+',out)), 'Permission denied' in out+err, 'not found' in out+err]
        host[base+'-check']=run('python3','-B',base+'/deploy/tests/deployed_release_api.py','test' if 'code' in base else 'production',run('git','-C',base,'rev-parse','HEAD')[1])[0]
    host['versions']=[run('docker','exec','--user','postgres',container,'postgres','--version')[1] for container in ['ablaki-pg-production','ablaki_postgres_1']]
    host['end']=os.statvfs('/').f_bavail*os.statvfs('/').f_frsize


os.nice(10)
v=os.statvfs('/')
host={'root':v.f_bavail*v.f_frsize}
try:
    inspect(host)
except Exception as e:
    host['err'] = [type(e).__name__, traceback.extract_tb(e.__traceback__)[-1].lineno]
print(json.dumps(host))
