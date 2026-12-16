"use strict";

const assert = require("node:assert/strict");

// Synthetic-device acknowledgement barrier. Read the exact retained outbound
// request before acknowledging it; never resend a command or relax API causality.
function waitForRetainedDiagnosticRequest(options) {
  return waitForRequest(options, options.protocol === "1.6" ? "GetDiagnostics" : "GetLog");
}

// Each generated station handles multiple identical settings reads. An earlier
// retained request must never release the next reply, even during source lag.
function retainedConfigurationHandler({ graph, identity, protocol, respond }) {
  const expected = protocol === "1.6" ? "GetConfiguration" : "GetVariables";
  let after = 0;
  let pending = false;
  return async (payload, action) => {
    assert.equal(action, expected);
    assert(!pending, "Concurrent synthetic settings read");
    pending = true;
    try {
      after = await waitForRequest({ graph, identity, protocol, payload }, action, after);
      return await respond(payload, action);
    } finally {
      pending = false;
    }
  };
}

async function waitForRequest({ graph, identity, protocol, payload,
  attempts = 50, spacingMs = 100, wait = ms => new Promise(resolve => setTimeout(resolve, ms)),
}, action, after = null) {
  assert.equal(typeof graph, "function");
  assert(/^ev-test-[a-zA-Z0-9-]+$/.test(identity));
  assert(["1.6", "2.0.1"].includes(protocol));
  assert(payload && typeof payload === "object" && !Array.isArray(payload));
  assert(Number.isInteger(attempts) && attempts >= 1 && attempts <= 50);
  assert(Number.isInteger(spacingMs) && spacingMs >= 0 && spacingMs <= 100);

  try {
    const result = await graph('query($name:String!){ChargingStations(where:{tenantId:{_eq:1},ocppConnectionName:{_eq:$name}},limit:2){id protocol}}', { name: identity });
    const stations = result?.ChargingStations;
    assert(Array.isArray(stations) && stations.length === 1);
    const station = stations[0];
    assert(Number.isInteger(station.id) && station.id > 0 && station.id <= 2147483647);
    assert([protocol, "ocpp" + protocol].includes(station.protocol));
    for (let attempt = 0; attempt < attempts; attempt++) {
      const variables = { station: station.id, action, match: payload };
      if (after !== null) variables.after = after;
      const result = await graph(after === null
        ? 'query($station:Int!,$action:String!,$match:jsonb!){OCPPMessages(where:{tenantId:{_eq:1},stationId:{_eq:$station},origin:{_eq:"csms"},type:{_eq:2},action:{_eq:$action},payload:{_eq:$match}},limit:2){id createdAt}}'
        : 'query($after:Int!,$station:Int!,$action:String!,$match:jsonb!){OCPPMessages(where:{id:{_gt:$after},tenantId:{_eq:1},stationId:{_eq:$station},origin:{_eq:"csms"},type:{_eq:2},action:{_eq:$action},payload:{_eq:$match}},limit:2){id createdAt}}', variables);
      const rows = result?.OCPPMessages;
      assert(Array.isArray(rows) && rows.length <= 1);
      if (rows.length === 1) {
        assert(Number.isInteger(rows[0].id) && rows[0].id > 0 && rows[0].id <= 2147483647);
        assert(typeof rows[0].createdAt === "string" && Number.isFinite(Date.parse(rows[0].createdAt)));
        if (after !== null) assert(rows[0].id > after);
        return rows[0].id;
      }
      if (attempt + 1 < attempts) await wait(spacingMs);
    }
  } catch {
    // Source errors may contain private capability material. Never echo them.
    throw new Error("Synthetic diagnostic request retention is unavailable; acknowledgement withheld.");
  }
  throw new Error("Synthetic diagnostic request was not retained within the bounded read window; acknowledgement withheld.");
}

module.exports = { waitForRetainedDiagnosticRequest, retainedConfigurationHandler };
