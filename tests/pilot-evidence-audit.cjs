const assert = require("node:assert/strict");
const { test } = require("node:test");
const { execFileSync, spawnSync } = require("node:child_process");
const fs = require("node:fs");
const os = require("node:os");
const path = require("node:path");
const { audit, parseManifest, GATES, SIGNOFFS, PREFLIGHT, APPROVALS } = require("../scripts/pilot-evidence-audit.cjs");

const hash = "a".repeat(64);
const group = (names) => Object.fromEntries(names.map((name) => [
  name, { state: "PASS", evidence_sha256: hash },
]));
function fixture() {
  return {
    schema_version: 1, release_sha: "b".repeat(40), ci_evidence_sha256: hash,
    csms_version: "2.1.0", scope: "supervised_hardware_pilot",
    approval_scope_sha256: hash, approvals: group(APPROVALS),
    preflight: group(PREFLIGHT), signoffs: group(SIGNOFFS),
    models: ["1.6", "2.0.1"].map((protocol, i) => ({
      scope_id: "synthetic_" + i, protocol,
      model_firmware_topology_sha256: String(i + 1).repeat(64),
      evidence_kind: "supervised_physical_observation", gates: group(GATES),
    })),
  };
}
function safety(result) {
  for (const key of ["evidence_authenticity_verified", "approved_inventory_verified",
    "hardware_pilot_approved", "physical_hardware_accepted",
    "production_accepted", "device_commands_sent"]) assert.equal(result[key], false);
}
test("a complete synthetic manifest is only structurally complete", () => {
  const result = audit(fixture());
  assert.equal(result.status, "structurally_complete_requires_independent_review");
  assert.equal(result.structurally_complete, true);
  assert.deepEqual(result.issue_codes, []);
  safety(result);
});
for (const [name, change, expected] of [
  ["missing approval", (m) => delete m.approvals.operator_window, "approval_coverage"],
  ["blocked preflight", (m) => { m.preflight.pinned_csms.state = "BLOCKED"; }, "preflight_not_passed"],
  ["missing signoff digest", (m) => { m.signoffs.finance.evidence_sha256 = null; }, "signoff_digest"],
  ["unsupported CSMS", (m) => { m.csms_version = "latest"; }, "csms_version"],
  ["malformed release SHA", (m) => { m.release_sha = "branch-name"; }, "release_sha"],
  ["missing CI evidence", (m) => { m.ci_evidence_sha256 = null; }, "ci_digest"],
  ["unbound approval scope", (m) => { m.approval_scope_sha256 = null; }, "approval_scope_digest"],
  ["missing protocol", (m) => { m.models[1].protocol = "1.6"; }, "protocol_coverage"],
  ["duplicate scope", (m) => { m.models[1].scope_id = m.models[0].scope_id; }, "model_scope_id"],
  ["duplicate model tuple", (m) => { m.models.push({...m.models[0], scope_id: "other"}); }, "duplicate_model_tuple"],
  ["simulator evidence", (m) => { m.models[0].evidence_kind = "simulated"; }, "model_evidence_kind"],
  ["missing model gate", (m) => delete m.models[1].gates.stop, "model_gate_coverage"],
  ["failed gate", (m) => { m.models[0].gates.metering.state = "FAIL"; }, "model_gate_not_passed"],
  ["unrecognized state", (m) => { m.models[0].gates.stop.state = "pass"; }, "model_gate_state"],
  ["unexpected secret", (m) => { m.private_token = "PRIVATE_VALUE"; }, "manifest_shape"],
]) {
  test(name, () => {
    const manifest = fixture();
    change(manifest);
    const result = audit(manifest);
    assert.equal(result.status, "blocked");
    assert(result.issue_codes.includes(expected));
    assert(!JSON.stringify(result).includes("PRIVATE_VALUE"));
    safety(result);
  });
}
test("strict manifest parser rejects duplicate decoded member names in any object", () => {
  const valid = JSON.stringify(fixture());
  assert.deepEqual(parseManifest(valid), fixture());
  for (const raw of [
    valid.replace('"schema_version":1', '"schema_version":2,"schema_version":1'),
    valid.replace('"state":"PASS"', '"state":"FAIL","state":"PASS"'),
    valid.replace('"state":"PASS"', '"st\\u0061te":"FAIL","state":"PASS"'),
    valid.replace('"protocol":"1.6"', '"protocol":"2.0.1","protocol":"1.6"'),
  ]) {
    assert.throws(() => parseManifest(raw), /duplicate object member/);
  }
  assert.deepEqual(parseManifest('{"items":[{"key":"x"},{"key":"y"}]}'),
    { items: [{ key: "x" }, { key: "y" }] });
  assert.deepEqual(parseManifest('{"text":"a \\"key\\": {}[]","key":1}'),
    { text: 'a "key": {}[]', key: 1 });
});
test("CLI rejects malformed, duplicate or oversized input without printing file paths or values", () => {
  const dir = fs.mkdtempSync(path.join(os.tmpdir(), "pilot-audit-"));
  const file = path.join(dir, "PRIVATE_VALUE.json");
  const script = path.resolve(__dirname, "../scripts/pilot-evidence-audit.cjs");
  try {
    fs.writeFileSync(file, JSON.stringify(fixture()));
    const good = JSON.parse(execFileSync(process.execPath, [script, file], { encoding: "utf8" }));
    assert.equal(good.structurally_complete, true);
    safety(good);
    for (const content of ["PRIVATE_VALUE", "x".repeat(256 * 1024 + 1),
      JSON.stringify(fixture()).replace('"state":"PASS"', '"state":"FAIL","state":"PASS"'),
      Buffer.from([0x7b, 0x22, 0xff, 0x22, 0x3a, 0x31, 0x7d])]) {
      fs.writeFileSync(file, content);
      const bad = spawnSync(process.execPath, [script, file], { encoding: "utf8" });
      assert.equal(bad.status, 2);
      assert.equal(bad.stderr, "");
      assert(!bad.stdout.includes("PRIVATE_VALUE"));
      const result = JSON.parse(bad.stdout);
      assert.deepEqual(result.issue_codes, ["input_unreadable_or_invalid"]);
      safety(result);
    }
  } finally {
    fs.rmSync(dir, { recursive: true, force: true });
  }
});

