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

test("scoped diagnostic requests retain the selected repair even if form values differ", async () => {
  const source = fs.readFileSync(process.env.DIAGNOSTIC_VENDOR_SOURCE ||
    path.join(__dirname, "../services/business-api/public/vendor-ops.js"), "utf8");
  const section = source.indexOf("async function diagnosticFiles(");
  const start = source.indexOf('                form(\n                    history,\n                    "Request diagnostic file",', section);
  const end = source.indexOf("            }\n            const states", start);
  assert.ok(start > section && end > start);
  const render = new vm.Script(source.slice(start, end));
  async function submit(repairOrder, input) {
    let fields, handler, request;
    render.runInNewContext({
      history: {}, repairOrder, crypto: { randomUUID: () => "synthetic-key" },
      form: (_region, _title, result, callback) => { fields = result; handler = callback; },
      send: async (payload) => { request = payload; },
    });
    await handler({reason: "Synthetic diagnostic evidence", repair_order_id: input});
    return [fields.some((field) => field.name === "repair_order_id"), request.repair_order_id];
  }
  assert.deepEqual(await submit(7, "9"), [false, 7]);
  assert.deepEqual(await submit(7, ""), [false, 7]);
  assert.deepEqual(await submit(null, "9"), [true, 9]);
  assert.deepEqual(await submit(null, ""), [true, undefined]);
});

test("diagnostic download controls and fetch use the same bounded receipt metadata", () => {
  const source = fs.readFileSync(process.env.DIAGNOSTIC_VENDOR_SOURCE ||
    path.join(__dirname, "../services/business-api/public/vendor-ops.js"), "utf8");
  const section = source.indexOf("async function diagnosticFiles(");
  const start = source.indexOf("        function downloadable(row)", section);
  const end = source.indexOf("        async function download(row)", start);
  assert.ok(start > section && end > start);
  const context = vm.createContext({});
  new vm.Script(source.slice(start, end)).runInContext(context);
  const receipt = { can_download: true, file_size: 524288, file_sha256: "a".repeat(64) };
  assert.equal(context.downloadable(receipt), true);
  for (const invalid of [
    {file_size: 0}, {file_size: 524289}, {file_size: "24"}, {file_size: 1.5},
    {file_sha256: null}, {file_sha256: "a".repeat(63)}, {file_sha256: ["a".repeat(64)]},
    {can_download: false},
  ]) {
    assert.equal(context.downloadable({ ...receipt, ...invalid }), false);
  }
  assert.match(source.slice(end), /if \(!historyCurrent\(\) \|\| !downloadable\(row\)\) return;/);
  assert.match(source.slice(end), /if \(downloadable\(row\)\)\s+button\(card, "Download private diagnostic file"/);
});

test("diagnostic transfer stops before reading a body with contradictory unencoded length", async () => {
  const source = fs.readFileSync(process.env.DIAGNOSTIC_VENDOR_SOURCE ||
    path.join(__dirname, "../services/business-api/public/vendor-ops.js"), "utf8");
  const section = source.indexOf("async function diagnosticFiles(");
  const start = source.indexOf("        async function download(row)", section);
  const end = source.indexOf("        try {\n            if (!historyCurrent()) return;", start);
  assert.ok(start > section && end > start);
  const handler = new vm.Script(source.slice(start, end));
  async function transfer(length, encoding) {
    let cancellation = 0, reads = 0;
    const context = vm.createContext({
      historyCurrent: () => true, downloadable: () => true, path: "fixture",
      reads: { signal: new AbortController().signal },
      fetch: async () => ({
        ok: true, status: 200,
        headers: { get: (key) => ({
          "content-type": "application/octet-stream", "content-length": length,
          "content-encoding": encoding,
        })[key] ?? null },
        body: {
          cancel: async () => { cancellation++; },
          getReader: () => { reads++; throw Error("Fixture stream reached"); },
        },
      }),
    });
    handler.runInContext(context);
    const expectedFailure = !encoding && length !== null && length !== "3";
    await assert.rejects(context.download({id: 2, file_size: 3}),
      expectedFailure ? /Diagnostic integrity mismatch/ : /Fixture stream reached/);
    return [reads, cancellation];
  }
  assert.deepEqual(await transfer("12"), [0, 1]);
  assert.deepEqual(await transfer("03"), [0, 1]);
  assert.deepEqual(await transfer("3"), [1, 0]);
  assert.deepEqual(await transfer(null), [1, 0]);
  assert.deepEqual(await transfer("12", "gzip"), [1, 0]);
});
