import importlib.util
import os
from pathlib import Path
import shutil
import subprocess
import tempfile
import unittest
from unittest.mock import patch

ROOT = Path(__file__).resolve().parents[1]
spec = importlib.util.spec_from_file_location('create', ROOT / 'scripts/backup-create.py')
create = importlib.util.module_from_spec(spec)
spec.loader.exec_module(create)
bundle = create.bundle


@unittest.skipUnless(shutil.which('php') and os.name == 'posix', 'PHP and POSIX required')
class BackupCreateTest(unittest.TestCase):
    def setUp(self):
        probe = subprocess.run(['php', '-r', 'exit(extension_loaded("sodium") && function_exists("posix_geteuid") ? 0 : 1);'])
        if probe.returncode:
            self.skipTest('PHP sodium and posix required')
        self.temp = tempfile.TemporaryDirectory()
        self.addCleanup(self.temp.cleanup)
        self.source, self.root, self.keys = [Path(self.temp.name) / n for n in ('source', 'backups', 'keys')]
        for directory in (self.source, self.root, self.keys):
            directory.mkdir(mode=0o700)
        for filename, magic in create.INPUTS.values():
            self.write(self.source / filename, magic + b'synthetic payload' * 100)
        self.manifest, self.encryption = self.keys / 'manifest', self.keys / 'encryption'
        self.write(self.manifest, b'm'*32)
        self.write(self.encryption, b'e'*32)
        self.fields = bundle.metadata('backup-1', 'a'*40, 'key-1', 1790000000)

    def write(self, path, data):
        path.write_bytes(data)
        path.chmod(0o600)

    def execute(self):
        return create.create(self.source, self.root, self.fields, self.manifest, self.encryption)

    def test_creation_is_authenticated_private_and_preserves_sources(self):
        before = {p.name: p.read_bytes() for p in self.source.iterdir()}
        result = self.execute()
        self.assertTrue(result['ciphertext_streams_authenticated'])
        self.assertFalse(result['restore_verified'])
        destination = self.root / 'backup-1'
        self.assertEqual(set(p.name for p in destination.iterdir()), set(bundle.ARCHIVES) | {'bundle.json'})
        self.assertEqual(before, {p.name: p.read_bytes() for p in self.source.iterdir()})
        self.assertTrue(bundle.authenticate(destination, self.fields, b'm'*32, self.encryption)['ciphertext_streams_authenticated'])
        self.assertEqual(list(self.root.iterdir()), [destination])

    def test_existing_backup_is_not_replaced(self):
        destination = self.root / 'backup-1'
        destination.mkdir(mode=0o700)
        self.write(destination / 'existing', b'keep')
        with self.assertRaises(bundle.BundleError):
            self.execute()
        self.assertEqual((destination / 'existing').read_bytes(), b'keep')

    def test_invalid_input_or_reused_key_leaves_no_bundle(self):
        self.write(self.source / 'business.dump', b'invalid')
        with self.assertRaises(bundle.BundleError):
            self.execute()
        self.write(self.source / 'business.dump', b'PGDMPvalid')
        self.write(self.encryption, b'm'*32)
        with self.assertRaises(bundle.BundleError):
            self.execute()
        self.assertEqual(list(self.root.iterdir()), [])

    def test_competing_destination_is_preserved(self):
        original = create.publish_directory
        def compete(fd, source, destination):
            (self.root / destination).mkdir(mode=0o700)
            return original(fd, source, destination)
        with patch.object(create, 'publish_directory', side_effect=compete):
            with self.assertRaises(OSError):
                self.execute()
        self.assertEqual(list(self.root.iterdir()), [self.root / 'backup-1'])
        self.assertEqual(list((self.root / 'backup-1').iterdir()), [])

    def test_failed_encryption_does_not_publish(self):
        with patch.object(create.subprocess, 'run', return_value=subprocess.CompletedProcess([], 1)):
            with self.assertRaises(bundle.BundleError):
                self.execute()
        self.assertEqual(list(self.root.iterdir()), [])


if __name__ == '__main__':
    unittest.main()
