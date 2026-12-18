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
        p = sp.run(a, stdout=sp.PIPE, stderr=sp.PIPE, timeout=30, universal_newlines=True)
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


def inspect(host):
    host['user'] = os.getuid()
    host['tools'] = {k:shutil.which(k) for k in ['crontab','sudo','journalctl','npm','node','python3','fuser','lsof','flock','ionice']}
    rc, out, err = run('crontab','-l')
    host['cron'] = [rc,len(out.splitlines()),'no crontab' in err,run('systemctl','is-active','cron')[0],run('systemctl','is-active','crond')[0]]
    host['sudo'] = [run('sudo','-n','-l',*a)[0] for a in [('journalctl','--vacuum-time=14d'),('crontab','-l'),('logrotate','--version')]]
    host['journal'] = [details(d) for d in P('/var/log/journal').glob('*') if d.is_dir()]
    host['paths'] = {k:details(P(k)) for k in ['/opt/ablaki-backend','/opt/ablaki-backend/maintenance','/opt/ablaki-frontend/releases','/opt/ablaki-frontend-test/releases','/opt/ablaki-frontend/incoming','/opt/ablaki-frontend-test/incoming','/etc/cron.d','/etc/cron.daily','/var/www/api.ablakin.ru','/var/code/ablaki']}
    host['node'] = {}
    for p in list(P('/opt/ablaki-frontend/releases').glob('pre-automation-*/project'))+[P('/var/code/ablaki-front-source/code')]:
        host['node'][str(p)] = [details(p),details(p/'node_modules'),list(check(p))]
    for b in ['/var/code/ablaki','/var/www/api.ablakin.ru']:
        state = P(b)/'.php-runtime-upgrade'
        host[b] = {'lock':details(state/'upgrade.lock'),'git':run('git','-C',b,'rev-parse','HEAD')[1][:40]}
        for p in state.glob('20*'):
            if not p.is_dir(): continue
            image=(p/'image-id').read_text().strip()
            host[b][p.name]=[details(p),details(p/'vendor'),(p/'vendor/autoload.php').is_file(),(p/'vendor/composer/installed.json').is_file(),run('docker','image','inspect','--format','{{.Id}}',image)[0], sorted(q.name for q in p.iterdir() if q.name in ['vendor','failed-vendor','image-reference','image-id','staged-vendor']),len(list(p.iterdir()))]
        host[b]['logs'] = [[p.name,details(p.parent),details(p)] for p in P(b).glob('yii2/*/runtime/logs/*.log.*') if re.fullmatch(r'[-\w.]+\.log\.[0-9]+(?:\.gz)?',p.name) and details(p)[2]>=30]
    host['images'] = []
    for image in sorted(set(run('docker','image','ls','--filter','dangling=true','--no-trunc','-q')[1].split())):
        a = json.loads(run('docker','image','inspect',image)[1])[0]
        labels = (a.get('Config') or {}).get('Labels') or {}
        project = labels.get('com.docker.compose.project','')
        host['images'].append([image, a['Created'][:10],len(a.get('RepoTags') or []),len(a.get('RepoDigests') or []),project if project.startswith('ablaki') else bool(project), (a.get('Config') or {}).get('WorkingDir') in ['/web','/web/yii2'], int(a['Size']/1048576), len(labels)])
    host['php'] = run('python3','--version')[1]
    host['tz'] = time.strftime('%z')


os.nice(10)
v=os.statvfs('/')
host={'root':v.f_bavail*v.f_frsize}
try:
    inspect(host)
except Exception as e:
    host['err'] = [type(e).__name__, traceback.extract_tb(e.__traceback__)[-1].lineno]
print(json.dumps(host))
