"""HTTP release regressions on a disposable pre-upgrade database and the real CLI worker."""
import json
import os
import re
import subprocess
import sys
import unittest
from pathlib import Path
from tempfile import TemporaryDirectory
import time
from concurrent.futures import ThreadPoolExecutor
from unittest.mock import patch
from urllib.parse import urlencode
from urllib.request import build_opener, HTTPCookieProcessor

from pilot_funding import summary as pilot_funding
from http_fixture import php, request, root, server
from deployed_release_api import database_version, check_worker, main as verify_deployed, validate_chronicle

sys.path.insert(0, str(root / 'deploy/postgresql'))
import test_cluster

fixtures = root / 'yii2/tests/release/fixtures'
chronicle = '/v1/world/chronicle'
environment = dict(ABLAKIN_HTTP_TEST_DSN='', WORLD_READ='1', WORLD_WRITE='0', STORAGE_V2='0', ECONOMY_TICK='0',
                   WORLD_WORKER='1', WORLD_SOCKET_WAKE_HOST='127.0.0.1',
                   TELEGRAM_AUTH_API_KEY='local-release-fixture-only-0123456789')


def locked_yii_version():
    packages = json.loads((root / 'yii2/composer.lock').read_text())['packages']
    return next(p['version'] for p in packages if p['name'] == 'yiisoft/yii2').lstrip('v')


