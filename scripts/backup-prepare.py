#!/usr/bin/env python3
"""Prepare authenticated recovery archives in a new private directory, offline."""
import argparse
import hmac
import importlib.util
import json
import os
from pathlib import Path
import subprocess
import sys
import tempfile


def load(name):
    spec = importlib.util.spec_from_file_location(name, Path(__file__).with_name(name + '.py'))
    module = importlib.util.module_from_spec(spec)
    spec.loader.exec_module(module)
    return module


creation = load('backup-create')
bundle = creation.bundle
guard = load('backup-artifact-guard')


def preparation_receipt(fields, source_record, plain_fingerprints, private):
    return {**fields, 'format': 'ev.recovery-preparation.v1',
            'ciphertext_manifest_verified': True, 'private_archive_validated': True,
            'plaintext_archives': {name: {'bytes': size, 'sha256': digest}
                                   for name, (size, digest) in plain_fingerprints.items()},
            'source_archives': source_record['archives'], 'private_entries': private['entries'],
            'database_restore_verified': False, 'production_ready': False}


def verify_preparation(source, prepared, fields, manifest_key_path):
    """Validate exact receipt, original encrypted bundle and current prepared files."""
    source, prepared = bundle.private_directory(source), bundle.private_directory(prepared)
    fields = bundle.metadata(fields['backup_id'], fields['source_sha'], fields['key_id'], fields['snapshot_epoch'])
    bundle.require(source.name == prepared.name == fields['backup_id']
                   and creation.disjoint(source, prepared), 'Unexpected recovery identity')
    keydir = bundle.private_directory(Path(manifest_key_path).parent)
    bundle.require(creation.disjoint(keydir, source) and creation.disjoint(keydir, prepared),
                   'Separate manifest key custody required')
    key = bundle.key_bytes(manifest_key_path)
    names = {plain for plain, _ in creation.INPUTS.values()} | {'preparation.json'}
    bundle.require({p.name for p in prepared.iterdir()} == names, 'Unexpected prepared file inventory')
    before = bundle.record(source, fields)
    bundle.verify(source, fields, key)
    plain = {name: creation.fingerprint(prepared / name, magic)
             for name, magic in creation.INPUTS.values()}
    private = guard.safe_tar(prepared / 'private.tar.gz')
    receipt = preparation_receipt(fields, before, plain, private)
    expected = bundle.canonical(bundle.signed(receipt, key)) + b'\n'
    actual = bundle.read_private(prepared / 'preparation.json', 65536, lambda stream, size: stream.read(size))
    bundle.require(hmac.compare_digest(expected, actual), 'Recovery preparation receipt or archive integrity rejected')
    bundle.require(plain == {name: creation.fingerprint(prepared / name, magic)
                            for name, magic in creation.INPUTS.values()}
                   and bundle.record(source, fields) == before
                   and {p.name for p in prepared.iterdir()} == names
                   and hmac.compare_digest(key, bundle.key_bytes(manifest_key_path)),
                   'Recovery files or key changed during verification')
    bundle.verify(source, fields, key)
    bundle.require(actual == bundle.read_private(prepared / 'preparation.json', 65536,
                                                  lambda stream, size: stream.read(size)),
                   'Preparation receipt changed during verification')
    return {'status': 'PASS', 'backup_id': fields['backup_id'], 'source_sha': fields['source_sha'],
            'preparation_receipt_verified': True, 'private_archive_validated': True,
            'restore_verified': False, 'cross_service_consistency_verified': False,
            'production_ready': False}


