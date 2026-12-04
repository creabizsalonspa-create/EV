#!/usr/bin/env python3
"""Create an authenticated offline backup bundle from staged archives."""
import argparse
import ctypes
import hashlib
import hmac
import importlib.util
import json
import os
from pathlib import Path
import subprocess
import sys
import tempfile

_spec = importlib.util.spec_from_file_location('backup_bundle', Path(__file__).with_name('backup-bundle.py'))
bundle = importlib.util.module_from_spec(_spec)
_spec.loader.exec_module(bundle)

INPUTS = {'business.encrypted': ('business.dump', b'PGDMP'),
          'private.encrypted': ('private.tar.gz', b'\x1f\x8b'),
          'csms.encrypted': ('csms.dump', b'PGDMP')}


def fingerprint(path, magic):
    def consume(stream, size):
        prefix = stream.read(len(magic))
        bundle.require(prefix == magic, 'Unexpected staged archive format')
        digest = hashlib.sha256(prefix)
        remaining = size - len(prefix)
        while remaining:
            block = stream.read(min(1048576, remaining))
            bundle.require(bool(block), 'Staged archive truncated')
            digest.update(block)
            remaining -= len(block)
        return (size, digest.hexdigest())
    return bundle.read_private(path, bundle.MAX_ARCHIVE, consume)


def disjoint(a, b):
    return a != b and a not in b.parents and b not in a.parents


def publish_directory(root_fd, source_name, destination_name):
    # Linux atomic no-replace rename. Never fall back to a replacing rename.
    libc = ctypes.CDLL(None, use_errno=True)
    rename = getattr(libc, 'renameat2', None)
    bundle.require(rename is not None, 'Atomic no-replace publication unavailable')
    rename.argtypes = [ctypes.c_int, ctypes.c_char_p, ctypes.c_int, ctypes.c_char_p, ctypes.c_uint]
    rename.restype = ctypes.c_int
    if rename(root_fd, os.fsencode(source_name), root_fd, os.fsencode(destination_name), 1):
        error = ctypes.get_errno()
        raise OSError(error, os.strerror(error))


def create(source, root, fields, manifest_key_path, encryption_key_path):
    source, root = bundle.private_directory(source), bundle.private_directory(root)
    manifest_key_path, encryption_key_path = Path(manifest_key_path), Path(encryption_key_path)
    for path in (manifest_key_path, encryption_key_path):
        keydir = bundle.private_directory(path.parent)
        bundle.require(disjoint(keydir, root) and disjoint(keydir, source),
                       'Key directories must be separate from source and destination')
    bundle.require(disjoint(source, root), 'Source and backup root must be separate')
    fields = bundle.metadata(fields['backup_id'], fields['source_sha'], fields['key_id'], fields['snapshot_epoch'])
    manifest_key = bundle.key_bytes(manifest_key_path)
    encryption_key = bundle.key_bytes(encryption_key_path)
    bundle.require(not hmac.compare_digest(manifest_key, encryption_key), 'Separate encryption and manifest keys required')
    destination = root / fields['backup_id']
    bundle.require(not os.path.lexists(destination), 'Backup identity already exists')
    before = {name: fingerprint(source / filename, magic) for name, (filename, magic) in INPUTS.items()}
    helper = Path(__file__).with_name('backup-secretstream.php').resolve(strict=True)
    root_fd = os.open(root, os.O_RDONLY | os.O_DIRECTORY | os.O_NOFOLLOW)
    try:
        root_stat = os.fstat(root_fd)
        with tempfile.TemporaryDirectory(prefix='.creating-', dir=root) as temporary:
            stage = Path(temporary)
            for name, (filename, magic) in INPUTS.items():
                bundle.require(fingerprint(source / filename, magic) == before[name], 'Staged archive changed')
                process = subprocess.run(['php', str(helper), 'encrypt', str(source / filename),
                                          str(stage / name), str(encryption_key_path)],
                                         stdin=subprocess.DEVNULL, capture_output=True, timeout=300)
                bundle.require(process.returncode == 0, 'Backup encryption failed')
                bundle.require(fingerprint(source / filename, magic) == before[name], 'Staged archive changed')
            bundle.seal(stage, fields, manifest_key)
            proof = bundle.authenticate(stage, fields, manifest_key, encryption_key_path)
            bundle.require(proof['ciphertext_streams_authenticated'] is True, 'Missing stream authentication')
            bundle.require(all(fingerprint(source / filename, magic) == before[name]
                               for name, (filename, magic) in INPUTS.items()), 'Staged archive set changed')
            bundle.require(hmac.compare_digest(manifest_key, bundle.key_bytes(manifest_key_path))
                           and hmac.compare_digest(encryption_key, bundle.key_bytes(encryption_key_path)),
                           'Backup keys changed')
            current = root.lstat()
            bundle.require((current.st_dev, current.st_ino, current.st_mode, current.st_uid) ==
                           (root_stat.st_dev, root_stat.st_ino, root_stat.st_mode, root_stat.st_uid),
                           'Backup root changed')
            stage_fd = os.open(stage, os.O_RDONLY | os.O_DIRECTORY | os.O_NOFOLLOW)
            try:
                os.fsync(stage_fd)
            finally:
                os.close(stage_fd)
            publish_directory(root_fd, stage.name, destination.name)
            os.fsync(root_fd)
    finally:
        os.close(root_fd)
    return {'status': 'PASS', 'backup_id': fields['backup_id'], 'source_sha': fields['source_sha'],
            'ciphertext_streams_authenticated': True, 'restore_verified': False,
            'cross_service_consistency_verified': False, 'production_ready': False}


def main(argv=None):
    parser = argparse.ArgumentParser(description=__doc__)
    for name in ('source', 'root', 'manifest-key', 'encryption-key'):
        parser.add_argument('--' + name, required=True, type=Path)
    for name in ('backup-id', 'source-sha', 'key-id'):
        parser.add_argument('--' + name, required=True)
    parser.add_argument('--snapshot-epoch', required=True, type=int)
    args = parser.parse_args(argv)
    try:
        fields = bundle.metadata(args.backup_id, args.source_sha, args.key_id, args.snapshot_epoch)
        print(json.dumps(create(args.source, args.root, fields, args.manifest_key, args.encryption_key), sort_keys=True))
        return 0
    except (OSError, ValueError, bundle.BundleError, subprocess.TimeoutExpired):
        print('FAIL: backup creation rejected; inspect any retained private bundle before retrying', file=sys.stderr)
        return 1


if __name__ == '__main__':
    sys.exit(main())
