// Preserve every original post-finance suite and source flag. Fresh windows
// prevent preceding commercial logins from exhausting charging operations.
const assert = require("node:assert/strict");
const { runPacedSuites } = require("./helpers/auth-batches.cjs");
const OPERATIONAL_SUITE_TIMEOUT_MS = 12 * 60 * 1000;
const OPERATIONAL_PREP_TIMEOUT_MS = 2 * 60 * 1000;
const groups = [
  ["auth-bootstrap", "session-cookie-read", "admin-current-authority-e2e"], // real cookie/current-Admin regressions; 3+4+2 = 9 authentication requests
  ["admin-reward-coupons-e2e", "admin-referral-programmes-e2e"], // 2+3=5 synthetic logins; unchanged dedicated auth window, no collection
  ["retail-partners-e2e"], // three synthetic Admin/customer logins; own unchanged authentication window, no money or external activation
  ["admin-command-secret-storage-e2e"], // two synthetic cookie logins; own unchanged auth/read window, no command execution
  ["vendor-session-observations-e2e"], // two cookie logins, versioned consent and private GETs; own unchanged window
  ["invoice-history", "money-input", "tariffs", "managed-gate"], // 3+0+4+2 = 9 logins
  [
    "canonical-topology",
    "reservation-lifecycle",
    "command-recovery",
    "charger-ingress",
    "charger-operations",
    "charger-diagnostics",
    "maintenance-windows",
  ], // 2+2+1+0+1+2+2 = 10 logins, including customer and vendor reservation history
  ["signed-firmware", "ocpi-credentials", "ocpi-incoming", "ocpi-receiver"], // signed delivery and two synthetic partner logins
  ["charger-certificates", "charger-certificate-chains"], // isolated PKI/TLS/owner controls; dedicated unchanged auth window
  ["rider-access", "charger-resets"], // six logins; separate unchanged auth window
  ["charging-business", "station-favorites"], // 3 registrations +2 registrations = 5
  ["client-demo-lifecycle"], // eight private fixture/browser logins; dedicated window
  ["vehicle-battery"], // existing stopped fixture; private alerts -> compatible nearby discovery
  ["operating-calendar"], // explicit operator calendar; six synthetic authentication requests, no charging
  ["vehicle-reservation"], // real garage/selected vehicle/future booking; scoped three-role reads, no charging
  ["privacy-e2e", "privacy-admin-e2e"], // canonical rights UI; three synthetic logins; no erasure or money
  ["privacy-access-copy"], // dedicated unchanged authentication window for reviewed private copies
  ["charging-reviews"], // own unchanged authentication window
  ["ocpi-test-invoice", "ocpi-credit-picker"], // TEST billing and source-credit review: at most 4 logins; unchanged auth window
  ["partner-billing"], // scoped source-to-ledger workbench; separate authentication window
  ["ocpi-unpaid-credit"], // source-qualified noncash correction; own unchanged auth window
  ["sandbox-roaming"], // isolated synthetic CPO contract; own auth window
  ["partner-favorites"], // own customer/Admin authentication window
  ["charger-configuration"], // two explicit source-device read workflows; own authentication window
  ["charger-availability-command"], // isolated device and browser acceptance for both OCPP versions
  ["diagnostic-files"], // two scoped file-transfer proofs; dedicated unchanged authentication window
];
// Prepare local adapter flags before the existing initial authentication wait.
// Rewriting .env immediately before a suite races artisan serve's process restart.
function prepareOperationalAdapters(execute) {
  for (const script of [
    "./scripts/configuration-read-setup",
    "./scripts/diagnostic-logs-setup",
    "./scripts/reset-operations-setup",
    "./scripts/availability-command-setup",
  ]) {
    const result = execute(script, [], {
      encoding: "utf8",
      timeout: OPERATIONAL_PREP_TIMEOUT_MS,
      killSignal: "SIGTERM",
    });
    if (result.error?.code === "ETIMEDOUT")
      throw new Error("Local operational preparation deadline exceeded: " + script);
    if (result.error) throw result.error;
    assert.equal(
      result.status,
      0,
      "Local operational preparation failed: " + script,
    );
  }
}
// One bounded, allowlisted synthetic suite per process. No retry or rate-limit bypass.
function spawnOperationalSuite(suite, execute, env = process.env) {
  assert.ok(groups.some((group) => group.includes(suite)), "Unknown operational suite");
  const extra = suite === "charging-business"
    ? { EV_CANONICAL_TARGETS: "1", EV_CSMS_CONSUMER: "1", EV_CSMS_DAEMON: "1", EV_CSMS_AUTO_DISPATCH: "1" }
    : {};
  return execute(process.execPath, ["tests/" + suite + ".cjs"], {
    encoding: "utf8",
    env: { ...env, ...extra },
    maxBuffer: 4 * 1024 * 1024,
    timeout: OPERATIONAL_SUITE_TIMEOUT_MS,
    killSignal: "SIGTERM",
  });
}

function assertOperationalSuiteExit(result, suite) {
  if (result?.error?.code === "ETIMEDOUT")
    throw new Error("Operational suite exceeded bounded synthetic CI budget: " + suite);
  if (result?.error) throw result.error;
  assert.equal(result?.status, 0, "Operational suite failed; no assertion retry: " + suite);
}

if (require.main === module) {
  const { spawnSync } = require("node:child_process");
  const fs = require("node:fs");
  fs.mkdirSync("artifacts/operational-browser", { recursive: true });
  prepareOperationalAdapters(spawnSync);
  runPacedSuites(groups, {
    wait: (ms) => new Promise((resolve) => setTimeout(resolve, ms)),
    run: (suite) => {
      const result = spawnOperationalSuite(suite, spawnSync);
      const output = (result.stdout || "") + (result.stderr || "");
      fs.writeFileSync(
        "artifacts/operational-browser/" + suite + ".txt",
        output,
      );
      process.stdout.write(output);
      assertOperationalSuiteExit(result, suite);
    },
  }).catch((e) => {
    console.error(e);
    process.exitCode = 1;
  });
}
module.exports = { groups, prepareOperationalAdapters, spawnOperationalSuite,
  assertOperationalSuiteExit, OPERATIONAL_SUITE_TIMEOUT_MS, OPERATIONAL_PREP_TIMEOUT_MS };
