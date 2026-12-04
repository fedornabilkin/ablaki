import runpy
import subprocess
import tempfile
import unittest
from pathlib import Path
from unittest.mock import patch, Mock

promote = runpy.run_path(str(Path(__file__).parents[1] / 'promote-release.py'))


class PromoteTests(unittest.TestCase):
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
                        dict(name='Extended checks after test deployment / MySQL',conclusion='failure')]}
        fix = dict(head_sha='candidate',conclusion='success',event='push',head_branch='feature/recover',
                   head_repository={'full_name':'fedornabilkin/ablaki'}, path='.github/workflows/backend.yml')
        for repair, checks, accepted in [(None, [], False), (20, [], False),
                (20, [dict(name='Required checks / MySQL',conclusion='success')], True)]:
            with self.subTest(repair=repair, accepted=accepted), patch.dict(gate.__globals__, {
                    'gh':Mock(side_effect=[runs,jobs,fix,{'jobs':checks}])}):
                if accepted:
                    gate('repo','backend','candidate',repair)
                else:
                    with self.assertRaises(RuntimeError):
                        gate('repo','backend','candidate',repair)


if __name__ == '__main__':
    unittest.main()