class ReleaseApi(unittest.TestCase):
    def setUp(self):
        self.migrations = set()
        self.checked_by_http = set()
        if environment['ABLAKIN_HTTP_TEST_DSN']:
            reset = [php, str(fixtures.parent / 'reset-ci-database.php')]
            self.addCleanup(subprocess.run, reset, check=True, timeout=60)
        fixture = server(**environment)
        self.port, self.directory = fixture.__enter__()
        self.addCleanup(fixture.__exit__, None, None, None)
        self.cli('prepare')

    def tearDown(self):
        if re.match(r'^test_m\d{6}_', self._testMethodName):
            self.assertIn(self._testMethodName[len('test_'):], self.checked_by_http,
                          'Apply the named migration and check its effect through HTTP.')

    def http(self, method, path, status, **kwargs):
        response = request(self.port, method, path, status, **kwargs)
        self.checked_by_http.update(self.migrations)
        return response

    def cli(self, *args, expected=0):
        process = subprocess.run([php, str(fixtures / 'release-api.php'), *args],
                                 env={**os.environ, **environment, 'ABLAKIN_HTTP_FIXTURE': str(self.directory)},
                                 stdout=subprocess.PIPE, stderr=subprocess.STDOUT, text=True, timeout=30)
        self.assertEqual(process.returncode, expected, process.stdout)
        if args[0] == 'migrate':
            self.migrations.update(args[1:])
            self.checked_by_http.difference_update(args[1:])
        return process.stdout

    def test_release_history_and_runtime_versions(self):
        extra = 'm270101_100000_release_fixture'
        pending = json.loads(self.cli('status', extra, expected=2))['pending_migrations']
        self.assertIn(extra, pending)
        self.assertIn('m261106_120000_telegram_settings', pending)
        self.assertIn('m261202_020000_activity_display_mode', pending)
        # A read against an old installation must not create even the migration table.
        self.cli('history', *(name for name in pending if name != extra))
        self.assertEqual(json.loads(self.cli('status', extra, expected=2))['pending_migrations'], [extra])
        self.cli('mark-applied', extra)
        state = json.loads(self.cli('status', extra))
        # The API reports the actual CLI interpreter. The image and deployed host verify the pinned patch.
        cli_version = subprocess.check_output([php, '-r', 'echo PHP_VERSION;'], text=True).strip()
        self.assertRegex(cli_version, r'^8\.3\.\d+$')
        major = 16 if environment['ABLAKIN_HTTP_TEST_DSN'] else None
        self.assertEqual(state, {'pending_migrations': [], 'php': cli_version, 'yii': locked_yii_version(),
                                 'postgresql_major': major})

    def test_m261231_080000_telegram_channel(self):
        self.cli('migrate', 'm261104_120000_telegram_auth')
        for _ in range(2):
            self.cli('migrate', 'm261231_080000_telegram_channel')
            self.assertEqual(self.http('GET', '/auth/telegram/config', 200), {'telegram': {'enabled': False}})
            self.http('POST', '/auth/telegram/channel-check', 401)

    def test_m261106_120000_telegram_settings(self):
        def config():
            return self.http('GET', '/auth/telegram/config', 200)

        self.assertEqual(config(), {'telegram': {'enabled': False}})
        self.cli('migrate', 'm261106_120000_telegram_settings')
        self.cli('register-bot')
        self.assertEqual(config(), {'telegram': {'enabled': True}})
        self.cli('migrate', 'm261106_120000_telegram_settings')
        self.assertEqual(config(), {'telegram': {'enabled': True}})

    def test_m270102_181000_world_space_v1(self):
        self.cli('migrate', 'm260927_100000_world_foundation')
        self.cli('world')
        self.cli('space-before')
        self.cli('migrate', 'm260927_101000_game_commands', 'm260927_105000_economy_accounts')
        self.cli('space-budget')
        endpoint = '/v1/world/atlas?id=5'
        version = 'm270102_181000_world_space_v1'
        read = lambda: self.http('GET', endpoint + '&view=space', 200)
        baseline = self.http('GET', endpoint, 200)
        self.assertNotIn('space', baseline)
        self.assertEqual(read()['space']['reason'], 'schema')
        before = self.cli('space-state')
        if environment['ABLAKIN_HTTP_TEST_DSN']:
            with ThreadPoolExecutor(max_workers=2) as pool:
                list(pool.map(lambda _: self.cli('migrate', version), range(2)))
        else:
            self.cli('migrate', version)
        first = read()
        self.assertEqual({k:v for k,v in first.items() if k != 'space'}, baseline)
        frame = first['space']
        self.assertEqual(frame['mode'], 'mapped')
        self.assertEqual(len(frame['terrain']['heights_mm']), 121)
        obj = frame['objects'][0]
        self.assertEqual([obj['id'],obj['x_mm'],obj['z_mm']], [6,10010000,-50050000])
        self.assertEqual(obj['entrances'], [{'side':'S','x_mm':10010000,'z_mm':-50045000}])
        self.cli('migrate', version)
        self.assertEqual(read(), first)
        self.assertEqual(self.http('GET', endpoint, 200), baseline)
        self.cli('space-rollback')
        self.assertEqual(read()['space']['reason'], 'schema')
        self.cli('migrate', version)
        self.assertEqual(read(), first)
        self.assertEqual(before, self.cli('space-state'))
        self.cli('space-private')
        private = read()
        self.assertEqual(private['space']['objects'][0]['entrances'], [])
        self.assertNotIn('owner_user_id', json.dumps(private))
        self.cli('space-legacy')
        self.assertEqual(read()['space']['reason'], 'region_scale')

    def test_m270102_030000_estate_receipts(self):
        for version in (None, 'm270102_030000_estate_receipts', 'm270102_030000_estate_receipts'):
            if version:
                self.cli('migrate', version)
                self.assertEqual(json.loads(self.cli('read-estate')), [0])
            self.http('GET', '/v1/world/nodes/1/estate', 401, error_code='WORLD_REQUEST_REJECTED')
            self.http('POST', '/v1/world/nodes/1/estate', 401, error_code='WORLD_REQUEST_REJECTED')

    def test_m270102_020000_district_aid(self):
        self.cli('old-canteen')
        self.cli('migrate', 'm270101_190000_dry_pantry')
        for version in (None, 'm270102_020000_district_aid', 'm270102_020000_district_aid'):
            if version:
                self.cli('migrate', version)
                self.assertEqual(json.loads(self.cli('read-aid')), [0, 0])
            self.http('POST', '/v1/world/economy/food', 401, error_code='WORLD_REQUEST_REJECTED')
            self.assertEqual(json.loads(self.cli('read-pantry')), [3, 0, 0, 0])

    def test_m270102_010000_district_freight(self):
        self.cli('old-canteen')
        self.cli('migrate', 'm270101_190000_dry_pantry')
        for version in (None, 'm270102_010000_district_freight', 'm270102_010000_district_freight'):
            if version:
                self.cli('migrate', version)
                self.assertEqual(json.loads(self.cli('read-freight')), [0, 0])
            self.http('POST', '/v1/world/economy/food', 401, error_code='WORLD_REQUEST_REJECTED')
            self.assertEqual(json.loads(self.cli('read-pantry')), [3, 0, 0, 0])

    def test_m270101_210000_drying_cargo(self):
        self.cli('old-canteen')
        self.cli('migrate', 'm270101_190000_dry_pantry')
        for version in (None, 'm270101_210000_drying_cargo', 'm270101_210000_drying_cargo'):
            if version:
                self.cli('migrate', version)
                self.assertEqual(json.loads(self.cli('read-cargo')), 0)
            self.http('POST', '/v1/world/economy/food', 401, error_code='WORLD_REQUEST_REJECTED')
            self.assertEqual(json.loads(self.cli('read-pantry')), [3, 0, 0, 0])

    def test_m270101_200000_canteen_reserve(self):
        self.cli('old-canteen')
        self.cli('migrate', 'm270101_190000_dry_pantry')
        for version in (None, 'm270101_200000_canteen_reserve', 'm270101_200000_canteen_reserve'):
            if version:
                self.cli('migrate', version)
                self.assertEqual(json.loads(self.cli('read-reserve')), [0, 0])
            self.http('POST', '/v1/world/economy/food', 401, error_code='WORLD_REQUEST_REJECTED')
            self.assertEqual(json.loads(self.cli('read-pantry')), [3, 0, 0, 0])

    def test_m270101_190000_dry_pantry(self):
        self.cli('old-canteen')
        self.cli('migrate', 'm270101_180000_paid_root_units')
        for version in (None, 'm270101_190000_dry_pantry', 'm270101_190000_dry_pantry'):
            if version:
                self.cli('migrate', version)
                self.assertEqual(json.loads(self.cli('read-pantry')), [3, 0, 0, 0])
            self.http('POST', '/v1/world/economy/food', 401, error_code='WORLD_REQUEST_REJECTED')
            self.assertEqual(json.loads(self.cli('read-paid-roots')), 0)

    def test_m270101_180000_paid_root_units(self):
        self.cli('old-canteen')
        self.cli('migrate', 'm270101_160000_canteen_lots')
        self.cli('migrate', 'm270101_170000_canteen_trip')
        for _ in range(2):
            self.cli('migrate', 'm270101_180000_paid_root_units')
            self.http('GET', '/v1/world/economy/kitchen/1', 401, error_code='WORLD_REQUEST_REJECTED')
            self.assertEqual(json.loads(self.cli('read-canteen')), [3, 0])
            self.assertEqual(json.loads(self.cli('read-haul')), 0)
            self.assertEqual(json.loads(self.cli('read-paid-roots')), 0)

    def test_m270101_170000_canteen_trip(self):
        self.cli('old-canteen')
        self.cli('migrate', 'm270101_160000_canteen_lots')
        for _ in range(2):
            self.cli('migrate', 'm270101_170000_canteen_trip')
            self.http('GET', '/v1/world/economy/kitchen/1', 401, error_code='WORLD_REQUEST_REJECTED')
            self.assertEqual(json.loads(self.cli('read-canteen')), [3, 0])
            self.assertEqual(json.loads(self.cli('read-haul')), 0)

    def test_m270101_160000_canteen_lots(self):
        self.cli('old-canteen')
        path = '/v1/world/economy/kitchen/1'
        self.http('GET', path, 401, error_code='WORLD_REQUEST_REJECTED')
        for _ in range(2):
            self.cli('migrate', 'm270101_160000_canteen_lots')
            self.http('GET', path, 401, error_code='WORLD_REQUEST_REJECTED')
            self.assertEqual(json.loads(self.cli('read-canteen')), [3, 0])

    def test_m261231_120000_walk_path(self):
        self.cli('old-walk')
        address = '/v1/world/nodes/1/presence'
        self.http('GET', address, 401, error_code='WORLD_REQUEST_REJECTED')
        original = json.loads(self.cli('read-walk'))
        for _ in range(2):
            self.cli('migrate', 'm261231_120000_walk_path')
            self.http('GET', address, 401, error_code='WORLD_REQUEST_REJECTED')
            self.assertEqual(json.loads(self.cli('read-walk')), dict(original, walk_path_json=None))

    def test_m261230_191000_voluntary_discard(self):
        self.cli('old-ground')
        address = '/v1/world/ground'
        self.http('GET', address, 401, error_code='WORLD_REQUEST_REJECTED')
        original = json.loads(self.cli('read-ground'))
        for _ in range(2):
            self.cli('migrate', 'm261230_191000_voluntary_discard')
            self.http('GET', address, 401, error_code='WORLD_REQUEST_REJECTED')
            self.assertEqual(json.loads(self.cli('read-ground')), dict(original, voluntary=None))

    def test_m261229_080000_camp_survey(self):
        self.cli('migrate', 'm260927_100000_world_foundation', 'm260927_101000_game_commands',
                 'm260928_004000_world_map_cells')
        self.cli('square-world')
        self.cli('migrate', 'm261211_120000_city_square')
        before = self.http('GET', '/v1/world/square', 200)
        placements = self.cli('square-placements')
        for _ in range(2):
            self.cli('migrate', 'm261229_080000_camp_survey')
            self.assertEqual(self.http('GET', '/v1/world/square', 200), before)
            self.assertEqual(self.cli('square-placements'), placements)

    def test_m261228_200000_world_terrain(self):
        self.cli('migrate', 'm260927_100000_world_foundation', 'm260927_101000_game_commands',
                 'm260928_004000_world_map_cells')
        self.cli('square-world')
        self.cli('migrate', 'm261211_120000_city_square')
        # The existing public square and its city must retain their identities.
        path = '/v1/world/square'
        before = self.http('GET', path, 200)
        placements = self.cli('square-placements')
        migration = 'm261228_200000_world_terrain'
        self.cli('migrate', migration)
        self.assertEqual(self.http('GET', path, 200), before)
        grids = json.loads(self.cli('city-terrain'))
        self.assertIn(before['city_id'], [int(row['id']) for row in grids])
        for city in grids:
            self.assertRegex(city['terrain_v1'], r'^[0-5]{25}$')
        self.cli('migrate', migration)
        self.assertEqual(self.http('GET', path, 200), before)
        self.assertEqual(json.loads(self.cli('city-terrain')), grids)
        self.assertEqual(self.cli('square-placements'), placements)

    def test_m261211_120000_city_square(self):
        path = '/v1/world/square'
        self.cli('migrate', 'm260927_100000_world_foundation', 'm260927_101000_game_commands',
                 'm260928_004000_world_map_cells')
        self.cli('square-world')
        self.http('GET', path, 404, error_code='SQUARE_NOT_FOUND')
        migration = 'm261211_120000_city_square'
        self.cli('migrate', migration)
        first = self.http('GET', path, 200)
        placements = json.loads(self.cli('square-placements'))
        self.assertEqual(first['city_name'], 'north-city')
        self.assertEqual(first['name'], 'Площадь')
        cities = {code for code, row in placements.items() if row['permitted']}
        self.assertEqual(cities, {'north-city', 'south-city'})
        squares = [row['id'] for code, row in placements.items() if code.startswith('city-square-')]
        self.assertEqual(len(squares), 2)
        self.assertEqual([self.http('GET', f'{path}?id={node}', 200)['city_name'] for node in squares],
                         ['north-city', 'south-city'])
        self.http('GET', f"{path}?id={first['city_id']}", 404, error_code='SQUARE_NOT_FOUND')
        self.cli('migrate', migration)
        self.assertEqual(self.http('GET', path, 200), first)
        self.assertEqual(json.loads(self.cli('square-placements')), placements)
        self.cli('hide-square-city')
        self.http('GET', f"{path}?id={first['id']}", 404, error_code='SQUARE_NOT_FOUND')
        self.assertEqual(self.http('GET', path, 200)['city_name'], 'south-city')

    def test_m261204_180000_referral_weekly_schedule(self):
        migration = 'm261204_180000_referral_weekly_schedule'
        self.cli('contest-admin')

        def page():
            return self.http('GET', '/referral-contest/index', 200, html=True)

        def switch():
            field = re.search(r'<input[^>]*role="switch"[^>]*>', page())
            self.assertIsNotNone(field)
            return 'checked' in field.group()

        browser = build_opener(HTTPCookieProcessor())
        url = f'http://127.0.0.1:{self.port}/referral-contest/index'

        def save(value):
            with browser.open(url, timeout=5) as response:
                csrf = re.search(r'name="_csrf" value="([^"]+)"', response.read().decode())
            self.assertIsNotNone(csrf)
            form = urlencode({'_csrf': csrf[1], 'action': 'weekly-schedule', 'enabled': value}).encode()
            with browser.open(url, data=form, timeout=5) as response:
                self.assertEqual(response.geturl(), url)
                self.assertEqual(response.status, 200)

        self.assertIn('Расписание станет доступно', page())
        with patch.dict(environment, REFERRAL_CONTEST_START=''):
            self.cli('migrate', migration)
            self.assertFalse(switch())
        with patch.dict(environment, REFERRAL_CONTEST_START='2026-11-23'):
            self.cli('migrate', migration)
            self.assertTrue(switch())
            save('0')
            self.cli('migrate', migration)
            self.assertFalse(switch())
        save('1')
        self.assertTrue(switch())

    def test_m261222_060000_world_player_days(self):
        migration = 'm261222_060000_world_player_days'
        self.cli('migrate', 'm260927_100000_world_foundation', 'm260927_101000_game_commands')
        self.cli('world')
        self.cli('pilot-member')
        def heartbeat(visit):
            return self.http('POST', '/v1/users/heartbeat', 200, body=json.dumps({'visit': visit}), token='http-fixture-member')
        before = heartbeat(True)
        self.assertIn('windowSeconds', before)
        self.cli('migrate', migration)
        self.assertIsNone(json.loads(self.cli('pilot-since')))
        self.cli('history', 'm260927_100000_world_foundation')
        self.assertIsNone(json.loads(self.cli('pilot-since')))
        self.cli('mark-applied', migration)
        self.assertEqual(json.loads(self.cli('pilot-since')), 1)
        self.assertEqual(heartbeat(False), before)
        self.assertEqual(json.loads(self.cli('pilot-days')), [])
        heartbeat(True)
        rows = json.loads(self.cli('pilot-days'))
        self.assertEqual([row['kind'] for row in rows], ['visit'])
        self.cli('migrate', migration)
        self.assertEqual(heartbeat(True), before)
        self.assertEqual(json.loads(self.cli('pilot-days')), rows)
        self.cli('pilot-peer')

        # Use the same endpoint from two clients. Measure loopback latency, never gate CI on wall time.
        def visit(token):
            started = time.monotonic()
            result = request(self.port, 'POST', '/v1/users/heartbeat', 200, body='{"visit":true}', token=token)
            self.assertEqual(result, before)
            return (time.monotonic() - started) * 1000

        with ThreadPoolExecutor(max_workers=2) as pool:
            durations = sorted(pool.map(visit, ['http-fixture-member', 'pilot-peer'] * 20))
        print(f'PILOT heartbeat clients=2 requests=40 p95_ms={durations[37]:.1f}', flush=True)
        self.assertEqual(json.loads(self.cli('pilot-days')), rows)
        self.assertEqual([row['kind'] for row in json.loads(self.cli('pilot-days', '2'))], ['visit'])

    def test_worker_recovers_an_expired_delivery_without_duplicating_the_event(self):
        self.cli('migrate', 'm260927_100000_world_foundation', 'm260927_101000_game_commands',
                 'm261130_120000_world_activity', 'm261202_020000_activity_display_mode')
        self.cli('world')
        self.cli('event', 'force')
        job = self.cli('claim-and-exit').strip()
        self.assertEqual(json.loads(self.cli('worker'))['completed'], 0)
        self.assertEqual(validate_chronicle(self.http('GET', chronicle, 200))['items'], [])
        self.cli('expire-lease', job)
        self.assertEqual(json.loads(self.cli('worker')), {'dispatched': 0, 'completed': 1, 'failed': 0})
        event, = validate_chronicle(self.http('GET', chronicle, 200))['items']
        state = json.loads(self.cli('delivery-status', job))
        self.assertEqual((state['status'], int(state['attempts']), int(state['fencing_token'])), ('done', 2, 2))
        self.assertEqual(json.loads(self.cli('worker')), {'dispatched': 0, 'completed': 0, 'failed': 0})
        self.assertEqual(validate_chronicle(self.http('GET', chronicle, 200))['items'], [event])

    def test_m261202_020000_activity_display_mode(self):
        self.http('GET', chronicle, 503, error_code='SCHEMA_NOT_READY')
        self.cli('migrate', 'm260927_100000_world_foundation', 'm260927_101000_game_commands',
                 'm261130_120000_world_activity')
        self.cli('world')

        def page():
            return validate_chronicle(self.http('GET', chronicle, 200))

        self.cli('event', 'ranked')
        self.assertEqual(page()['items'], [])
        self.assertEqual(json.loads(self.cli('worker')), {'dispatched': 1, 'completed': 1, 'failed': 0})
        old, = page()['items']
        self.assertEqual((old['display_mode'], old['type'], old['version']), ('ranked', 'world.mining.completed', 1))

        self.cli('migrate', 'm261202_020000_activity_display_mode')
        self.assertEqual(page()['items'], [old])
        self.cli('event', 'force')
        self.assertEqual(page()['items'], [old])
        self.assertEqual(json.loads(self.cli('worker')), {'dispatched': 1, 'completed': 1, 'failed': 0})
        new, previous = page()['items']
        self.assertEqual(previous, old)
        self.assertEqual((new['version'], new['display_mode'], new['node_id']), (1, 'force', 1))
        self.assertIsNone(new['map_node_id'])  # The pre-map root is public text only.
        self.assertGreater(new['cursor'], old['cursor'])
        self.cli('migrate', 'm261202_020000_activity_display_mode')
        self.assertEqual(json.loads(self.cli('worker')), {'dispatched': 0, 'completed': 0, 'failed': 0})
        self.assertEqual(page()['items'], [new, old])


