const assert = require("node:assert/strict");
const fs = require("node:fs");
const path = require("node:path");
const test = require("node:test");
const vm = require("node:vm");

test("repair-scoped diagnostic history rejects any receipt from a different work order", () => {
  const source = fs.readFileSync(process.env.DIAGNOSTIC_VENDOR_SOURCE ||
    path.join(__dirname, "../services/business-api/public/vendor-ops.js"), "utf8");
  const section = source.indexOf("async function diagnosticFiles(");
  const start = source.indexOf("            if (\n                !result ||", section);
  const end = source.indexOf("            history.append(", start);
  assert.ok(section >= 0 && start > section && end > start);
  const guard = new vm.Script(source.slice(start, end));
  const receipt = {
    id: 12, protocol: "1.6", evidence: "AUTHENTICATED_SOURCE",
    physical_device_verified: false, can_download: true, repair_order_id: 7,
  };
  const verify = (repairOrder, data) => guard.runInNewContext({
    repairOrder, page: 1,
    result: {
      can_request: true, can_manage: true, evidence: "AUTHENTICATED_SOURCE",
      maximum_file_bytes: 524288, charging_capacity_changed: false,
      current_page: 1, last_page: 1, total: data.length, data,
    },
  });
  for (const unexpected of [9, null, undefined, "7"]) {
    assert.throws(() => verify(7, [receipt, { ...receipt, id: 13, repair_order_id: unexpected }]),
      /Unexpected diagnostic receipt/);
  }
  assert.doesNotThrow(() => verify(7, [receipt]));
  assert.doesNotThrow(() => verify(7, []));
  assert.doesNotThrow(() => verify(null, [receipt, { ...receipt, id: 13, repair_order_id: null }]));
});
