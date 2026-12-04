#!/usr/bin/env python3
"""Stream exact reviewed archive bytes into a disposable recovery consumer."""
import argparse
import hashlib
import hmac
import os
from pathlib import Path
import re
import stat
import sys

LIMIT = 8 * 1024**3


class StreamError(Exception):
    pass


def require(condition, reason):
    if not condition:
        raise StreamError(reason)


def identity(info):
    return (info.st_dev, info.st_ino, info.st_mode, info.st_uid, info.st_gid,
            info.st_nlink, info.st_size, info.st_mtime_ns, info.st_ctime_ns)


def stream_archive(path, expected, output):
    path = Path(path)
    require(type(expected) is str and re.fullmatch('[a-f0-9]{64}', expected),
            'Invalid expected archive digest')
    require(path.is_absolute() and path.resolve(strict=True) == path,
            'Canonical archive path required')
    fd = os.open(path, os.O_RDONLY | os.O_NOFOLLOW | os.O_NONBLOCK)
    with os.fdopen(fd, 'rb') as source:
        initial = os.fstat(source.fileno())
        require(stat.S_ISREG(initial.st_mode) and initial.st_uid == os.geteuid()
                and initial.st_nlink == 1 and not initial.st_mode & 0o077
                and 0 < initial.st_size <= LIMIT, 'Unsafe archive file')

        def stable():
            require(identity(initial) == identity(os.fstat(source.fileno())) == identity(path.lstat()),
                    'Archive changed during restore streaming')

        def consume(destination):
            digest = hashlib.sha256()
            remaining = initial.st_size
            while remaining:
                block = source.read(min(1048576, remaining))
                require(bool(block), 'Truncated archive')
                remaining -= len(block)
                digest.update(block)
                if destination is not None:
                    require(destination.write(block) == len(block), 'Incomplete recovery stream write')
            require(source.read(1) == b'', 'Archive grew during restore streaming')
            stable()
            require(hmac.compare_digest(digest.hexdigest(), expected), 'Archive digest mismatch')

        stable()
        consume(None)  # Reject known bad input before any bytes reach the consumer.
        source.seek(0)
        consume(output)  # Bind the exact bytes emitted from the same descriptor.
        output.flush()
        stable()


def main(argv=None):
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--archive', required=True, type=Path)
    parser.add_argument('--sha256', required=True)
    args = parser.parse_args(argv)
    try:
        stream_archive(args.archive, args.sha256, sys.stdout.buffer)
        return 0
    except (OSError, ValueError, StreamError):
        print('FAIL: recovery stream rejected; discard disposable target', file=sys.stderr)
        return 1


if __name__ == '__main__':
    sys.exit(main())
