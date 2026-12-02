#!/usr/bin/env python3
"""Install the WebSocket location in the existing ablakin.ru HTTPS server."""
import argparse
import os
from pathlib import Path
import re
import shutil
import subprocess
import tempfile


VHOST = Path('/etc/nginx/sites-available/ablakin.ru')
LOCATION = '''    location = /world-socket {
        if ($http_upgrade = "") {
            add_header Upgrade websocket always;
            return 426;
        }
        proxy_pass http://127.0.0.1:2180;
        proxy_http_version 1.1;
        proxy_set_header Upgrade $http_upgrade;
        proxy_set_header Connection "upgrade";
        proxy_set_header Origin $http_origin;
        proxy_read_timeout 150s;
    }'''


def configure(content):
    # The shared file also contains the API, redirect and test servers.
    blocks = re.finditer(r'^server\s*\{.*?^\}', content, re.M | re.S)
    servers = [block for block in blocks
               if re.search(r'^\s*server_name\s+ablakin\.ru;', block[0], re.M)
               and re.search(r'^\s*listen\s+[^;#]*\b443\b[^;#]*\bssl\b', block[0], re.M)]
    if len(servers) != 1:
        raise ValueError('Expected one HTTPS server for ablakin.ru')
    server = servers[0]
    routes = re.findall(r'^\s*location\s+[^\n{]*?/world-socket\b', server[0], re.M)
    if routes:
        if len(routes) == 1 and LOCATION in server[0]:
            return content
        raise ValueError('Review the existing /world-socket location before installing')
    end = server.end() - 1
    return content[:end] + '\n' + LOCATION + '\n' + content[end:]


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--check', action='store_true', help='check the active vhost without writing')
    args = parser.parse_args()
    if VHOST.is_symlink() or Path('/etc/nginx/sites-enabled/ablakin.ru').resolve(strict=True) != VHOST:
        parser.error('Expected the enabled nginx site to point to ' + str(VHOST))
    original = VHOST.read_bytes()
    updated = configure(original.decode()).encode()
    if args.check:
        print('Route installed' if updated == original else 'Route can be installed')
        return
    if os.geteuid() != 0:
        parser.error('Run as root to install the nginx location')
    if updated == original:
        subprocess.run(['nginx', '-t'], check=True)
        subprocess.run(['systemctl', 'reload', 'nginx'], check=True)
        return
    with tempfile.TemporaryDirectory(dir=VHOST.parent) as tmp:
        backup, candidate = Path(tmp) / 'original', Path(tmp) / 'candidate'
        os.link(VHOST, backup)
        shutil.copy2(VHOST, candidate)
        candidate.write_bytes(updated)
        if VHOST.read_bytes() != original:
            raise RuntimeError('The vhost changed during installation')
        os.replace(candidate, VHOST)
        try:
            subprocess.run(['nginx', '-t'], check=True)
            subprocess.run(['systemctl', 'reload', 'nginx'], check=True)
        except BaseException:
            os.replace(backup, VHOST)
            raise


if __name__ == '__main__':
    main()
