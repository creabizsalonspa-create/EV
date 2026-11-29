"""Regression tests for the compiled mobile APK security audit."""
import importlib.util
from pathlib import Path
import unittest
import tempfile
from types import SimpleNamespace
from unittest.mock import patch

ROOT = Path(__file__).resolve().parents[1]
MODULE = ROOT / "scripts/audit_mobile_apk.py"
spec = importlib.util.spec_from_file_location("mobile_apk_audit", MODULE)
audit = importlib.util.module_from_spec(spec)
spec.loader.exec_module(audit)

BADGING = """package: name='com.creabiz.hasone.customer.dev' versionCode='1'
sdkVersion:'24'
targetSdkVersion:'36'
"""
MANIFEST = """E: application
  A: android:allowBackup(0x01010280)=(type 0x12)0x0
  A: android:fullBackupContent(0x010104eb)=@0x7f140000
  A: android:usesCleartextTraffic(0x010104ec)=(type 0x12)0x0
  A: android:dataExtractionRules(0x0101063e)=@0x7f140001
  E: meta-data
    A: android:name(0x01010003)="com.google.android.geo.API_KEY" (Raw: "com.google.android.geo.API_KEY")
    A: android:value(0x01010024)="" (Raw: "")
"""
EXPECTED = "com.creabiz.hasone.customer.dev"
DEBUG_CONFIG_REF = "  A: android:networkSecurityConfig(0x01010527)=@0x7f140002\\n"
DEBUG_RESOURCES = (
    "spec resource 0x7f140002 "
    "com.creabiz.hasone.customer.dev:xml/ev_debug_network_security: flags=0x0"
)
DEBUG_RULES = """E: network-security-config
  E: base-config
    A: cleartextTrafficPermitted=(type 0x12)0x0
    E: trust-anchors
      E: certificates
        A: src="system" (Raw: "system")
  E: domain-config
    A: cleartextTrafficPermitted=(type 0x12)0xffffffff
    E: domain
      A: includeSubdomains=(type 0x12)0x0
      C: "localhost"
    E: domain
      A: includeSubdomains=(type 0x12)0x0
      C: "127.0.0.1"
"""
DOMAINS = sorted(audit.BACKUP_DOMAINS)


def exclusions(indent):
    return "".join(
        " " * indent + "E: exclude\n" +
        " " * (indent + 2) + 'A: domain="' + domain + '" (Raw: "' + domain + '")\n' +
        " " * (indent + 2) + 'A: path="." (Raw: ".")\n'
        for domain in DOMAINS
    )


LEGACY = "E: full-backup-content\n" + exclusions(2)
EXTRACTION = (
    "E: data-extraction-rules\n"
    "  E: cloud-backup\n" + exclusions(4) +
    "  E: device-transfer\n" + exclusions(4)
)


