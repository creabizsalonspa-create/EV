#!/usr/bin/env python3
"""Audit the compiled Android manifest and distribution signer, not source only.

Requires Android SDK build-tools (aapt; apksigner for release). This audit
does NOT prove physical-device behavior, Google API restrictions, or store
acceptance. No signing secrets or API-key values are printed.
"""
import argparse
import json
import os
from pathlib import Path
import re
import subprocess
import sys

try:
    from mobile_apk_evidence import EvidenceError, verified_snapshot, verify_backup_resource_refs, verify_single_config_backup_refs, verify_single_signer
except ModuleNotFoundError:
    from scripts.mobile_apk_evidence import EvidenceError, verified_snapshot, verify_backup_resource_refs, verify_single_config_backup_refs, verify_single_signer


class AuditError(ValueError):
    """A release safety invariant is not met."""


def _sdk_tool(name, supplied=None):
    if supplied:
        return str(supplied)
    sdk = os.environ.get("ANDROID_SDK_ROOT") or os.environ.get("ANDROID_HOME")
    if sdk:
        candidates = sorted((Path(sdk) / "build-tools").glob("*/" + name),
                            reverse=True)
        if candidates:
            return str(candidates[0])
    raise AuditError("Android SDK build tool unavailable: " + name)


def _run(command):
    try:
        process = subprocess.run(
            command, check=True, capture_output=True, text=True, timeout=90,
        )
    except (OSError, subprocess.CalledProcessError, subprocess.TimeoutExpired) as exc:
        raise AuditError("Could not verify APK using Android build tools") from exc
    return process.stdout


def _application_policy_rows(manifest, name):
    """Bind security attributes to the single application element."""
    stack = []
    applications = 0
    rows = []
    for line in manifest.splitlines():
        indent = len(line) - len(line.lstrip(" "))
        element = re.fullmatch(r" *E: ([^\s]+)(?: \(line=\d+\))? *", line)
        if element:
            while stack and stack[-1][0] >= indent:
                stack.pop()
            stack.append((indent, element[1]))
            if element[1] == "application":
                applications += 1
                if len(stack) > 1 and stack[-2][1] != "manifest":
                    raise AuditError("Invalid compiled application hierarchy")
            continue
        if re.match(r" *A: android:" + re.escape(name) + r"\(", line):
            if not stack or stack[-1][1] != "application" or indent <= stack[-1][0]:
                raise AuditError("Misplaced compiled Android " + name + " attribute")
            rows.append(line.strip())
    if applications != 1:
        raise AuditError("Expected one compiled application element")
    return rows


def _required_false(manifest, name):
    rows = _application_policy_rows(manifest, name)
    if len(rows) != 1 or not re.fullmatch(
        r"A: android:" + re.escape(name) + r"\([^)]*\)=\(type 0x12\)0x0",
        rows[0],
    ):
        raise AuditError("Compiled Android manifest must set " + name + "=false")


BACKUP_DOMAINS = frozenset({
    "root", "file", "database", "sharedpref", "external",
    "device_root", "device_file", "device_database", "device_sharedpref",
})


def _backup_tree(xml):
    """Parse only the small aapt XML tree vocabulary used by backup rules."""
    root = None
    stack = []
    for line in xml.splitlines():
        if not line.strip():
            continue
        element = re.fullmatch(r" *(E: ([a-z-]+)(?: \(line=\d+\))?)", line)
        attribute = re.fullmatch(
            r' *(A: (domain|path)="([^"]*)"(?: \(Raw: "([^"]*)"\))?)', line
        )
        indent = len(line) - len(line.lstrip(" "))
        if element:
            while stack and stack[-1][0] >= indent:
                stack.pop()
            node = {"name": element.group(2), "attrs": {}, "children": []}
            if stack:
                stack[-1][1]["children"].append(node)
            elif root is None:
                root = node
            else:
                raise AuditError("Multiple compiled backup document roots")
            stack.append((indent, node))
        elif attribute and stack and indent > stack[-1][0]:
            name, value, raw = attribute.group(2, 3, 4)
            node = stack[-1][1]
            if name in node["attrs"] or node["children"] or (raw is not None and raw != value):
                raise AuditError("Ambiguous compiled backup attribute")
            node["attrs"][name] = value
        else:
            raise AuditError("Unexpected compiled backup document content")
    if root is None:
        raise AuditError("Compiled backup document is unavailable")
    return root


