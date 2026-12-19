"""Read-only checks on the release host. Compatible with the VPS system Python 3.6."""
import argparse
from pathlib import Path
import json
import re
import subprocess
import time

from http_fixture import request, root


def database_version(target, state, marker=Path('/opt/ablaki-backend-test/postgresql16/active')):
    expected = 11 if target == 'test' and not marker.is_file() else 16
    if state.get('postgresql_major') != expected:
        raise RuntimeError('Expected PostgreSQL {} for {}'.format(expected, target))
    return expected


def validate_chronicle(page):
    if type(page.get('cursor')) is not int or page['cursor'] < 0 or not isinstance(page.get('items'), list):
        raise RuntimeError('Invalid chronicle cursor or items')
    for item in page['items']:
        if type(item.get('version')) is not int or item['version'] != 1:
            raise RuntimeError('Unexpected chronicle event contract version')
    return page


def check_worker(container, since, timeout=60):
    deadline = time.monotonic() + timeout
    while True:
        running = subprocess.check_output(['docker', 'inspect', '-f', '{{.State.Running}}', container], timeout=5)
        if running.strip() != b'true':
            raise RuntimeError('World worker is stopped')
        output = subprocess.check_output(['docker', 'logs', '--since', str(since), '--tail', '100', container],
                                         stderr=subprocess.STDOUT, timeout=5)
        for line in reversed(output.splitlines()):
            try:
                batch = json.loads(line.decode())
            except (UnicodeError, ValueError):
                continue
            if isinstance(batch, dict) and all(type(batch.get(k)) is int and batch[k] >= 0
                                               for k in ('dispatched', 'completed', 'failed')):
                if batch['failed']:
                    raise RuntimeError('World worker reported failed jobs in its latest cycle')
                return
        if time.monotonic() >= deadline:
            raise RuntimeError('No fresh completed world worker cycle')
        time.sleep(2)


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('target', choices=['test', 'production'])
    parser.add_argument('sha')
    args = parser.parse_args()
    since = int(time.time()) + 1  # Exclude an earlier cycle from the same clock second.
    actual = subprocess.check_output(['git', '-c', 'safe.directory=' + str(root),
                                      '-C', str(root), 'rev-parse', 'HEAD']).decode().strip()
    if not re.fullmatch('[a-f0-9]{40}', args.sha) or actual != args.sha:
        raise RuntimeError('Deployed backend checkout differs from the checked release')
    legacy = (root / 'yii2/tests/release/fixtures/release-api-legacy.txt').read_text().splitlines()
    migrations = root / 'yii2/console/migrations'
    additional = sorted(p.stem for p in migrations.glob('m*.php') if 'migrations/' + p.name not in legacy)
    command = ['docker-compose', 'exec', '-T', 'php', 'php', '/web/yii2/yii',
               'release/migration-status', ','.join(additional)]
    result = subprocess.run(command, cwd=str(root), stdout=subprocess.PIPE, timeout=20)
    if result.returncode not in (0, 2):
        raise RuntimeError('Could not read the deployed migration history (exit {})'.format(result.returncode))
    state = json.loads(result.stdout.decode())
    if result.returncode == 2 or state['pending_migrations'] != []:
        raise RuntimeError('Pending release migrations: ' + ', '.join(state['pending_migrations']))
    packages = json.loads((root / 'yii2/composer.lock').read_text(encoding='utf-8'))['packages']
    yii_version = next(p['version'] for p in packages if p['name'] == 'yiisoft/yii2')
    if state['php'] != '8.3.36' or state['yii'] != yii_version.lstrip('v'):
        raise RuntimeError('Deployed PHP or Yii version differs from the release')
    major = database_version(args.target, state)
    address = subprocess.check_output(['docker-compose', 'port', 'nginx', '80'], cwd=str(root), timeout=10)
    port = int(address.decode().strip().rsplit(':', 1)[1])
    validate_chronicle(request(port, 'GET', '/v1/world/chronicle', 200))
    check_worker('ablaki-world-worker-' + args.target, since)
    if args.target == 'test':
        subprocess.run(['python3', '-B', 'deploy/postgresql/test_cluster.py', 'routes'],
                       cwd=str(root), check=True, timeout=60)
    print('Release {} verified on {}: PostgreSQL {}, migration history, HTTP chronicle and fresh worker cycle.'.format(actual, args.target, major))


if __name__ == '__main__':
    main()
