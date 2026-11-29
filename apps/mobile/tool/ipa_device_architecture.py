"""Inspect the main signed iPhoneOS executable's Mach-O device platform."""
import plistlib
from pathlib import PurePosixPath
import struct
import re

from audit_ipa_package import require

ARM64 = 0x0100000C
MH_EXECUTE = 2
LC_BUILD_VERSION = 0x32
PLATFORM_IOS = 2
MAX_COMMAND_BYTES = 16 * 1024 * 1024


def inspect_device_binary(executable, kinds):
    with executable.open('rb') as stream:
        header = stream.read(32)
        require(len(header) == 32 and header[:4] == b'\xcf\xfa\xed\xfe',
                'Expected thin little-endian 64-bit device executable; fat binaries require separate review')
        _, cpu, subtype, kind, count, size, _, reserved = struct.unpack('<8I', header)
        require(cpu == ARM64 and (subtype & 0xffffff) in (0, 2) and kind in kinds and reserved == 0,
                'Executable is not supported ARM64 iOS code')
        require(0 < count <= 10000 and count * 8 <= size <= MAX_COMMAND_BYTES
                and size <= executable.stat().st_size - 32, 'Invalid Mach-O load-command table')
        commands = stream.read(size)
        require(len(commands) == size, 'Truncated Mach-O load-command table')
    offset = 0
    versions = []
    for _ in range(count):
        require(offset + 8 <= size, 'Truncated Mach-O command')
        command, length = struct.unpack_from('<2I', commands, offset)
        require(length >= 8 and length % 8 == 0 and offset + length <= size,
                'Invalid Mach-O command size')
        if command == LC_BUILD_VERSION:
            require(length >= 24, 'Truncated Mach-O build version')
            platform, minimum, sdk, tools = struct.unpack_from('<4I', commands, offset + 8)
            require(length == 24 + tools * 8 and platform == PLATFORM_IOS
                    and 0 < minimum <= sdk, 'Executable does not target physical iOS')
            versions.append((minimum, sdk))
        # Do not accept ambiguous legacy platform commands alongside modern evidence.
        require(command not in (0x24, 0x25, 0x2f, 0x30), 'Legacy Mach-O platform command requires separate review')
        offset += length
    require(offset == size and len(versions) == 1, 'Missing or ambiguous iOS build platform')
    minimum, sdk = versions[0]
    def version(value):
        return f'{value >> 16}.{(value >> 8) & 255}.{value & 255}'
    return ('arm64e' if (subtype & 0xffffff) == 2 else 'arm64',
            version(minimum), version(sdk))


def minimum_version(value):
    require(isinstance(value, str) and re.fullmatch(r'[0-9]{1,5}(?:\.[0-9]{1,3}){0,2}', value),
            'Invalid declared minimum iOS version')
    parts = tuple(int(part) for part in value.split('.'))
    parts += (0,) * (3 - len(parts))
    require(0 < parts[0] <= 65535 and all(0 <= part <= 255 for part in parts[1:]),
            'Invalid declared minimum iOS version')
    return parts


def nested_metadata_minimum(child, declared):
    require(isinstance(child, dict), 'Invalid embedded executable metadata')
    require(child.get('CFBundleSupportedPlatforms', ['iPhoneOS']) == ['iPhoneOS']
            and child.get('DTPlatformName', 'iphoneos') == 'iphoneos',
            'Embedded bundle does not declare physical iOS')
    minimum = minimum_version(child['MinimumOSVersion']) if 'MinimumOSVersion' in child else declared
    require(minimum <= declared, 'Embedded bundle declares a higher minimum iOS version')
    return minimum


def device_architecture(app):
    metadata = plistlib.loads((app / 'Info.plist').read_bytes())
    executable = app / metadata['CFBundleExecutable']
    architecture, minimum, sdk = inspect_device_binary(executable, {MH_EXECUTE})
    declared = minimum_version(metadata['MinimumOSVersion'])
    require(tuple(int(part) for part in minimum.split('.')) <= declared,
            'Main executable minimum exceeds declared minimum iOS version')

    # Detect embedded code by magic even when a file has no executable suffix.
    # Declared framework and extension executables must exist and must be
    # included in the scan. Unsupported fat/legacy code requires separate review.
    declared_code = {executable: {MH_EXECUTE}}
    declared_minimum = {}
    for directory in app.rglob('*'):
        if not directory.is_dir() or directory.suffix not in ('.framework', '.appex', '.app', '.xpc'):
            continue
        info = directory / 'Info.plist'
        require(info.is_file() and 0 < info.stat().st_size <= 1024 * 1024,
                'Missing or oversized embedded executable metadata')
        child = plistlib.loads(info.read_bytes())
        child_minimum = nested_metadata_minimum(child, declared)
        name = child.get('CFBundleExecutable')
        require(isinstance(name, str) and name not in ('', '.', '..')
                and PurePosixPath(name).name == name and '\\' not in name,
                'Invalid embedded executable name')
        code = directory / name
        require(code.is_file(), 'Missing declared embedded executable')
        declared_code[code] = {6} if directory.suffix == '.framework' else {MH_EXECUTE}
        declared_minimum[code] = child_minimum

    checked = set()
    macho_magic = {b'\xcf\xfa\xed\xfe', b'\xfe\xed\xfa\xcf',
                   b'\xce\xfa\xed\xfe', b'\xfe\xed\xfa\xce',
                   b'\xca\xfe\xba\xbe', b'\xbe\xba\xfe\xca',
                   b'\xca\xfe\xba\xbf', b'\xbf\xba\xfe\xca'}
    for path in app.rglob('*'):
        if not path.is_file() or path == executable:
            continue
        with path.open('rb') as stream:
            magic = stream.read(4)
        if path not in declared_code and path.suffix != '.dylib' and magic not in macho_magic:
            continue
        kinds = declared_code.get(path, {6} if path.suffix == '.dylib' else {MH_EXECUTE, 6, 8})
        _, child_minimum, _ = inspect_device_binary(path, kinds)
        require(minimum_version(child_minimum) <= declared_minimum.get(path, declared),
                'Embedded executable minimum exceeds declared minimum iOS version')
        checked.add(path)
    require(set(declared_code) - {executable} <= checked, 'Embedded code inspection incomplete')
    return {'main_executable_device_architecture_verified': True,
            'main_executable_architecture': architecture,
            'main_executable_platform': 'iOS', 'main_executable_minimum_ios': minimum,
            'main_executable_sdk': sdk, 'nested_executable_architectures_verified': True,
            'nested_executable_count': len(checked),
            'nested_executable_scope': 'thin modern Mach-O code in extracted application'}
