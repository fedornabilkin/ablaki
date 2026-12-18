from pathlib import Path
import tempfile
import hashlib
import unittest
from unittest.mock import patch
import collections
import time
import once


class Tests(unittest.TestCase):
    def setUp(self):
        tmp = tempfile.TemporaryDirectory()
        self.addCleanup(tmp.cleanup)
        self.root = Path(tmp.name)
        self.d = self.root / 'node_modules'
        self.d.mkdir()
        (self.d / 'package').touch()
        self.stats = collections.Counter()
        self.image = 'sha256:' + 'b'*64
        self.meta = dict(Id=self.image, RepoTags=[], RepoDigests=[], Created='2025-01-01', Config={'Env':['PHP_VERSION=8']})

    def test_require_matched_manifest(self):
        a,b = (self.root / name for name in ['package.json','package-lock.json'])
        a.write_bytes(b'a')
        with patch.object(once, 'MODULES', {self.root: tuple(hashlib.sha256(c).hexdigest() for c in [b'a',b'b'])}):
            self.assertFalse(once.manifest(self.root))
            b.write_bytes(b'wrong')
            self.assertFalse(once.manifest(self.root))
            b.write_bytes(b'b')
            self.assertTrue(once.manifest(self.root))
            with patch.object(once, 'mounts', return_value=(set(),set())), patch.object(once,'idle'):
                once.dependencies(self.root, time.time()+1, self.stats, False)
                self.assertTrue(self.d.exists())
                once.dependencies(self.root, time.time()+1, self.stats, True)
                self.assertFalse(self.d.exists())
                self.assertEqual((a.read_bytes(),b.read_bytes()), (b'a',b'b'))

    def test_image_guards(self):
        ok = lambda data, protected=set(), used=set(): once.approved(self.image, data, protected, used, '2026-01-01')
        self.assertFalse(ok(self.meta))
        with patch.object(once,'APPROVED',{hashlib.sha256(self.image.encode()).hexdigest()}):
            self.assertTrue(ok(self.meta))
            self.assertFalse(ok(self.meta,{self.image}))
            self.assertFalse(ok(self.meta,set(),{self.image}))
            for meta in [dict(RepoTags=['name:tag']),dict(RepoDigests=['saved']),dict(Config={'Env':[]}),dict(Created='2026-02-01')]:
                self.assertFalse(ok(dict(self.meta,**meta)))

    def test_hardlink_must_be_inside_same_tree(self):
        import os
        os.link(self.d / "package", self.d / "bin")
        once.node_size(self.d,time.time()+5,self.stats)
        self.assertEqual(self.stats["linked"],1)
        os.link(self.d / "package",self.root / "other")
        with self.assertRaises(ValueError):
            once.node_size(self.d,time.time()+5,self.stats)

    def test_mount_protection(self):
        for mount in [self.root,self.d,self.d / 'nested']:
            with self.assertRaises(RuntimeError):
                once.idle(self.d,{mount})

    def test_missing_rollback_does_not_remove_older(self):
        state=self.root / '.php-runtime-upgrade'
        old,latest=[state / name for name in once.PHP['test']]
        (old / 'vendor').mkdir(parents=True)
        (old / 'image-reference').touch()
        (old / 'image-id').write_text(self.image)
        (self.root / 'yii2/vendor').mkdir(parents=True)
        (self.root / 'yii2/vendor/autoload.php').touch()
        latest.mkdir()
        with self.assertRaises(ValueError):
            once.old_php('test',self.root,time.time()+5,self.stats,True)
        self.assertTrue(old.exists())


if __name__ == '__main__':
    unittest.main()