def _assert_compiled_exclusions(node, label):
    if node["attrs"]:
        raise AuditError("Unexpected compiled " + label + " attributes")
    domains = set()
    for rule in node["children"]:
        if rule["name"] == "include":
            raise AuditError("Compiled " + label + " unexpectedly allows inclusions")
        if (rule["name"] != "exclude" or rule["children"]
                or set(rule["attrs"]) != {"domain", "path"}
                or rule["attrs"]["path"] != "."):
            raise AuditError("Unexpected compiled " + label + " exclusion structure")
        domain = rule["attrs"]["domain"]
        if domain in domains:
            raise AuditError("Duplicate compiled " + label + " exclusion")
        domains.add(domain)
    missing = BACKUP_DOMAINS - domains
    if missing:
        raise AuditError("Compiled " + label + " missing full " + sorted(missing)[0] + " exclusion")
    if domains != BACKUP_DOMAINS:
        raise AuditError("Unexpected compiled " + label + " exclusion domain")


def _verify_compiled_backup_rules(legacy, extraction):
    if not legacy or not extraction:
        raise AuditError("Compiled backup documents are unavailable")
    old = _backup_tree(legacy)
    if old["name"] != "full-backup-content":
        raise AuditError("Compiled legacy backup rule document is unavailable")
    _assert_compiled_exclusions(old, "legacy backup")
    new = _backup_tree(extraction)
    sections = new["children"]
    if (new["name"] != "data-extraction-rules" or new["attrs"]
            or sorted(section["name"] for section in sections) != ["cloud-backup", "device-transfer"]):
        raise AuditError("Compiled extraction rules lack exact cloud/device sections")
    for section in sections:
        _assert_compiled_exclusions(section, section["name"])


def _verify_network_security(manifest, mode, resources, rules):
    rows = _application_policy_rows(manifest, "networkSecurityConfig")
    if len(rows) > 1:
        raise AuditError("Ambiguous compiled network security reference")
    reference = re.fullmatch(
        r"A: android:networkSecurityConfig\([^)]*\)=@0x([0-9a-fA-F]{8})",
        rows[0],
    ) if rows else None
    if mode == "release" and "android:networkSecurityConfig" in manifest:
        raise AuditError("Distribution APK contains a network security override")
    if reference is None:
        if "android:networkSecurityConfig" in manifest:
            raise AuditError("Unresolved compiled network security reference")
        return
    if mode == "release":
        # Android may override usesCleartextTraffic when this is present.
        raise AuditError("Distribution APK contains a network security override")
    if not resources or not rules:
        raise AuditError("Compiled debug network security rules are unavailable")
    resource = (
        r"(?m)^\s*spec resource 0x" + reference.group(1) +
        r"\s+\S+:xml/ev_debug_network_security\b"
    )
    if not re.search(resource, resources, flags=re.IGNORECASE):
        raise AuditError("Compiled debug network security resource is unexpected")
    policy = re.findall(
        r"A:\s*cleartextTrafficPermitted=\(type 0x12\)0x([0-9a-fA-F]+)",
        rules,
    )
    domains = re.findall(r'(?m)^\s*C:\s*"([^"]+)"\s*$', rules)
    subdomains = re.findall(
        r"A:\s*includeSubdomains=\(type 0x12\)0x([0-9a-fA-F]+)",
        rules,
    )
    trust = re.findall(r'A:\s*src="([^"]+)"', rules)
    if (
        "E: base-config" not in rules
        or "E: domain-config" not in rules
        or policy != ["0", "ffffffff"]
        or sorted(domains) != ["127.0.0.1", "localhost"]
        or subdomains != ["0", "0"]
        or trust != ["system"]
    ):
        raise AuditError(
            "Compiled debug network policy permits unapproved cleartext origins"
        )


