#!/usr/bin/env python3
import importlib.util
import subprocess
import tempfile
import unittest
import sys
from pathlib import Path
from unittest.mock import patch

sys.dont_write_bytecode = True
spec = importlib.util.spec_from_file_location('release_plan', Path(__file__).parents[1] / 'release-plan.py')
plan = importlib.util.module_from_spec(spec)
spec.loader.exec_module(plan)


class ReleasePlanTests(unittest.TestCase):
    def test_api_collection_only_adds_collection_validation(self):
        self.assertFalse(any(plan.classify(['Insomnia.json']).values()))
        php = 'yii2/common/services/user/Wallet.php'
        self.assertEqual(plan.classify(['Insomnia.json', php]), plan.classify([php]))
        self.assertTrue(plan.classify(['Insomnia.json', 'docker/php/Dockerfile'])['runtime'])
        with tempfile.TemporaryDirectory() as directory:
            path = Path(directory) / 'Insomnia.json'
            for content in ['{', '{}', '{"_type":"export","resources":[]}']:
                path.write_text(content)
                with self.assertRaises(ValueError):
                    plan.validate_api_collection(path)
        plan.validate_api_collection(Path(__file__).resolve().parents[2] / 'Insomnia.json')

    def test_docs_and_tests_do_not_publish(self):
        self.assertFalse(any(plan.classify(['docs/plan/a.md', 'AGENTS.md']).values()))
        result = plan.classify(['yii2/tests/release/world-rating.php'])
        self.assertFalse(result['publish'])
        self.assertTrue(result['database'])

    def test_minimum_covers_isolated_unit_and_loopback_changes(self):
        for path in ('yii2/tests/unit/notification-test.php', 'yii2/tests/unit/isolation.php',
                     'deploy/unit-tests.py', 'deploy/tests/api-http.py', 'yii2/tests/release/fixtures/http-entry.php'):
            with self.subTest(path=path):
                self.assertEqual({key for key, enabled in plan.classify([path]).items() if enabled}, {'checks'})
                for other in ('yii2/tests/release/world-domain-regression.php', 'docker/php/Dockerfile',
                              'yii2/console/migrations/example.php'):
                    self.assertEqual(plan.classify([path, other]), plan.classify([other]))
                self.assertTrue(all(plan.classify([path], known=False).values()))
                self.assertTrue(all(plan.classify([path], force=True).values()))

    def test_ci_tools_select_the_suites_they_run(self):
        for path in ('.github/workflows/database-inventory.yml', 'deploy/postgresql/world-autonomy.sql'):
            self.assertEqual({key for key, enabled in plan.classify([path]).items() if enabled}, {'checks'})
        for path in ('deploy/postgresql/inventory.py','deploy/postgresql/environment.py'):
            self.assertTrue(plan.classify([path])['publish'])
        for path in ('deploy/release-plan.py', 'deploy/tests/release-plan.py'):
            self.assertFalse(any(plan.classify([path]).values()))
            for other in ('yii2/composer.lock', 'docker/php/entrypoint.sh', 'yii2/common/models/Account.php'):
                self.assertEqual(plan.classify([path, other]), plan.classify([other]))
        runner = 'deploy/backend-checks.sh'
        self.assertEqual({key for key, enabled in plan.classify([runner]).items() if enabled},
                         {'checks', 'database'})
        for path in ('.github/workflows/backend-full.yml', 'deploy/tests/http_fixture.py', 'deploy/tests/release-api.py'):
            self.assertEqual(plan.classify([path]), plan.classify([runner]), path)
        for path in ('deploy/tests/pipeline.sh', 'deploy/tests/production-release.sh', 'deploy/tests/world-socket-route.py'):
            self.assertEqual({key for key, enabled in plan.classify([path]).items() if enabled}, {'checks'}, path)
        mixed = plan.classify([runner, 'docker/nginx/add/php.conf'])
        self.assertTrue(mixed['publish'] and mixed['runtime'] and mixed['database'])

    def test_ci_only_change_runs_every_check_without_a_deployment(self):
        workflow = '.github/workflows/backend.yml'
        result = plan.classify([workflow])
        self.assertEqual({key for key, enabled in result.items() if enabled}, {'checks', 'database', 'runtime'})
        for paths in ([workflow, 'yii2/api/controllers/Player.php'], ['docker/php/Dockerfile', workflow]):
            self.assertTrue(plan.classify(paths)['publish'])

    def test_unrecognized_unit_helpers_keep_full_checks(self):
        for path in ('yii2/tests/unit/custom.php', 'yii2/tests/unit/nested/new-test.php'):
            self.assertTrue(plan.classify([path])['database'])

    def test_proxy_runs_cors_without_database(self):
        result = plan.classify(['docker/nginx/add/php.conf'])
        self.assertTrue(result['runtime'] and result['publish'])
        self.assertFalse(result['database'])

    def test_gameplay_and_migrations_are_checked(self):
        light = plan.classify(['yii2/api/components/ListSerializer.php'])
        self.assertTrue(light['publish'] and light['checks'])
        self.assertFalse(light['runtime'] or light['database'])
        self.assertFalse(any(plan.classify(['deploy/promote-release.py']).values()))
        for path in ['yii2/common/modules/world/models/domain/GardenHarvest.php', 'yii2/common/services/user/Wallet.php']:
            result = plan.classify([path])
            self.assertTrue(result['database'])
            self.assertFalse(result['runtime'])
        self.assertTrue(plan.classify(['yii2/console/migrations/new.php'])['additive'])

    def test_unknown_files_and_missing_base_fail_closed(self):
        for path in ['docker/php/Dockerfile', 'yii2/composer.lock', 'new-service/code.py']:
            result = plan.classify([path])
            self.assertTrue(result['runtime'] and result['database'])
        self.assertTrue(all(plan.classify([], known=False).values()))
        self.assertTrue(all(plan.classify(['docs/a.md'], force=True).values()))

    def test_base_is_successful_publish_not_audit_or_failed_release(self):
        # A candidate run is never a successful publication.
        runs = {'workflow_runs': [{'id': 3, 'head_branch': 'master', 'head_sha': 'c'*40}, {'id': 2, 'head_branch': 'master', 'head_sha': 'b'*40}, {'id': 1, 'head_branch': 'master', 'head_sha': 'a'*40}]}
        responses = [runs, {'jobs': [{'name': 'Read-only production preflight', 'conclusion': 'success'}]}, {'jobs': [{'name': 'Deploy backend to production', 'conclusion': 'failure'}]}, {'jobs': [{'name': 'Deploy backend to production', 'conclusion': 'success'}]}]
        with patch.object(plan, 'api', side_effect=responses), patch.dict(plan.os.environ, {'GITHUB_RUN_ID': '9'}):
            self.assertEqual(plan.published_base('production'), 'a'*40)

    def test_candidate_requires_exact_commit_base_repository_and_recent_success(self):
        sha, base = 'a'*40, 'b'*40
        run = dict(id=19, run_attempt=1, head_sha=sha, event='push', conclusion='success',
                   head_branch='feature/new', head_repository={'full_name': 'team/game'},
                   created_at=plan.datetime.now(plan.timezone.utc).isoformat())
        job = dict(name='Checked production candidate '+base, conclusion='success')
        cases = [({}, {}, '19'), ({'head_sha': base}, {}, ''), ({'head_branch': 'test'}, {}, ''),
                 ({'created_at': '2020-01-01T00:00:00Z'}, {}, ''), ({'head_repository': {'full_name': 'other/game'}}, {}, ''),
                 ({}, {'name': 'Checked production candidate '+sha}, ''), ({}, {'conclusion': 'skipped'}, '')]
        for change, job_change, expected in cases:
            with self.subTest(change=change, job=job_change), patch.dict(plan.os.environ, {'GITHUB_REPOSITORY': 'team/game'}), \
                    patch.object(plan, 'api', side_effect=[{'workflow_runs': [run | change]}, {'jobs': [job | job_change]}]):
                self.assertEqual(plan.candidate_run(base, sha), expected)
        with patch.dict(plan.os.environ, {'GITHUB_REPOSITORY': 'team/game'}):
            with patch.object(plan, 'api', side_effect=[{'workflow_runs':[run]}, {'jobs':[job]}]):
                self.assertEqual(plan.candidate_run(base, sha, 'test'), '')
            with patch.object(plan, 'api', side_effect=[{'workflow_runs':[run]}, {'jobs':[dict(job, name='Checked test candidate '+base)]}]):
                self.assertEqual(plan.candidate_run(base, sha, 'test'), '19')

    def test_diff_includes_intermediate_commits_and_rename_source(self):
        with tempfile.TemporaryDirectory() as directory:
            def git(*args):
                return subprocess.check_output(['git', '-C', directory, *args], stderr=subprocess.DEVNULL).decode().strip()
            git('init'); git('config', 'user.name', 'Fixture'); git('config', 'user.email', 'fixture@example.invalid')
            root = Path(directory); (root/'source.php').write_text('one'); git('add', '.'); git('commit', '-qm', 'published'); base = git('rev-parse', 'HEAD')
            (root/'source.php').write_text('two'); git('add', '.'); git('commit', '-qm', 'failed release')
            (root/'docs').mkdir(); git('mv', 'source.php', 'docs/archive.md'); git('commit', '-qm', 'documentation')
            previous = Path.cwd()
            try:
                plan.os.chdir(directory)
                self.assertEqual(set(plan.changed_files(base, 'HEAD')), {'source.php', 'docs/archive.md'})
                self.assertIsNone(plan.changed_files('f'*40, 'HEAD'))
            finally:
                plan.os.chdir(previous)

    def test_read_only_runs_and_explicit_maintenance(self):
        for event, checks_only, maintenance, expected_publish in [
            ('schedule', '', '', False), ('pull_request', '', '', False),
            ('workflow_dispatch', 'true', 'true', False),
            ('workflow_dispatch', '', 'true', True), ('push', '', '', False),
        ]:
            with self.subTest(event=event, maintenance=maintenance), tempfile.TemporaryDirectory() as directory:
                output = Path(directory) / 'output'
                with patch.dict(plan.os.environ, {'GITHUB_EVENT_NAME': event, 'CHECKS_ONLY': checks_only,
                    'MAINTENANCE': maintenance, 'FORCE_FULL': '', 'TARGET': 'production', 'GITHUB_OUTPUT': str(output)}), \
                    patch.object(plan, 'git', return_value='a'*40), patch.object(plan, 'published_base', return_value='a'*40), \
                    patch.object(plan, 'changed_files', return_value=['docs/a.md']):
                    plan.main()
                values = dict(line.split('=', 1) for line in output.read_text().splitlines())
                self.assertEqual(values['publish'], str(expected_publish).lower())
                if event in ('schedule', 'pull_request') or maintenance:
                    self.assertEqual(values['database'], 'true')


if __name__ == '__main__':
    unittest.main()
