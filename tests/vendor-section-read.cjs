const { chromium } = require("playwright");
const assert = require("node:assert/strict");
(async () => {
  const browser = await chromium.launch({
    headless: true,
    executablePath: process.env.EV_CHROMIUM_PATH || undefined,
    args: ["--no-sandbox"],
  });
  try {
    async function fixture(blocked = false, owner = true, diagnostics = false, firmware = false) {
      const page = await browser.newPage();
      await page.route("http://127.0.0.1:19582/**", (route) =>
        route.fulfill({
          contentType: "text/html",
          body: '<section id="workspace"></section>',
        }),
      );
      await page.goto("http://127.0.0.1:19582/");
      await page.addScriptTag({
        path: "services/business-api/public/station-time.js",
      });
      await page.addScriptTag({
        path: "services/business-api/public/vendor-ops.js",
      });
      await page.evaluate(
        async ({ blocked, owner, diagnostics, firmware }) => {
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
              owner, company_read: true, private_evidence: !diagnostics && !firmware,
              inventory_read: owner || diagnostics || firmware,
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
            ui: (tag, text, values) => {
              const node = document.createElement(tag);
              if (window.useDiagnosticLocale) return window.EvLocale.bind(node, text, values);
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
              if (path.includes("/operational-analytics?")) {
                window.operationalReads = (window.operationalReads || 0) + 1;
                const filters = new URL(path, "https://example.test").searchParams;
                return {
                  company_id: company.id,
                  evidence: "SIMULATED_SOURCE",
                  physical_uptime_verified: false,
                  physical_site_demand_verified: false,
                  billing_authority: false,
                  financial_visible: false,
                  from: filters.get("from"),
                  to: filters.get("to"),
                  window_seconds: 86400,
                  sites: [],
                  invoice_facts: [],
                };
              }
              if ((diagnostics || firmware) && path.startsWith("vendor-ops/companies/1/sites?"))
                return paged([{ id: 2, name: "Fixture site" }]);
              if ((diagnostics || firmware) && path.startsWith("vendor-ops/companies/1/sites/2/chargers?"))
                return paged([diagnostics ? { ...charger, source: "direct_unverified" } : charger]);
              if (diagnostics && path.endsWith("/diagnostic-logs?page=1")) {
                window.diagnosticReads = (window.diagnosticReads || 0) + 1;
                if (!window.diagnosticRead) {
                  window.diagnosticRead = true;
                  await pause;
                }
                return {
                  ...paged(window.diagnosticRows ?? []), current_page: window.diagnosticPage ?? 1, can_request: false, can_manage: false,
                  evidence: "AUTHENTICATED_SOURCE", maximum_file_bytes: 524288,
                  charging_capacity_changed: false,
                };
              }
              if (firmware && path.endsWith("/firmware-operations?page=1"))
                return { ...paged([]), can_manage: false, adapter_enabled: true,
                  physical_execution_verified: false };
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
        { blocked, owner, diagnostics, firmware },
      );
      await page
        .getByRole("button", { name: "Open company", exact: true })
        .click();
      if (!diagnostics && !firmware) await page.waitForFunction(() => window.docsRead);
      return page;
    }
    const owner = await fixture();
    await owner.waitForFunction(() => window.notices.length > 0);
    assert.equal(
      await owner.locator('[data-vendor-form="Invite company staff"]').count(),
      1,
      "An unavailable evidence-history read must not remove independent authorized staff controls",
    );
    await owner.getByRole("button", { name: "Charging operational analytics" }).click();
    const report = owner.locator("[data-operational-analytics]");
    const csv = report.getByRole("link", { name: "Download report CSV" });
    await csv.waitFor();
    await csv.evaluate(link => { window.priorOperationalExport = link; });
    const newDate = "2026-11-01";
    await report.locator("[name=operational_from]").fill(newDate);
    // Unapplied edits preserve the previously applied report and exports.
    assert.notEqual(new URL(await csv.getAttribute("href"), "https://example.test").searchParams.get("from"), newDate);
    await report.getByRole("button", { name: "Apply and refresh" }).click();
    await csv.waitFor();
    assert.equal(new URL(await csv.getAttribute("href"), "https://example.test").searchParams.get("from"), newDate);
    const blocked = await owner.evaluate(() => {
      const oldLink = window.priorOperationalExport;
      const event = new MouseEvent("click", { cancelable: true });
      oldLink.onclick(event);
      return !oldLink.isConnected && event.defaultPrevented;
    });
    assert(blocked, "An export callback from the replaced report must cancel its navigation");
    const hiddenRead = await owner.evaluate(() => {
      const form = document.querySelector("[data-operational-analytics] form");
      const before = window.operationalReads;
      Object.defineProperty(document, "hidden", { configurable: true, value: true });
      try {
        document.dispatchEvent(new Event("visibilitychange"));
        form.dispatchEvent(new Event("submit", { cancelable: true }));
        return { before, after: window.operationalReads };
      } finally {
        delete document.hidden;
      }
    });
    assert.equal(hiddenRead.after, hiddenRead.before, "A hidden report cannot submit another private read");
    await report.getByRole("button", { name: "Apply and refresh" }).click();
    await csv.waitFor();
    const detachedRead = await owner.evaluate(() => {
      const form = document.querySelector("[data-operational-analytics] form");
      const before = window.operationalReads;
      form.closest("[data-operational-analytics]").remove();
      form.dispatchEvent(new Event("submit", { cancelable: true }));
      return { before, after: window.operationalReads };
    });
    assert.equal(detachedRead.after, detachedRead.before, "A replaced report cannot submit another private read");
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
      "PASS: owner controls stay independent of evidence errors; obsolete operational exports are blocked.",
    );
    const diagnostics = await fixture(false, false, true);
    await diagnostics.getByRole("button", { name: "Open chargers", exact: true }).click();
    const open = diagnostics.getByRole("button", { name: "Diagnostic files", exact: true });
    await open.click();
    await diagnostics.waitForFunction(() => window.diagnosticRead);
    await diagnostics.evaluate(() => {
      for (const hidden of [true, false]) {
        Object.defineProperty(document, "hidden", { configurable: true, value: hidden });
        document.dispatchEvent(new Event("visibilitychange"));
      }
      release();
    });
    await open.and(diagnostics.locator("button:enabled")).waitFor();
    const source = diagnostics.getByText("Registered diagnostic source", { exact: true });
    assert.equal(await source.count(), 0, "Late diagnostic history cannot repopulate after returning to the tab");
    await diagnostics.getByRole("button", { name: "Refresh diagnostic history", exact: true }).click();
    await source.waitFor();
    await diagnostics.evaluate(() => dispatchEvent(new Event("pagehide")));
    assert.equal(await source.count(), 0, "Leaving the page clears the retained diagnostic history");
    console.log("PASS: diagnostic history requires explicit fresh read after tab or page departure.");
    await diagnostics.evaluate(() => {
      const receipt = {
        id: 12, protocol: "2.0.1", evidence: "AUTHENTICATED_SOURCE",
        physical_device_verified: false, can_download: true,
        expires_at: "2026-11-17T13:00:00+04:00",
        file_size: 3, file_sha256: "a".repeat(64),
      };
      window.diagnosticRows = [
        receipt,
        { ...receipt, id: 13, physical_device_verified: true },
      ];
    });
    const refresh = diagnostics.getByRole("button", { name: "Refresh diagnostic history", exact: true });
    await refresh.click();
    await diagnostics.waitForFunction(() => notices.length > 0);
    assert.equal(await source.count(), 0, "A malformed page cannot expose partial diagnostic history");
    assert.equal(await diagnostics.getByRole("button", {
      name: "Download private diagnostic file", exact: true,
    }).count(), 0);
    const noticesBeforeScopeChecks = await diagnostics.evaluate(() => notices.length);
    await diagnostics.evaluate(() => {
      window.diagnosticRows[1] = { ...window.diagnosticRows[0] };
    });
    await refresh.click();
    await diagnostics.waitForFunction((count) => notices.length > count, noticesBeforeScopeChecks);
    assert.equal(await source.count(), 0, "Duplicate diagnostic receipts are rejected");
    const noticesBeforePageCheck = await diagnostics.evaluate(() => notices.length);
    await diagnostics.evaluate(() => {
      window.diagnosticRows.pop();
      window.diagnosticPage = 2;
    });
    await refresh.click();
    await diagnostics.waitForFunction((count) => notices.length > count, noticesBeforePageCheck);
    assert.equal(await source.count(), 0, "A different diagnostic page cannot mount controls");
    await diagnostics.evaluate(() => { window.diagnosticPage = 1; });
    await refresh.click();
    await source.waitFor();
    assert.equal(await diagnostics.getByRole("button", {
      name: "Download private diagnostic file", exact: true,
    }).count(), 1);
    const uploadClock = diagnostics.getByText("Diagnostic upload expires", { exact: true })
      .locator("xpath=following-sibling::*[1]");
    const expectedUpload = await diagnostics.evaluate(() =>
      window.EvStationTime.serverEventTime("2026-11-17T09:00:00Z", "en"),
    );
    assert.notEqual(expectedUpload, "Event time unavailable");
    assert.equal(await uploadClock.textContent(), expectedUpload);
    console.log("PASS: diagnostic history validates all receipts before displaying the page.");

    await diagnostics.evaluate(() => {
      window.EvLanguages = {language: "en", updateSelector() {}};
      window.useDiagnosticLocale = true;
      window.diagnosticRows[0].dispatch_failure_stage = "source_preflight";
    });
    await diagnostics.addScriptTag({path: "services/business-api/public/locale-data.js"});
    await diagnostics.addScriptTag({path: "services/business-api/public/locale.js"});
    await refresh.click();
    const failure = diagnostics.getByText("Source identity or connection requires review", {exact: true});
    await failure.waitFor();
    const failureNode = await failure.elementHandle();
    const readsBeforeLanguageSwitch = await diagnostics.evaluate(() => diagnosticReads);
    await diagnostics.evaluate(() => {
      window.EvLanguages.language = "ar";
      dispatchEvent(new Event("ev:language-activation"));
    });
    assert.equal(await failureNode.textContent(), "تتطلب هوية المصدر أو الاتصال مراجعة");
    assert.equal(await failureNode.evaluate(node => node.isConnected), true);
    assert.equal(await diagnostics.evaluate(() => diagnosticReads), readsBeforeLanguageSwitch);
    await diagnostics.evaluate(() => {
      window.EvLanguages.language = "en";
      dispatchEvent(new Event("ev:language-activation"));
    });
    assert.equal(await failureNode.textContent(), "Source identity or connection requires review");
    assert.equal(await diagnostics.evaluate(() => diagnosticReads), readsBeforeLanguageSwitch);

    const translatedSource = diagnostics.getByText(
      "Registered source diagnostics; physical device unverified.", { exact: true },
    );
    const download = diagnostics.getByRole("button", {
      name: "Download private diagnostic file", exact: true,
    });
    await diagnostics.evaluate(async () => {
      const bytes = Uint8Array.of(1, 2, 3);
      const digest = await crypto.subtle.digest("SHA-256", bytes);
      window.diagnosticRows[0].file_sha256 = [...new Uint8Array(digest)]
        .map((byte) => byte.toString(16).padStart(2, "0")).join("");
      window.downloadReceipts = [];
      const click = HTMLAnchorElement.prototype.click;
      HTMLAnchorElement.prototype.click = function () {
        if (this.download.startsWith("charger-log-")) {
          window.downloadReceipts.push(this.download);
          return;
        }
        return click.call(this);
      };
      window.diagnosticTransferLength = "5";
      window.diagnosticDownloads = [];
      window.fetch = async (url, { credentials, redirect, signal }) => {
        window.diagnosticDownloads.push({ url, credentials, redirect, hasSignal: signal instanceof AbortSignal });
        return new Response(
          window.diagnosticTransferCorrupt ? Uint8Array.of(3, 2, 1) : bytes,
          { headers: {
            "content-type": "application/octet-stream",
            "content-length": window.diagnosticTransferLength,
          } },
        );
      };
    });
    await refresh.click();
    await translatedSource.waitFor();
    const noticesBeforeTransfer = await diagnostics.evaluate(() => notices.length);
    const readsBeforeTransfer = await diagnostics.evaluate(() => diagnosticReads);
    const transferStatus = diagnostics.locator("[data-diagnostic-receipt]").getByRole("status");
    const transferFailure = "Private diagnostic download failed. Try again or refresh diagnostic history.";
    const arabicTransferFailure = "تعذّر تنزيل ملف التشخيص الخاص. حاول مرة أخرى أو حدّث سجل التشخيص.";
    await download.click();
    await transferStatus.getByText(transferFailure, { exact: true }).waitFor();
    assert.deepEqual(await diagnostics.evaluate(() => downloadReceipts), []);
    await diagnostics.evaluate(() => {
      window.EvLanguages.language = "ar";
      dispatchEvent(new Event("ev:language-activation"));
    });
    await transferStatus.getByText(arabicTransferFailure, { exact: true }).waitFor();
    await diagnostics.evaluate(() => {
      window.EvLanguages.language = "en";
      dispatchEvent(new Event("ev:language-activation"));
    });
    await transferStatus.getByText(transferFailure, { exact: true }).waitFor();
    await diagnostics.evaluate(() => {
      window.diagnosticTransferLength = "3";
      window.diagnosticTransferCorrupt = true;
    });
    await download.click();
    await download.and(diagnostics.locator("button:enabled")).waitFor();
    await transferStatus.getByText(transferFailure, { exact: true }).waitFor();
    assert.deepEqual(await diagnostics.evaluate(() => downloadReceipts), []);
    await diagnostics.evaluate(() => { window.diagnosticTransferCorrupt = false; });
    await download.click();
    await diagnostics.waitForFunction(() => downloadReceipts.length === 1);
    assert.deepEqual(await diagnostics.evaluate(() => downloadReceipts), ["charger-log-12.bin"]);
    assert.equal(await transferStatus.textContent(), "");
    assert.equal(await diagnostics.evaluate(() => notices.length), noticesBeforeTransfer);
    assert.equal(await diagnostics.evaluate(() => diagnosticReads), readsBeforeTransfer);
    assert.deepEqual(await diagnostics.evaluate(() => diagnosticDownloads), Array.from({ length: 3 }, () => ({
      url: "/api/vendor-ops/companies/1/chargers/3/diagnostic-logs/12/download",
      credentials: "same-origin", redirect: "error", hasSignal: true,
    })));

    await diagnostics.evaluate(() => {
      const fixtureFetch = window.fetch;
      window.fetch = (...args) => new Promise((resolve) => {
        window.releaseDiagnosticTransfer = () => resolve(fixtureFetch(...args));
      });
    });
    await download.click();
    const progress = transferStatus.getByText("Downloading private diagnostic file…", { exact: true });
    await progress.waitFor({ timeout: 2000 });
    assert.equal(await download.isDisabled(), true);
    await diagnostics.evaluate(() => {
      window.EvLanguages.language = "ar";
      dispatchEvent(new Event("ev:language-activation"));
    });
    await transferStatus.getByText("جارٍ تنزيل ملف التشخيص الخاص…", { exact: true }).waitFor();
    assert.equal(await diagnostics.evaluate(() => diagnosticReads), readsBeforeTransfer);
    await diagnostics.evaluate(() => {
      window.EvLanguages.language = "en";
      dispatchEvent(new Event("ev:language-activation"));
    });
    await progress.waitFor();
    await diagnostics.evaluate(() => window.releaseDiagnosticTransfer());
    await download.and(diagnostics.locator("button:enabled")).waitFor();
    assert.equal(await transferStatus.textContent(), "");
    assert.deepEqual(await diagnostics.evaluate(() => downloadReceipts), ["charger-log-12.bin", "charger-log-12.bin"]);

    await diagnostics.evaluate(() => {
      window.transfers = [];
      window.fetch = (_, { signal }) => new Promise((resolve, reject) => {
        transfers.push(signal);
        signal.addEventListener("abort", () => reject(new TypeError("Retired diagnostic fixture transfer")));
      });
    });
    await download.click();
    await diagnostics.evaluate(() => dispatchEvent(new Event("pagehide")));
    assert.equal(await diagnostics.evaluate(() => transfers[0].aborted), true);
    assert.equal(await transferStatus.count(), 0);
    await refresh.click();
    await download.click();
    assert.equal(await diagnostics.evaluate(() => transfers[1].aborted), false);
    await refresh.click();
    await translatedSource.waitFor();
    assert.equal(await diagnostics.evaluate(() => transfers[1].aborted), true);
    assert.equal(await transferStatus.textContent(), "");
    assert.equal(await diagnostics.evaluate(() => notices.length), noticesBeforeTransfer);
    console.log("PASS: page departure and receipt replacement abort private transfers independently.");

    const firmwarePage = await fixture(false, false, false, true);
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
