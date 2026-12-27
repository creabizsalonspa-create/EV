const { test } = require("node:test");
const assert = require("node:assert/strict");
const fs = require("node:fs");
const os = require("node:os");
const path = require("node:path");

class FixtureSocket extends EventTarget {
  static OPEN = 1;
  readyState = FixtureSocket.OPEN;
  frames = [];
  constructor() {
    super();
    queueMicrotask(() => this.dispatchEvent(new Event("open")));
  }
  send(frame) { this.frames.push(JSON.parse(frame)); }
  receive(frame) {
    this.dispatchEvent(new MessageEvent("message", { data: JSON.stringify(frame) }));
  }
  close() {
    this.readyState = 3;
    this.dispatchEvent(new Event("close"));
  }
}

test("in-flight simulator requests and replies stay on their originating connection", async (t) => {
  const dir = fs.mkdtempSync(path.join(os.tmpdir(), "ev-ocpp-reconnect-"));
  t.after(() => fs.rmSync(dir, { recursive: true, force: true }));
  const fixture = path.join(dir, "fixture.env");
  fs.writeFileSync(fixture, "CHARGING_HASURA_ADMIN_SECRET=unused\n");
  const previousEnv = process.env.EV_CSMS_FIXTURE_ENV;
  process.env.EV_CSMS_FIXTURE_ENV = fixture;
  const previousSocket = globalThis.WebSocket;
  globalThis.WebSocket = FixtureSocket;
  t.after(() => {
    globalThis.WebSocket = previousSocket;
    if (previousEnv === undefined) delete process.env.EV_CSMS_FIXTURE_ENV;
    else process.env.EV_CSMS_FIXTURE_ENV = previousEnv;
  });
  const { SimulatedCharger } = require("./csms-local.cjs");
  for (const [protocol, action] of [["1.6", "GetDiagnostics"], ["2.0.1", "GetLog"]]) {
    const charger = new SimulatedCharger(protocol, "ev-test-reconnect");
    await charger.connect();
    const old = charger.socket;
    let complete;
    const delayed = new Promise((resolve) => { complete = resolve; });
    charger.diagnosticHandler = () => delayed;
    old.receive([2, "old", action, {}]);
    const first = charger.call("Heartbeat", {}, "reused");
    const disconnected = assert.rejects(first, /closed before RPC reply/);
    await assert.rejects(charger.call("Heartbeat", {}, "reused"), /already pending/);
    await charger.close();
    await disconnected;
    await charger.connect();
    complete({});
    await new Promise(setImmediate);
    assert.deepEqual(old.frames, [[2, "reused", "Heartbeat", {}]]);
    assert.deepEqual(charger.socket.frames, []);
    charger.diagnosticHandler = () => ({});
    charger.socket.receive([2, "current", action, {}]);
    await new Promise(setImmediate);
    assert.deepEqual(charger.socket.frames, [[3, "current", {}]]);
    const second = charger.call("Heartbeat", {}, "reused");
    old.receive([3, "reused", { source: "old" }]);
    charger.socket.receive([3, "reused", { source: "current" }]);
    assert.deepEqual(await second, { source: "current" });
    const boot = charger.boot({ manufacturer: "Lab", model: "QA2" });
    const [, id, operation, payload] = charger.socket.frames.at(-1);
    assert.equal(operation, "BootNotification");
    assert.equal(payload.chargePointVendor ?? payload.chargingStation.vendorName, "Lab");
    assert.equal(payload.chargePointModel ?? payload.chargingStation.model, "QA2");
    charger.socket.receive([3, id, { status: "Accepted" }]);
    await boot;
    await charger.close();
    const handshake = charger.connect();
    charger.socket.close();
    await assert.rejects(handshake, /closed before handshake/);
  }
});
