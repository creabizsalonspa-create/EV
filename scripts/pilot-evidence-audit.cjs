const fs = require("node:fs");
const { createHash, createPublicKey, verify } = require("node:crypto");
const { verifyEvidenceFiles } = require("./pilot-evidence-files.cjs");

const GATES = Object.freeze([
  "admission", "boot_clock", "evse_topology", "authorization",
  "reservation", "start", "metering", "stop", "faults", "recovery",
  "firmware", "reset", "privacy", "rollback",
]);
const SIGNOFFS = Object.freeze([
  "implementation_migrations", "model_firmware_matrix", "security",
  "site_safety", "fault_recovery_rollback", "finance", "business_owner",
]);
const PREFLIGHT = Object.freeze([
  "deployment_backup_restore", "database_separation", "pinned_csms",
  "signed_inbox_isolation", "registered_admission", "tariff_payment_sandbox",
  "session_capacity", "source_lineage", "capacity_monitoring",
  "audit_rollback", "operational_notices",
]);
const APPROVALS = Object.freeze([
  "operator_window", "site_technician", "manufacturer_identity",
  "security_transport", "business_limits", "incident_contacts",
  "availability_notice", "rollback_authority",
]);
const STATES = ["PASS", "FAIL", "BLOCKED", "NOT TESTED"];
const MAX_BYTES = 256 * 1024;
const digest = (value) => typeof value === "string" && /^[a-f0-9]{64}$/.test(value);
const id = (value) => typeof value === "string" && /^[a-zA-Z0-9_-]{1,64}$/.test(value);
const record = (v) => v !== null && typeof v === "object" && !Array.isArray(v);
const exactKeys = (v, keys) => record(v) &&
  Object.keys(v).length === keys.length &&
  keys.every((key) => Object.hasOwn(v, key));

function audit(manifest) {
  const issues = new Set();
  const issue = (code) => issues.add(code);
  const evidence = (row, label) => {
    if (!exactKeys(row, ["state", "evidence_sha256"])) {
      issue(label + "_shape"); return;
    }
    if (!STATES.includes(row.state)) issue(label + "_state");
    if (row.state !== "PASS") issue(label + "_not_passed");
    if (row.state === "PASS" && !digest(row.evidence_sha256))
      issue(label + "_digest");
    if (row.state !== "PASS" && row.evidence_sha256 !== null && !digest(row.evidence_sha256))
      issue(label + "_digest");
  };
  const group = (rows, names, label) => {
    if (!exactKeys(rows, names)) { issue(label + "_coverage"); return; }
    for (const name of names) evidence(rows[name], label);
  };
  const fields = ["schema_version", "release_sha", "ci_evidence_sha256",
    "csms_version", "scope", "approval_scope_sha256", "approvals", "preflight", "models", "signoffs"];
  if (!exactKeys(manifest, fields)) issue("manifest_shape");
  if (record(manifest)) {
    if (manifest.schema_version !== 1) issue("schema_version");
    if (manifest.scope !== "supervised_hardware_pilot") issue("scope");
    if (manifest.csms_version !== "2.1.0") issue("csms_version");
    if (typeof manifest.release_sha !== "string" || !/^[a-f0-9]{40}$/.test(manifest.release_sha))
      issue("release_sha");
    if (!digest(manifest.ci_evidence_sha256)) issue("ci_digest");
    if (!digest(manifest.approval_scope_sha256)) issue("approval_scope_digest");
    group(manifest.approvals, APPROVALS, "approval");
    group(manifest.preflight, PREFLIGHT, "preflight");
    group(manifest.signoffs, SIGNOFFS, "signoff");
    const models = manifest.models;
    if (!Array.isArray(models) || models.length < 2 || models.length > 100) {
      issue("model_coverage");
    } else {
      const modelIds = new Set(), tuples = new Set(), protocols = new Set();
      for (const model of models) {
        if (!exactKeys(model, ["scope_id", "protocol", "model_firmware_topology_sha256",
          "evidence_kind", "gates"])) {
          issue("model_shape"); continue;
        }
        if (!id(model.scope_id) || modelIds.has(model.scope_id)) issue("model_scope_id");
        modelIds.add(model.scope_id);
        const knownProtocol = ["1.6", "2.0.1"].includes(model.protocol);
        if (!knownProtocol) issue("model_protocol");
        else protocols.add(model.protocol);
        const validIdentity = digest(model.model_firmware_topology_sha256);
        if (!validIdentity) issue("model_identity_digest");
        if (knownProtocol && validIdentity) {
          const tuple = model.protocol + ":" + model.model_firmware_topology_sha256;
          if (tuples.has(tuple)) issue("duplicate_model_tuple");
          tuples.add(tuple);
        }
        if (model.evidence_kind !== "supervised_physical_observation") issue("model_evidence_kind");
        group(model.gates, GATES, "model_gate");
      }
      if (protocols.size !== 2) issue("protocol_coverage");
    }
  }
  // Even perfect structure says nothing about authenticity, actual coverage
  // of an approved inventory, physical execution, or valid signatures.
  // Never echo identifiers, input values, paths, raw evidence or secrets.
  return {
    status: issues.size ? "blocked" : "structurally_complete_requires_independent_review",
    structurally_complete: issues.size === 0,
    issue_codes: [...issues].sort(),
    evidence_authenticity_verified: false,
    approved_inventory_verified: false,
    hardware_pilot_approved: false,
    physical_hardware_accepted: false,
    production_accepted: false,
    device_commands_sent: false,
  };
}

