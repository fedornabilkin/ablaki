"""Retire the disconnected PG11 volume on the approved test installation only."""
import contextlib
import fcntl
import io
import json
import os
from pathlib import Path
import re
import sys
import time
import traceback

import rehearse16 as tools
import verify16
from test_cluster import CONTROL, SOURCE, IMAGE, ROOT, need, volume, run
from rehearse16 import docker


def free():
    v = os.statvfs(str(CONTROL))
    return v.f_frsize * v.f_bavail


def copies(token):
    folders = [p for p in CONTROL.glob('backup16-*') if (p / 'restored').is_file()]
    need(folders, 'No verified PG16 restore')
    for folder in [CONTROL / ('backup-' + token)] + folders:
        need(folder.resolve() == folder and folder.is_dir(), 'Invalid backup path')
        for f in ('app.dump', 'manifest', 'roles.sql', 'sha256.json'):
            path = folder / f
            need(path.is_file() and not path.is_symlink() and path.stat().st_size > 0, 'Invalid backup')
        tools.verify_files(folder)
    need(any(re.fullmatch(r'PG16\.16 tables282 sequences185 dump\d+MiB free\d+MiB',
                          (p / 'restored').read_text().strip()) for p in folders), 'Restore result missing')
    return len(folders)


def candidate(token):
    need(SOURCE == 'ablaki_postgresdata' and volume(token) != SOURCE, 'Not the test source')
    need(not tools.source_retired(token), 'Already retired')
    meta = json.loads(docker('volume', 'inspect', SOURCE))[0]
    labels = meta.get('Labels') or {}
    need(meta['Name'] == SOURCE and meta['Driver'] == 'local' and not meta.get('Options')
         and meta['Scope'] == 'local' and not labels.get('ru.ablaki.test.pg16')
         and labels.get('com.docker.compose.project', 'ablaki') == 'ablaki'
         and labels.get('com.docker.compose.volume', 'postgresdata') == 'postgresdata', 'Unknown volume owner')
    need(not docker('ps', '-aq', '--filter', 'volume=' + SOURCE), 'Attached volume')
    return meta


def offline_version():
    # No server process, no network and no writable mount. Do not initialize a cluster.
    return docker('run', '--rm', '--network=none', '--user', 'postgres', '--read-only',
                  '--security-opt=no-new-privileges', '--cap-drop=ALL',
                  '--mount', 'type=volume,source=' + SOURCE + ',target=/var/lib/postgresql/data,readonly,volume-nocopy',
                  '--entrypoint', 'sh', IMAGE, '-ec',
                  'cd /var/lib/postgresql/data; test ! -e postmaster.pid; test -s global/pg_control; cat PG_VERSION')


def front():
    version = Path('/var/code/ablaki-front/deploy-version.txt').read_text().strip()
    need(re.fullmatch(r'[0-9a-f]{40}', version), 'Unknown frontend')
    need(run(['curl', '--noproxy', '*', '-fsS', '--max-time', '10',
              'http://127.0.0.1:3181/deploy-version.txt']) == version, 'Test frontend unavailable')


def apply_retirement(token, expected):
    pending = CONTROL / 'retired11.pending'
    marker = CONTROL / 'retired11'
    need(not marker.exists() and not marker.is_symlink(), 'Existing marker')
    with pending.open('x') as out:
        out.write(token + '\n')
        out.flush()
        os.fsync(out.fileno())
    try:
        need(candidate(token) == expected, 'Changed volume')
        need(docker('volume', 'rm', 'ablaki_postgresdata') == SOURCE, 'Unexpected Docker response')
        pending.replace(marker)
    except Exception:
        if SOURCE in docker('volume', 'ls', '-q').splitlines():
            pending.unlink()
        raise
    need(tools.source_retired(token), 'Retirement not recorded')


def procedure(apply, report):
    report['phase'] = 'admitted'
    initial = verify16.active()
    token = initial[0]
    report['phase'] = 'copies'
    report['restored16'] = copies(token)
    report['phase'] = 'inactive'
    metadata = candidate(token)
    report['phase'] = 'version'
    need(offline_version() == '11', 'Not PG11')
    report['old_version'] = 11
    report['phase'] = 'services'
    front()
    verify16.smoke()
    need(verify16.active() == initial, 'Active server changed')
    need(candidate(token) == metadata, 'Changed source')
    report['tested'] = True
    report['before'] = free()
    if apply:
        report['phase'] = 'retire'
        apply_retirement(token, metadata)
        report['deleted'] = True
        report['after'] = free()
        report['phase'] = 'recheck'
        need(initial == verify16.active(), 'New database changed')
        front()
        verify16.smoke()
        need(initial == verify16.active() and tools.source_retired(token), 'Test identity changed')
        need(copies(token) == report['restored16'], 'Backup state changed')
        report['rechecked'] = True
    report['phase'] = 'done'


def main():
    os.umask(0o077)
    report = {'root': free(), 'start': int(time.time())}
    try:
        need(sys.argv[1:] in (['--preview'], ['--retire-checked-test-11']), 'Invalid args')
        need(ROOT == Path.cwd() and CONTROL.resolve() == CONTROL and CONTROL.stat().st_mode & 0o077 == 0,
             'Unsafe control directory')
        with (CONTROL.parent / 'world-setup.lock').open('r') as lock, contextlib.redirect_stdout(io.StringIO()):
            fcntl.flock(lock, fcntl.LOCK_EX | fcntl.LOCK_NB)
            procedure(sys.argv[1] == '--retire-checked-test-11', report)
    except Exception as exc:
        report['error'] = [type(exc).__name__, [[Path(f.filename).name, f.lineno]
                           for f in traceback.extract_tb(exc.__traceback__)]]
    report['end'] = free()
    print(json.dumps(report))
    return int('error' in report)


if __name__ == '__main__':
    raise SystemExit(main())
