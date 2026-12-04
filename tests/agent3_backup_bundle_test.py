import importlib.util
from pathlib import Path
import tempfile
import subprocess
import shutil
import unittest
from unittest.mock import patch

ROOT = Path(__file__).resolve().parents[1]
spec = importlib.util.spec_from_file_location('bundle', ROOT / 'scripts/backup-bundle.py')
bundle = importlib.util.module_from_spec(spec)
spec.loader.exec_module(bundle)


class BackupBundleTest(unittest.TestCase):
    def setUp(self):
        self.temp = tempfile.TemporaryDirectory()
        self.addCleanup(self.temp.cleanup)
        self.directory = Path(self.temp.name) / 'backup'
        self.directory.mkdir(mode=0o700)
        self.keys = Path(self.temp.name) / 'keys'
        self.keys.mkdir(mode=0o700)
        self.key = self.keys / 'manifest.key'
        self.key.write_bytes(b'k' * 32)
        self.key.chmod(0o600)
        for index, name in enumerate(bundle.ARCHIVES):
            path = self.directory / name
            path.write_bytes(bundle.MAGIC + bytes([index]) * 64)
            path.chmod(0o600)
        self.fields = bundle.metadata('backup-1', 'a' * 40, 'key-1', 1790000000)

    def test_seal_and_verify_never_assert_restore(self):
        sealed = bundle.seal(self.directory, self.fields, bundle.key_bytes(self.key))
        verified = bundle.verify(self.directory, self.fields, bundle.key_bytes(self.key))
        self.assertFalse(sealed['restore_verified'])
        self.assertFalse(verified['production_ready'])
        self.assertFalse(verified['cross_service_consistency_verified'])
        self.assertEqual(set(sealed['archives']), set(bundle.ARCHIVES))
        self.assertEqual((self.directory / 'bundle.json').stat().st_mode & 0o777, 0o600)

    def test_wrong_key_identity_and_ciphertext_rejected(self):
        key = bundle.key_bytes(self.key)
        bundle.seal(self.directory, self.fields, key)
        for fields, selected_key in [(self.fields, b'x' * 32), ({**self.fields, 'backup_id': 'other'}, key),
                                     ({**self.fields, 'source_sha': 'b' * 40}, key),
                                     ({**self.fields, 'snapshot_epoch': 1790000001}, key)]:
            with self.assertRaises(bundle.BundleError):
                bundle.verify(self.directory, fields, selected_key)
        path = self.directory / bundle.ARCHIVES[0]
        path.write_bytes(bundle.MAGIC + b'x' * 64)
        with self.assertRaises(bundle.BundleError):
            bundle.verify(self.directory, self.fields, key)

    def test_duplicate_seal_does_not_replace_manifest(self):
        key = bundle.key_bytes(self.key)
        bundle.seal(self.directory, self.fields, key)
        manifest = self.directory / 'bundle.json'
        before = manifest.read_bytes()
        with self.assertRaises(bundle.BundleError):
            bundle.seal(self.directory, self.fields, key)
        self.assertEqual(manifest.read_bytes(), before)

    def test_missing_plaintext_symlink_and_shared_files_rejected(self):
        path = self.directory / bundle.ARCHIVES[0]
        original = path.read_bytes()
        for data, mode in [(b'PGDMP' + b'x' * 64, 0o600), (original, 0o640)]:
            path.write_bytes(data)
            path.chmod(mode)
            with self.assertRaises(bundle.BundleError):
                bundle.seal(self.directory, self.fields, b'k' * 32)
        path.unlink()
        with self.assertRaises(OSError):
            bundle.seal(self.directory, self.fields, b'k' * 32)
        path.symlink_to(self.key)
        with self.assertRaises(bundle.BundleError):
            bundle.seal(self.directory, self.fields, b'k' * 32)
        self.assertFalse((self.directory / 'bundle.json').exists())

    def test_modified_manifest_rejected_without_parsing(self):
        key = bundle.key_bytes(self.key)
        bundle.seal(self.directory, self.fields, key)
        path = self.directory / 'bundle.json'
        path.write_bytes(path.read_bytes().replace(b'false', b'0', 1))
        with self.assertRaises(bundle.BundleError):
            bundle.verify(self.directory, self.fields, key)

    def test_verification_detects_change_while_manifest_is_read(self):
        key = bundle.key_bytes(self.key)
        bundle.seal(self.directory, self.fields, key)
        original = bundle.read_private

        def change_after_manifest(path, maximum, consume):
            result = original(path, maximum, consume)
            if path.name == 'bundle.json':
                (self.directory / bundle.ARCHIVES[0]).write_bytes(bundle.MAGIC + b'z' * 64)
            return result

        with patch.object(bundle, 'read_private', side_effect=change_after_manifest):
            with self.assertRaisesRegex(bundle.BundleError, 'changed during verification'):
                bundle.verify(self.directory, self.fields, key)

    @unittest.skipUnless(shutil.which('php'), 'PHP CLI required')
    def test_authenticate_three_real_streams_without_plaintext_publication(self):
        php = shutil.which('php')
        probe = subprocess.run([php, '-r', 'exit(extension_loaded("sodium") && function_exists("posix_geteuid") ? 0 : 1);'])
        if probe.returncode:
            self.skipTest('PHP sodium/posix required')
        encryption = self.keys / 'encryption.key'
        encryption.write_bytes(b'e'*32)
        encryption.chmod(0o600)
        plain = self.keys / 'synthetic'
        plain.write_bytes(b'private synthetic payload'*10000)
        plain.chmod(0o600)
        for name in bundle.ARCHIVES:
            destination = self.directory / name
            destination.unlink()
            subprocess.run([php, str(ROOT / 'scripts/backup-secretstream.php'), 'encrypt',
                            str(plain), str(destination), str(encryption)], check=True, capture_output=True)
        manifest_key = bundle.key_bytes(self.key)
        bundle.seal(self.directory, self.fields, manifest_key)
        before = {p.name: p.read_bytes() for p in self.directory.iterdir()}
        result = bundle.authenticate(self.directory, self.fields, manifest_key, encryption)
        self.assertTrue(result['ciphertext_streams_authenticated'])
        self.assertFalse(result['restore_verified'])
        self.assertEqual(before, {p.name: p.read_bytes() for p in self.directory.iterdir()})
        with self.assertRaises(bundle.BundleError):
            bundle.authenticate(self.directory, self.fields, manifest_key, self.key)
        encryption.write_bytes(b'w'*32)
        with self.assertRaises(bundle.BundleError):
            bundle.authenticate(self.directory, self.fields, manifest_key, encryption)
        self.assertEqual(before, {p.name: p.read_bytes() for p in self.directory.iterdir()})

    def test_cli_key_must_be_outside_backup_set(self):
        nested = self.directory / 'nested'
        nested.mkdir(mode=0o700)
        key = nested / 'manifest.key'
        key.write_bytes(b'k' * 32)
        key.chmod(0o600)
        args = ['seal', '--directory', str(self.directory), '--manifest-key', str(key),
                '--backup-id', 'backup-1', '--source-sha', 'a'*40, '--key-id', 'key-1',
                '--snapshot-epoch', '1790000000']
        self.assertEqual(bundle.main(args), 1)
        self.assertFalse((self.directory / 'bundle.json').exists())


if __name__ == '__main__':
    unittest.main()
