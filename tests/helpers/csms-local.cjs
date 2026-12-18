const fs = require("node:fs");
const { randomUUID } = require("node:crypto");
const assert = require("node:assert/strict");
const { CONNECT_TIMEOUT_MS, RPC_TIMEOUT_MS } = require('./csms-timeouts.cjs');
const env = fs.readFileSync(process.env.EV_CSMS_FIXTURE_ENV || "services/csms/charging/.env", "utf8");
const secret = env
  .split("\n")
  .find((l) => l.startsWith("CHARGING_HASURA_ADMIN_SECRET="))
  .split("=")[1];
async function graph(query, variables = {}) {
  const response = await fetch("http://127.0.0.1:8095/v1/graphql", {
    method: "POST",
    headers: {
      "Content-Type": "application/json",
      "x-hasura-admin-secret": secret,
    },
    body: JSON.stringify({ query, variables }),
    signal: AbortSignal.timeout(15000),
  });
  const data = await response.json();
  assert(response.ok, "GraphQL transport rejected");
  if (data.errors) throw Error(JSON.stringify(data.errors));
  return data.data;
}
async function coreToken() {
  const r = await fetch("http://127.0.0.1:8080/dev/token", {
    method: "POST",
    headers: { "Content-Type": "application/json" },
    body: JSON.stringify({ roles: ["admin"], tenantId: 1 }),
    signal: AbortSignal.timeout(10000),
  });
  assert.equal(r.status, 200);
  return (await r.json()).accessToken;
}
async function coreCommand(token, protocol, station, action, payload) {
  assert(
    /^ev-test-[a-zA-Z0-9-]+$/.test(station),
    "Only generated local simulator identifiers are permitted",
  );
  assert(["1.6", "2.0.1"].includes(protocol), "Unsupported simulator protocol");
  const r = await fetch(
    `http://127.0.0.1:8080/ocpp/${protocol}/evdriver/${action}?identifier=${encodeURIComponent(station)}&tenantId=1`,
    {
      method: "POST",
      headers: {
        "Content-Type": "application/json",
        Authorization: "Bearer " + token,
      },
      body: JSON.stringify(payload),
      signal: AbortSignal.timeout(30000),
    },
  );
  assert.equal(r.status, 200);
  const j = await r.json();
  assert.equal(j[0]?.success, true);
  return j;
}
async function poll(fn, description, timeout = 12000) {
  const deadline = Date.now() + timeout;
  let last;
  while (Date.now() < deadline) {
    last = await fn();
    if (last) return last;
    await new Promise((r) => setTimeout(r, 100));
  }
  throw Error(description + " did not converge");
}
class SimulatedCharger {
  constructor(version, name) {
    assert(
      ["1.6", "2.0.1"].includes(version),
      "Unsupported simulator protocol",
    );
    assert(
      /^ev-test-[a-zA-Z0-9-]+$/.test(name),
      "Only generated local simulator identifiers are permitted",
    );
    this.version = version;
    this.name = name;
    this.pending = new Map();
    this.commands = [];
    this.acceptSafeReset = false;
    this.availabilityReply = null;
    this.firmwareHandler = null;
    this.configurationHandler = null;
    this.diagnosticHandler = null;
  }
  async connect() {
    const socket = new WebSocket(
      "ws://127.0.0.1:8081/" + this.name,
      "ocpp" + this.version,
    );
    this.socket = socket;
    // A delayed handler must only answer the connection that delivered its CALL.
    const sendReply = (frame) => {
      if (this.socket === socket && socket.readyState === WebSocket.OPEN)
        socket.send(frame);
    };
    socket.addEventListener("close", () => {
      for (const [id, call] of this.pending) {
        if (call.socket === socket) {
          this.pending.delete(id);
          call.reject(Error("Simulator connection closed before RPC reply"));
        }
      }
    });
    socket.addEventListener("message", (event) => {
      if (this.socket !== socket || socket.readyState !== WebSocket.OPEN) return;
      const m = JSON.parse(event.data);
      if (m[0] === 2) {
        this.commands.push({ action: m[2], payload: m[3] });
        if (
          ["GetDiagnostics", "GetLog"].includes(m[2]) &&
          this.diagnosticHandler
        ) {
          Promise.resolve()
            .then(() => this.diagnosticHandler(m[3], m[2]))
            .then((reply) => sendReply(JSON.stringify([3, m[1], reply])))
            .catch(() =>
              sendReply(
                JSON.stringify([
                  4,
                  m[1],
                  "GenericError",
                  "Synthetic diagnostic request unavailable",
                  {},
                ]),
              ),
            );
        } else if (
          ["GetConfiguration", "GetVariables"].includes(m[2]) &&
          this.configurationHandler
        ) {
          Promise.resolve()
            .then(() => this.configurationHandler(m[3], m[2]))
            .then((reply) => sendReply(JSON.stringify([3, m[1], reply])))
            .catch(() =>
              sendReply(
                JSON.stringify([
                  4,
                  m[1],
                  "GenericError",
                  "Synthetic settings read unavailable",
                  {},
                ]),
              ),
            );
        } else if (m[2] === "ChangeAvailability" && this.availabilityReply) {
          sendReply(JSON.stringify([3, m[1], { status: this.availabilityReply }]));
        } else if (m[2] === "Reset" && this.acceptSafeReset) {
          assert(["Soft", "OnIdle"].includes(m[3].type), "Unsafe reset mode");
          sendReply(JSON.stringify([3, m[1], { status: "Accepted" }]));
        } else if (
          ["SignedUpdateFirmware", "UpdateFirmware"].includes(m[2]) &&
          this.firmwareHandler
        ) {
          Promise.resolve(this.firmwareHandler(m[3], m[2]))
            .then((reply) => sendReply(JSON.stringify([3, m[1], reply])))
            .catch(() =>
              sendReply(
                JSON.stringify([
                  4,
                  m[1],
                  "GenericError",
                  "Synthetic signed firmware handling failed",
                  {},
                ]),
              ),
            );
        } else if (
          [
            "RemoteStartTransaction",
            "RequestStartTransaction",
            "RemoteStopTransaction",
            "RequestStopTransaction",
          ].includes(m[2])
        )
          sendReply(JSON.stringify([3, m[1], { status: "Accepted" }]));
        else
          sendReply(
            JSON.stringify([
              4,
              m[1],
              "NotImplemented",
              "Unsupported simulator command",
              {},
            ]),
          );
      } else if (m[0] === 3 || m[0] === 4) {
        const p = this.pending.get(m[1]);
        if (p && p.socket === socket) {
          this.pending.delete(m[1]);
          m[0] === 3 ? p.resolve(m[2]) : p.reject(Error(JSON.stringify(m)));
        }
      }
    });
    await new Promise((resolve, reject) => {
      const timer = setTimeout(() => {
        reject(Error("Connect timeout"));
        socket.close();
      }, CONNECT_TIMEOUT_MS);
      socket.addEventListener("close", () => {
        clearTimeout(timer);
        reject(Error("Simulator closed before handshake"));
      }, { once: true });
      socket.addEventListener(
        "open",
        () => {
          clearTimeout(timer);
          resolve();
        },
        { once: true },
      );
      socket.addEventListener(
        "error",
        (event) => {
          clearTimeout(timer);
          reject(
            Error(
              "WebSocket failed: " +
                (event.error?.message || event.message || "handshake rejected"),
            ),
          );
        },
        { once: true },
      );
    });
  }
  async reconnect() {
    // isOnline=false can precede the upstream socket-registry cleanup. Retry
    // only connection handshakes; never resend protocol commands/transactions.
    const deadline = Date.now() + 12000;
    let last;
    do {
      try {
        await this.connect();
        return;
      } catch (error) {
        last = error;
        if (!error.message.includes("handshake rejected")) throw error;
        this.socket.close();
        await new Promise((resolve) => setTimeout(resolve, 250));
      }
    } while (Date.now() < deadline);
    throw new Error("Simulator reconnect did not converge: " + last.message);
  }
  call(action, payload, id = randomUUID()) {
    const socket = this.socket;
    return new Promise((resolve, reject) => {
      if (!socket || socket.readyState !== WebSocket.OPEN) throw Error("Simulator connection is closed");
      if (this.pending.has(id)) throw Error("Simulator RPC ID already pending");
      const timer = setTimeout(() => {
        this.pending.delete(id);
        reject(Error(action + " timed out"));
      }, RPC_TIMEOUT_MS);
      this.pending.set(id, {
        socket,
        resolve: (x) => {
          clearTimeout(timer);
          resolve(x);
        },
        reject: (e) => {
          clearTimeout(timer);
          reject(e);
        },
      });
      try {
        socket.send(JSON.stringify([2, id, action, payload]));
      } catch (error) {
        this.pending.delete(id);
        clearTimeout(timer);
        reject(error);
      }
    });
  }
  async boot({
    manufacturer = "CreaBiz Simulator",
    model = "Session QA",
  } = {}) {
    const result = await this.call(
      "BootNotification",
      this.version === "1.6"
        ? {
            chargePointVendor: manufacturer,
            chargePointModel: model,
          }
        : {
            reason: "PowerUp",
            chargingStation: {
              vendorName: manufacturer,
              model,
            },
          },
    );
    assert.equal(result.status, "Accepted");
    return result;
  }
  status(status = "Available", connector = 1, evse = 1) {
    return this.call(
      "StatusNotification",
      this.version === "1.6"
        ? {
            connectorId: connector,
            errorCode: status === "Faulted" ? "PowerSwitchFailure" : "NoError",
            status,
            timestamp: new Date().toISOString(),
          }
        : {
            timestamp: new Date().toISOString(),
            connectorStatus: status,
            evseId: evse,
            connectorId: connector,
          },
    );
  }
  async close() {
    if (!this.socket || this.socket.readyState === 3) return;
    await new Promise((resolve) => {
      const t = setTimeout(resolve, 3000);
      this.socket.addEventListener(
        "close",
        () => {
          clearTimeout(t);
          resolve();
        },
        { once: true },
      );
      this.socket.close();
    });
  }
}
module.exports = { graph, coreToken, coreCommand, poll, SimulatedCharger };