class DeployedRelease(unittest.TestCase):
    def test_postgres_switch_is_specific_to_test(self):
        with TemporaryDirectory() as work:
            marker = Path(work) / 'active'
            old, new = {'postgresql_major': 11}, {'postgresql_major': 16}
            self.assertEqual(database_version('test', old, marker), 11)
            with self.assertRaises(RuntimeError):
                database_version('test', new, marker)
            self.assertEqual(database_version('production', new, marker), 16)
            marker.touch()
            self.assertEqual(database_version('test', new, marker), 16)
            self.assertEqual(database_version('production', new, marker), 16)
            for target, wrong in [('test', old), ('test', {}), ('production', old)]:
                with self.assertRaises(RuntimeError):
                    database_version(target, wrong, marker)

    def test_test_volume_must_match_marker_and_cannot_reinitialize(self):
        token = 'a' * 32
        config = test_cluster.override(token)
        self.assertIn('external:', config)
        self.assertIn('ablaki_test16_' + token, config)
        self.assertIn('PG_VERSION', config)
        self.assertNotIn('postgresdata:', config)
        with self.assertRaises(RuntimeError):
            test_cluster.override('invalid')
        db = {'Config': {'Labels': {'com.docker.compose.project': 'ablaki', 'com.docker.compose.service': 'postgres'},
                         'Env': []}, 'State': {'Running': True},
              'NetworkSettings': {'Networks': {'ablaki_default': {}}},
              'Mounts': [{'Destination': '/data/postgres', 'Name': 'ablaki_postgresdata'}]}
        with patch.object(test_cluster, 'inspect', return_value=db), self.assertRaisesRegex(RuntimeError, 'volume'):
            test_cluster.verify_cluster(token)

    def test_pilot_needs_both_starts_and_rewards_in_the_same_city(self):
        cities = [{'two_starts_funded': True, 'two_reward_sets_funded': False},
                  {'two_starts_funded': False, 'two_reward_sets_funded': True}]
        npc = {'wallet_cr': '0.0000', 'workplaces': [{'free_cr': None}, {'free_cr': '0.0010'}]}
        report = {'cities': cities, 'npc': npc}
        self.assertEqual(pilot_funding(report),
                         'two starts=yes, rewards in same city=no, NPC wallet positive=no, positive budgets=1/2')
        cities[0]['two_reward_sets_funded'] = True
        self.assertIn('rewards in same city=yes', pilot_funding(report))
        self.assertIn('two starts=no', pilot_funding({'cities': [], 'npc': None}))

    def test_wrong_checkout_stops_readiness_check(self):
        with patch.object(sys, 'argv', ['probe', 'test', 'a' * 40]), \
                patch('subprocess.check_output', return_value=b'b' * 40), self.assertRaisesRegex(RuntimeError, 'checkout'):
            verify_deployed()

    def test_pending_migration_and_wrong_runtime_fail_readiness(self):
        for state, code, error in [
                ({'pending_migrations': ['m270101_100000_release_fixture']}, 2, 'm270101'),
                ({'pending_migrations': [], 'php': '8.1.0', 'yii': locked_yii_version()}, 0, 'version'),
                ({'pending_migrations': [], 'php': '8.3.37', 'yii': locked_yii_version()}, 0, 'version'),
                ({'pending_migrations': [], 'php': '8.3.36', 'yii': '0.0.0'}, 0, 'version')]:
            result = subprocess.CompletedProcess([], code, json.dumps(state).encode())
            with self.subTest(state=state), patch.object(sys, 'argv', ['probe', 'test', 'a' * 40]), \
                    patch('subprocess.check_output', return_value=b'a' * 40), \
                    patch('subprocess.run', return_value=result), self.assertRaisesRegex(RuntimeError, error):
                verify_deployed()

    def test_idle_worker_must_finish_a_new_cycle_without_failures(self):
        idle = b'{"dispatched":0,"completed":0,"failed":0}'
        failed = b'{"dispatched":1,"completed":0,"failed":1}'
        for output, error in [(b'', 'No fresh'), (idle + b'\n' + failed, 'failed jobs'), (idle, None)]:
            with self.subTest(output=output), patch('subprocess.check_output', side_effect=[b'true', output]) as docker:
                if error:
                    with self.assertRaisesRegex(RuntimeError, error):
                        check_worker('fixture-worker', 12345, timeout=0)
                else:
                    check_worker('fixture-worker', 12345, timeout=0)
                self.assertIn('12345', docker.call_args.args[0])