def prepare(source, root, fields, manifest_key_path, encryption_key_path):
    source, root = bundle.private_directory(source), bundle.private_directory(root)
    fields = bundle.metadata(fields['backup_id'], fields['source_sha'], fields['key_id'], fields['snapshot_epoch'])
    bundle.require(source.name == fields['backup_id'] and creation.disjoint(source, root),
                   'Unexpected backup identity or overlapping recovery root')
    for path in (manifest_key_path, encryption_key_path):
        keydir = bundle.private_directory(Path(path).parent)
        bundle.require(creation.disjoint(keydir, root) and creation.disjoint(keydir, source),
                       'Separate key custody required')
    manifest_key = bundle.key_bytes(manifest_key_path)
    encryption_key = bundle.key_bytes(encryption_key_path)
    bundle.require(not hmac.compare_digest(manifest_key, encryption_key), 'Separate keys required')
    destination = root / fields['backup_id']
    bundle.require(not os.path.lexists(destination), 'Recovery destination already exists')
    before = bundle.record(source, fields)
    bundle.authenticate(source, fields, manifest_key, encryption_key_path)
    helper = Path(__file__).with_name('backup-secretstream.php').resolve(strict=True)
    root_fd = os.open(root, os.O_RDONLY | os.O_DIRECTORY | os.O_NOFOLLOW)
    try:
        root_stat = os.fstat(root_fd)
        with tempfile.TemporaryDirectory(prefix='.preparing-', dir=root) as temporary:
            stage = Path(temporary)
            for encrypted, (plain, magic) in creation.INPUTS.items():
                bundle.require(bundle.ciphertext(source / encrypted) == before['archives'][encrypted],
                               'Encrypted archive changed before recovery preparation')
                result = subprocess.run(['php', str(helper), 'decrypt', str(source / encrypted),
                                         str(stage / plain), str(encryption_key_path)],
                                        stdin=subprocess.DEVNULL, capture_output=True, timeout=300)
                bundle.require(result.returncode == 0, 'Archive decryption failed')
                bundle.require(bundle.ciphertext(source / encrypted) == before['archives'][encrypted],
                               'Encrypted archive changed during preparation')
                creation.fingerprint(stage / plain, magic)
            # Reuse the existing bounded archive parser; never extract the tar here.
            private = guard.safe_tar(stage / 'private.tar.gz')
            plain_fingerprints = {plain: creation.fingerprint(stage / plain, magic)
                                  for plain, magic in creation.INPUTS.values()}
            bundle.require(bundle.record(source, fields) == before, 'Encrypted bundle changed')
            bundle.verify(source, fields, manifest_key)
            bundle.require(hmac.compare_digest(manifest_key, bundle.key_bytes(manifest_key_path))
                           and hmac.compare_digest(encryption_key, bundle.key_bytes(encryption_key_path)),
                           'Backup keys changed')
            current = root.lstat()
            bundle.require((current.st_dev, current.st_ino, current.st_mode, current.st_uid) ==
                           (root_stat.st_dev, root_stat.st_ino, root_stat.st_mode, root_stat.st_uid),
                           'Recovery root changed')
            receipt = preparation_receipt(fields, before, plain_fingerprints, private)
            fd = os.open(stage / 'preparation.json', os.O_WRONLY | os.O_CREAT | os.O_EXCL, 0o600)
            with os.fdopen(fd, 'wb') as output:
                output.write(bundle.canonical(bundle.signed(receipt, manifest_key)) + b'\n')
                output.flush()
                os.fsync(output.fileno())
            stage_fd = os.open(stage, os.O_RDONLY | os.O_DIRECTORY | os.O_NOFOLLOW)
            try:
                os.fsync(stage_fd)
            finally:
                os.close(stage_fd)
            creation.publish_directory(root_fd, stage.name, destination.name)
            os.fsync(root_fd)
    finally:
        os.close(root_fd)
    return {'status': 'PASS', 'backup_id': fields['backup_id'], 'source_sha': fields['source_sha'],
            'private_archive_validated': True, 'restore_verified': False,
            'cross_service_consistency_verified': False, 'production_ready': False}


def main(argv=None):
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('action', nargs='?', choices=('prepare', 'verify'), default='prepare')
    for name in ('source', 'root', 'manifest-key'):
        parser.add_argument('--' + name, required=True, type=Path)
    parser.add_argument('--encryption-key', type=Path)
    for name in ('backup-id', 'source-sha', 'key-id'):
        parser.add_argument('--' + name, required=True)
    parser.add_argument('--snapshot-epoch', required=True, type=int)
    args = parser.parse_args(argv)
    try:
        fields = bundle.metadata(args.backup_id, args.source_sha, args.key_id, args.snapshot_epoch)
        bundle.require((args.action == 'prepare') == (args.encryption_key is not None),
                       'Encryption key required only for preparation')
        if args.action == 'prepare':
            result = prepare(args.source, args.root, fields, args.manifest_key, args.encryption_key)
        else:
            result = verify_preparation(args.source, args.root / fields['backup_id'], fields, args.manifest_key)
        print(json.dumps(result, sort_keys=True))
        return 0
    except (OSError, ValueError, bundle.BundleError, guard.ArchiveError, subprocess.TimeoutExpired):
        print('FAIL: recovery preparation rejected; inspect any retained private directory before retrying', file=sys.stderr)
        return 1


if __name__ == '__main__':
    sys.exit(main())
