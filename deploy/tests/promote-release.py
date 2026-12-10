import runpy
import subprocess
import tempfile
import unittest
import json
from concurrent.futures import ThreadPoolExecutor
from threading import Barrier
from pathlib import Path
from unittest.mock import patch, Mock

promote = runpy.run_path(str(Path(__file__).parents[1] / 'promote-release.py'))


class PromoteTests(unittest.TestCase):
    def test_two_competing_fast_forwards_keep_one_release_and_preserve_both_candidates(self):
        with tempfile.TemporaryDirectory() as folder:
            root = Path(folder)
            source = root/'source'
            subprocess.check_call(['git','init','-q',str(source)])
            def git(*args):
                return subprocess.check_output(['git','-C',str(source),*args],text=True).strip()
            git('config','user.name','Fixture')
            git('config','user.email','fixture@example.invalid')
            git('commit','--allow-empty','-qm','base')
            base = git('rev-parse','HEAD')
            git('update-ref','refs/heads/test',base)
            tree = git('rev-parse','HEAD^{tree}')
            candidates = [git('commit-tree',tree,'-p',base,'-m',name) for name in ('one','two')]
            barrier = Barrier(2)
            def compete(sha):
                barrier.wait(timeout=10)
                return subprocess.run(['git','-C',str(source),'update-ref','refs/heads/test',sha,base],
                                      capture_output=True,timeout=30).returncode
            with ThreadPoolExecutor(max_workers=2) as pool:
                status = list(pool.map(compete,candidates))
            self.assertEqual(status.count(0),1)
            self.assertEqual(git('rev-parse','refs/heads/test'), candidates[status.index(0)])

    def test_one_command_orders_publications_and_stops_before_production_on_test_failure(self):
        run = promote['main']
        with tempfile.TemporaryDirectory() as folder:
            manifest = Path(folder)/'release.json'
            revision = {'base':'a'*40, 'sha':'b'*40}
            manifest.write_text(json.dumps({c:dict(directory=c,test=revision,production=revision)
                                           for c in ('frontend','backend')}))
            for fail, expected in [(False,['backend/test','frontend/test','backend/production','frontend/production']),
                                   (True,['backend/test','frontend/test'])]:
                observed = []
                def check(url, component, target, *_):
                    observed.append(component+'/'+target)
                    if fail and component=='frontend' and target=='test':
                        raise RuntimeError('Test smoke failed')
                with patch('sys.argv',['promote',str(manifest),'--production','--apply']), patch.dict(run.__globals__,
                        {'validate':Mock(), 'paired':lambda *_:True, 'publish_ref':Mock(), 'background_gate':Mock(), 'await_publication':check}):
                    if fail:
                        with self.assertRaises(RuntimeError):
                            run()
                    else:
                        run()
                self.assertEqual(observed, expected)

    def test_validate_accepts_same_checked_files_and_rejects_an_untested_delta(self):
        with tempfile.TemporaryDirectory() as repo:
            git = lambda *args: subprocess.check_output(['git', '-C', repo, *args], text=True).strip()
            git('init', '-q')
            git('config','user.name','Fixture')
            git('config','user.email','fixture@example.invalid')
            git('remote','add','origin','https://github.com/fedornabilkin/ablaki.git')
            git('commit','--allow-empty','-qm','base')
            base = git('rev-parse','HEAD')
            Path(repo,'page').write_text('one')
            git('add','page')
            git('commit','-qm','tested')
            tip = git('rev-parse','HEAD')
            spec = dict(directory=repo, test=dict(base=base,sha=tip), production=dict(base=base,sha=tip))
            promote['validate']({'backend':spec},True)
            spec['production'] = dict(base=base, sha=base)
            with self.assertRaises(ValueError):
                promote['validate']({'backend':spec},True)

    def test_repeat_and_moved_base_never_push(self):
        function = promote['publish_ref']
        push = Mock()
        candidate = dict(base='a',sha='b')
        with patch.dict(function.__globals__, {'git':push,'gh':lambda _: {'object':{'sha':'b'}}}):
            function('.', 'repo', 'test', candidate)
        with patch.dict(function.__globals__, {'git':push,'gh':lambda _: {'object':{'sha':'new'}}}):
            with self.assertRaises(RuntimeError):
                function('.', 'repo', 'test', candidate)
        push.assert_not_called()

    def test_red_background_allows_only_a_repair_that_passed_the_failed_suite(self):
        gate = promote['background_gate']
        runs = {'workflow_runs':[dict(id=10,html_url='test-run')]}
        jobs = {'jobs':[dict(name='Deploy backend to test',conclusion='success'),
                        dict(name='Extended checks after test deployment / PostgreSQL',conclusion='failure')]}
        fix = dict(head_sha='candidate',conclusion='success',event='push',head_branch='feature/recover',
                   head_repository={'full_name':'fedornabilkin/ablaki'}, path='.github/workflows/backend.yml')
        for repair, checks, accepted in [(None, [], False), (20, [], False),
                (20, [dict(name='Required checks / PostgreSQL',conclusion='success')], True)]:
            with self.subTest(repair=repair, accepted=accepted), patch.dict(gate.__globals__, {
                    'gh':Mock(side_effect=[runs,jobs,fix,{'jobs':checks}])}):
                if accepted:
                    gate('repo','backend','candidate',repair)
                else:
                    with self.assertRaises(RuntimeError):
                        gate('repo','backend','candidate',repair)


if __name__ == '__main__':
    unittest.main()
