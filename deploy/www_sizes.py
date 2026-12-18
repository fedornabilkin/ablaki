"""Read-only, metadata-only accounting for immediate children of /var/www."""
import collections
import json
import os
import re
import stat
import subprocess
import time

ROOT = '/var/www'
MIB = 1024 ** 2


def kind(path):
    parts = path.lower().split('/')
    name = parts[-1]
    if '.git' in parts or '.svn' in parts:
        return 'vcs'
    if re.search(r'\.(?:sql|dump|pgdump)(?:\.(?:gz|bz2|xz|zip|zst|7z))?$', name):
        return 'sql'
    if re.search(r'\.log(?:[.-][0-9.-]+)?(?:\.gz)?$', name) or set(parts[:-1]) & {'logs', 'log'}:
        return 'logs'
    if set(parts[:-1]) & {'cache', 'caches', '.cache', 'cache_html', 'tmp', 'temp'}:
        return 'cache'
    if name.endswith(('.zip', '.tgz', '.tar', '.gz', '.bz2', '.xz', '.rar', '.7z', '.bak', '.backup', '.zst')):
        return 'archives'
    if set(parts[:-1]) & {'node_modules', 'vendor', 'bower_components'}:
        return 'deps'
    if name.endswith(('.jpeg', '.jpg', '.webp', '.png', '.gif', '.ico', '.svg', '.bmp', '.avif', '.tiff')):
        return 'images'
    if name.endswith(('.mp3', '.mp4', '.ogg', '.wav', '.avi', '.webm', '.flv', '.mov', '.m4a')):
        return 'av'
    if name.endswith(('.ttf', '.otf', '.eot', '.woff', '.woff2')):
        return 'fonts'
    if name.endswith(('.js', '.css', '.ts', '.map', '.less', '.scss', '.vue', '.mjs')):
        return 'assets'
    if name.endswith(('.html', '.htm', '.php', '.phtml', '.php5', '.tpl', '.inc', '.py', '.xml', '.twig')):
        return 'code'
    if name.endswith(('.pdf', '.doc', '.docx', '.xlsx', '.xls', '.rtf', '.odt', '.pptx', '.txt')):
        return 'documents'
    return 'other'


def safe_name(path):
    return '/'.join('[private]' if ('@' in p or re.search(r'(?i)^(?:\.env\b|id_rsa|id_ed25519)|\.(?:pem|key|pfx|p12)$', p))
                    else re.sub(r'[^\w. +(),\-~\[\]]', '_', p)[:120] for p in path.split('/'))


def audit(root):
    rootmeta = os.lstat(root)
    if not stat.S_ISDIR(rootmeta.st_mode) or os.path.realpath(root) != root:
        raise RuntimeError('Unexpected root')
    used = set()
    sizes = {'root': rootmeta.st_blocks * 512, 'sites': {}, 'ts': int(time.time())}
    stats = sizes['sites']
    mounts = set()
    with open('/proc/self/mountinfo') as stream:
        for line in stream:
            mounts.add(line.split()[4].replace('\\040', ' '))

    def measure(path, relative, detail):
        try:
            st = os.lstat(path)
            if path in mounts or st.st_dev != rootmeta.st_dev:
                detail['mounts'] += 1
                return
            size = st.st_blocks * 512
            if stat.S_ISDIR(st.st_mode):
                detail['dirs'] += 1
                detail['total'] += size
                if relative:
                    detail['sections'][relative.split('/')[0] + '/'] += size
                for item in sorted(os.listdir(path)):
                    measure(os.path.join(path, item), relative + '/' + item if relative else item, detail)
                return
            if st.st_nlink > 1:
                key = st.st_dev, st.st_ino
                if key in used:
                    detail['hardlinks'] += 1
                    return
                used.add(key)
            detail['total'] += size
            detail['sections'][relative.split('/')[0] + '/' if '/' in relative else '.'] += size
            if stat.S_ISLNK(st.st_mode):
                detail['links'] += 1
            if stat.S_ISREG(st.st_mode):
                detail['files'] += 1
                detail['logical'] += st.st_size
                category = kind(relative)
                detail['category'][category] += size
                detail['counts'][category] += 1
                if detail['report']:
                    detail['largest'].append((size, relative, st.st_size, category, int(st.st_mtime)))
        except OSError as exc:
            detail['errors'][str(exc.errno)] += 1

    def summary(site):
        return dict(total=0, files=0, logical=0, links=0, dirs=0, hardlinks=0, mounts=0,
                    sections=collections.Counter(), category=collections.Counter(), counts=collections.Counter(),
                    errors=collections.Counter(), largest=[], report=site not in ('api.ablakin.ru','ablakin.ru'))

    for site in sorted(os.listdir(root)):
        path = os.path.join(root, site)
        if os.path.isdir(path) and not os.path.islink(path):
            detail = stats[safe_name(site)] = summary(site)
            measure(path, '', detail)
        else:
            if '.' not in stats:
                stats['.'] = summary('.')
            measure(path, site, stats['.'])
    for site, detail in stats.items():
        detail['sections'] = [(safe_name(k), v) for k,v in detail['sections'].most_common(10)]
        biggest = sorted(detail['largest'], reverse=True)
        detail['largest'] = [(b, safe_name(f), logical, cat, t) for i,(b,f,logical,cat,t) in enumerate(biggest)
                             if i < 10 or b >= MIB or (cat in ('sql','archives','logs') and b >= MIB//4)][:80]
    return sizes


if __name__ == '__main__':
    os.nice(15)
    result = audit(ROOT)
    du = subprocess.run(['du', '-sx', '-B1', '--', ROOT], stdout=subprocess.PIPE, stderr=subprocess.DEVNULL, timeout=100)
    result['du'] = [int(du.stdout.split()[0]), du.returncode] if du.stdout else [0, du.returncode]
    fs = os.statvfs(ROOT)
    result['free'] = fs.f_bavail * fs.f_frsize
    result['end'] = int(time.time())
    print(json.dumps(result, separators=(',', ':')))
