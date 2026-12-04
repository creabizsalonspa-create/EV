import importlib.util
from pathlib import Path
import tempfile
import unittest

ROOT = Path(__file__).resolve().parents[1]
spec = importlib.util.spec_from_file_location('retention', ROOT / 'scripts/backup-retention.py')
retention = importlib.util.module_from_spec(spec)
spec.loader.exec_module(retention)
bundle = retention.bundle
NOW = 1790000000


class RetentionTest(unittest.TestCase):
    def setUp(self):
        self.tmp = tempfile.TemporaryDirectory()
        self.addCleanup(self.tmp.cleanup)
        self.root = Path(self.tmp.name) / 'backups'
        self.root.mkdir(mode=0o700)
        self.key = b'k'*32

    def add(self, name, age):
        path = self.root / name
        path.mkdir(mode=0o700)
        for filename in bundle.ARCHIVES:
            archive = path / filename
            archive.write_bytes(bundle.MAGIC + b'x'*64)
            archive.chmod(0o600)
        fields = bundle.metadata(name, 'a'*40, 'key-1', NOW-age*retention.DAY)
        bundle.seal(path, fields, self.key)
        return path

    def test_authenticated_inventory_keeps_minimum_ties_holds_and_recent(self):
        for name, age in [('a', 1), ('b', 10), ('c', 10), ('d', 40), ('e', 50)]:
            self.add(name, age)
        before = {p: p.read_bytes() for p in self.root.rglob('*') if p.is_file()}
        records = retention.inventory(self.root, self.key, 'key-1', NOW)
        result = retention.plan(records, NOW, 7, 2, ['e'])
        self.assertEqual([r['backup_id'] for r in result['entries'] if r['disposition']=='review_expired'], ['d'])
        self.assertFalse(result['deletion_authorized'])
        self.assertFalse(result['restore_verified'])
        self.assertTrue(result['minimum_met'])
        self.assertEqual(before, {p: p.read_bytes() for p in self.root.rglob('*') if p.is_file()})

    def test_tampered_archive_aborts_entire_inventory(self):
        path = self.add('a', 2)
        (path / bundle.ARCHIVES[0]).write_bytes(bundle.MAGIC + b'y'*64)
        with self.assertRaises(bundle.BundleError):
            retention.inventory(self.root, self.key, 'key-1', NOW)

    def test_wrong_key_future_clock_unknown_hold_and_short_inventory(self):
        self.add('a', 2)
        with self.assertRaises(bundle.BundleError):
            retention.inventory(self.root, b'z'*32, 'key-1', NOW)
        with self.assertRaises(bundle.BundleError):
            retention.inventory(self.root, self.key, 'other', NOW)
        rows = retention.inventory(self.root, self.key, 'key-1', NOW)
        with self.assertRaises(bundle.BundleError):
            retention.plan(rows, NOW, 1, 2, ['missing'])
        result = retention.plan(rows, NOW, 1, 2, [])
        self.assertFalse(result['minimum_met'])
        self.assertEqual(result['entries'][0]['disposition'], 'retain')
        self.add('future', -1)
        with self.assertRaises(bundle.BundleError):
            retention.inventory(self.root, self.key, 'key-1', NOW)

    def test_symlink_and_renamed_bundle_rejected(self):
        path = self.add('a', 2)
        path.rename(self.root / 'b')
        with self.assertRaises(bundle.BundleError):
            retention.inventory(self.root, self.key, 'key-1', NOW)
        (self.root / 'b').rename(path)
        (self.root / 'alias').symlink_to(path, target_is_directory=True)
        with self.assertRaises(bundle.BundleError):
            retention.inventory(self.root, self.key, 'key-1', NOW)


if __name__ == '__main__':
    unittest.main()