def audit_manifest(
    badging, manifest, *, expected_package, mode="debug",
    maps_required=False, expected_signer_sha256=None, signer_output=None,
    backup_rules=None, extraction_rules=None,
    network_resources=None, network_rules=None, expected_version_code=None,
):
    """Evaluate compiled aapt/apksigner output; safe to test with fixtures."""
    match = re.search(r"(?m)^package: name='([^']+)'", badging)
    if match is None:
        raise AuditError("Compiled APK package identity could not be read")
    package = match.group(1)
    if package != expected_package:
        raise AuditError("Compiled APK package identity does not match expected ID")
    package_rows = re.findall(r"(?m)^package: [^\n]+$", badging)
    versions = re.findall(r"\bversionCode='([1-9][0-9]*)'", package_rows[0]) if len(package_rows) == 1 else []
    if len(versions) != 1 or int(versions[0]) > 2100000000:
        raise AuditError("Missing or invalid compiled APK version code")
    if expected_version_code is not None and str(expected_version_code) != versions[0]:
        raise AuditError("Compiled APK version code does not match approved release")

    sdk = re.search(r"(?m)^targetSdkVersion:'([0-9]+)'", badging)
    if sdk is None or int(sdk.group(1)) < 1:
        raise AuditError("Compiled target Android SDK version is missing")

    _required_false(manifest, "allowBackup")
    _required_false(manifest, "usesCleartextTraffic")
    for name in ("fullBackupContent", "dataExtractionRules"):
        rows = _application_policy_rows(manifest, name)
        if len(rows) != 1 or not re.fullmatch(
            r"A: android:" + name + r"\([^)]*\)=@0x[0-9a-fA-F]{8}", rows[0]
        ):
            raise AuditError("Compiled Android manifest is missing " + name)
    _verify_compiled_backup_rules(backup_rules, extraction_rules)
    _verify_network_security(manifest, mode, network_resources, network_rules)

    if maps_required:
        maps = re.search(
            r'A:\s*android:name[^\n]*="com\.google\.android\.geo\.API_KEY"'
            r'[^\n]*\n\s*A:\s*android:value[^\n]*="([^"]*)"',
            manifest,
        )
        if maps is None or not maps.group(1).strip() or \
                maps.group(1).startswith("$("):
            raise AuditError("Compiled APK is missing its Google Maps API key")

    result = {"package": package, "version_code": versions[0],
              "version_code_matches_approved": expected_version_code is not None,
              "target_sdk": int(sdk.group(1)),
              "mode": mode, "backup_disabled": True,
              "compiled_backup_exclusions_verified": True,
              "remote_cleartext_disabled": True}
    if mode == "release":
        # BuildType can accidentally be configured as debuggable/testOnly even
        # when its name is release and it has a non-debug signing certificate.
        for unsafe_attribute in ("debuggable", "testOnly"):
            rows = _application_policy_rows(manifest, unsafe_attribute)
            if rows and (len(rows) != 1 or not re.fullmatch(
                r"\s*A:\s*android:" + unsafe_attribute + r"\([^)]*\)=\(type 0x12\)0x0\s*",
                rows[0],
            )):
                raise AuditError(
                    "Distribution APK enables Android " + unsafe_attribute
                )
        if package.lower().endswith((".dev", ".debug", ".test")):
            raise AuditError("Distribution APK uses a nonproduction package ID")
        if not expected_signer_sha256 or \
                not re.fullmatch(r"[0-9a-fA-F]{64}", expected_signer_sha256):
            raise AuditError("Release requires the approved signing certificate digest")
        if not signer_output:
            raise AuditError("Release APK signature has not been verified")
        # A configured digest may accidentally have been copied from a
        # debug build. Reject the conventional Android debug certificate
        # even when its fingerprint is the caller's supplied "expected" one.
        if re.search(
            r"(?mi)^Signer #\d+ certificate DN:[^\n]*\bCN\s*=\s*Android Debug\b",
            signer_output,
        ):
            raise AuditError("Distribution APK is signed with Android Debug")
        try:
            result["approved_signer_digest"] = verify_single_signer(
                signer_output, expected_signer_sha256
            )
        except EvidenceError as exc:
            raise AuditError(str(exc)) from exc
    elif mode != "debug":
        raise AuditError("Unknown APK release mode")
    return result