test("optional private evidence directory verifies bytes only, never authenticity", () => {
  const dir = fs.mkdtempSync(path.join(os.tmpdir(), "pilot-files-"));
  const file = path.join(dir, "PRIVATE_MANIFEST.json");
  const bundle = path.join(dir, "PRIVATE_BUNDLE");
  const script = path.resolve(__dirname, "../scripts/pilot-evidence-audit.cjs");
  const { createHash } = require("node:crypto");
  const content = "synthetic evidence bytes";
  const sha = createHash("sha256").update(content).digest("hex");
  const manifest = fixture();
  manifest.ci_evidence_sha256 = sha;
  manifest.approval_scope_sha256 = sha;
  for (const group of [manifest.approvals, manifest.preflight, manifest.signoffs,
    ...manifest.models.map((model) => model.gates)]) {
    for (const row of Object.values(group)) row.evidence_sha256 = sha;
  }
  const entries = manifest.models.map((model, i) => {
    const bytes = "synthetic topology " + i;
    model.model_firmware_topology_sha256 = createHash("sha256").update(bytes).digest("hex");
    return [model.model_firmware_topology_sha256, bytes];
  });
  const run = (directory, expected) => {
    const reply = spawnSync(process.execPath, [script, file, "--evidence-dir", directory], { encoding: "utf8" });
    assert.equal(reply.status, expected);
    assert.equal(reply.stderr, "");
    assert(!reply.stdout.includes("PRIVATE_"));
    assert(!reply.stdout.includes(sha));
    assert(!reply.stdout.includes(content));
    const result = JSON.parse(reply.stdout);
    safety(result);
    return result;
  };
  try {
    fs.mkdirSync(bundle);
    fs.writeFileSync(file, JSON.stringify(manifest));
    for (const [name, bytes] of [[sha, content], ...entries]) {
      fs.writeFileSync(path.join(bundle, name), bytes);
    }
    const good = run(bundle, 0);
    assert.equal(good.evidence_file_integrity_checked, true);
    assert.equal(good.evidence_file_integrity_verified, true);
    assert.equal(good.evidence_file_count, 3);
    assert.equal(good.status, "structurally_complete_requires_independent_review");
    assert.deepEqual(good.evidence_file_issue_codes, []);
    const target = path.join(bundle, sha);
    fs.writeFileSync(target, "changed bytes");
    assert(run(bundle, 2).evidence_file_issue_codes.includes("evidence_digest_mismatch"));
    fs.unlinkSync(target);
    assert(run(bundle, 2).evidence_file_issue_codes.includes("evidence_file_unreadable"));
    fs.mkdirSync(target);
    assert(run(bundle, 2).evidence_file_issue_codes.includes("evidence_file_type_or_size"));
    fs.rmdirSync(target);
    fs.writeFileSync(target, "");
    assert(run(bundle, 2).evidence_file_issue_codes.includes("evidence_file_type_or_size"));
    fs.truncateSync(target, 16 * 1024 * 1024 + 1);
    assert(run(bundle, 2).evidence_file_issue_codes.includes("evidence_file_type_or_size"));
    fs.unlinkSync(target);
    fs.writeFileSync(path.join(dir, "PRIVATE_OUTSIDE"), content);
    fs.symlinkSync(path.join(dir, "PRIVATE_OUTSIDE"), target);
    assert(run(bundle, 2).evidence_file_issue_codes.includes("evidence_file_unreadable"));
    assert(run(path.join(dir, "PRIVATE_MISSING"), 2).evidence_file_issue_codes.includes("evidence_directory_unavailable"));
    manifest.preflight.pinned_csms.state = "FAIL";
    fs.writeFileSync(file, JSON.stringify(manifest));
    const blocked = run(bundle, 2);
    assert.equal(blocked.evidence_file_integrity_checked, false);
    assert.deepEqual(blocked.evidence_file_issue_codes, ["manifest_blocked"]);
  } finally {
    fs.rmSync(dir, { recursive: true, force: true });
  }
});