class ProductionPostgres(unittest.TestCase):
    def setUp(self):
        import tempfile
        with patch.object(sys, 'path', [str(root / 'deploy/postgresql')] + sys.path):
            import environment as postgres
        self.pg = postgres
        directory = tempfile.TemporaryDirectory()
        self.addCleanup(directory.cleanup)
        state = patch.object(postgres, 'STATE', type(root)(directory.name))
        state.start()
        self.addCleanup(state.stop)
        self.token = 'b' * 64
        (postgres.STATE / 'id').write_text(self.token)
        self.marker = postgres.STATE / 'active16'

    def test_dependency_release_verifies_live_services_without_refresh(self):
        pg = self.pg
        sha = 'a' * 40
        with patch.object(pg, 'finish') as verify, patch.object(pg, 'inspect', return_value='true') as inspect, \
                patch.object(pg, 'docker') as docker:
            with self.assertRaisesRegex(RuntimeError, 'not active'):
                pg.verify_live(sha)
            self.marker.write_text(self.token)
            for name in (pg.PRIMARY, pg.PHP, pg.WORKER, pg.SOCKET):
                inspect.side_effect = lambda service, fmt: 'false' if service == name else 'true'
                with self.assertRaisesRegex(RuntimeError, 'not running'):
                    pg.verify_live(sha)
            verify.assert_not_called()
            inspect.side_effect = None
            pg.verify_live(sha)
            verify.assert_called_once_with(sha)
            docker.assert_not_called()

    def test_release_follows_admission_and_never_falls_back_to_old_data(self):
        pg = self.pg
        with patch.object(pg, 'docker', return_value=pg.DATA11) as docker:
            self.assertEqual(pg.production_volume(self.token), (pg.DATA11, 11, 'postgres:11'))
            docker.return_value = pg.DATA11 + '\n' + pg.DATA16
            with self.assertRaisesRegex(RuntimeError, 'without admission'):
                pg.production_volume(self.token)
            self.marker.write_text('a' * 64)
            with self.assertRaisesRegex(RuntimeError, 'Invalid'):
                pg.production_volume(self.token)
            self.marker.write_text(self.token)
            with self.assertRaisesRegex(RuntimeError, 'still running'):
                pg.production_volume(self.token)
            docker.return_value = ''
            self.assertEqual(pg.production_volume(self.token), (pg.DATA16, 16, pg.IMAGE16))

    def test_recreation_cannot_initialize_storage_or_join_another_writer(self):
        pg = self.pg
        with patch.object(pg, 'docker', return_value='other') as docker:
            with self.assertRaisesRegex(RuntimeError, 'attached'):
                pg.start_existing(pg.DATA16, 16, pg.IMAGE16, self.token)
            self.assertEqual(docker.call_count, 1)
            docker.return_value = ''
            pg.start_existing(pg.DATA16, 16, pg.IMAGE16, self.token)
            args = docker.call_args.args
            self.assertIn(pg.DATA16 + ':/var/lib/postgresql/data', args)
            self.assertIn(pg.IMAGE16, args)
            self.assertEqual(args[args.index('--entrypoint') + 1], 'sh')
            self.assertIn('PG_VERSION', args[-3])
            self.assertEqual(args[-1], '16')

    def test_running_server_must_match_the_admitted_major_and_volume(self):
        pg = self.pg
        self.marker.write_text(self.token)
        def docker(*args):
            return {'ps': '', 'volume': self.token, 'image': 'pinned'}[args[0]]
        with patch.object(pg, 'docker', side_effect=docker), \
                patch.object(pg, 'existing_names', return_value={pg.PRIMARY}), \
                patch.object(pg, 'inspect', side_effect=[self.token, pg.DATA16, 'pinned', 'true']), \
                patch('subprocess.call', return_value=0), patch.object(pg, 'psql', return_value='11'), \
                self.assertRaisesRegex(RuntimeError, 'version mismatch'):
            pg.check_primary()


