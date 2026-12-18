#!/usr/bin/env python3
"""Daily retention for Ablaki on the shared VDS. No argument means dry run."""
import argparse
import collections
import contextlib
import fcntl
import json
import os
from pathlib import Path
import re
import shutil
import stat
import subprocess
import time

DAY = 86400
HOME = Path('/opt/ablaki-backend/maintenance')
SITES = {
    'production': (Path('/opt/ablaki-frontend'), Path('/var/www/ablakin.ru'), Path('/var/www/api.ablakin.ru')),
    'test': (Path('/opt/ablaki-frontend-test'), Path('/var/code/ablaki-front'), Path('/var/code/ablaki'))
}
SHA = re.compile(r'[a-f0-9]{40}')


def free():
    v = os.statvfs('/')
    return v.f_bavail * v.f_frsize


def directory(path):
    if not path.is_dir() or path.resolve() != path:
        raise ValueError('Unsafe directory')


def regular(path):
    return path.is_file() and not path.is_symlink() and path.stat().st_nlink == 1


def marker(file):
    if not regular(file) or file.stat().st_size > 64:
        return None
    value = file.read_bytes().strip()
    if re.fullmatch(b'[a-f0-9]{40}', value):
        return value.decode('ascii')


@contextlib.contextmanager
def locked(file):
    directory(file.parent)
    if not regular(file):
        raise ValueError('Invalid lock')
    with os.fdopen(os.open(str(file), os.O_RDONLY | os.O_NOFOLLOW | os.O_NONBLOCK), 'rb') as stream:
        fcntl.flock(stream, fcntl.LOCK_EX | fcntl.LOCK_NB)
        yield os.fstat(stream.fileno())


def tree_size(root, cutoff, allow_links=False):
    """Refuse recent, special or mounted entries. Never follow even an internal link."""
    directory(root)
    if not shutil.rmtree.avoids_symlink_attacks:
        raise RuntimeError('fd-safe rmtree required')
    dev = root.parent.stat().st_dev
    with open('/proc/self/mountinfo') as f:
        for line in f:
            mount = line.split()[4]
            if mount == str(root) or mount.startswith(str(root) + '/'):
                raise ValueError('Mount inside candidate')

    def visit(path):
        st = path.lstat()
        if st.st_dev != dev or st.st_mtime >= cutoff:
            raise ValueError('Different filesystem or recent entry')
        size = st.st_blocks * 512
        if stat.S_ISDIR(st.st_mode):
            if not os.access(str(path), os.W_OK | os.X_OK):
                raise PermissionError('Unwritable directory')
            return size + sum(visit(p) for p in path.iterdir())
        if stat.S_ISLNK(st.st_mode) and allow_links:
            return size
        if not stat.S_ISREG(st.st_mode) or st.st_nlink != 1:
            raise ValueError('Unsafe entry')
        return size
    return visit(root)


def account(stats, kind, size):
    stats[kind] += 1
    stats[kind + '_bytes'] += size


def logs(repo, cutoff, stats, apply):
    directory(repo)
    for app in ('api', 'backend', 'console', 'frontend'):
        folder = repo / 'yii2' / app / 'runtime/logs'
        if not folder.exists():
            continue
        directory(folder)
        for file in folder.iterdir():
            if not re.fullmatch(r'app\.log\.[1-9][0-9]*(?:\.gz)?', file.name) or not regular(file):
                continue
            if file.stat().st_mtime >= cutoff:
                continue
            try:
                with locked(file) as st:
                    if st.st_mtime >= cutoff or st.st_nlink != 1:
                        continue
                    # Only this process may hold the archive, via the advisory lock above.
                    owners = subprocess.run(['/bin/fuser', str(file)], stdout=subprocess.PIPE,
                                            stderr=subprocess.DEVNULL, timeout=10)
                    if owners.returncode or owners.stdout.split() != [str(os.getpid()).encode()]:
                        continue
                    if file.lstat() != st:
                        continue
                    if apply:
                        file.unlink()
                    account(stats, 'logs', st.st_blocks * 512)
            except (BlockingIOError, FileNotFoundError):
                continue