class MobileApkAuditTests(unittest.TestCase):
    def audit(self, badging=BADGING, manifest=MANIFEST, **kwargs):
        return audit.audit_manifest(
            badging, manifest, expected_package=kwargs.pop("package", EXPECTED),
            backup_rules=kwargs.pop("backup_rules", LEGACY),
            extraction_rules=kwargs.pop("extraction_rules", EXTRACTION),
            **kwargs,
        )

    def test_protected_debug_package_is_accepted(self):
        result = self.audit()
        self.assertEqual(EXPECTED, result["package"])
        self.assertEqual(36, result["target_sdk"])
        self.assertTrue(result["backup_disabled"])
        self.assertTrue(result["remote_cleartext_disabled"])

    def test_unexpected_package_is_rejected(self):
        with self.assertRaisesRegex(audit.AuditError, "identity"):
            self.audit(package="com.example.foreign")

    def test_missing_or_enabled_backup_is_rejected(self):
        for text in (
            MANIFEST.replace(
                "android:allowBackup(0x01010280)=(type 0x12)0x0",
                "android:allowBackup(0x01010280)=(type 0x12)0xffffffff",
            ),
            MANIFEST.replace("  A: android:dataExtractionRules(0x0101063e)=@0x7f140001", ""),
        ):
            with self.subTest(manifest=text):
                with self.assertRaises(audit.AuditError):
                    self.audit(manifest=text)

    def test_compiled_backup_rules_must_exclude_all_sensitive_domains(self):
        broken_legacy = LEGACY.replace(
            'A: domain="device_sharedpref" (Raw: "device_sharedpref")',
            'A: domain="other" (Raw: "other")',
        )
        with self.assertRaisesRegex(audit.AuditError, "device_sharedpref"):
            self.audit(backup_rules=broken_legacy)
        with self.assertRaisesRegex(audit.AuditError, "unexpectedly allows"):
            self.audit(backup_rules=LEGACY + "  E: include\n")

    def test_compiled_backup_tree_rejects_decoy_nested_and_duplicate_rules(self):
        # Old text matching accepted domain/path pairs under any element.
        variants = [
            LEGACY.replace("E: exclude", "E: ignored"),
            LEGACY.replace("  E: exclude\n", "  E: wrapper\n    E: exclude\n", 1),
            LEGACY + exclusions(2),
            LEGACY.replace('A: path="." (Raw: ".")',
                           'A: path="." (Raw: "different")', 1),
            LEGACY.replace('A: path="." (Raw: ".")',
                           'A: path="." (Raw: ".")\n    A: path="."', 1),
        ]
        for variant in variants:
            with self.subTest(variant=variant[:80]), self.assertRaises(audit.AuditError):
                self.audit(backup_rules=variant)

    def test_compiled_extraction_requires_exact_direct_sections(self):
        for variant in [
            EXTRACTION + "  E: cloud-backup\n" + exclusions(4),
            EXTRACTION.replace("  E: cloud-backup", "  E: ignored"),
            "E: data-extraction-rules\n  E: wrapper\n" +
            "\n".join("  " + line for line in EXTRACTION.splitlines()[1:]),
        ]:
            with self.subTest(variant=variant[:80]), self.assertRaises(audit.AuditError):
                self.audit(extraction_rules=variant)
        # Actual aapt output includes line annotations.
        annotated = "\n".join(line + " (line=2)" if line.strip().startswith("E:") else line
                              for line in LEGACY.splitlines())
        self.assertTrue(self.audit(backup_rules=annotated)["compiled_backup_exclusions_verified"])

    def test_compiled_cloud_and_transfer_exclusions_are_both_required(self):
        missing_transfer = EXTRACTION.split("  E: device-transfer", 1)[0]
        with self.assertRaisesRegex(audit.AuditError, "cloud/device"):
            self.audit(extraction_rules=missing_transfer)
        cloud, transfer = EXTRACTION.split("  E: device-transfer", 1)
        broken_transfer = transfer.replace(
            'A: domain="device_sharedpref" (Raw: "device_sharedpref")',
            'A: domain="other" (Raw: "other")',
        )
        with self.assertRaisesRegex(audit.AuditError, "device_sharedpref"):
            self.audit(extraction_rules=cloud + "  E: device-transfer" + broken_transfer)

    def test_privacy_attributes_must_belong_to_application(self):
        # Full aapt tree shape, including a namespace and manifest parent.
        full = "N: android=http://schemas.android.com/apk/res/android\n  E: manifest (line=1)\n"
        full += "\n".join("    " + line for line in MANIFEST.splitlines())
        self.assertTrue(self.audit(manifest=full)["backup_disabled"])
        for name in ("allowBackup", "usesCleartextTraffic", "fullBackupContent", "dataExtractionRules"):
            rows = MANIFEST.splitlines()
            attr = next(line for line in rows if "android:" + name + "(" in line)
            # An attribute moved onto a nested child is not application policy.
            nested = "\n".join(line for line in rows if line != attr) + "\n  E: activity\n  " + attr
            with self.subTest(name=name), self.assertRaises(audit.AuditError):
                self.audit(manifest=nested)
        with self.assertRaises(audit.AuditError):
            self.audit(manifest=MANIFEST + "\nE: application\n")

    def test_backup_and_cleartext_require_unique_exact_boolean_evidence(self):
        for name, attribute_id in (("allowBackup", "0x01010280"),
                                   ("usesCleartextTraffic", "0x010104ec")):
            original = "  A: android:" + name + "(" + attribute_id + ")=(type 0x12)0x0"
            for variant in [
                MANIFEST + original + "\n",
                MANIFEST + original.replace("=(type 0x12)0x0", "=(type 0x12)0xffffffff") + "\n",
                MANIFEST.replace(original, original + " trailing evidence"),
                MANIFEST.replace(original, original.replace("=(type 0x12)0x0", "=@0x7f140000")),
            ]:
                with self.subTest(name=name, variant=variant), self.assertRaises(audit.AuditError):
                    self.audit(manifest=variant)

    def test_cleartext_enabled_is_rejected(self):
        unsafe = MANIFEST.replace(
            "android:usesCleartextTraffic(0x010104ec)=(type 0x12)0x0",
            "android:usesCleartextTraffic(0x010104ec)=(type 0x12)0xffffffff",
        )
        with self.assertRaisesRegex(audit.AuditError, "usesCleartextTraffic"):
            self.audit(manifest=unsafe)

    def test_debug_policy_permits_only_exact_loopback_origins(self):
        manifest = MANIFEST.replace('  E: meta-data', DEBUG_CONFIG_REF + '  E: meta-data')
        result = self.audit(
            manifest=manifest,
            network_resources=DEBUG_RESOURCES,
            network_rules=DEBUG_RULES,
        )
        self.assertTrue(result["remote_cleartext_disabled"])
        for altered_rules in (
            DEBUG_RULES.replace('"localhost"', '"example.com"'),
            DEBUG_RULES.replace(
                "A: includeSubdomains=(type 0x12)0x0",
                "A: includeSubdomains=(type 0x12)0xffffffff",
                1,
            ),
            DEBUG_RULES.replace('A: src="system"', 'A: src="user"'),
        ):
            with self.subTest(altered=altered_rules[:50]):
                with self.assertRaisesRegex(audit.AuditError, "unapproved"):
                    self.audit(
                        manifest=manifest,
                        network_resources=DEBUG_RESOURCES,
                        network_rules=altered_rules,
                    )

    def test_debug_policy_requires_exact_compiled_resource_reference(self):
        manifest = MANIFEST.replace('  E: meta-data', DEBUG_CONFIG_REF + '  E: meta-data')
        with self.assertRaisesRegex(audit.AuditError, "resource"):
            self.audit(
                manifest=manifest,
                network_resources=DEBUG_RESOURCES.replace(
                    "ev_debug_network_security", "unknown_policy"
                ),
                network_rules=DEBUG_RULES,
            )

    def test_distribution_cannot_load_debug_network_security_config(self):
        manifest = MANIFEST.replace('  E: meta-data', DEBUG_CONFIG_REF + '  E: meta-data')
        prod = BADGING.replace(EXPECTED, "com.creabiz.approved.production")
        with self.assertRaisesRegex(audit.AuditError, "network security override"):
            self.audit(
                badging=prod,
                package="com.creabiz.approved.production",
                manifest=manifest,
                mode="release",
                expected_signer_sha256="a" * 64,
                signer_output="Signer #1 certificate SHA-256 digest: " + "a" * 64,
            )

    def test_missing_maps_key_is_rejected_when_explicitly_required(self):
        with self.assertRaisesRegex(audit.AuditError, "Google Maps"):
            self.audit(maps_required=True)

    def test_configured_maps_key_is_accepted_without_returning_key(self):
        manifest = MANIFEST.replace(
            'android:value(0x01010024)=""',
            'android:value(0x01010024)="synthetic-only-credential"',
        )
        result = self.audit(manifest=manifest, maps_required=True)
        self.assertNotIn("synthetic-only-credential", str(result))

    def test_release_cannot_use_development_identity(self):
        sha = "a" * 64
        with self.assertRaisesRegex(audit.AuditError, "nonproduction"):
            self.audit(
                mode="release", expected_signer_sha256=sha,
                signer_output="Signer #1 certificate SHA-256 digest: " + sha,
            )

    def test_release_requires_known_signer_and_matching_cert(self):
        prod_badging = BADGING.replace(EXPECTED, "com.creabiz.hasone.customer")
        with self.assertRaisesRegex(audit.AuditError, "approved signing"):
            self.audit(badging=prod_badging, package="com.creabiz.hasone.customer",
                       mode="release")
        with self.assertRaisesRegex(audit.AuditError, "does not match"):
            self.audit(
                badging=prod_badging, package="com.creabiz.hasone.customer",
                mode="release", expected_signer_sha256="a" * 64,
                signer_output="Signer #1 certificate SHA-256 digest: " + "b" * 64,
            )
        result = self.audit(
            badging=prod_badging, package="com.creabiz.hasone.customer",
            mode="release", expected_signer_sha256="a" * 64,
            signer_output="Signer #1 certificate SHA-256 digest: " + "a" * 64,
        )
        self.assertEqual("a" * 64, result["approved_signer_digest"])

    def test_release_rejects_android_debug_signer_even_with_matching_digest(self):
        prod = BADGING.replace(EXPECTED, "com.creabiz.creabiz_ev")
        digest = "a" * 64
        debug_signer = (
            "Signer #1 certificate DN: C=US, O=Android, CN=Android Debug\\n"
            "Signer #1 certificate SHA-256 digest: " + digest
        )
        with self.assertRaisesRegex(audit.AuditError, "Android Debug"):
            self.audit(
                badging=prod,
                package="com.creabiz.creabiz_ev",
                mode="release",
                expected_signer_sha256=digest,
                signer_output=debug_signer,
            )

    def test_release_refuses_debuggable_and_test_only_flags(self):
        prod = BADGING.replace(EXPECTED, "com.creabiz.production.example")
        digest = "a" * 64
        signer = "Signer #1 certificate SHA-256 digest: " + digest
        for unsafe_attribute in ("debuggable", "testOnly"):
            with self.subTest(attribute=unsafe_attribute):
                manifest = (
                    MANIFEST.replace("  E: meta-data",
                    "  A: android:" + unsafe_attribute +
                    "(0x0101000f)=(type 0x12)0xffffffff\n  E: meta-data")
                )
                with self.assertRaisesRegex(audit.AuditError, unsafe_attribute):
                    self.audit(
                        badging=prod,
                        package="com.creabiz.production.example",
                        manifest=manifest,
                        mode="release",
                        expected_signer_sha256=digest,
                        signer_output=signer,
                    )

    def test_artifact_audit_binds_actual_manifest_resource_refs_and_snapshot(self):
        resources = (
            "spec resource 0x7f140000 " + EXPECTED + ":xml/ev_backup_rules: flags=0x0\n"
            "spec resource 0x7f140001 " + EXPECTED + ":xml/ev_data_extraction_rules: flags=0x0"
        )
        with tempfile.TemporaryDirectory() as directory:
            apk = Path(directory) / "original.apk"
            apk.write_bytes(b"fixture")
            args = SimpleNamespace(apk=str(apk), aapt="aapt", apksigner=None,
                                   mode="debug", expected_package=EXPECTED,
                                   require_maps_key=False, expected_signer_sha256=None)
            with patch.object(audit, "_run", side_effect=[
                BADGING, MANIFEST, LEGACY, EXTRACTION, resources
            ]) as run:
                result = audit.audit_file(args)
                self.assertTrue(result["compiled_backup_exclusions_verified"])
                paths = [call.args[0][3] for call in run.call_args_list]
                self.assertEqual(len(set(paths)), 1)
                self.assertNotEqual(paths[0], str(apk))
                self.assertFalse(Path(paths[0]).exists())
            with patch.object(audit, "_run", side_effect=[
                BADGING, MANIFEST, LEGACY, EXTRACTION,
                resources.replace("ev_backup_rules", "unexpected")
            ]), self.assertRaises(audit.AuditError):
                audit.audit_file(args)

    def test_version_identity_is_bound_when_approved(self):
        self.assertTrue(self.audit(expected_version_code="1")["version_code_matches_approved"])
        self.assertFalse(self.audit()["version_code_matches_approved"])
        self.assertEqual("1", self.audit()["version_code"])
        for text in [BADGING.replace("versionCode='1'", ""),
                     BADGING.replace("versionCode='1'", "versionCode='0'"),
                     BADGING.replace("versionCode='1'", "versionCode='2100000001'"),
                     BADGING + BADGING]:
            with self.subTest(text=text), self.assertRaises(audit.AuditError):
                self.audit(badging=text)
        with self.assertRaisesRegex(audit.AuditError, "approved release"):
            self.audit(expected_version_code="2")

    def test_release_rejects_unresolved_policy_attributes(self):
        prod = BADGING.replace(EXPECTED, "com.creabiz.production.example")
        args = dict(badging=prod, package="com.creabiz.production.example",
                    mode="release", expected_signer_sha256="a" * 64,
                    signer_output="Signer #1 certificate SHA-256 digest: " + "a" * 64)
        for attribute in ["debuggable", "testOnly", "networkSecurityConfig"]:
            for value in ["@0x7f140002", "(type 0x12)0x2"]:
                with self.subTest(attribute=attribute, value=value), self.assertRaises(audit.AuditError):
                    self.audit(manifest=MANIFEST + "  A: android:" + attribute +
                               "(0x0101000f)=" + value + "\n", **args)
        self.assertTrue(self.audit(manifest=MANIFEST.replace("  E: meta-data",
                                  "  A: android:debuggable(0x0101000f)=(type 0x12)0x0\n  E: meta-data"),
                                  **args)["compiled_backup_exclusions_verified"])

    def test_missing_target_sdk_is_rejected(self):
        text = BADGING.replace("targetSdkVersion:'36'\n", "")
        with self.assertRaisesRegex(audit.AuditError, "target Android SDK"):
            self.audit(badging=text)


if __name__ == "__main__":
    unittest.main()
