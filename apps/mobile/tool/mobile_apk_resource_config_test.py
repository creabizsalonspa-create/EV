"""Native CI regression for the compiled release resource configuration gate."""
from pathlib import Path
import sys
import unittest

ROOT = Path(__file__).resolve().parents[3]
sys.path.insert(0, str(ROOT / 'scripts'))
from mobile_apk_evidence import EvidenceError, verify_single_config_backup_refs

PACKAGE = 'com.example.ev'
MANIFEST = ('A: android:fullBackupContent(0x010104eb)=@0x7f140000\n'
            'A: android:dataExtractionRules(0x0101063e)=@0x7f140001')
SPECS = ('spec resource 0x7f140000 com.example.ev:xml/ev_backup_rules: flags=0x0\n'
         'spec resource 0x7f140001 com.example.ev:xml/ev_data_extraction_rules: flags=0x0\n')
VALUES = ('  config (default):\n'
          '    resource 0x7f140000 com.example.ev:xml/ev_backup_rules: t=0x03 d=0x00000001 (s=0x0008 r=0x00)\n'
          '      (string8) "res/xml/ev_backup_rules.xml"\n'
          '    resource 0x7f140001 com.example.ev:xml/ev_data_extraction_rules: t=0x03 d=0x00000002 (s=0x0008 r=0x00)\n'
          '      (string16) "res/xml/ev_data_extraction_rules.xml"\n')


class ResourceConfigTest(unittest.TestCase):
    def test_exact_default_values(self):
        verify_single_config_backup_refs(MANIFEST, SPECS + VALUES, PACKAGE)

    def test_rejects_missing_alternate_or_ambiguous_values(self):
        for values in ['', VALUES + VALUES, VALUES.replace('(default)', 'v31'),
                       VALUES + VALUES.replace('(default)', 'night'),
                       VALUES.replace('res/xml/ev_backup_rules.xml', 'res/xml-v31/other.xml'),
                       VALUES.replace('t=0x03', 't=0x01'),
                       VALUES.replace('com.example.ev:xml/ev_data_extraction_rules:', 'com.other.ev:xml/ev_data_extraction_rules:'),
                       VALUES.replace('(string8)', '(unknown)'),
                       VALUES.replace('  config (default):\n', '')]:
            with self.subTest(values=values), self.assertRaises(EvidenceError):
                verify_single_config_backup_refs(MANIFEST, SPECS + values, PACKAGE)


if __name__ == '__main__':
    unittest.main()
