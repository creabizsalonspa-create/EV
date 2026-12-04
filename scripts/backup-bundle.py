#!/usr/bin/env python3
"""Seal and verify an operator-staged encrypted backup set, offline only."""
import argparse
import hashlib
import hmac
import json
import os
from pathlib import Path
import re
import stat
import subprocess
import sys
import tempfile

ARCHIVES = ('business.encrypted', 'private.encrypted', 'csms.encrypted')
MAGIC = b'CREABIZ-BACKUP-1\n'
FORMAT = 'ev.encrypted-backup-bundle.v1'
MAX_ARCHIVE = 8 * 1024**3


class BundleError(Exception):
    pass


def require(condition, message):
    if not condition:
        raise BundleError(message)


def identity(info):
    return (info.st_dev, info.st_ino, info.st_mode, info.st_uid, info.st_gid,
            info.st_nlink, info.st_size, info.st_mtime_ns, info.st_ctime_ns)


def private_directory(path):
    path = Path(path)
    info = path.lstat()
    require(path.is_absolute() and path.resolve(strict=True) == path and
            stat.S_ISDIR(info.st_mode) and info.st_uid == os.geteuid() and
            not info.st_mode & 0o077, 'Owner-private canonical directory required')
    return path


def read_private(path, maximum, consume):
    require(hasattr(os, 'O_NOFOLLOW') and hasattr(os, 'O_NONBLOCK'),
            'Secure file descriptors unavailable')
    path = Path(path)
    require(path.is_absolute() and path.resolve(strict=True) == path,
            'Canonical file path required')
    fd = os.open(path, os.O_RDONLY | os.O_NOFOLLOW | os.O_NONBLOCK)
    with os.fdopen(fd, 'rb') as stream:
        initial = os.fstat(stream.fileno())
        require(stat.S_ISREG(initial.st_mode) and initial.st_uid == os.geteuid()
                and initial.st_nlink == 1 and not initial.st_mode & 0o077
                and 0 < initial.st_size <= maximum, 'Unsafe or oversized bundle file')
        result = consume(stream, initial.st_size)
        require(stream.tell() == initial.st_size and stream.read(1) == b'' and
                identity(initial) == identity(os.fstat(stream.fileno())) == identity(path.lstat()),
                'Bundle file changed during read')
        return result


def ciphertext(path):
    def consume(stream, size):
        header = stream.read(len(MAGIC))
        require(header == MAGIC and size >= len(MAGIC) + 24 + 4 + 17,
                'Expected encrypted backup stream')
        digest = hashlib.sha256(header)
        remaining = size - len(header)
        while remaining:
            block = stream.read(min(1048576, remaining))
            require(bool(block), 'Truncated encrypted archive')
            digest.update(block)
            remaining -= len(block)
        return {'sha256': digest.hexdigest(), 'bytes': size}
    return read_private(path, MAX_ARCHIVE, consume)


def canonical(value):
    return json.dumps(value, sort_keys=True, separators=(',', ':'), allow_nan=False).encode()


def key_bytes(path):
    def consume(stream, size):
        require(size == 32, 'Separate 32-byte manifest key required')
        return stream.read(32)
    return read_private(path, 32, consume)


def metadata(backup_id, source_sha, key_id, snapshot_epoch):
    require(type(backup_id) is str and re.fullmatch(r'[A-Za-z0-9][A-Za-z0-9_-]{0,63}', backup_id)
            and type(key_id) is str and re.fullmatch(r'[A-Za-z0-9][A-Za-z0-9_-]{0,63}', key_id)
            and type(source_sha) is str and re.fullmatch(r'[a-f0-9]{40}', source_sha)
            and type(snapshot_epoch) is int and 1600000000 <= snapshot_epoch <= 4102444800,
            'Invalid backup identity or snapshot clock')
    return {'format': FORMAT, 'backup_id': backup_id, 'source_sha': source_sha,
            'key_id': key_id, 'snapshot_epoch': snapshot_epoch,
            'snapshot_scope': 'independently_staged_archives',
            'cross_service_consistency_verified': False, 'restore_verified': False}


def record(directory, identity_fields):
    return {**identity_fields, 'archives': {name: ciphertext(directory / name) for name in ARCHIVES}}


def signed(record_data, key):
    return {**record_data, 'manifest_hmac_sha256': hmac.new(key, canonical(record_data), hashlib.sha256).hexdigest()}


