import sys
import tempfile
import unittest
from pathlib import Path
from unittest.mock import patch

sys.path.insert(0, str(Path(__file__).resolve().parents[1] / 'postgresql'))
import environment as env


class ProductionEnvironment(unittest.TestCase):
    def test_compose_keeps_operator_overrides_and_other_projects(self):
        source = ('version: "3"\nvolumes:\n  postgresdata:\n  redisData:\nservices:\n'
                  '  nginx:\n    image: custom/nginx\n  postgres:\n    volumes:\n'
                  '      - postgresdata:/data/postgres\n  php:\n    env_file: .env\n')
        expected = source.replace('  postgresdata:\n', '').replace(
            '  postgres:\n    volumes:\n      - postgresdata:/data/postgres\n', '')
        self.assertEqual(env.omit_service(source), expected)
        self.assertEqual(env.omit_service(expected), expected)

    def test_wrong_owner_blocks_container_and_volume_removal(self):
        with patch.object(env, 'existing_names', return_value={env.OLD}), \
                patch.object(env, 'inspect', side_effect=['old-id', 'another-project/postgres']), \
                patch.object(env, 'docker', return_value='') as docker:
            with self.assertRaisesRegex(RuntimeError, 'Wrong owner'):
                env.remove_retired(env.OLD, 'image')
            docker.assert_called_once_with('volume', 'ls', '-q')

    def test_no_deletion_without_proof_of_detached_initialized_data(self):
        volume = env.MOUNTS[env.OLD]['/data/postgres']
        with tempfile.TemporaryDirectory() as state, patch.object(env, 'STATE', Path(state)), \
                patch.object(env, 'existing_names', return_value=set()), \
                patch.object(env, 'attached', return_value=[]), patch.object(env, 'docker', return_value=volume) as docker:
            with self.assertRaisesRegex(RuntimeError, 'Cannot verify identity'):
                env.remove_retired(env.OLD, 'image')
            docker.assert_called_once_with('volume', 'ls', '-q')

    def test_detached_volume_with_new_files_is_preserved(self):
        volume = env.MOUNTS[env.UNSTARTED]['/data/postgres']
        with patch.object(env, 'existing_names', return_value=set()), patch.object(env, 'attached', return_value=[]), \
                patch.object(env, 'volume_signature', return_value='nonempty'), patch.object(env, 'docker', return_value=volume) as docker:
            with self.assertRaisesRegex(RuntimeError, 'contains data'):
                env.remove_retired(env.UNSTARTED, 'image')
            docker.assert_called_once_with('volume', 'ls', '-q')


if __name__ == '__main__':
    unittest.main()
