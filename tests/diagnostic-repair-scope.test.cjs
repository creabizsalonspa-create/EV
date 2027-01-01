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
  assert.match(source.slice(end), /if \(downloadable\(row\)\) \{[^}]+button\(card, "Download private diagnostic file"/);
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

test("diagnostic stream always releases its reader and only publishes verified current bytes", async () => {
  const source = fs.readFileSync(process.env.DIAGNOSTIC_VENDOR_SOURCE ||
    path.join(__dirname, "../services/business-api/public/vendor-ops.js"), "utf8");
  const start = source.indexOf("        async function download(row)", source.indexOf("async function diagnosticFiles("));
  const end = source.indexOf("        try {\n            if (!historyCurrent()) return;", start);
  assert.ok(start >= 0 && end > start);
  const handler = new vm.Script(source.slice(start, end));
  const { createHash, webcrypto } = require("node:crypto");
  const bytes = Uint8Array.of(1, 2, 3);
  const expected = createHash("sha256").update(bytes).digest("hex");
  async function transfer({ wrong = false, oversize = false, retire = false, failCancel = false } = {}) {
    let index = 0, clicks = 0, releases = 0, current = true;
    const context = vm.createContext({
      historyCurrent: () => current, downloadable: () => true, path: "fixture",
      reads: { signal: new AbortController().signal }, Blob, downloads: new Set(),
      crypto: webcrypto, setTimeout: (callback) => callback(),
      URL: { createObjectURL: () => "blob:fixture", revokeObjectURL() {} },
      document: { createElement: () => ({click: () => { clicks++; }, remove() {}}), body: {append() {}} },
      fetch: async () => ({
        ok: true, status: 200, headers: {get: (key) => key === "content-type" ? "application/octet-stream" : null},
        body: {getReader: () => ({
          read: async () => {
            if (index++) return {done: true};
            if (retire) current = false;
            return {done: false, value: oversize ? Uint8Array.of(1, 2, 3, 4) : bytes};
          },
          cancel: async () => { if (failCancel) throw Error("Synthetic cancellation error"); },
          releaseLock: () => { releases++; },
        })},
      }),
    });
    handler.runInContext(context);
    const download = context.download({id: 2, file_size: 3, file_sha256: wrong ? "0".repeat(64) : expected});
    if (oversize) await assert.rejects(download, /Diagnostic file exceeds limit/);
    else if (wrong && !retire) await assert.rejects(download, /Diagnostic integrity mismatch/);
    else await download;
    return [clicks, releases, context.downloads.size];
  }
  assert.deepEqual(await transfer(), [1, 1, 0]);
  assert.deepEqual(await transfer({wrong: true}), [0, 1, 0]);
  assert.deepEqual(await transfer({retire: true}), [0, 1, 0]);
  assert.deepEqual(await transfer({oversize: true, failCancel: true}), [0, 1, 0]);
});

test("private repair history retires when hidden and requires an explicit fresh read", async () => {
  const source = fs.readFileSync(process.env.DIAGNOSTIC_VENDOR_SOURCE ||
    path.join(__dirname, "../services/business-api/public/vendor-ops.js"), "utf8");
  const start = source.indexOf("    async function repairOrders(");
  const end = source.indexOf("    async function diagnostics(", start);
  const runStart = source.indexOf("    async function run(action, button)");
  const runEnd = source.indexOf("    function form(", runStart);
  assert.ok(start >= 0 && end > start);
  assert.ok(runStart >= 0 && runEnd > runStart);

  class Element extends EventTarget {
    constructor(text = "") {
      super();
      this.textContent = text;
      this.children = [];
      this.dataset = {};
      this.isConnected = true;
    }
    append(...nodes) { this.children.push(...nodes); }
    replaceChildren(...nodes) { this.children = nodes; }
    querySelector() { return null; }
    setAttribute() {}
    find(label) {
      if (this.textContent === label) return this;
      return this.children.map(child => child.find(label)).find(Boolean);
    }
    get text() { return this.textContent + this.children.map(child => child.text).join(""); }
  }
  const parent = new Element();
  const owner = new AbortController();
  const window = new EventTarget();
  window.EvLocale = {attribute() {}};
  const document = Object.assign(new EventTarget(), {
    hidden: false,
    createElement: () => new Element(),
  });
  let historyReads = 0;
  const heldReads = [];
  const result = (note) => ({
    current_page: 1, last_page: 1, total: 1,
    data: [{state: "open", note, created_at: null}],
  });
  const context = vm.createContext({
    parent, root: parent, controller: owner, document, window, Element, AbortController, generation: 1,
    MutationObserver: class {observe() {} disconnect() {}},
    base: "vendor-ops/", valid: () => true, notice: (error) => { throw error; },
    ui: (_tag, text) => new Element(text), raw: (_tag, text) => new Element(text),
    eventClock: () => new Element(), pager() {},
    api: async (request) => {
      if (!request.includes("/history?")) return {
        commands_sent: false, capacity_changed: false, physical_repair_verified: false,
        can_manage: false, data: [{id: 3, alert_id: 2, state: "open"}],
      };
      if (++historyReads >= 2) return new Promise(resolve => heldReads.push(resolve));
      return result("Private earlier repair note");
    },
  });
  vm.runInContext(source.slice(runStart, runEnd) + source.slice(start, end), context);
  await context.repairOrders({id: 1}, {id: 2}, parent, 1);
  const opener = parent.find("Repair history");
  assert(opener);
  const readHistory = () => { if (!opener.disabled) return opener.onclick(); };
  await readHistory();
  assert.match(parent.text, /Private earlier repair note/);
  window.dispatchEvent(new Event("pagehide"));
  assert.doesNotMatch(parent.text, /Private earlier repair note/);
  const pending = readHistory();
  document.hidden = true;
  document.dispatchEvent(new Event("visibilitychange"));
  assert.doesNotMatch(parent.text, /Loading/);
  await readHistory();
  assert.equal(historyReads, 2);
  document.hidden = false;
  document.dispatchEvent(new Event("visibilitychange"));
  assert.equal(historyReads, 2);
  assert.equal(opener.disabled, false);
  const fresh = readHistory();
  assert.equal(historyReads, 3);
  assert.equal(opener.disabled, true);
  heldReads[0](result("Late private repair note"));
  await pending;
  assert.equal(opener.disabled, true);
  assert.doesNotMatch(parent.text, /Late private repair note/);
  heldReads[1](result("Fresh private repair note"));
  await fresh;
  assert.equal(opener.disabled, false);
  assert.match(parent.text, /Fresh private repair note/);
});

test("private diagnostic submission cannot dispatch twice or reopen retired history", async () => {
  const source = fs.readFileSync(process.env.DIAGNOSTIC_VENDOR_SOURCE ||
    path.join(__dirname, "../services/business-api/public/vendor-ops.js"), "utf8");
  const section = source.indexOf("    async function diagnosticFiles(");
  const start = source.indexOf("        async function send(intent)", section);
  const end = source.indexOf("        function downloadable(row)", start);
  assert.ok(section >= 0 && start > section && end > start);
  const handler = new vm.Script(source.slice(start, end));

  async function scenario({ retired, rejected }) {
    let active = true, settle, sent = 0, repaint = 0, notices = 0;
    const intent = { request_key: "synthetic-request", reason: "Fixture only", repair_order_id: 3 };
    const refresh = {disabled: false};
    const context = vm.createContext({
      current: () => true, historyCurrent: () => active,
      sending: false, pending: null, refresh,
      pane: {querySelectorAll: () => [refresh]},
      path: "synthetic-diagnostics", page: 1, repairOrder: 3,
      company: {}, charger: {}, parent: {}, epoch: 1,
      api: async () => {
        sent++;
        return new Promise((resolve, reject) => {
          settle = rejected ? () => reject(Error("Fixture uncertainty")) : resolve;
        });
      },
      diagnosticFiles: async (...args) => {
        repaint++;
        assert.equal(args[5], rejected ? intent : null);
        assert.equal(args[6], 3);
      },
      notice: () => notices++,
    });
    handler.runInContext(context);
    const write = context.send(intent);
    const retained = context.send({request_key: "must-not-dispatch"});
    assert.equal(sent, 1);
    await retained;
    assert.equal(refresh.disabled, true);
    if (retired) {
      active = false;
      await context.send(intent);
      assert.equal(sent, 1);
    }
    settle();
    await write;
    assert.equal(refresh.disabled, false);
    assert.equal(context.pending, intent);
    return [repaint, notices];
  }

  assert.deepEqual(await scenario({retired: true, rejected: false}), [0, 0]);
  assert.deepEqual(await scenario({retired: true, rejected: true}), [0, 0]);
  assert.deepEqual(await scenario({retired: false, rejected: false}), [1, 0]);
  assert.deepEqual(await scenario({retired: false, rejected: true}), [1, 1]);
});

test("diagnostic observation and revocation are scoped to the current history", async () => {
  const source = fs.readFileSync(process.env.DIAGNOSTIC_VENDOR_SOURCE ||
    path.join(__dirname, "../services/business-api/public/vendor-ops.js"), "utf8");
  const section = source.indexOf("    async function diagnosticFiles(");
  const controls = source.indexOf('                if (!row.cancelled_at)\n                    button(card, "Inspect diagnostic source"', section);
  const end = source.indexOf("                history.append(card);", controls);
  const mutation = source.indexOf("        async function changeDiagnosticHistory(", section);
  const helper = mutation < 0 ? "" : source.slice(mutation, source.indexOf("        function downloadable(row)", mutation));
  assert.ok(section >= 0 && controls > section && end > controls);
  const render = new vm.Script(helper + source.slice(controls, end));

  async function exercise(method, timing, fails = false) {
    let active = timing !== "before", settle, confirms = 0, refreshes = 0, notices = 0;
    const calls = [], handlers = [];
    const refreshControl = {disabled: false};
    render.runInNewContext({
      current: () => true, historyCurrent: () => active,
      sending: false, pane: {querySelectorAll: () => [refreshControl]}, path: "scoped-history", epoch: 1, page: 1,
      row: {id: 5}, card: {}, result: {can_manage: true},
      company: {}, charger: {}, parent: {}, repairOrder: 3, pending: {request_key: "original"},
      document: {documentElement: {lang: "en"}},
      button: (_parent, _label, action) => handlers.push(action),
      confirm: () => { confirms++; return true; },
      api: async (url, verb) => {
        calls.push([url, verb]);
        return new Promise((resolve, reject) => {
          settle = fails ? () => reject(Error("Synthetic failure")) : resolve;
        });
      },
      diagnosticFiles: async (_company, _charger, _parent, _epoch, _page, intent, repairOrder) => {
        assert.equal(intent.request_key, "original");
        assert.equal(repairOrder, 3);
        refreshes++;
      },
      notice: () => notices++,
    });
    const action = handlers[method === "POST" ? 0 : 1]();
    if (timing === "before") {
      assert.deepEqual(calls, []);
      await action;
      assert.equal(confirms, 0);
      return;
    }
    assert.deepEqual(calls, [[method === "POST" ? "scoped-history/5/observe" : "scoped-history/5", method]]);
    const competing = handlers[method === "POST" ? 1 : 0]();
    assert.equal(calls.length, 1);
    await competing;
    assert.equal(refreshControl.disabled, true);
    assert.equal(confirms, method === "DELETE" ? 1 : 0);
    if (timing === "while") active = false;
    settle();
    await action;
    assert.equal(refreshControl.disabled, false);
    assert.equal(refreshes, timing === "current" && !fails ? 1 : 0);
    assert.equal(notices, timing === "current" && fails ? 1 : 0);
  }

  for (const method of ["POST", "DELETE"]) {
    await exercise(method, "before");
    await exercise(method, "while");
    await exercise(method, "while", true);
    await exercise(method, "current");
    await exercise(method, "current", true);
  }
});

test("retired diagnostic navigation cannot clear an uncertain request or page private history", async () => {
  const source = fs.readFileSync(process.env.DIAGNOSTIC_VENDOR_SOURCE ||
    path.join(__dirname, "../services/business-api/public/vendor-ops.js"), "utf8");
  const section = source.indexOf("    async function diagnosticFiles(");
  const clearLabel = source.indexOf('"Clear pending form after reviewing history"', section);
  const start = source.lastIndexOf("                button(", clearLabel);
  const end = source.indexOf("            } else if (result.can_request)", clearLabel);
  const pageStart = source.indexOf("            pager(history, result", end);
  const pageEnd = source.indexOf("        } catch (error)", pageStart);
  assert.ok(section >= 0 && start > section && end > start && pageEnd > pageStart && pageStart > end);
  const render = new vm.Script(source.slice(start, end) + source.slice(pageStart, pageEnd));
  const calls = [], callbacks = [];
  let current = false;
  const pending = {request_key: "synthetic-retained"};
  const context = vm.createContext({
    button: (_node, _label, callback) => callbacks.push(callback),
    pager: (_node, _result, callback) => callbacks.push(callback),
    historyCurrent: () => current, sending: false, history: {}, result: {},
    company: {}, charger: {}, parent: {}, epoch: 1, page: 1, pending, repairOrder: 3,
    diagnosticFiles: async (...args) => calls.push(args.slice(4)),
  });
  render.runInContext(context);
  const [clear, page] = callbacks;
  await clear();
  await page(2);
  assert.deepEqual(calls, []);
  current = true;
  context.sending = true;
  await clear();
  await page(2);
  assert.deepEqual(calls, []);
  context.sending = false;
  await page(2);
  await clear();
  assert.deepEqual(calls, [[2, pending, 3], [1, null, 3]]);
});

test("private diagnostic reads abort when a workspace ancestor is detached", () => {
  const source = fs.readFileSync(process.env.DIAGNOSTIC_VENDOR_SOURCE ||
    path.join(__dirname, "../services/business-api/public/vendor-ops.js"), "utf8");
  const section = source.indexOf("    async function diagnosticFiles(");
  const start = source.indexOf("        const reads = new AbortController();", section);
  const end = source.indexOf("        async function send(intent)", start);
  assert.ok(section >= 0 && start > section && end > start);

  for (const retirement of ["ancestor", "pagehide", "workspace"]) {
    const root = {parentNode: null};
    const workspace = {parentNode: root};
    const parent = {parentNode: workspace};
    const pane = {isConnected: true, parentNode: parent};
    const controller = new AbortController();
    const page = new EventTarget();
    const watched = new Set();
    let callback, clears = 0;
    const context = vm.createContext({
      AbortController, controller, parent, pane, current: () => pane.isConnected,
      document: new EventTarget(), window: page,
      history: {replaceChildren: () => clears++},
      MutationObserver: class {
        constructor(listener) { callback = listener; }
        observe(node) { watched.add(node); }
        disconnect() { watched.clear(); }
      },
    });
    const signal = new vm.Script(source.slice(start, end) + "\nreads.signal").runInContext(context);
    assert.equal(signal.aborted, false);
    if (retirement === "ancestor") {
      pane.isConnected = false;
      if (watched.has(root)) callback();
    } else if (retirement === "pagehide") {
      page.dispatchEvent(new Event("pagehide"));
    } else {
      controller.abort();
    }
    assert.equal(signal.aborted, true, retirement);
    assert.equal(clears, 1, retirement);
    assert.equal(watched.size, 0, retirement);
  }
});