// JSON.parse alone silently accepts duplicate object members (last value wins).
// Scan only after successful JSON syntax validation, using decoded member names
// and a separate key set for each object, including escaped aliases.
function parseManifest(text) {
  const manifest = JSON.parse(text);
  const tokens = /"(?:[^"\\]|\\[\s\S])*"|[{}\[\]:]/g;
  const colon = /\s*:/y;
  const containers = [];
  let token;
  while ((token = tokens.exec(text)) !== null) {
    const value = token[0];
    if (value === "{") containers.push(new Set());
    else if (value === "[") containers.push(null);
    else if (value === "}" || value === "]") containers.pop();
    else if (value[0] === '"') {
      colon.lastIndex = tokens.lastIndex;
      if (colon.test(text)) {
        const keys = containers[containers.length - 1];
        const key = JSON.parse(value);
        if (!(keys instanceof Set) || keys.has(key)) throw Error("duplicate object member");
        keys.add(key);
      }
    }
  }
  return manifest;
}

// The operator supplies an independently retained approval inventory, not
// a model list derived from the manifest. Byte binding is not signature proof.
function compareApprovedScope(manifest, scope, byteDigest) {
  const issues = new Set();
  const add = (code) => issues.add(code);
  if (byteDigest !== manifest.approval_scope_sha256) add("approval_scope_bytes_mismatch");
  if (!exactKeys(scope, ["schema_version", "release_sha", "csms_version", "scope", "models"]) ||
      scope.schema_version !== 1 || scope.release_sha !== manifest.release_sha ||
      scope.csms_version !== manifest.csms_version || scope.scope !== manifest.scope) {
    add("approval_scope_identity");
  }
  const approved = new Map();
  const tuples = new Set();
  if (!Array.isArray(scope?.models) || scope.models.length < 2 || scope.models.length > 100) {
    add("approval_scope_model_coverage");
  } else {
    for (const entry of scope.models) {
      if (!exactKeys(entry, ["scope_id", "protocol", "model_firmware_topology_sha256"]) ||
          !id(entry.scope_id) || !["1.6", "2.0.1"].includes(entry.protocol) ||
          !digest(entry.model_firmware_topology_sha256)) {
        add("approval_scope_model_shape"); continue;
      }
      const tuple = entry.protocol + ":" + entry.model_firmware_topology_sha256;
      if (approved.has(entry.scope_id) || tuples.has(tuple)) add("approval_scope_duplicate_model");
      approved.set(entry.scope_id, tuple);
      tuples.add(tuple);
    }
  }
  for (const entry of manifest.models) {
    if (!approved.has(entry.scope_id)) add("manifest_model_not_in_scope");
    else if (approved.get(entry.scope_id) !== entry.protocol + ":" + entry.model_firmware_topology_sha256)
      add("manifest_model_identity_mismatch");
    approved.delete(entry.scope_id);
  }
  if (approved.size) add("approved_model_missing");
  return { approval_scope_comparison_checked: true,
    approval_scope_matches_supplied_inventory: issues.size === 0,
    approval_scope_issue_codes: [...issues].sort() };
}

function readBoundedBytes(path, maxBytes) {
  // Read at most one extra byte rather than loading an unbounded file.
  const fd = fs.openSync(path, fs.constants.O_RDONLY | fs.constants.O_NONBLOCK);
  try {
    if (!fs.fstatSync(fd).isFile()) throw Error("not a regular file");
    const buffer = Buffer.alloc(maxBytes + 1);
    let length = 0;
    while (length < buffer.length) {
      const count = fs.readSync(fd, buffer, length, buffer.length - length, null);
      if (count === 0) break;
      length += count;
    }
    if (length > maxBytes) throw Error("oversized input");
    return buffer.subarray(0, length);
  } finally {
    fs.closeSync(fd);
  }
}

function readBoundedJson(path) {
  const bytes = readBoundedBytes(path, MAX_BYTES);
  return { value: parseManifest(new TextDecoder("utf-8", { fatal: true }).decode(bytes)),
    sha256: createHash("sha256").update(bytes).digest("hex"), bytes };
}

