import runpy
import unittest
from pathlib import Path

timing = runpy.run_path(str(Path(__file__).parents[1] / 'release-timing.py'))


class TimingTests(unittest.TestCase):
    def test_owner_clock_includes_queue_and_excludes_background(self):
        def stamp(seconds):
            return f'2026-12-04T06:{seconds//60:02}:{seconds%60:02}Z'
        receipt = dict(release_id='sample', requested_at=stamp(0))
        run = dict(created_at=stamp(8), run_attempt=1, head_sha='a'*40, html_url='run')
        jobs = [dict(name=name, conclusion='success', started_at=stamp(start), completed_at=stamp(end),
                     steps=[]) for name, start, end in [('Select checks', 20, 35), ('Deploy backend to test', 40, 100),
                     ('Extended checks after test deployment / MySQL', 102, 300)]]
        report = timing['summarize'](receipt, 'backend', 'test', run, jobs)
        self.assertEqual((report['queue_seconds'],report['seconds_to_ready']), (12,100))
        self.assertIsNone(report['within_120_seconds'])
        report = timing['summarize'](receipt, 'backend', 'test', run, jobs, stamp(121))
        self.assertFalse(report['within_120_seconds'])
        jobs[1]['conclusion'] = 'failure'
        with self.assertRaises(ValueError):
            timing['summarize'](receipt, 'backend', 'test', run, jobs, stamp(121))


if __name__ == '__main__':
    unittest.main()
