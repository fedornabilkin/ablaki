from pathlib import Path
import tempfile
import unittest
from unittest.mock import patch, call
import retire11_once as r


class TestDelete(unittest.TestCase):
    def setUp(self):
        tmp = tempfile.TemporaryDirectory()
        self.addCleanup(tmp.cleanup)
        self.control = Path(tmp.name)
        self.identity = ('1' * 32, 'pg16-container')
        self.meta = {'Name': 'ablaki_postgresdata', 'Driver': 'local'}
        self.args = {}
        for module, name, result in [(r.verify16,'active',self.identity), (r.verify16,'smoke',None),
                                     (r,'candidate',self.meta), (r,'offline_version','11'), (r,'copies',1),
                                     (r,'front',None), (r,'docker',r.SOURCE), (r.tools,'source_retired',True)]:
            p = patch.object(module, name, return_value=result)
            self.args[name] = p.start()
            self.addCleanup(p.stop)
        p = patch.object(r, 'CONTROL', self.control)
        p.start()
        self.addCleanup(p.stop)

    def test_preview(self):
        r.procedure(False,{})
        self.args['docker'].assert_not_called()

    def test_stop_if_failed(self):
        for name in ('active','copies','candidate','front','smoke'):
            with self.subTest(name=name):
                self.args[name].side_effect = RuntimeError()
                with self.assertRaises(RuntimeError):
                    r.procedure(True,{})
                self.args[name].side_effect = None
                self.args['docker'].assert_not_called()

    def test_wrong_version(self):
        self.args['offline_version'].return_value='16'
        with self.assertRaises(RuntimeError):
            r.procedure(True,{})
        self.args['docker'].assert_not_called()

    def test_container_changed(self):
        self.args['active'].side_effect=[self.identity, (self.identity[0],'new')]
        with self.assertRaises(RuntimeError):
            r.procedure(True,{})
        self.args['docker'].assert_not_called()

    def test_only_one_literal_volume_and_recheck(self):
        report={}
        r.procedure(True,report)
        self.args['docker'].assert_called_once_with('volume','rm','ablaki_postgresdata')
        self.assertEqual(self.args['smoke'].call_count,2)
        self.assertTrue(report['rechecked'])
        self.assertEqual((self.control/'retired11').read_text().strip(), self.identity[0])

    def test_docker_refuses_busy_volume(self):
        self.args['docker'].side_effect=[RuntimeError('busy'),r.SOURCE]
        with self.assertRaises(RuntimeError):
            r.procedure(True,{})
        self.assertFalse((self.control/'retired11').exists())


if __name__ == '__main__':
    unittest.main()