test("independent approval inventory comparison binds bytes and exact model set to the release", () => {
  const dir = fs.mkdtempSync(path.join(os.tmpdir(), "pilot-scope-"));
  const file = path.join(dir, "PRIVATE_MANIFEST");
  const scopeFile = path.join(dir, "PRIVATE_SCOPE");
  const script = path.resolve(__dirname, "../scripts/pilot-evidence-audit.cjs");
  const { createHash } = require("node:crypto");
  const manifest = fixture();
  const scope = { schema_version: 1, release_sha: manifest.release_sha,
    csms_version: manifest.csms_version, scope: manifest.scope,
    models: manifest.models.map(({scope_id, protocol, model_firmware_topology_sha256}) =>
      ({scope_id, protocol, model_firmware_topology_sha256})) };
  const run = (value, expected, bind = true, raw = JSON.stringify(value)) => {
    if (bind) manifest.approval_scope_sha256 = createHash("sha256").update(raw).digest("hex");
    fs.writeFileSync(scopeFile, raw);
    fs.writeFileSync(file, JSON.stringify(manifest));
    const reply = spawnSync(process.execPath, [script, file, "--approved-scope", scopeFile], {encoding: "utf8"});
    assert.equal(reply.status, expected);
    assert.equal(reply.stderr, "");
    assert(!reply.stdout.includes("PRIVATE_"));
    assert(!reply.stdout.includes("synthetic_"));
    const result = JSON.parse(reply.stdout);
    safety(result);
    return result;
  };
  try {
    const good = run(scope, 0);
    assert.equal(good.approval_scope_matches_supplied_inventory, true);
    assert.equal(good.approval_scope_comparison_checked, true);
    assert.deepEqual(good.approval_scope_issue_codes, []);
    assert.equal(run({...scope, models: [...scope.models].reverse()}, 0).approval_scope_matches_supplied_inventory, true);
    assert(run(scope, 2, false).approval_scope_issue_codes.includes("approval_scope_bytes_mismatch"));
    assert(run({...scope, release_sha: "c".repeat(40)}, 2).approval_scope_issue_codes.includes("approval_scope_identity"));
    assert(run({...scope, models: [...scope.models, {scope_id: "extra", protocol: "1.6",
      model_firmware_topology_sha256: "e".repeat(64)}]}, 2).approval_scope_issue_codes.includes("approved_model_missing"));
    assert(run({...scope, models: [scope.models[0], {...scope.models[1], scope_id: "replacement"}]}, 2)
      .approval_scope_issue_codes.includes("manifest_model_not_in_scope"));
    assert(run({...scope, models: [scope.models[0], {...scope.models[1], protocol: "1.6"}]}, 2)
      .approval_scope_issue_codes.includes("manifest_model_identity_mismatch"));
    assert(run({...scope, models: [...scope.models, scope.models[0]]}, 2)
      .approval_scope_issue_codes.includes("approval_scope_duplicate_model"));
    assert(run(scope, 2, true, JSON.stringify(scope).replace('"schema_version":1','"schema_version":2,"schema_version":1'))
      .approval_scope_issue_codes.includes("approval_scope_unreadable_or_invalid"));
    manifest.preflight.pinned_csms.state = "FAIL";
    assert.deepEqual(run(scope, 2).approval_scope_issue_codes, ["manifest_blocked"]);
  } finally {
    fs.rmSync(dir, {recursive: true, force: true});
  }
});

