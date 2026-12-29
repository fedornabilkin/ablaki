"""Only test vhosts. No redirects, accounts, cookies or response bodies in logs."""
import re
from http.client import HTTPConnection

def read(kind, path, get=False, port=3181):
    client = HTTPConnection('94.250.251.94', port, timeout=8)
    try:
        client.request('GET' if get or port == 3180 else 'HEAD', path, headers={'Accept-Encoding': 'identity' if get else 'gzip'})
        r = client.getresponse()
        if r.status != 200:
            raise RuntimeError('Test host did not return HTTP 200 for ' + kind)
        h = ','.join(v for k,v in r.getheaders() if k.lower() == 'cache-control').lower()
        age = re.search(r'max-age=(\d+)', h)
        print('TEST_HTTP', kind, r.status, 'ttl', int(age[1]) if age else -1,
              'validator', int('etag' in r.headers or 'last-modified' in r.headers),
              'immutable', int('immutable' in h), 'no_store', int('no-store' in h),
              'no_cache', int('no-cache' in h), 'private', int('private' in h),
              'public', int('public' in h), 'gzip', int(r.getheader('Content-Encoding') == 'gzip'))
        if get:
            return r.read(16384).decode('utf-8')
    finally:
        client.close()

if read('version', '/deploy-version.txt', True).strip() != 'b3388a1168749a7df5af3107b0e804d17239c144':
    raise SystemExit('Review test frontend version.')
html = read('root', '/', True)
read('html', '/index.html')
read('atlas', '/world/camp')
for ext in ('js','css'):
    asset = re.search(r'["\'](/assets/[\w-]+-[\w-]{8}\.'+ext+r')["\']', html)
    if asset:
        read(ext, asset[1])
read('webp', '/assets/biomes-CMvAFosz.webp')
read('api', '/v1/world/chronicle', port=3180)
