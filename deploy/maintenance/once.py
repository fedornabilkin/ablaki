"""One-off removal of reviewed legacy dependencies and dangling PHP builds."""
import collections
import contextlib
import hashlib
import json
import os
from pathlib import Path
import re
import shutil
import subprocess as sp
import sys
import stat
import time
import traceback

if __name__ == '__main__':
    source = Path('/opt/ablaki-backend/maintenance/rotate.py')
    if hashlib.sha256(source.read_bytes()).hexdigest() != '28b5c24e09d3c5e313e6f2edda7bb7ba06800837cf697611402067637121c082':
        raise ValueError('Unverified retention script')
    sys.path.insert(0, str(source.parent))

from rotate import SITES, HOME, DAY, locked, directory, regular, active, tree_size, free, account

# Only these package.json and package-lock.json pairs passed npm ci, npm ls and a clean build.
PROJECT = ('064e8ceddeb2655ed56a04cf4fdfbe754f24448bae61428e3eaff0a56beb778b',
           '3190e98192d8e50af45a9987a3de61e056c4d7da2afa3fcc42bab24af574a2af')
MODULES = {
    Path('/opt/ablaki-frontend/releases/pre-automation-20260905T171611Z/project'): PROJECT,
    Path('/opt/ablaki-frontend/releases/pre-automation-20260905T173034Z/project'): PROJECT,
    Path('/var/code/ablaki-front-source/code'): (
        '45bd643246d81603da1b058ff1591c2fa5ec582db697133163ccb1dceb8dd557',
        '300fafc09ea6955d770a18a77f7786c37a316753f23d3dbe2b4bcc694bcf7f5f')
}
# Require the exact reviewed pair and validate the more recent image + autoloader again.
PHP = {
    'production': ['20261024T202218Z-14693', '20261204T223707Z-6819'],
    'test': ['20261024T201348Z-6161', '20261210T191704Z-24546'],
}
# SHA-256 fingerprints of complete, independently inspected image IDs.
APPROVED = {
    '26de2fdd35b69365b6eb724f4f3747dc454cb0dd2924a7f2c22ffa33e63ebd9b',
    '1fd093e16ddfd8db1c4223b32b563eb29b72944836b21ccb920c07fe0cb579ac',
    'a76987a4f18da9d6e72c4cdbea943c6f5fc4b8b456b94f07616b16cb7dc05c5b',
    'cb7f33e2a4dc406e114bc19651129e0a708ee956e65198e1f3213413a36bd2dd',
    'aeb71c13ea4976b89d0e182f3afbb81f156e821cd60d305d4c16238a28727500',
    'b50dce1a608e292424e135d6faed378c890c43c3e6513218525bf9f391d6629b',
    '96aaa37922692fdfc3f96183d0ff49065d806ac873c668c9d1bf217b930c5777',
    '3da4e6bc978e6eb94107c62f75d962456e7def03b6c7fc3e49df33a753c963dc',
    '29de9b6c86bf04a35c0bd6952dde18c45ae770953c5d91c824db309d8b2a7c96',
}


def docker(*args):
    return sp.check_output(['docker', *args], stderr=sp.PIPE, timeout=60, universal_newlines=True).strip()


def mounts():
    containers = docker('ps', '-aq', '--no-trunc').split()
    if not containers:
        raise RuntimeError('No containers')
    items = docker('container', 'inspect', '--format', '{{.Image}} {{json .Mounts}}', *containers)
    used, paths = set(), set()
    for line in items.splitlines():
        ident, data = line.split(' ', 1)
        used.add(ident)
        paths.update(Path(m['Source']).resolve() for m in json.loads(data)
                     if m.get('Type') == 'bind' and m.get('Source'))
    return used, paths


def idle(path, mounts, repo=None):
    if any((m == path or path in m.parents or m in path.parents) and m != repo for m in mounts):
        raise RuntimeError('Mounted')
    state = sp.run(['lsof', '-nP', '-t', '+D', str(path)], stdout=sp.PIPE, stderr=sp.PIPE, timeout=100)
    if state.returncode != 1 or state.stdout or b'cannot' in state.stderr or b'WARNING' in state.stderr:
        raise RuntimeError('Open files or incomplete scan')


def manifest(path):
    directory(path)
    files = [path / f for f in ('package.json', 'package-lock.json')]
    if not all(regular(f) for f in files) or path not in MODULES:
        return False
    return tuple(hashlib.sha256(f.read_bytes()).hexdigest() for f in files) == MODULES[path]


def node_size(target, cutoff, stats):
    # Old npm versions can hardlink several bins inside the same node_modules.
    # Require the entire set of linked names to be inside this exact disposable tree.
    directory(target)
    dev = target.parent.stat().st_dev
    if not shutil.rmtree.avoids_symlink_attacks:
        raise RuntimeError('fd-safe rmtree required')
    with open('/proc/self/mountinfo') as stream:
        for line in stream:
            mount = line.split()[4]
            if mount == str(target) or mount.startswith(str(target) + '/'):
                raise ValueError('Nested mount')
    links, expected = collections.Counter(), {}
    def visit(path):
        st = path.lstat()
        if st.st_dev != dev or st.st_mtime >= cutoff:
            raise RuntimeError('Recent or mounted')
        size = st.st_blocks * 512
        if stat.S_ISDIR(st.st_mode):
            if not os.access(str(path), os.W_OK | os.X_OK):
                raise PermissionError('Unwritable')
            return size + sum(visit(p) for p in path.iterdir())
        if stat.S_ISLNK(st.st_mode):
            return size
        if not stat.S_ISREG(st.st_mode):
            stats['special'] += 1
            raise ValueError('Special file')
        if st.st_nlink > 1:
            links[st.st_ino] += 1
            expected[st.st_ino] = st.st_nlink
            if links[st.st_ino] > 1:
                return 0
        return size
    size = visit(target)
    stats['linked'] += len(links)
    if dict(links) != expected:
        stats['external'] += sum(1 for k,v in expected.items() if links[k] != v)
        raise ValueError('Linked outside dependencies')
    return size