def active(releases, web):
    directory(web)
    sha = marker(releases / '.current')
    if not sha or marker(web / 'deploy-version.txt') != sha:
        raise ValueError('Published version mismatch')
    directory(releases / sha)
    if marker(releases / sha / 'deploy-version.txt') != sha or not regular(web / 'index.html'):
        raise ValueError('Invalid deployed release')
    return sha


def ready(releases, sha):
    folder = releases / sha
    flag = releases / (sha + '.ready')
    return (folder.is_dir() and not folder.is_symlink() and marker(flag) == sha
            and regular(folder / 'index.html') and marker(folder / 'deploy-version.txt') == sha)


def staged(path):
    archive = 'frontend-' + path.name + '.tar.gz'
    allowed = {'frontend-deploy.sh', 'frontend-stage.sh', 'dist', 'received.files.sha256',
               archive, archive + '.sha256', archive + '.files.sha256'}
    return (regular(path / 'frontend-deploy.sh') and all(p.name in allowed for p in path.iterdir())
            and (not (path / 'dist').exists() or marker(path / 'dist/deploy-version.txt') == path.name))


def frontend(base, web, cutoff, stats, apply):
    releases, incoming = base / 'releases', base / 'incoming'
    directory(incoming)
    with locked(releases / '.deploy.lock'):
        current = active(releases, web)
        versions = {}
        for folder in releases.iterdir():
            sha = folder.name
            if SHA.fullmatch(sha) and ready(releases, sha):
                versions[sha] = (folder.stat().st_mtime, (releases / (sha + '.ready')).stat().st_mtime)
        if current not in versions:
            raise ValueError('Missing current release')
        keep = {current}
        for column in (0, 1):
            newest = sorted((v[column] for v in versions.values()), reverse=True)[:5]
            keep.update(k for k, v in versions.items() if v[column] >= newest[-1])
        for sha, times in versions.items():
            if sha in keep or max(times) >= cutoff:
                continue
            folder, temp, flag = releases / sha, incoming / sha, releases / (sha + '.ready')
            try:
                size = tree_size(folder, cutoff)
                if temp.is_symlink():
                    continue
                temp_size = tree_size(temp, cutoff) if temp.exists() else 0
                if temp_size and not staged(temp):
                    continue
            except ValueError:
                stats['protected'] += 1
                continue
            if apply and (active(releases, web) != current or not ready(releases, sha)):
                raise RuntimeError('Deployment changed')
            if temp_size:
                if apply:
                    shutil.rmtree(str(temp))
                account(stats, 'incoming', temp_size)
            if apply:
                flag.unlink()
                shutil.rmtree(str(folder))
            account(stats, 'releases', size)
        if active(releases, web) != current:
            raise RuntimeError('Changed current release')
        stats['retained'] = len(versions) - stats['releases']


def rotate(apply=False):
    report = {'root': free(), 'started': int(time.time()), 'apply': apply}
    for target, (base, web, repo) in SITES.items():
        stats = report[target] = collections.Counter()
        for func, args, days in [(logs, (repo,), 30), (frontend, (base, web), 14)]:
            try:
                func(*args, report['started'] - days * DAY, stats, apply)
            except BlockingIOError:
                stats[func.__name__ + '_busy'] += 1
            except Exception as exc:
                stats[func.__name__ + '_error'] = type(exc).__name__
                report['error'] = True
    report['end'] = free()
    return report


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--apply', action='store_true')
    args = parser.parse_args()
    os.umask(0o077)
    os.nice(10)
    if args.apply:
        directory(HOME)
        with locked(HOME / 'rotation.lock'):
            result = rotate(True)
            tmp = HOME / 'report.tmp'
            with open(str(tmp), 'w') as stream:
                json.dump(result, stream)
            tmp.replace(HOME / 'latest.json')
    else:
        result = rotate()
    print(json.dumps(result))
    return int(bool(result.get('error')))


if __name__ == '__main__':
    raise SystemExit(main())
