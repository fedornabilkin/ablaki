"""Read-only checks after VDS housekeeping."""
import hashlib
import json
import os
from pathlib import Path
import re
import subprocess as sp
import time
import traceback


def command(*args, **kwargs):
    return sp.check_output(args, stderr=sp.PIPE, timeout=110, **kwargs).strip()


def disk():
    stat = os.statvfs('/')
    return dict(total=stat.f_blocks * stat.f_frsize, used=(stat.f_blocks - stat.f_bfree) * stat.f_frsize,
                avail=stat.f_bavail * stat.f_frsize, reserved=(stat.f_bfree - stat.f_bavail) * stat.f_frsize)


def service(target, repo, commit):
    command('python3', '-B', 'deploy/tests/deployed_release_api.py', target, commit, cwd=repo)
    return True


def web(prod):
    base = Path('/opt/ablaki-frontend' if prod else '/opt/ablaki-frontend-test') / 'releases'
    root = Path('/var/www/ablakin.ru' if prod else '/var/code/ablaki-front')
    current = (base / '.current').read_text().strip()
    if not re.fullmatch('[a-f0-9]{40}',current):
        return False
    url = 'https://ablakin.ru' if prod else 'http://127.0.0.1:3181'
    def fetch(uri):
        opts = ['--resolve','ablakin.ru:443:127.0.0.1'] if prod else []
        return command('curl', '-fsS', '--max-time', '10', '--noproxy', '*', *opts, url+uri)
    if current.encode() != fetch('/deploy-version.txt') or (root / 'deploy-version.txt').read_text().strip() != current:
        return False
    js = re.search(rb'src="(/assets/[A-Za-z0-9._/-]+\.js)"',fetch('/')).group(1).decode()
    if '..' in js:
        return False
    return (base / current / js[1:]).read_bytes().strip() == fetch(js) == (root / js[1:]).read_bytes().strip()



folder=Path('/opt/ablaki-backend/maintenance/recovery-20261218')
report={'root':disk(),'time':int(time.time()),'compressed':[]}
for p in folder.rglob('*.tar.gz'):
    report['compressed'].append([p.name if p.name in ['php-rollback.tar.gz','node_modules.tar.gz','vendor.tar.gz'] else 'other',p.stat().st_blocks*512,int(p.with_name(p.name+'.sha256').exists())])
report['pending']=[(p.stat().st_blocks*512,int(p.stat().st_mtime)) for p in folder.glob('tmp*/tree.tar.gz')]
report['left']=[len(list(Path('/opt/ablaki-frontend/releases').glob('pre-automation-*/code/node_modules'))),len(list(Path('/opt/ablaki-backend/releases').glob('*/vendor'))),int(Path('/opt/vsqr-frontend/releases/pre-automation-20260905T104831Z').is_dir())]
for key,flag in [('production',True),('test',False)]:
    try:
        report[key]=web(flag)
    except Exception:
        report[key]=False
print(json.dumps(report))
