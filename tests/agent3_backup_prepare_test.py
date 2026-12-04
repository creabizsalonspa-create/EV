import importlib.util
import io
import os
from pathlib import Path
import shutil
import subprocess
import tarfile
import tempfile
import unittest
from unittest.mock import patch

ROOT = Path(__file__).resolve().parents[1]
spec = importlib.util.spec_from_file_location('prepare', ROOT / 'scripts/backup-prepare.py')
prepare = importlib.util.module_from_spec(spec)
spec.loader.exec_module(prepare)
bundle = prepare.bundle


@unittest.skipUnless(shutil.which('php') and os.name == 'posix', 'PHP and POSIX required')
class BackupPrepareTest(unittest.TestCase):
    def setUp(self):
        if subprocess.run(['php', '-r', 'exit(extension_loaded("sodium") && function_exists("posix_geteuid") ? 0 : 1);']).returncode:
            self.skipTest('PHP sodium and posix required')
        self.temp = tempfile.TemporaryDirectory()
        self.addCleanup(self.temp.cleanup)
        self.source, self.backups, self.root, self.keys = [Path(self.temp.name) / n for n in ('source', 'backups', 'recovery', 'keys')]
        for directory in (self.source, self.backups, self.root, self.keys):
            directory.mkdir(mode=0o700)
        for filename in ('business.dump', 'csms.dump'):
            self.write(self.source / filename, b'PGDMPsynthetic')
        self.manifest, self.encryption = self.keys / 'manifest', self.keys / 'encryption'
        self.write(self.manifest, b'm'*32)
        self.write(self.encryption, b'e'*32)
        self.fields = bundle.metadata('backup-1', 'a'*40, 'key-1', 1790000000)

    def write(self, path, data):
        path.write_bytes(data)
        path.chmod(0o600)

    def stage(self, member='private/probe'):
        path = self.source / 'private.tar.gz'
        with tarfile.open(path, 'w:gz') as archive:
            info = tarfile.TarInfo(member)
            info.mode = 0o600
            info.size = 4
            archive.addfile(info, io.BytesIO(b'test'))
        path.chmod(0o600)
        prepare.creation.create(self.source, self.backups, self.fields, self.manifest, self.encryption)
        return self.backups / 'backup-1'

    def execute(self, source):
        return prepare.prepare(source, self.root, self.fields, self.manifest, self.encryption)

    def test_prepare_private_archives_and_no_restore_claim(self):
        source = self.stage()
        result = self.execute(source)
        self.assertFalse(result['restore_verified'])
        self.assertTrue(result['private_archive_validated'])
        destination = self.root / 'backup-1'
        for name in ('business.dump', 'csms.dump', 'private.tar.gz'):
            self.assertEqual((destination / name).read_bytes(), (self.source / name).read_bytes())
            self.assertEqual((destination / name).stat().st_mode & 0o777, 0o600)
        self.assertEqual((destination / 'preparation.json').stat().st_mode & 0o777, 0o600)
        with self.assertRaises(bundle.BundleError):
            self.execute(source)
        self.assertEqual(list(self.root.iterdir()), [destination])

    def test_verify_preparation_detects_tampered_plaintext_receipt_and_source(self):
        source = self.stage()
        self.execute(source)
        destination = self.root / 'backup-1'
        def verify():
            return prepare.verify_preparation(source, destination, self.fields, self.manifest)
        result = verify()
        self.assertTrue(result['preparation_receipt_verified'])
        self.assertFalse(result['restore_verified'])
        for target in (destination / 'business.dump', destination / 'preparation.json',
                       source / 'csms.encrypted'):
            original = target.read_bytes()
            target.write_bytes(original + b'x')
            with self.assertRaises(bundle.BundleError):
                verify()
            target.write_bytes(original)
        self.assertTrue(verify()['preparation_receipt_verified'])

    def test_verify_rejects_extra_files_and_concurrent_plaintext_change(self):
        source = self.stage()
        self.execute(source)
        destination = self.root / 'backup-1'
        extra = destination / 'untracked'
        self.write(extra, b'not part of receipt')
        with self.assertRaises(bundle.BundleError):
            prepare.verify_preparation(source, destination, self.fields, self.manifest)
        extra.unlink()
        original = bundle.read_private
        def change(path, maximum, consume):
            result = original(path, maximum, consume)
            if path == destination / 'preparation.json':
                (destination / 'business.dump').write_bytes(b'PGDMPdifferent')
            return result
        with patch.object(bundle, 'read_private', side_effect=change):
            with self.assertRaises(bundle.BundleError):
                prepare.verify_preparation(source, destination, self.fields, self.manifest)

    def test_authenticated_but_unsafe_tar_never_published(self):
        source = self.stage('../outside')
        with self.assertRaises(prepare.guard.ArchiveError):
            self.execute(source)
        self.assertEqual(list(self.root.iterdir()), [])

    def test_wrong_key_or_tamper_never_publishes_plaintext(self):
        source = self.stage()
        self.write(self.encryption, b'x'*32)
        with self.assertRaises(bundle.BundleError):
            self.execute(source)
        self.write(self.encryption, b'e'*32)
        self.write(source / 'csms.encrypted', bundle.MAGIC + b'x'*64)
        with self.assertRaises(bundle.BundleError):
            self.execute(source)
        self.assertEqual(list(self.root.iterdir()), [])


if __name__ == '__main__':
    unittest.main()
