#!/usr/bin/env python3
"""Install the reviewed retention job in the deployment user's crontab."""
import hashlib
import json
import os
from pathlib import Path
import subprocess as sp
import tempfile
import traceback

HOME = Path('/opt/ablaki-backend/maintenance')
SCRIPT = HOME / 'rotate.py'
COMMAND = ['/usr/bin/ionice', '-c3', '/usr/bin/python3', '-IB', str(SCRIPT), '--apply']
JOB = ('37 4 * * * ' + ' '.join(COMMAND) + ' >/dev/null').encode()


def crontab():
    p = sp.run(['/usr/bin/crontab', '-l'], stdout=sp.PIPE, stderr=sp.PIPE, timeout=10)
    if p.returncode == 1 and p.stderr.startswith(b'no crontab for ') and not p.stdout:
        return b''
    p.check_returncode()
    return p.stdout


def updated(old):
    matches = [line for line in old.splitlines() if str(SCRIPT).encode() in line]
    if matches == [JOB]:
        return old
    if matches:
        raise ValueError('Conflicting crontab entry')
    return old + (b'\n' if old and not old.endswith(b'\n') else b'') + JOB + b'\n'


def setup(source, report):
    os.umask(0o077)
    os.environ['LC_ALL'] = 'C'
    if os.getuid() == 0 or HOME.parent.resolve() != HOME.parent or HOME.parent.stat().st_uid != os.getuid():
        raise PermissionError('Use the deployment account')
    sp.check_call(['systemctl', 'is-active', '--quiet', 'cron'], timeout=10)
    old = crontab()
    new = updated(old)
    HOME.mkdir(mode=0o700, exist_ok=True)
    if HOME.resolve() != HOME or HOME.stat().st_uid != os.getuid() or HOME.stat().st_mode & 0o077:
        raise PermissionError('Maintenance directory is not private')
    lock = HOME / 'rotation.lock'
    if not lock.exists():
        lock.touch(mode=0o600, exist_ok=False)
    if SCRIPT.is_symlink() or (SCRIPT.exists() and SCRIPT.read_bytes() != source):
        raise FileExistsError('Refuse to replace another job')
    if not SCRIPT.exists():
        with tempfile.NamedTemporaryFile(dir=str(HOME), delete=False) as tmp:
            tmp.write(source)
        os.replace(tmp.name, str(SCRIPT))
    if SCRIPT.read_bytes() != source:
        raise ValueError('Content mismatch')
    report['sha256'] = hashlib.sha256(source).hexdigest()
    preview = json.loads(sp.check_output(COMMAND[:-1], timeout=100))
    report['root'] = preview['root']
    if preview.get('error') or any(preview[k].get('retained', 0) < 5 for k in ('production', 'test')):
        raise RuntimeError('Preview failed or deployment in progress')
    if new != old:
        if crontab() != old:
            raise RuntimeError('Concurrent crontab edit')
        sp.run(['/usr/bin/crontab', '-'], input=new, check=True, timeout=10)
    report['installed'] = crontab() == new
    if not report['installed']:
        raise RuntimeError('Failed to install crontab')
    for key in ('first', 'repeat'):
        result = sp.run(COMMAND, stdout=sp.PIPE, timeout=160)
        report[key] = json.loads(result.stdout)
        result.check_returncode()
    report['verified'] = (crontab() == new and SCRIPT.read_bytes() == source
                          and json.loads((HOME / 'latest.json').read_text()) == report['repeat'])
    if not report['verified']:
        raise RuntimeError('Failed post-install verification')


if __name__ == '__main__':
    report = {'root': None}
    try:
        # Remote installation supplies the exact bytes from the checked checkout.
        if 'payload' not in globals():
            payload = Path(__file__).with_name('rotate.py').read_bytes()
        setup(payload, report)
    except Exception as exc:
        report['error'] = [type(exc).__name__, [x.lineno for x in traceback.extract_tb(exc.__traceback__)]]
    print(json.dumps(report))
    raise SystemExit(int('error' in report))
