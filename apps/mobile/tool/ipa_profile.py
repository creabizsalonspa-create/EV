"""Check an independently pinned App Store provisioning profile, not CMS trust."""
from datetime import datetime, timezone
import hashlib
import plistlib
import re
import subprocess

from audit_ipa_package import require, AuditError


def decode_profile(path):
    try:
        result = subprocess.run(['/usr/bin/security', 'cms', '-D', '-i', str(path)],
                                capture_output=True, timeout=30, check=False)
    except (OSError, subprocess.TimeoutExpired) as exc:
        raise AuditError('Provisioning profile decoder unavailable') from exc
    require(result.returncode == 0 and 0 < len(result.stdout) <= 4 * 1024 * 1024,
            'Cannot decode provisioning profile')
    try:
        return plistlib.loads(result.stdout)
    except (ValueError, TypeError, plistlib.InvalidFileException) as exc:
        raise AuditError('Invalid provisioning profile') from exc


def _entitlement_equal(actual, allowed):
    # bool is an int subclass in Python, but distinct in signed plists.
    return type(actual) is type(allowed) and actual == allowed


def _keychain_group_allowed(group, candidate, team):
    if not isinstance(group, str) or not isinstance(candidate, str):
        return False
    prefix = team + '.'
    if (not group.startswith(prefix) or not group[len(prefix):]
            or '*' in group or any(ord(c) < 33 or ord(c) == 127 or c.isspace() for c in group)):
        return False
    return group == candidate or candidate == team + '.*'


def verify_main_entitlements(signed, allowed, team):
    """Conservative main-app entitlement subset; no generic wildcard expansion.

    Profile list values grant a set of individual values, not all possible
    values. Unknown nested entitlement types require separate manual review.
    Only the conventional team-scoped keychain wildcard is recognized.
    """
    require(isinstance(signed, dict) and isinstance(allowed, dict),
            'Invalid main-app entitlement data')
    for key, actual in signed.items():
        require(isinstance(key, str) and key in allowed,
                'Signed entitlement absent from pinned profile')
        permitted = allowed[key]
        if key == 'keychain-access-groups':
            require(isinstance(actual, list) and isinstance(permitted, list)
                    and bool(actual) and bool(permitted),
                    'Expected nonempty keychain entitlement group lists')
        if isinstance(actual, list):
            require(isinstance(permitted, list) and
                    all(isinstance(value, str) for value in actual) and
                    all(isinstance(value, str) for value in permitted) and
                    len(actual) == len(set(actual)),
                    'Unsupported signed entitlement list')
            if key == 'keychain-access-groups':
                valid = all(any(_keychain_group_allowed(value, candidate, team)
                                for candidate in permitted) for value in actual)
            else:
                valid = all(value in permitted and '*' not in value for value in actual)
        else:
            valid = (type(actual) in (str, bool, int, bytes) and
                     _entitlement_equal(actual, permitted) and
                     (not isinstance(actual, str) or '*' not in actual))
        require(valid, 'Signed entitlement exceeds pinned profile')


def profile_evidence(app, team, bundle, leaf, pin, *, now=None, signed_entitlements=None):
    require(isinstance(pin, str) and re.fullmatch(r'[0-9a-fA-F]{64}', pin),
            'Expected independently approved provisioning profile digest')
    path = app / 'embedded.mobileprovision'
    require(path.is_file() and 0 < path.stat().st_size <= 4 * 1024 * 1024,
            'Missing or oversized embedded provisioning profile')
    before = hashlib.sha256(path.read_bytes()).hexdigest()
    require(before == pin.lower(), 'Provisioning profile pin mismatch')
    profile = decode_profile(path)
    require(isinstance(profile, dict), 'Invalid profile data')
    require(profile.get('TeamIdentifier') == [team] and profile.get('Platform') == ['iOS'],
            'Provisioning profile team or platform mismatch')
    require('ProvisionedDevices' not in profile and profile.get('ProvisionsAllDevices', False) is False,
            'Expected App Store profile, not device or enterprise distribution')
    rights = profile.get('Entitlements')
    require(isinstance(rights, dict) and rights.get('application-identifier') == team + '.' + bundle
            and rights.get('com.apple.developer.team-identifier') == team
            and rights.get('get-task-allow') is False,
            'Provisioning profile app identity or debug entitlement mismatch')
    require(rights.get('beta-reports-active') is True, 'Expected App Store distribution entitlement')
    dates = [profile.get(key) for key in ('CreationDate', 'ExpirationDate')]
    require(all(isinstance(d, datetime) for d in dates), 'Missing profile validity dates')
    start, end = [d.replace(tzinfo=timezone.utc) if d.tzinfo is None else d.astimezone(timezone.utc) for d in dates]
    require(start <= (now or datetime.now(timezone.utc)) < end, 'Provisioning profile not currently valid')
    certs = profile.get('DeveloperCertificates')
    require(isinstance(certs, list) and 0 < len(certs) <= 100 and
            all(isinstance(c, bytes) and 0 < len(c) <= 1024 * 1024 for c in certs)
            and leaf in certs, 'Signing certificate not authorized by pinned profile')
    if signed_entitlements is not None:
        verify_main_entitlements(signed_entitlements, rights, team)
    require(hashlib.sha256(path.read_bytes()).hexdigest() == before, 'Provisioning profile changed during inspection')
    return {'profile_pin_verified': True, 'profile_identity_and_validity_verified': True,
            'profile_distribution_type': 'app-store', 'profile_expires_utc': end.isoformat(),
            'profile_sha256': before, 'profile_cms_trust_verified': False,
            'main_signed_entitlements_profile_subset_verified': signed_entitlements is not None,
            'profile_all_entitlements_verified': False, 'provisioning_verified': False}