class MigrationCoverage(unittest.TestCase):
    def test_every_new_migration_has_a_release_api_case(self):
        legacy = set((fixtures / 'release-api-legacy.txt').read_text().splitlines())
        cases = {name[len('test_'):] for name in unittest.defaultTestLoader.getTestCaseNames(ReleaseApi)}
        for area in ('migrations', 'world-migrations'):
            for path in sorted((root / 'yii2/console' / area).glob('m*.php')):
                if area + '/' + path.name not in legacy:
                    self.assertIn(path.stem, cases, 'Add a release API test for ' + str(path.relative_to(root)))


if __name__ == '__main__':
    if '--database' in sys.argv or os.environ.get('ABL_TEST_DSN'):
        if '--database' in sys.argv:
            sys.argv.remove('--database')
        dsn = os.environ.get('ABL_TEST_DSN')
        if dsn != 'pgsql:host=127.0.0.1;port=5432;dbname=ablakin_ci':
            sys.exit('--database requires the dedicated loopback ablakin_ci database')
        environment['ABLAKIN_HTTP_TEST_DSN'] = dsn
    result = unittest.main(verbosity=2, exit=False).result
    if os.environ.get('GITHUB_ACTIONS') == 'true':
        for case, detail in result.errors + result.failures:
            message = detail.strip().replace('%', '%25').replace('\r', '%0D').replace('\n', '%0A')
            print(f'::error title={case.id()}::{message}')
    sys.exit(0 if result.wasSuccessful() and not result.skipped else 1)