def audit_file(args):
    apk = Path(args.apk)
    if not apk.is_file():
        raise AuditError("APK file does not exist")
    try:
        with verified_snapshot(apk) as (snapshot, sha):
            result = _audit_snapshot(args, snapshot)
            result["sha256"] = sha
        return result
    except (EvidenceError, OSError) as exc:
        raise AuditError("APK evidence verification failed") from exc


def _audit_snapshot(args, apk):
    aapt = _sdk_tool("aapt", args.aapt)
    badging = _run([aapt, "dump", "badging", str(apk)])
    manifest = _run([aapt, "dump", "xmltree", str(apk), "AndroidManifest.xml"])
    legacy = _run([aapt, "dump", "xmltree", str(apk),
                   "res/xml/ev_backup_rules.xml"])
    extraction = _run([aapt, "dump", "xmltree", str(apk),
                       "res/xml/ev_data_extraction_rules.xml"])
    resources = _run([aapt, "dump", "--values", "resources", str(apk)]) if args.mode == "release" else _run([aapt, "dump", "resources", str(apk)])
    if args.mode == "release":
        verify_single_config_backup_refs(manifest, resources, args.expected_package)
    else:
        verify_backup_resource_refs(manifest, resources, args.expected_package)
    network_rules = None
    if "android:networkSecurityConfig" in manifest and args.mode == "debug":
        network_rules = _run([
            aapt, "dump", "xmltree", str(apk),
            "res/xml/ev_debug_network_security.xml",
        ])
    signature = None
    if args.mode == "release":
        signer = _sdk_tool("apksigner", args.apksigner)
        signature = _run([signer, "verify", "--print-certs", str(apk)])
    result = audit_manifest(
        badging, manifest,
        expected_package=args.expected_package, mode=args.mode,
        maps_required=args.require_maps_key,
        expected_signer_sha256=args.expected_signer_sha256,
        signer_output=signature,
        backup_rules=legacy,
        extraction_rules=extraction,
        network_resources=resources,
        network_rules=network_rules,
        expected_version_code=getattr(args, "expected_version_code", None),
    )
    result["backup_resource_default_config_verified"] = args.mode == "release"
    return result


def main(argv=None):
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("apk", help="Local compiled APK to inspect")
    parser.add_argument("--expected-package", required=True)
    parser.add_argument("--expected-version-code", help="Independently approved release versionCode")
    parser.add_argument("--mode", choices=("debug", "release"), default="debug")
    parser.add_argument("--expected-signer-sha256",
                        help="Mandatory expected certificate SHA-256 for release")
    parser.add_argument("--require-maps-key", action="store_true")
    parser.add_argument("--aapt", help="Override Android SDK aapt path")
    parser.add_argument("--apksigner", help="Override Android SDK apksigner path")
    args = parser.parse_args(argv)
    try:
        result = audit_file(args)
    except AuditError as exc:
        print("APK AUDIT FAILED: " + str(exc), file=sys.stderr)
        return 1
    print(json.dumps(result, sort_keys=True))
    return 0


if __name__ == "__main__":
    sys.exit(main())