test("approved scope signature binds exact inventory bytes to the supplied Ed25519 public key", (t) => {
  const { createHash, generateKeyPairSync, sign } = require("node:crypto");
  const dir = fs.mkdtempSync(path.join(os.tmpdir(), "pilot-signature-"));
  t.after(() => fs.rmSync(dir, { recursive: true, force: true }));
  const manifestPath = path.join(dir, "PRIVATE_MANIFEST");
  const scopePath = path.join(dir, "PRIVATE_SCOPE");
  const signaturePath = path.join(dir, "PRIVATE_SIGNATURE");
  const keyPath = path.join(dir, "PRIVATE_KEY");
  const script = path.resolve(__dirname, "../scripts/pilot-evidence-audit.cjs");
  const manifest = fixture();
  const scope = {
    schema_version: 1,
    release_sha: manifest.release_sha,
    csms_version: manifest.csms_version,
    scope: manifest.scope,
    models: manifest.models.map(({ scope_id, protocol, model_firmware_topology_sha256 }) =>
      ({ scope_id, protocol, model_firmware_topology_sha256 })),
  };
  const bytes = Buffer.from(JSON.stringify(scope));
  const { publicKey, privateKey } = generateKeyPairSync("ed25519");
  const detached = sign(null, bytes, privateKey);
  const pem = publicKey.export({ type: "spki", format: "pem" });
  const args = [script, manifestPath, "--approved-scope", scopePath,
    "--scope-signature", signaturePath, "--scope-trusted-key", keyPath];

  const saveScope = (scopeBytes) => {
    manifest.approval_scope_sha256 = createHash("sha256").update(scopeBytes).digest("hex");
    fs.writeFileSync(manifestPath, JSON.stringify(manifest));
    fs.writeFileSync(scopePath, scopeBytes);
  };
  const run = (expected, params = args) => {
    const reply = spawnSync(process.execPath, params, { encoding: "utf8" });
    assert.equal(reply.status, expected);
    assert.equal(reply.stderr, "");
    assert(!reply.stdout.includes("PRIVATE_"));
    assert(!reply.stdout.includes("synthetic_"));
    const result = JSON.parse(reply.stdout);
    safety(result);
    return result;
  };
  saveScope(bytes);
  fs.writeFileSync(signaturePath, detached);
  fs.writeFileSync(keyPath, pem);
  const good = run(0);
  assert.equal(good.approval_scope_signature_checked, true);
  assert.equal(good.approval_scope_signature_valid_for_supplied_key, true);
  assert.deepEqual(good.approval_scope_signature_issue_codes, []);

  // The changed inventory still matches the manifest digest and model set.
  // Only a valid signature on those exact new bytes could clear this gate.
  saveScope(Buffer.concat([bytes, Buffer.from("\n")]));
  const changed = run(2);
  assert.equal(changed.approval_scope_matches_supplied_inventory, true);
  assert.equal(changed.approval_scope_signature_valid_for_supplied_key, false);
  assert.deepEqual(changed.approval_scope_signature_issue_codes, ["approval_scope_signature_mismatch"]);

  saveScope(bytes);
  const unrelatedKey = generateKeyPairSync("ed25519").publicKey;
  fs.writeFileSync(keyPath, unrelatedKey.export({ type: "spki", format: "pem" }));
  assert.deepEqual(run(2).approval_scope_signature_issue_codes, ["approval_scope_signature_mismatch"]);
  fs.writeFileSync(keyPath, pem);
  fs.writeFileSync(signaturePath, detached.subarray(1));
  assert.deepEqual(run(2).approval_scope_signature_issue_codes, ["approval_scope_signature_or_key_invalid"]);
  assert.deepEqual(run(2, args.slice(0, -2)).issue_codes, ["input_unreadable_or_invalid"]);
});