def seal(directory, identity_fields, key):
    destination = directory / 'bundle.json'
    require(not os.path.lexists(destination), 'Existing manifest cannot be replaced')
    data = signed(record(directory, identity_fields), key)
    fd, temporary = tempfile.mkstemp(prefix='.bundle-', suffix='.pending', dir=directory)
    try:
        with os.fdopen(fd, 'wb') as output:
            output.write(canonical(data) + b'\n')
            output.flush()
            os.fsync(output.fileno())
        require(data == signed(record(directory, identity_fields), key), 'Backup set changed before publication')
        os.link(temporary, destination)
    finally:
        os.unlink(temporary)
    return data


def verify(directory, identity_fields, key):
    # Exact canonical bytes avoid duplicate keys, numeric-type ambiguity and
    # parsing untrusted nested structures. The same serializer seals the set.
    expected = canonical(signed(record(directory, identity_fields), key)) + b'\n'
    actual = read_private(directory / 'bundle.json', 65536, lambda s, n: s.read(n))
    require(hmac.compare_digest(expected, actual), 'Bundle identity or encrypted archive integrity rejected')
    require(expected == canonical(signed(record(directory, identity_fields), key)) + b'\n',
            'Backup set changed during verification')
    return {'status': 'PASS', **identity_fields, 'ciphertext_manifest_verified': True,
            'production_ready': False}


def authenticate(directory, identity_fields, manifest_key, encryption_key_path):
    """Verify the manifest and all three streams without producing plaintext."""
    encryption_key_path = Path(encryption_key_path)
    keydir = private_directory(encryption_key_path.parent)
    require(keydir != directory and directory not in keydir.parents,
            'Encryption key must be held separately from backup set')
    key = key_bytes(encryption_key_path)
    require(not hmac.compare_digest(key, manifest_key), 'Separate encryption and manifest keys required')
    result = verify(directory, identity_fields, manifest_key)
    before = record(directory, identity_fields)
    helper = Path(__file__).with_name('backup-secretstream.php').resolve(strict=True)
    for name in ARCHIVES:
        require(ciphertext(directory / name) == before['archives'][name],
                'Bundle changed before stream authentication')
        try:
            process = subprocess.run(['php', str(helper), 'verify', str(directory / name),
                                      '-', str(encryption_key_path)],
                                     stdin=subprocess.DEVNULL, capture_output=True, timeout=300)
        except subprocess.TimeoutExpired:
            raise BundleError('Backup stream authentication timed out') from None
        require(process.returncode == 0, 'Backup stream authentication rejected')
        require(ciphertext(directory / name) == before['archives'][name],
                'Bundle changed during stream authentication')
        require(hmac.compare_digest(key, key_bytes(encryption_key_path)),
                'Encryption key changed during authentication')
    require(record(directory, identity_fields) == before, 'Bundle changed during authentication')
    verify(directory, identity_fields, manifest_key)
    return {**result, 'ciphertext_streams_authenticated': True}


def main(argv=None):
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('action', choices=('seal', 'verify', 'authenticate'))
    parser.add_argument('--directory', required=True, type=Path)
    parser.add_argument('--manifest-key', required=True, type=Path)
    parser.add_argument('--encryption-key', type=Path)
    parser.add_argument('--backup-id', required=True)
    parser.add_argument('--source-sha', required=True)
    parser.add_argument('--key-id', required=True)
    parser.add_argument('--snapshot-epoch', required=True, type=int)
    args = parser.parse_args(argv)
    try:
        directory = private_directory(args.directory)
        key_directory = private_directory(args.manifest_key.parent)
        require(key_directory != directory and directory not in key_directory.parents,
                'Manifest key must be held separately from backup set')
        fields = metadata(args.backup_id, args.source_sha, args.key_id, args.snapshot_epoch)
        key = key_bytes(args.manifest_key)
        require((args.action == 'authenticate') == (args.encryption_key is not None),
                'Encryption key is required only for stream authentication')
        if args.action == 'authenticate':
            result = authenticate(directory, fields, key, args.encryption_key)
        else:
            result = seal(directory, fields, key) if args.action == 'seal' else verify(directory, fields, key)
        print(json.dumps({'status': 'PASS', 'action': args.action, 'backup_id': result['backup_id'],
                          'ciphertext_streams_authenticated': result.get('ciphertext_streams_authenticated', False),
                          'restore_verified': False, 'production_ready': False}, sort_keys=True))
        return 0
    except (OSError, ValueError, BundleError):
        print('FAIL: backup bundle identity, file safety or integrity rejected', file=sys.stderr)
        return 1


if __name__ == '__main__':
    sys.exit(main())
