"""Verify backup and monitoring guards without connecting to Docker."""
from pathlib import Path
import tempfile
import unittest
from unittest.mock import patch

import rehearse16 as tools


class TestSourceState(unittest.TestCase):
    def setUp(self):
        tmp = tempfile.TemporaryDirectory()
        self.addCleanup(tmp.cleanup)
        self.control = Path(tmp.name)
        self.token = '1' * 32
        (self.control / 'admit16').write_text(self.token + '\n')
        self.marker = self.control / 'retired11'

    def retired(self, present, attached=False):
        volumes = ['ablaki_test16_' + self.token, 'ablaki-pg-production-data']
        if present:
            volumes.append('ablaki_postgresdata')

        def docker(*args):
            if args == ('volume', 'ls', '-q'):
                return '\n'.join(volumes)
            self.assertEqual(args, ('ps', '-aq', '--filter', 'volume=ablaki_postgresdata'))
            return 'container' if attached else ''

        with patch.object(tools, 'CONTROL', self.control), patch.object(tools, 'docker', docker):
            return tools.source_retired(self.token)

    def test_inactive_source_before_retirement(self):
        self.assertFalse(self.retired(True))
        with self.assertRaises(RuntimeError):
            self.retired(True, attached=True)

    def test_unexpected_disappearance(self):
        with self.assertRaises(RuntimeError):
            self.retired(False)

    def test_retirement_only_for_same_admission(self):
        self.marker.write_text(self.token + '\n')
        self.assertTrue(self.retired(False))
        with self.assertRaises(RuntimeError):
            self.retired(True)
        self.marker.write_text('2' * 32)
        with self.assertRaises(RuntimeError):
            self.retired(False)

    def test_receipt_must_be_a_regular_file(self):
        self.marker.symlink_to(self.control / 'admit16')
        with self.assertRaises(RuntimeError):
            self.retired(False)


if __name__ == '__main__':
    unittest.main()