test("final pilot manifest signature binds evidence digests and exact manifest bytes", (t) => {
  const { generateKeyPairSync, sign } = require("node:crypto");
  const dir = fs.mkdtempSync(path.join(os.tmpdir(), "pilot-manifest-signature-"));
  t.after(() => fs.rmSync(dir, { recursive: true, force: true }));
  const manifestPath = path.join(dir, "PRIVATE_MANIFEST");
  const signaturePath = path.join(dir, "PRIVATE_SIGNATURE");
  const keyPath = path.join(dir, "PRIVATE_PUBLIC_KEY");
  const script = path.resolve(__dirname, "../scripts/pilot-evidence-audit.cjs");
  const manifest = fixture();
  const bytes = Buffer.from(JSON.stringify(manifest));
  const { publicKey, privateKey } = generateKeyPairSync("ed25519");
  const pem = publicKey.export({ type: "spki", format: "pem" });
  fs.writeFileSync(keyPath, pem);
  fs.writeFileSync(signaturePath, sign(null, bytes, privateKey));
  const args = [script, manifestPath, "--manifest-signature", signaturePath,
    "--manifest-trusted-key", keyPath];
  const run = (expected, params = args) => {
    const reply = spawnSync(process.execPath, params, { encoding: "utf8" });
    assert.equal(reply.status, expected);
    assert.equal(reply.stderr, "");
    assert(!reply.stdout.includes("PRIVATE_"));
    assert(!reply.stdout.includes(manifest.release_sha));
    const result = JSON.parse(reply.stdout);
    safety(result);
    return result;
  };

  fs.writeFileSync(manifestPath, bytes);
  const good = run(0);
  assert.equal(good.manifest_signature_checked, true);
  assert.equal(good.manifest_signature_valid_for_supplied_key, true);
  assert.deepEqual(good.manifest_signature_issue_codes, []);

  for (const modified of [
    Buffer.concat([bytes, Buffer.from("\n")]),
    JSON.stringify({ ...manifest, ci_evidence_sha256: "e".repeat(64) }),
  ]) {
    fs.writeFileSync(manifestPath, modified);
    const changed = run(2);
    assert.equal(changed.structurally_complete, true);
    assert.equal(changed.manifest_signature_valid_for_supplied_key, false);
    assert.deepEqual(changed.manifest_signature_issue_codes, ["manifest_signature_mismatch"]);
  }

  fs.writeFileSync(manifestPath, bytes);
  fs.writeFileSync(keyPath, generateKeyPairSync("ed25519").publicKey.export({ type: "spki", format: "pem" }));
  assert.deepEqual(run(2).manifest_signature_issue_codes, ["manifest_signature_mismatch"]);
  fs.writeFileSync(keyPath, pem);
  fs.writeFileSync(signaturePath, Buffer.alloc(65));
  assert.deepEqual(run(2).manifest_signature_issue_codes, ["manifest_signature_or_key_invalid"]);
  assert.deepEqual(run(2, args.slice(0, -2)).issue_codes, ["input_unreadable_or_invalid"]);

  fs.writeFileSync(manifestPath, JSON.stringify({ ...manifest, models: [] }));
  assert.deepEqual(run(2).manifest_signature_issue_codes, ["manifest_blocked"]);
});