def dependencies(folder, cutoff, stats, apply):
    target = folder / 'node_modules'
    if not target.exists():
        return
    if not manifest(folder):
        raise RuntimeError('Dependency inputs changed')
    size = node_size(target, cutoff, stats)
    idle(target, mounts()[1])
    if apply:
        if not manifest(folder):
            raise RuntimeError('Manifest changed')
        shutil.rmtree(str(target))
    account(stats, 'node', size)


def read_image(folder):
    directory(folder)
    f = folder / 'image-id'
    if not regular(f) or not re.fullmatch(r'sha256:[a-f0-9]{64}', f.read_text().strip()):
        raise RuntimeError('Missing rollback image')
    return f.read_text().strip()


def verify_rollback(backup):
    directory(backup / 'vendor')
    for f in ('image-reference', 'vendor/autoload.php', 'vendor/composer/installed.json'):
        if not regular(backup / f):
            raise ValueError('Missing dependencies')
    image = read_image(backup)
    if docker('image', 'inspect', '--format', '{{.Id}}', image) != image:
        raise RuntimeError('Image missing')
    version = docker('run', '--rm', '--network=none', '--read-only', '--cap-drop=ALL',
                     '--user', '65534:65534', '--security-opt=no-new-privileges',
                     '--mount', 'type=bind,src=' + str(backup / 'vendor') + ',target=/restore/vendor,readonly',
                     '--entrypoint', 'php', image, '-r',
                     'require "/restore/vendor/autoload.php"; if (!class_exists("yii\\\\base\\\\Component")) exit(2); echo PHP_VERSION;')
    if not re.fullmatch(r'8\.\d+\.\d+', version):
        raise RuntimeError('Rollback failed')


def old_php(site, repo, cutoff, stats, apply):
    state = repo / '.php-runtime-upgrade'
    old, latest = [state / name for name in PHP[site]]
    if not old.exists():
        return
    if sorted(state.glob('20*')) != [old, latest] or not regular(repo / 'yii2/vendor/autoload.php'):
        raise RuntimeError('Rollback layout changed')
    if {p.name for p in old.iterdir()} != {'vendor', 'image-id', 'image-reference'}:
        raise RuntimeError('Unexpected backup')
    read_image(old)
    verify_rollback(latest)
    size = tree_size(old, cutoff, allow_links=True)
    idle(old, mounts()[1], repo)
    if apply:
        shutil.rmtree(str(old))
    account(stats, 'php', size)


def approved(image, meta, protected, used, cutoff):
    return (re.fullmatch(r'sha256:[a-f0-9]{64}', image) and meta['Id'] == image
            and hashlib.sha256(image.encode()).hexdigest() in APPROVED
            and image not in protected and image not in used
            and not meta.get('RepoTags') and not meta.get('RepoDigests')
            and meta['Created'][:10] < cutoff
            and any(s.startswith('PHP_VERSION=') for s in meta['Config']['Env']))


def clean_images(stats, apply):
    protected = set()
    for _, _, repo in SITES.values():
        for f in repo.glob('.php-runtime-upgrade/*/image-id'):
            protected.add(read_image(f.parent))
    images = set(docker('image', 'ls', '-q', '--no-trunc', '--filter', 'dangling=true').split())
    cutoff = time.strftime('%Y-%m-%d', time.gmtime(time.time() - 7 * DAY))
    for image in sorted(images):
        meta = json.loads(docker('image', 'inspect', image))[0]
        if approved(image, meta, protected, mounts()[0], cutoff):
            if apply:
                docker('image', 'rm', '--no-prune', image)
            stats['images'] += 1


def main(apply):
    os.nice(10)
    r = collections.Counter(root=free(), started=int(time.time()), apply=apply)
    cutoff = time.time() - 30 * DAY

    def perform(label, fun, *args):
        try:
            fun(*args)
        except Exception as exc:
            r[label + '_failed'] = [type(exc).__name__, [x.lineno for x in traceback.extract_tb(exc.__traceback__)]]
            r['errors'] += 1

    def work():
        with contextlib.ExitStack() as stack:
            locks = [HOME / 'rotation.lock', Path('/opt/ablaki-backend-test/world-setup.lock'),
                     SITES['production'][2] / 'yii2/common/runtime/financial-maintenance/operator.lock']
            for base, web, repo in SITES.values():
                locks.extend([base / 'releases/.deploy.lock', repo / '.php-runtime-upgrade/upgrade.lock'])
            for lock in locks:
                stack.enter_context(locked(lock))
            versions = [active(base / 'releases', web) for base, web, _ in SITES.values()]
            for i, folder in enumerate(sorted(MODULES)):
                perform('node' + str(i), dependencies, folder, cutoff, r, apply)
            r['after_node'] = free()
            perform('docker', clean_images, r, apply)
            r['after_images'] = free()
            for site, (_, _, repo) in SITES.items():
                perform(site, old_php, site, repo, cutoff, r, apply)
            if versions != [active(base / 'releases', web) for base, web, _ in SITES.values()]:
                raise RuntimeError('Frontend changed')
            r['unchanged'] = True

    perform('work', work)
    r['end'] = free()
    print(json.dumps(r))
    return int(bool(r['errors']))


if __name__ == '__main__':
    raise SystemExit(main(sys.argv[1:] == ['--apply']))