function checkSignature(bytes, keyPath, signaturePath, label) {
  try {
    const pem = new TextDecoder("utf-8", { fatal: true }).decode(readBoundedBytes(keyPath, 1024)).trim();
    if (!/^-----BEGIN PUBLIC KEY-----\r?\n[A-Za-z0-9+/=\r\n]+\r?\n-----END PUBLIC KEY-----$/.test(pem))
      throw Error("expected one SPKI public key");
    const key = createPublicKey(pem);
    const signature = readBoundedBytes(signaturePath, 64);
    if (key.asymmetricKeyType !== "ed25519" || signature.length !== 64)
      throw Error("expected Ed25519 public key and detached signature");
    const verified = verify(null, bytes, key, signature);
    return { [label + "_signature_checked"]: true,
      [label + "_signature_valid_for_supplied_key"]: verified,
      [label + "_signature_issue_codes"]: verified ? [] : [label + "_signature_mismatch"] };
  } catch {
    return { [label + "_signature_checked"]: false,
      [label + "_signature_valid_for_supplied_key"]: false,
      [label + "_signature_issue_codes"]: [label + "_signature_or_key_invalid"] };
  }
}

if (require.main === module) {
  let result;
  try {
    const options = new Map();
    if (process.argv.length < 3 || (process.argv.length - 3) % 2) throw Error("invalid arguments");
    for (let i = 3; i < process.argv.length; i += 2) {
      const option = process.argv[i];
      if (!["--evidence-dir", "--approved-scope", "--scope-signature", "--scope-trusted-key",
        "--manifest-signature", "--manifest-trusted-key"].includes(option) || options.has(option))
        throw Error("invalid arguments");
      options.set(option, process.argv[i + 1]);
    }
    const signedScope = options.has("--scope-signature") || options.has("--scope-trusted-key");
    if (signedScope && !["--approved-scope", "--scope-signature", "--scope-trusted-key"].every((option) => options.has(option)))
      throw Error("scope signature requires the approved scope and trusted key");
    const signedManifest = options.has("--manifest-signature");
    if (signedManifest !== options.has("--manifest-trusted-key"))
      throw Error("manifest signature requires the trusted key");
    const { value: manifest, bytes: manifestBytes } = readBoundedJson(process.argv[2]);
    result = audit(manifest);
    if (signedManifest) {
      const signature = result.structurally_complete
        ? checkSignature(manifestBytes, options.get("--manifest-trusted-key"), options.get("--manifest-signature"), "manifest")
        : { manifest_signature_checked: false,
            manifest_signature_valid_for_supplied_key: false,
            manifest_signature_issue_codes: ["manifest_blocked"] };
      Object.assign(result, signature);
      if (!signature.manifest_signature_valid_for_supplied_key) result.status = "blocked";
    }
    if (options.has("--approved-scope")) {
      let comparison = { approval_scope_comparison_checked: false,
        approval_scope_matches_supplied_inventory: false,
        approval_scope_issue_codes: ["manifest_blocked"] };
      let scope;
      if (result.structurally_complete) {
        try {
          scope = readBoundedJson(options.get("--approved-scope"));
          comparison = compareApprovedScope(manifest, scope.value, scope.sha256);
        } catch {
          comparison.approval_scope_issue_codes = ["approval_scope_unreadable_or_invalid"];
        }
      }
      Object.assign(result, comparison);
      if (!comparison.approval_scope_matches_supplied_inventory) result.status = "blocked";
      if (signedScope) {
        const signature = comparison.approval_scope_matches_supplied_inventory
          ? checkSignature(scope.bytes, options.get("--scope-trusted-key"), options.get("--scope-signature"), "approval_scope")
          : { approval_scope_signature_checked: false,
              approval_scope_signature_valid_for_supplied_key: false,
              approval_scope_signature_issue_codes: ["approval_scope_not_matched"] };
        Object.assign(result, signature);
        if (!signature.approval_scope_signature_valid_for_supplied_key) result.status = "blocked";
      }
    }
    if (options.has("--evidence-dir")) {
      const fileResult = result.structurally_complete
        ? verifyEvidenceFiles(manifest, options.get("--evidence-dir"))
        : { evidence_file_integrity_checked: false, evidence_file_integrity_verified: false,
            evidence_file_count: 0, evidence_file_issue_codes: ["manifest_blocked"] };
      Object.assign(result, fileResult);
      if (!fileResult.evidence_file_integrity_verified) result.status = "blocked";
    }
  } catch {
    result = audit(null);
    result.issue_codes = ["input_unreadable_or_invalid"];
  }
  console.log(JSON.stringify(result));
  process.exitCode = result.status === "blocked" ? 2 : 0;
}

module.exports = { audit, parseManifest, compareApprovedScope, GATES, SIGNOFFS, PREFLIGHT, APPROVALS };
