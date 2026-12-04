#!/usr/bin/env python3
"""Offline authenticated backup retention review. Never delete or restore files."""
import argparse
import importlib.util
import json
from pathlib import Path
import sys

_spec = importlib.util.spec_from_file_location('backup_bundle', Path(__file__).with_name('backup-bundle.py'))
bundle = importlib.util.module_from_spec(_spec)
_spec.loader.exec_module(bundle)
MAX_BUNDLES = 1000
DAY = 86400


def inventory(root, key, key_id, now):
    root = bundle.private_directory(root)
    names = []
    for path in root.iterdir():
        bundle.require(len(names) < MAX_BUNDLES, 'Backup inventory exceeds limit')
        names.append(path)
    verified = []
    for path in sorted(names):
        directory = bundle.private_directory(path)
        manifest = bundle.read_private(directory / 'bundle.json', 65536, lambda s, n: s.read(n))
        data = json.loads(manifest)
        bundle.require(type(data) is dict, 'Invalid bundle manifest')
        fields = bundle.metadata(data.get('backup_id'), data.get('source_sha'), data.get('key_id'), data.get('snapshot_epoch'))
        bundle.require(fields['backup_id'] == directory.name and fields['key_id'] == key_id
                       and fields['snapshot_epoch'] <= now, 'Unexpected bundle identity or future clock')
        bundle.verify(directory, fields, key)
        bundle.require(manifest == bundle.read_private(directory / 'bundle.json', 65536, lambda s, n: s.read(n)),
                       'Manifest changed during inventory')
        verified.append(fields)
    bundle.require(sorted(names) == sorted(root.iterdir()), 'Backup inventory changed during review')
    return verified


def plan(records, now, days, minimum, holds):
    bundle.require(type(now) is int and 1600000000 <= now <= 4102444800
                   and type(days) is int and 1 <= days <= 3650
                   and type(minimum) is int and 2 <= minimum <= MAX_BUNDLES,
                   'Invalid retention policy')
    bundle.require(len(records) <= MAX_BUNDLES, 'Backup inventory exceeds limit')
    ids = {row['backup_id'] for row in records}
    bundle.require(len(ids) == len(records) and set(holds) <= ids, 'Duplicate backup or unknown hold')
    bundle.require(all(type(row['snapshot_epoch']) is int and 1600000000 <= row['snapshot_epoch'] <= now
                       for row in records), 'Invalid backup clock')
    ordered = sorted(records, key=lambda row: (-row['snapshot_epoch'], row['backup_id']))
    # Preserve every bundle tied with the minimum-count boundary.
    floor = ordered[min(minimum, len(ordered))-1]['snapshot_epoch'] if ordered else now
    rows = []
    for row in ordered:
        reasons = []
        if row['backup_id'] in holds:
            reasons.append('operator_hold')
        if row['snapshot_epoch'] >= floor:
            reasons.append('minimum_verified_count')
        if now - row['snapshot_epoch'] < days * DAY:
            reasons.append('within_retention_window')
        rows.append({'backup_id': row['backup_id'], 'snapshot_epoch': row['snapshot_epoch'],
                     'source_sha': row['source_sha'], 'disposition': 'retain' if reasons else 'review_expired',
                     'reasons': reasons})
    return {'status': 'PASS', 'policy_epoch': now, 'retention_days': days,
            'minimum_verified_bundles': minimum, 'minimum_met': len(ordered) >= minimum,
            'entries': rows, 'deletion_authorized': False, 'restore_verified': False,
            'production_ready': False}


def main(argv=None):
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--root', required=True, type=Path)
    parser.add_argument('--manifest-key', required=True, type=Path)
    parser.add_argument('--key-id', required=True)
    parser.add_argument('--as-of-epoch', required=True, type=int)
    parser.add_argument('--retention-days', required=True, type=int)
    parser.add_argument('--minimum-bundles', required=True, type=int)
    parser.add_argument('--hold', action='append', default=[])
    args = parser.parse_args(argv)
    try:
        root = bundle.private_directory(args.root)
        keydir = bundle.private_directory(args.manifest_key.parent)
        bundle.require(keydir != root and root not in keydir.parents, 'Manifest key must be separate')
        bundle.metadata('policy', '0'*40, args.key_id, args.as_of_epoch)
        records = inventory(root, bundle.key_bytes(args.manifest_key), args.key_id, args.as_of_epoch)
        result = plan(records, args.as_of_epoch, args.retention_days, args.minimum_bundles, args.hold)
        print(json.dumps(result, sort_keys=True))
        return 0
    except (OSError, ValueError, bundle.BundleError, RecursionError):
        print('FAIL: retention inventory or policy rejected; no files changed', file=sys.stderr)
        return 1


if __name__ == '__main__':
    sys.exit(main())
