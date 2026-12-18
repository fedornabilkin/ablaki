import collections
import os
from pathlib import Path
import tempfile
import time
import unittest
from unittest.mock import patch

import rotate
import install


class Rotation(unittest.TestCase):
    def setUp(self):
        tmp = tempfile.TemporaryDirectory()
        self.addCleanup(tmp.cleanup)
        self.root = Path(tmp.name)
        self.base = self.root / 'base'
        self.releases = self.base / 'releases'
        self.incoming = self.base / 'incoming'
        self.web = self.root / 'web'
        self.logs = self.root / 'yii2/api/runtime/logs'
        for path in (self.releases, self.incoming, self.web, self.logs):
            path.mkdir(parents=True)
        self.changes = collections.Counter()
        self.cutoff = time.time() - 14 * rotate.DAY
        self.lock = self.releases / '.deploy.lock'
        self.lock.touch()
        self.shas = ['%040x' % i for i in range(10)]
        for i, sha in enumerate(self.shas):
            source, transport = self.releases / sha, self.incoming / sha
            source.mkdir()
            transport.mkdir()
            flag = self.releases / (sha + '.ready')
            flag.write_text(sha)
            (source / 'deploy-version.txt').write_text(sha)
            (source / 'index.html').write_text('ok')
            (transport / 'frontend-deploy.sh').touch()
            for item in (source, transport, flag, *source.iterdir(), *transport.iterdir()):
                self.old(item, i)
        (self.releases / '.current').write_text(self.shas[0])
        (self.web / 'deploy-version.txt').write_text(self.shas[0])
        (self.web / 'index.html').write_text('published')

    def old(self, file, i=0):
        t = self.cutoff - 30 * rotate.DAY + i
        os.utime(str(file), (t, t))

    def apply(self, enabled=True):
        self.changes.clear()
        rotate.frontend(self.base, self.web, self.cutoff, self.changes, enabled)

    def test_preserve_other_entries_and_refuse_conflicts(self):
        for old in (b'', b'MAILTO=""\n1 2 * * * date', b'# unrelated\n'):
            result = install.updated(old)
            self.assertTrue(result.startswith(old))
            self.assertEqual(install.updated(result), result)
            self.assertEqual(result.splitlines().count(install.JOB), 1)
        with self.assertRaises(ValueError):
            install.updated(install.JOB.replace(b'37 4', b'11 6'))

    def test_retention_and_repeat(self):
        self.apply(False)
        self.assertEqual(self.changes['releases'], 4)
        self.assertEqual(len(list(self.incoming.iterdir())), 10)
        self.apply()
        self.assertEqual(self.changes['incoming'], 4)
        for i, sha in enumerate(self.shas):
            for file in (self.releases / sha, self.releases / (sha + '.ready'), self.incoming / sha):
                self.assertEqual(file.exists(), i == 0 or i >= 5)
        self.apply()
        self.assertEqual(self.changes['releases'], 0)

    def test_keep_by_readiness_and_protect_new_upload(self):
        self.old(self.releases / (self.shas[1] + '.ready'), 60)
        transport = self.incoming / self.shas[2]
        (transport / 'frontend-deploy.sh').touch()
        self.apply()
        for sha in [self.shas[1], self.shas[2], self.shas[5]]:
            self.assertTrue((self.releases / sha).exists())

    def test_keep_invalid_or_foreign(self):
        (self.releases / (self.shas[1] + '.ready')).write_text(self.shas[0])
        (self.releases / self.shas[2] / 'deploy-version.txt').write_text(self.shas[0])
        (self.incoming / self.shas[3] / 'notes').touch()
        (self.releases / self.shas[4] / 'link').symlink_to(self.web)
        (self.releases / 'pre-automation').mkdir()
        for path in [self.releases / self.shas[4], self.incoming / self.shas[3]]:
            self.old(path)
        self.apply()
        self.assertEqual(self.changes['releases'], 0)
        self.assertTrue((self.releases / 'pre-automation').exists())

    def test_deploy_lock_and_version_mismatch(self):
        with rotate.locked(self.lock), self.assertRaises(BlockingIOError):
            self.apply()
        (self.web / 'deploy-version.txt').write_text(self.shas[1])
        with self.assertRaises(ValueError):
            self.apply()
        self.assertEqual(len(list(self.incoming.iterdir())), 10)

    def test_keep_live_new_open_and_linked_logs(self):
        for name in ('app.log.1', 'app.log.2.gz', 'app.log.3', 'app.log.4', 'app.log', 'dump.log.1'):
            file = self.logs / name
            file.write_text('fixture')
            if name != 'app.log.3':
                self.old(file)
        (self.logs / 'app.log.5').symlink_to(self.logs / 'app.log')
        with rotate.locked(self.logs / 'app.log.4'):
            rotate.logs(self.root, self.cutoff, self.changes, True)
        self.assertEqual(self.changes['logs'], 2)
        self.assertEqual(sorted(x.name for x in self.logs.iterdir()),
                         ['app.log', 'app.log.3', 'app.log.4', 'app.log.5', 'dump.log.1'])

    def test_failed_or_busy_frontend_does_not_remove_releases(self):
        sites = {'test': (self.base, self.web, self.root)}
        with patch.object(rotate, 'SITES', sites):
            with rotate.locked(self.lock):
                self.assertEqual(rotate.rotate(True)['test']['frontend_busy'], 1)
            (self.web / 'deploy-version.txt').unlink()
            self.assertTrue(rotate.rotate(True)['error'])
        self.assertEqual(len(list(self.incoming.iterdir())), 10)


if __name__ == '__main__':
    unittest.main()
