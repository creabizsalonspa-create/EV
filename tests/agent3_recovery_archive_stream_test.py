import hashlib
import importlib.util
import io
import os
from pathlib import Path
import tempfile
import unittest

ROOT = Path(__file__).resolve().parents[1]
spec = importlib.util.spec_from_file_location('stream', ROOT / 'scripts/recovery-archive-stream.py')
stream = importlib.util.module_from_spec(spec)
spec.loader.exec_module(stream)


class RecoveryArchiveStreamTest(unittest.TestCase):
    def setUp(self):
        self.temp = tempfile.TemporaryDirectory()
        self.addCleanup(self.temp.cleanup)
        self.path = Path(self.temp.name) / 'archive'
        self.data = b'PGDMP' + b'x' * (2 * 1048576)
        self.path.write_bytes(self.data)
        self.path.chmod(0o600)
        self.digest = hashlib.sha256(self.data).hexdigest()

    def test_exact_multichunk_bytes(self):
        output = io.BytesIO()
        stream.stream_archive(self.path, self.digest, output)
        self.assertEqual(output.getvalue(), self.data)

    def test_wrong_digest_rejected_before_output(self):
        output = io.BytesIO()
        with self.assertRaises(stream.StreamError):
            stream.stream_archive(self.path, 'a'*64, output)
        self.assertEqual(output.getvalue(), b'')

    def test_symlink_hardlink_shared_permissions_and_fifo_rejected(self):
        root = self.path.parent
        alias = root / 'alias'
        alias.symlink_to(self.path)
        with self.assertRaises(stream.StreamError):
            stream.stream_archive(alias, self.digest, io.BytesIO())
        alias.unlink()
        os.link(self.path, alias)
        with self.assertRaises(stream.StreamError):
            stream.stream_archive(self.path, self.digest, io.BytesIO())
        alias.unlink()
        self.path.chmod(0o640)
        with self.assertRaises(stream.StreamError):
            stream.stream_archive(self.path, self.digest, io.BytesIO())
        os.mkfifo(alias, 0o600)
        with self.assertRaises(stream.StreamError):
            stream.stream_archive(alias, self.digest, io.BytesIO())

    def test_mutation_during_output_invalidates_stream(self):
        path = self.path
        class MutatingOutput(io.BytesIO):
            def write(self, data):
                with path.open('r+b') as archive:
                    archive.seek(-1, os.SEEK_END)
                    archive.write(b'z')
                return super().write(data)
        with self.assertRaises(stream.StreamError):
            stream.stream_archive(path, self.digest, MutatingOutput())

    def test_path_replacement_and_short_consumer_fail(self):
        path = self.path
        class ReplacingOutput(io.BytesIO):
            def write(self, data):
                replacement = path.with_name('replacement')
                replacement.write_bytes(path.read_bytes())
                replacement.chmod(0o600)
                replacement.replace(path)
                return super().write(data)
        with self.assertRaises(stream.StreamError):
            stream.stream_archive(path, self.digest, ReplacingOutput())
        class ShortOutput(io.BytesIO):
            def write(self, data):
                return 0
        with self.assertRaises(stream.StreamError):
            stream.stream_archive(path, self.digest, ShortOutput())


if __name__ == '__main__':
    unittest.main()
