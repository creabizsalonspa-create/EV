const { chromium } = require("playwright");
const assert = require("node:assert/strict");
(async () => {
  const browser = await chromium.launch({
    headless: true,
    executablePath: process.env.EV_CHROMIUM_PATH || undefined,
    args: ["--no-sandbox"],
  });
  try {
    async function fixture(blocked = false, owner = true, firmware = false) {
      const page = await browser.newPage();
      await page.route("http://127.0.0.1:19582/**", (route) =>
        route.fulfill({
          contentType: "text/html",
          body: '<section id="workspace"></section>',
        }),
      );
      await page.goto("http://127.0.0.1:19582/");
      await page.addScriptTag({
        path: "services/business-api/public/vendor-ops.js",
      });
      await page.evaluate(
        async ({ blocked, owner, firmware }) => {
          window.notices = [];
          window.docsRead = false;
          window.firmwareReads = 0;
          window.actor = {
            id: 1,
            role: "vendor",
            email_verified_at: "2026-11-14T00:00:00Z",
          };
          window.EvLocale = {
            attribute: (node, key, label) => node.setAttribute(key, label),
            bind: (node, text) => {
              node.textContent = text;
              return node;
            },
            text: (text) => text,
          };
          const paged = (data) => ({
            data,
            current_page: 1,
            last_page: 1,
            total: data.length,
          });
          const company = {
            id: 1,
            legal_name: "Scoped company fixture",
            status: "approved",
            capabilities: {
              owner, company_read: true,
              private_evidence: !firmware, inventory_read: firmware,
            },
          };
          const charger = {
            id: 3, asset_reference: "Fixture charger", manufacturer: "Synthetic",
            model: "Fixture", ocpp_protocol: "2.0.1", source: "simulator",
          };
          const pause = new Promise((resolve) => (window.release = resolve));
          window.workspace = createVendorWorkspace({
            root: document.querySelector("#workspace"),
            actor: () => window.actor,
            ui: (tag, text) => {
              const node = document.createElement(tag);
              node.textContent = text;
              return node;
            },
            csrf: () => "",
            expired: () => {
              window.actor = null;
              window.workspace.clear();
            },
            notice: (error) => window.notices.push(error.status),
            api: async (path, method = "GET") => {
              if (method !== "GET") throw Error("Fixture must never mutate");
              if (path === "regions") return [];
              if (path.startsWith("vendor-ops/companies?"))
                return paged([company]);
              if (firmware && path.startsWith("vendor-ops/companies/1/sites?"))
                return paged([{ id: 2, name: "Fixture site" }]);
              if (firmware && path.startsWith("vendor-ops/companies/1/sites/2/chargers?"))
                return paged([charger]);
              if (firmware && path.endsWith("/firmware-operations?page=1"))
                return { ...paged([]), can_manage: false, adapter_enabled: true };
              if (firmware && path.endsWith("/firmware-compatibility")) {
                firmwareReads++;
                if (firmwareReads === 2)
                  await new Promise((resolve) => (window.releaseFirmware = resolve));
                return {
                  charger_id: charger.id, manufacturer: charger.manufacturer, model: charger.model,
                  protocol: charger.ocpp_protocol, source_snapshot_verified: true,
                  physical_hardware_accepted: false, firmware_dispatch_authorized: false,
                  observed_source_firmware: "private-fixture-version",
                  source_last_message_at: "2026-11-14T00:00:00Z", releases: [],
                };
              }
              if (path.includes("/documents?")) {
                window.docsRead = true;
                if (blocked) await pause;
                throw Object.assign(
                  Error("Controlled unavailable evidence read"),
                  { status: 503 },
                );
              }
              return paged([]);
            },
          });
          await window.workspace.setActor(window.actor);
        },
        { blocked, owner, firmware },
      );
      await page
        .getByRole("button", { name: "Open company", exact: true })
        .click();
      if (!firmware) await page.waitForFunction(() => window.docsRead);
      return page;
    }
    const owner = await fixture();
    await owner.waitForFunction(() => window.notices.length > 0);
    assert.equal(
      await owner.locator('[data-vendor-form="Invite company staff"]').count(),
      1,
      "An unavailable evidence-history read must not remove independent authorized staff controls",
    );
    const revoked = await fixture(true);
    await revoked.evaluate(() => {
      window.actor = null;
      window.workspace.clear();
      window.release();
    });
    await revoked.evaluate(
      () =>
        new Promise((resolve) =>
          requestAnimationFrame(() => requestAnimationFrame(resolve)),
        ),
    );
    assert.equal(await revoked.locator("#workspace").textContent(), "");
    const viewer = await fixture(false, false);
    await viewer.waitForFunction(() => window.notices.length > 0);
    assert.equal(
      await viewer.locator('[data-vendor-form="Invite company staff"]').count(),
      0,
    );
    console.log(
      "PASS: evidence-read failure preserves independent owner controls; revoked and non-owner contexts cannot acquire them. Controlled fixtures only.",
    );

    const firmwarePage = await fixture(false, false, true);
    await firmwarePage.getByRole("button", { name: "Open chargers", exact: true }).click();
    await firmwarePage.getByRole("button", { name: "Signed firmware operations", exact: true }).click();
    const read = firmwarePage.getByRole("button", { name: "Check live source firmware compatibility", exact: true });
    const preview = firmwarePage.locator("[data-firmware-compatibility]");
    const snapshot = preview.getByRole("heading", { name: "Authenticated source snapshot", exact: true });
    const setHidden = (hidden) => firmwarePage.evaluate((value) => {
      Object.defineProperty(document, "hidden", { configurable: true, value });
      document.dispatchEvent(new Event("visibilitychange"));
    }, hidden);
    await read.click();
    await snapshot.waitFor();
    await setHidden(true);
    assert.equal(await preview.count(), 0, "A hidden tab must discard the firmware source snapshot");
    await read.click();
    assert.equal(await firmwarePage.evaluate(() => firmwareReads), 1);
    await setHidden(false);
    assert.equal(await preview.count(), 0);

    await read.click();
    await firmwarePage.waitForFunction(() => typeof releaseFirmware === "function");
    await setHidden(true);
    await setHidden(false);
    await firmwarePage.evaluate(() => releaseFirmware());
    // Wait until the workspace action handles the delayed result.
    await read.and(firmwarePage.locator("button:enabled")).waitFor();
    assert.equal(await preview.count(), 0, "A pre-background response cannot repopulate the view");
    await read.click();
    await snapshot.waitFor();
    await firmwarePage.evaluate(() => dispatchEvent(new Event("pagehide")));
    assert.equal(await preview.count(), 0);
    assert.equal(await firmwarePage.evaluate(() => firmwareReads), 3);
    console.log("PASS: private firmware preview clears on hide and requires an explicit fresh read.");
  } finally {
    await browser.close();
  }
})().catch((error) => {
  console.error(error.message);
  process.exitCode = 1;
});
