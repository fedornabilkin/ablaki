#!/usr/bin/env python3
"""Local SSH entry point for converting the legacy PHP site to a read-only museum."""
import argparse
import hashlib
import json
import re
import subprocess
import sys
from pathlib import Path


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('action', choices=['discover', 'inspect', 'apply', 'verify'])
    parser.add_argument('--host', required=True, help='OpenSSH alias for the VDS')
    parser.add_argument('--source', default='./test', help='local legacy source tree')
    parser.add_argument('--root', default='/var/www/ablaki.ru', help='remote document root for discovery')
    parser.add_argument('--config', type=Path, help='local JSON manifest for inspect/apply/verify')
    parser.add_argument('--admin-login-tested', action='store_true')
    parser.add_argument('--inventory-reviewed', action='store_true',
                        help='confirmed site-exclusive DB identity, PHP routes, cron and all other writers')
    args = parser.parse_args()
    if not re.fullmatch(r'[A-Za-z0-9_][A-Za-z0-9_@.-]*', args.host):
        parser.error('use an SSH alias; put ports and keys in ~/.ssh/config')
    if args.action == 'apply' and not (args.admin_login_tested and args.inventory_reviewed):
        parser.error('apply requires --admin-login-tested and --inventory-reviewed')
    source = Path(args.source).resolve(strict=True)
    if not source.is_dir():
        parser.error('--source must be the local legacy directory')
    if args.action == 'discover':
        cfg = {'docroot': args.root}
        candidates = []
        for path in source.rglob('*.php'):
            if path.is_symlink() or not path.is_file():
                continue
            name = path.relative_to(source).as_posix()
            if path.name.lower() in ('index.php', 'config.php', 'db.php', 'database.php') or 'cron' in name.lower():
                candidates.append(name)
        print('Local PHP entry/config/cron candidates (paths only):', flush=True)
        for name in sorted(candidates)[:100]:
            print(' ', name)
    else:
        if not args.config:
            parser.error('--config is required')
        cfg = json.loads(args.config.read_text(encoding='utf-8'))
        files = cfg.get('fingerprints', [])
        if not files:
            parser.error('fingerprints must name local PHP files relative to the document root')
        hashes = {}
        for name in files:
            path = (source / name).resolve(strict=True)
            if path == source or source not in path.parents or path.suffix.lower() != '.php':
                parser.error('fingerprints must refer to PHP files inside --source')
            hashes[name] = hashlib.sha256(path.read_bytes()).hexdigest()
        cfg['hashes'] = hashes
    cfg['action'] = args.action
    agent = Path(__file__).with_name('legacy-museum-host.py').read_text(encoding='utf-8')
    payload = agent + '\nremote_main(' + repr(cfg) + ')\n'
    cmd = ['ssh', '-T', '-o', 'BatchMode=yes', '-o', 'StrictHostKeyChecking=yes',
           '--', args.host, 'if [ "$(id -u)" = 0 ]; then exec python3 -; else exec sudo -n python3 -; fi']
    return subprocess.run(cmd, input=payload.encode('utf-8')).returncode


if __name__ == '__main__':
    try:
        sys.exit(main())
    except (OSError, ValueError, KeyError) as error:
        sys.exit(str(error))
