const fs = require("node:fs");
const path = require("node:path");
const { createHash } = require("node:crypto");

const MAX_FILE = 16 * 1024 * 1024;
const MAX_TOTAL = 256 * 1024 * 1024;
const MAX_FILES = 1528; // 2 + 26 global references + 100 × (1 topology + 14 gates)

// Called only after the existing strict manifest audit succeeds.
function verifyEvidenceFiles(manifest, directory) {
  const refs = new Set([manifest.ci_evidence_sha256, manifest.approval_scope_sha256]);
  const collect = (group) => {
    for (const row of Object.values(group)) refs.add(row.evidence_sha256);
  };
  collect(manifest.approvals);
  collect(manifest.preflight);
  collect(manifest.signoffs);
  for (const model of manifest.models) {
    refs.add(model.model_firmware_topology_sha256);
    collect(model.gates);
  }
  const result = { evidence_file_integrity_checked: true,
    evidence_file_integrity_verified: false, evidence_file_count: refs.size,
    evidence_file_issue_codes: [] };
  const issues = new Set();
  let total = 0;
  try {
    if (!Number.isInteger(fs.constants.O_NOFOLLOW) ||
        !fs.lstatSync(directory).isDirectory() || refs.size > MAX_FILES) throw Error();
    const root = fs.realpathSync(directory);
    const rootIdentity = fs.statSync(root, { bigint: true });
    for (const digest of refs) {
      if (typeof digest !== "string" || !/^[a-f0-9]{64}$/.test(digest)) {
        issues.add("evidence_reference_invalid"); continue;
      }
      let fd;
      try {
        const currentRoot = fs.statSync(root, { bigint: true });
        if (currentRoot.dev !== rootIdentity.dev || currentRoot.ino !== rootIdentity.ino) {
          issues.add("evidence_directory_changed"); break;
        }
        fd = fs.openSync(path.join(root, digest),
          fs.constants.O_RDONLY | fs.constants.O_NONBLOCK | fs.constants.O_NOFOLLOW);
        const before = fs.fstatSync(fd, { bigint: true });
        if (!before.isFile() || before.size < 1n || before.size > BigInt(MAX_FILE)) {
          issues.add("evidence_file_type_or_size"); continue;
        }
        if (BigInt(total) + before.size > BigInt(MAX_TOTAL)) {
          issues.add("evidence_total_budget"); break;
        }
        const hash = createHash("sha256");
        const buffer = Buffer.alloc(64 * 1024);
        let size = 0;
        while (true) {
          const count = fs.readSync(fd, buffer, 0, buffer.length, null);
          if (!count) break;
          size += count;
          total += count;
          if (size > MAX_FILE || total > MAX_TOTAL || BigInt(size) > before.size) {
            issues.add("evidence_file_changed"); break;
          }
          hash.update(buffer.subarray(0, count));
        }
        const after = fs.fstatSync(fd, { bigint: true });
        if (BigInt(size) !== before.size || before.size !== after.size ||
            before.mtimeNs !== after.mtimeNs || before.ctimeNs !== after.ctimeNs) {
          issues.add("evidence_file_changed");
        } else if (hash.digest("hex") !== digest) {
          issues.add("evidence_digest_mismatch");
        }
        if (total > MAX_TOTAL) { issues.add("evidence_total_budget"); break; }
      } catch {
        issues.add("evidence_file_unreadable");
      } finally {
        if (fd !== undefined) fs.closeSync(fd);
      }
    }
  } catch {
    issues.add("evidence_directory_unavailable");
  }
  result.evidence_file_issue_codes = [...issues].sort();
  result.evidence_file_integrity_verified = issues.size === 0;
  return result;
}

module.exports = { verifyEvidenceFiles };
