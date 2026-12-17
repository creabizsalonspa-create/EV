import plistlib
from pathlib import Path
import struct
import tempfile
import unittest

from audit_ipa_package import AuditError
from ipa_device_architecture import device_architecture


def binary(kind=2, platform=2, cpu=0x0100000c, minimum=15 << 16):
    return struct.pack('<8I6I', 0xfeedfacf, cpu, 0, kind, 1, 24, 0, 0,
                       0x32, 24, platform, minimum, 18 << 16, 0)


class NestedArchitectureTest(unittest.TestCase):
    def setUp(self):
        temp = tempfile.TemporaryDirectory()
        self.addCleanup(temp.cleanup)
        self.app = Path(temp.name) / 'Runner.app'
        self.app.mkdir()
        (self.app / 'Info.plist').write_bytes(plistlib.dumps(
            {'CFBundleExecutable': 'Runner', 'MinimumOSVersion': '15.0'}))
        (self.app / 'Runner').write_bytes(binary())
        self.framework = self.app / 'Frameworks' / 'App.framework'
        self.framework.mkdir(parents=True)
        (self.framework / 'Info.plist').write_bytes(plistlib.dumps(
            {'CFBundleExecutable': 'App'}))
        self.code = self.framework / 'App'
        self.code.write_bytes(binary(kind=6))

    def test_valid_nested_framework_and_unlabelled_code(self):
        (self.app / 'extra').write_bytes(binary(kind=8))
        (self.app / 'ordinary.txt').write_text('resource')
        result = device_architecture(self.app)
        self.assertTrue(result['nested_executable_architectures_verified'])
        self.assertEqual(result['nested_executable_count'], 2)

    def test_simulator_and_wrong_kind_or_minimum_rejected(self):
        for data in [binary(kind=6, platform=7), binary(kind=2),
                     binary(kind=6, cpu=0x01000007),
                     binary(kind=6, minimum=16 << 16), b'\xca\xfe\xba\xbe']:
            with self.subTest(data=data), self.assertRaises(AuditError):
                self.code.write_bytes(data)
                device_architecture(self.app)

    def test_declared_missing_or_disguised_code_rejected(self):
        self.code.unlink()
        with self.assertRaises(AuditError):
            device_architecture(self.app)
        self.code.write_bytes(b'not code')
        with self.assertRaises(AuditError):
            device_architecture(self.app)
        self.code.write_bytes(binary(kind=6))
        (self.app / 'hidden').write_bytes(binary(kind=6, platform=7))
        with self.assertRaises(AuditError):
            device_architecture(self.app)

    def test_nested_metadata_must_agree_with_device_platform_and_minimum(self):
        info = self.framework / 'Info.plist'
        for fields in [
            {'CFBundleSupportedPlatforms': ['iPhoneSimulator']},
            {'DTPlatformName': 'iphonesimulator'},
            {'MinimumOSVersion': '16.0'},
            {'MinimumOSVersion': '14.0'},
            {'MinimumOSVersion': '15.256'},
            {'MinimumOSVersion': '15.0.0.0'},
            {'MinimumOSVersion': 15},
        ]:
            with self.subTest(fields=fields), self.assertRaises(AuditError):
                info.write_bytes(plistlib.dumps({'CFBundleExecutable': 'App', **fields}))
                device_architecture(self.app)
        info.write_bytes(plistlib.dumps({'CFBundleExecutable': 'App',
            'MinimumOSVersion': '15.0', 'CFBundleSupportedPlatforms': ['iPhoneOS'],
            'DTPlatformName': 'iphoneos'}))
        self.assertEqual(device_architecture(self.app)['nested_executable_count'], 1)

    def test_invalid_nested_metadata_rejected(self):
        (self.framework / 'Info.plist').write_bytes(plistlib.dumps(
            {'CFBundleExecutable': '../Runner'}))
        with self.assertRaises(AuditError):
            device_architecture(self.app)


if __name__ == '__main__':
    unittest.main()
