// Real loopback CSMS source + Laravel + browser. Synthetic chargers only.
const assert = require("node:assert/strict");
const { randomBytes } = require("node:crypto");
const { execFileSync, spawn } = require("node:child_process");
const { chromium } = require("playwright");
const fs = require("node:fs"),
  os = require("node:os"),
  pathUtil = require("node:path");
const { BusinessClient } = require("./helpers/business-client.cjs");
const { SimulatedCharger, poll } = require("./helpers/csms-local.cjs");
(async () => {
  for (const prefix of ["16", "20"]) {
    const run = prefix + randomBytes(3).toString("hex");
    const password = randomBytes(24).toString("hex") + "aA9!";
    const f = JSON.parse(
      execFileSync(
        "./scripts/php",
        ["tests/Fixtures/charger-diagnostics.php", run, password],
        { encoding: "utf8" },
      ),
    );
    assert(f.fixture_only);
    const client = new BusinessClient();
    client.csrf = (await client.request("csrf")).token;
    await client.request("login", "POST", {
      email: `canonical-owner-${run}@example.test`,
      password,
    });
    client.csrf = (await client.request("csrf")).token;
    const path = `vendor-ops/companies/${f.company_id}/chargers/${f.charger_id}/source-diagnostics`;
    const absent = await client.request(path);
    assert.equal(absent.source_registered, false);
    assert.equal(absent.source_online, null);
    const charger = new SimulatedCharger(f.protocol, f.identity);
    try {
      await charger.connect();
      await charger.boot();
      await charger.status("Faulted");
      await charger.status("Available");
      const report = await poll(async () => {
        const value = await client.request(path);
        return value.source_online &&
          value.recent_message_observed &&
          value.events[0]?.connectorStatus === "Available" &&
          value.events.some((e) => e.connectorStatus === "Faulted")
          ? value
          : null;
      }, "source-backed online/fault/recovery diagnostics");
      assert.equal(report.protocol, f.protocol);
      assert.equal(report.commands_sent, false);
      assert.equal(report.physical_charging_verified, false);
      const faultPath = path.replace("/source-diagnostics", "/fault-alerts");
      const runObserver = () => {
        try {
          return JSON.parse(
            execFileSync(
              "./scripts/csms-observe-faults",
              ["--once", "--binding=" + f.binding_id],
              { encoding: "utf8", timeout: 60000, maxBuffer: 262144 },
            ).trim(),
          );
        } catch (error) {
          // execFileSync's message discards stdout review codes. Print only
          // allowlisted categories, never stdout/stderr or a raw source row.
          const allowed = new Set([
            "worker_disabled", "worker_lock", "worker_internal_failure",
            "source_authority", "cursor_evidence", "station_projection",
            "page_watermark", "protocol_receipt", "source_timestamp",
            "source_chronology", "component_identity", "same_time_conflict",
            "event_replay_conflict", "scope_or_lineage", "source_unavailable",
          ]);
          const output = [error?.stdout, error?.stderr]
            .filter((value) => typeof value === "string")
            .map((value) => value.slice(0, 262144))
            .join("\n");
          const codes = [...new Set(
            [...output.matchAll(/\[review:([a-z_]{1,40})\]/g)]
              .map((match) => match[1])
              .filter((code) => allowed.has(code)),
          )].sort();
          const status = Number.isInteger(error?.status) ? error.status : null;
          const protocol = f.protocol === "1.6" ? "1.6" : "2.0.1";
          throw Error("Fault observer failed (no retry): " +
            JSON.stringify({ protocol, status, review: codes.length ? codes : ["unknown"] }));
        }
      };
      assert(runObserver().alerts_created >= 1);
      assert.equal(runObserver().alerts_created, 0);
      const monitored = await client.request(path);
      assert.equal(monitored.automatic_monitor.state, "caught_up");
      assert(monitored.automatic_monitor.checked_at);
      assert.equal(monitored.status_durations.state, "observed");
      assert.equal(monitored.status_durations.physical_uptime_verified, false);
      for (const component of monitored.status_durations.components) {
        assert.equal(
          Object.values(component.observed_status_seconds).reduce(
            (a, b) => a + b,
            0,
          ) + component.unknown_seconds,
          86400,
        );
      }

      const inspected = await client.request(
        faultPath + "/inspect",
        "POST",
        {},
      );
      assert.equal(inspected.alerts_created, 0);
      assert.equal(
        (await client.request(faultPath + "/inspect", "POST", {}))
          .alerts_created,
        0,
      );
      const alerts = await client.request(faultPath);
      assert(alerts.data.some((a) => a.recovery_observed_at !== null));
      const browser = await chromium.launch({
        headless: true,
        executablePath: process.env.EV_CHROMIUM_PATH || undefined,
        args: ["--no-sandbox"],
      });
      try {
        const context = await browser.newContext({
          viewport: { width: 390, height: 844 },
        });
        await context.addCookies(
          [...client.cookies].map(([name, value]) => ({
            name,
            value,
            url: client.base,
          })),
        );
        const page = await context.newPage(),
          errors = [];
        page.on("pageerror", (e) => errors.push(e.message));
        await page.goto(client.base);
        const ops = page.locator("#vendor-operations");
        await ops
          .locator("article")
          .filter({
            has: page.getByRole("heading", { name: f.name, exact: true }),
          })
          .first()
          .getByRole("button", { name: "Open company", exact: true })
          .click();
        await ops
          .getByRole("button", { name: "Open chargers", exact: true })
          .click();
        await ops
          .getByRole("button", { name: "Source diagnostics", exact: true })
          .click();
        const panel = ops.locator("[data-source-diagnostics]");
        await panel
          .getByText("Source reports online", { exact: true })
          .waitFor();
        assert.match(await panel.innerText(), /Faulted/);
        await panel
          .getByText("Observed status durations over 24 hours", { exact: true })
          .waitFor();
        assert.match(await panel.innerText(), /Unknown seconds/);

        await panel
          .getByRole("button", { name: "Fault alerts", exact: true })
          .click();
        const faultRow = panel.locator("[data-fault-alert]").first();
        await faultRow
          .getByRole("textbox")
          .fill("Investigating the observed simulator fault");
        await faultRow
          .getByRole("button", { name: "Save", exact: true })
          .click();
        await panel
          .getByText("Fault acknowledged", { exact: true })
          .first()
          .waitFor();
        await faultRow
          .getByRole("button", { name: "Repair work orders", exact: true })
          .click();
        let repairs = panel.locator("[data-repair-orders]");
        const repairAlert = alerts.data.find(
          (a) => a.recovery_observed_at !== null,
        );
        assert.equal(
          await repairs.locator("[name=repair_alert]").inputValue(),
          String(repairAlert.id),
        );
        page.on("dialog", (dialog) =>
          dialog.accept("Private synthetic repair investigation note"),
        );
        await repairs
          .getByRole("button", { name: "Open repair work order", exact: true })
          .click();
        await repairs.getByText("Repair open", { exact: true }).waitFor();
        for (const [button, state] of [
          ["Begin repair", "Repair in progress"],
          ["Submit repair review", "Repair awaiting review"],
          ["Close repair review", "Repair review closed"],
        ]) {
          await repairs
            .getByRole("button", { name: button, exact: true })
            .click();
          await repairs.getByText(state, { exact: true }).waitFor();
        }
        await faultRow.getByText("Repair review closed", { exact: true }).waitFor();
        await page.locator("#language").click();
        await page.waitForFunction(() => document.documentElement.dir === "rtl");
        await faultRow.getByText("أُغلقت مراجعة الإصلاح", { exact: true }).waitFor();
        await page.locator("#language").click();
        await page.waitForFunction(() => document.documentElement.dir === "ltr");
        await repairs
          .getByRole("button", { name: "Repair history", exact: true })
          .click();
        await repairs
          .getByText("Private synthetic repair investigation note", {
            exact: true,
          })
          .first()
          .waitFor();
        const repairPath = path.replace(
          "/source-diagnostics",
          "/repair-orders",
        );
        const repairList = await client.request(repairPath);
        assert.equal(repairList.data[0].state, "closed");
        assert.equal(repairList.capacity_changed, false);
        assert.equal(repairList.commands_sent, false);
        const history = await client.request(
          repairPath + "/" + repairList.data[0].id + "/history",
        );
        const closure = history.data.find((event) => event.state === "closed");
        assert.equal(closure.closure_evidence.status, "source_recovery_recorded");
        assert.equal(closure.closure_evidence.physical_repair_verified, false);
        assert.deepEqual(
          Object.keys(closure.closure_evidence).sort(),
          ["fault", "latest", "physical_repair_verified", "recovery", "reviewed_at", "status"],
        );
        for (const key of ["fault", "recovery", "latest"]) {
          const observed = closure.closure_evidence[key];
          assert.deepEqual(Object.keys(observed).sort(), ["occurred_at", "source_event_id"]);
          assert(Number.isInteger(observed.source_event_id));
          assert(Number.isFinite(Date.parse(observed.occurred_at)));
        }
        await repairs
          .getByText("Historical source recovery recorded", { exact: true })
          .waitFor();
        await repairs
          .getByText("Physical repair not verified", { exact: true })
          .waitFor();
        const evidenceLabels = [
          ["fault", "Fault #", "العطل رقم "],
          ["recovery", "Recovery #", "التعافي رقم "],
          ["latest", "Latest observation #", "آخر رصد رقم "],
        ];
        for (const [key, englishPrefix] of evidenceLabels) {
          const event = closure.closure_evidence[key];
          await repairs
            .getByText(englishPrefix + event.source_event_id, { exact: true })
            .waitFor();
          const clock = repairs.locator(`[data-repair-evidence-clock="${key}"][data-source-event-id="${event.source_event_id}"]`);
          const expected = await page.evaluate(
            (source) => ["en", "ar"].map((lang) =>
              window.EvStationTime.serverEventTime(source, lang)
            ), event.occurred_at,
          );
          assert.notEqual(expected[0], "Event time unavailable");
          const actual = await clock.evaluate((node) => ({
            translations: [node.dataset.en, node.dataset.ar],
            visible: node.textContent,
          }));
          assert.deepEqual(actual.translations, expected);
          assert.equal(actual.visible, expected[0]);
        }
        const historyUrl = new URL(
          "/api/" + repairPath + "/" + repairList.data[0].id + "/history?page=1",
          client.base,
        );
        const scopedHistory = (url) => url.href === historyUrl.href;
        const historyButton = repairs.getByRole("button", {
          name: "Repair history",
          exact: true,
        });
        const invalidEvidence = {
          ...closure.closure_evidence,
          reviewed_at: "2026-02-30T05:02:00Z",
        };
        const reversedEvents = {
          ...closure.closure_evidence,
          recovery: {
            ...closure.closure_evidence.recovery,
            source_event_id: closure.closure_evidence.fault.source_event_id,
          },
        };
        const reversedMicroseconds = {
          ...closure.closure_evidence,
          fault: {
            source_event_id: 101,
            occurred_at: "2026-11-07T08:00:00.123002Z",
          },
          recovery: {
            source_event_id: 102,
            occurred_at: "2026-11-07T08:00:00.123001Z",
          },
          latest: {
            source_event_id: 103,
            occurred_at: "2026-11-07T08:00:00.123003Z",
          },
          reviewed_at: "2026-11-07T08:00:00.123004Z",
        };
        const atReviewWindowBoundary = {
          ...reversedMicroseconds,
          fault: {...reversedMicroseconds.fault, occurred_at: "2026-11-07T08:00:00.123000Z"},
          reviewed_at: "2026-11-07T08:05:00.123003Z",
        };
        const inconsistentRepeatedEvent = {
          ...atReviewWindowBoundary,
          latest: {
            ...atReviewWindowBoundary.latest,
            source_event_id: atReviewWindowBoundary.recovery.source_event_id,
          },
          reviewed_at: "2026-11-07T08:00:00.123004Z",
        };
        const validMicroseconds = {
          ...reversedMicroseconds,
          fault: atReviewWindowBoundary.fault,
        };
        const fixtureReceipts = [
          invalidEvidence,
          reversedEvents,
          reversedMicroseconds,
          atReviewWindowBoundary,
          inconsistentRepeatedEvent,
          validMicroseconds,
        ];
        let interceptedHistoryReads = 0;
        let releaseOlderHistoryRead;
        const olderHistoryRelease = new Promise((resolve) => { releaseOlderHistoryRead = resolve; });
        await page.route(scopedHistory, async (route) => {
          if (route.request().method() !== "GET") return route.continue();
          interceptedHistoryReads++;
          if (interceptedHistoryReads === 2) await olderHistoryRelease;
          return route.fulfill({
            json: {
              ...history,
              last_page: 2,
              total: Math.max(history.total, fixtureReceipts.length),
              data: fixtureReceipts.map((receipt) => ({
                ...closure,
                closure_evidence: receipt,
              })),
            },
          });
        });
        await historyButton.click();
        const fallback = repairs.getByText("Closure evidence requires review", {
          exact: true,
        });
        await fallback.last().waitFor();
        assert.equal(await fallback.count(), 5);
        assert.equal(interceptedHistoryReads, 1);
        const evidenceClocks = repairs.locator("[data-repair-evidence-clock]");
        assert.equal(await evidenceClocks.count(), 3);
        const fixtureFaultClock = await repairs
          .locator('[data-repair-evidence-clock="fault"][data-source-event-id="101"]')
          .evaluate((node) => node.dataset.en);
        assert.equal(
          fixtureFaultClock,
          await page.evaluate(
            (source) => window.EvStationTime.serverEventTime(source, "en"),
            validMicroseconds.fault.occurred_at,
          ),
        );
        const nextHistoryUrl = new URL(historyUrl);
        nextHistoryUrl.searchParams.set("page", "2");
        const scopedNextHistory = (url) => url.href === nextHistoryUrl.href;
        const newestNote = "Newer synthetic repair history page";
        await page.route(scopedNextHistory, (route) => {
          if (route.request().method() !== "GET") return route.continue();
          return route.fulfill({
            json: {
              ...history,
              current_page: 2,
              last_page: 2,
              data: [{ ...closure, note: newestNote }],
            },
          });
        });
        const newestHistory = repairs.getByText(newestNote, { exact: true });
        const repairCard = repairs.locator(`[data-repair-order-id="${repairList.data[0].id}"]`);
        try {
          await Promise.all([
            page.waitForRequest((request) =>
              request.method() === "GET" && scopedHistory(new URL(request.url())),
            ),
            historyButton.click(),
          ]);
          const historyRegion = repairCard.locator('section[aria-live="polite"]');
          await historyRegion.getByText("Loading…", { exact: true }).waitFor();
          await page.locator("#language").click();
          await page.waitForFunction(() => document.documentElement.dir === "rtl");
          await repairCard.getByRole("region", { name: "سجل الإصلاح", exact: true })
            .getByText("جارٍ التحميل…", { exact: true }).waitFor();
          await page.locator("#language").click();
          await page.waitForFunction(() => document.documentElement.dir === "ltr");
          await historyRegion.getByText("Loading…", { exact: true }).waitFor();
          assert.equal(await historyRegion.locator("[data-repair-evidence-clock]").count(), 0);
          assert.equal(await fallback.count(), 0);
          await repairCard.getByRole("button", { name: "Next", exact: true }).click();
          await newestHistory.waitFor();
        } finally {
          releaseOlderHistoryRead();
        }
        await poll(() => historyButton.isEnabled(), "prior repair history request settled");
        assert.equal(await newestHistory.count(), 1);
        assert.equal(await fallback.count(), 0);
        assert.equal(interceptedHistoryReads, 2);
        await page.unroute(scopedNextHistory);
        await page.unroute(scopedHistory);
        let failedHistoryReads = 0;
        await page.route(scopedHistory, (route) => {
          if (route.request().method() !== "GET") return route.continue();
          failedHistoryReads++;
          return route.abort("connectionfailed");
        });
        const unavailableHistory = repairCard.getByText(
          "Section data unavailable. Refresh to retry.", { exact: true },
        );
        await repairCard.getByRole("button", { name: "Previous", exact: true }).click();
        await unavailableHistory.waitFor();
        assert.equal(await newestHistory.count(), 0);
        assert.equal(await repairCard.locator('section[aria-live="polite"]').count(), 1);
        assert.equal(failedHistoryReads, 1);
        await page.unroute(scopedHistory);
        await page.route(scopedHistory, (route) => {
          if (route.request().method() !== "GET") return route.continue();
          return route.fulfill({
            json: {
              ...history,
              current_page: 2,
              last_page: 2,
              data: [{ ...closure, note: "Unexpected synthetic repair history page" }],
            },
          });
        });
        await page.locator("#language").click();
        await repairCard.getByText("بيانات القسم غير متاحة. حدّث للمحاولة مجددًا.", { exact: true }).waitFor();
        const arabicRetry = repairCard.getByRole("button", { name: "تحديث القسم", exact: true });
        const arabicHistory = repairCard.getByRole("region", { name: "سجل الإصلاح", exact: true });
        const mismatchedResponse = page.waitForResponse((response) =>
          scopedHistory(new URL(response.url())) && response.request().method() === "GET",
        );
        await arabicRetry.press("Enter");
        await mismatchedResponse;
        await poll(() => arabicRetry.isEnabled(), "Arabic repair retry settles");
        assert.equal(await arabicHistory.evaluate((element) => element === document.activeElement), true);
        await page.locator("#language").click();
        await unavailableHistory.waitFor();
        assert.equal(await repairCard.getByText("Unexpected synthetic repair history page", { exact: true }).count(), 0);
        assert.equal(await evidenceClocks.count(), 0);
        const englishRetry = repairCard.getByRole("button", { name: "Refresh section", exact: true });
        await page.unroute(scopedHistory);
        await page.route(scopedHistory, (route) => {
          if (route.request().method() !== "GET") return route.continue();
          return route.fulfill({
            json: { ...history, data: [closure, null] },
          });
        });
        const malformedReply = page.waitForResponse((response) =>
          scopedHistory(new URL(response.url())) && response.request().method() === "GET",
        );
        await englishRetry.click();
        await malformedReply;
        await poll(() => englishRetry.isEnabled(), "malformed repair history settles");
        await unavailableHistory.waitFor();
        assert.equal(await evidenceClocks.count(), 0);
        await page.unroute(scopedHistory);
        const restoredResponsePromise = page.waitForResponse(
          (response) => scopedHistory(new URL(response.url())) && response.request().method() === "GET",
        );
        await englishRetry.press("Enter");
        const restoredResponse = await restoredResponsePromise;
        assert.equal(restoredResponse.ok(), true);
        assert.deepEqual((await restoredResponse.json()).data, history.data);
        await unavailableHistory.waitFor({ state: "detached" });
        assert.equal(await evidenceClocks.count(), 3);
        const englishHistory = repairCard.getByRole("region", { name: "Repair history", exact: true });
        assert.equal(await englishHistory.evaluate((element) => element === document.activeElement), true);
        let visibilityReads = 0;
        let releaseHiddenHistory;
        let releaseFreshHistory;
        const hiddenHistoryRelease = new Promise(resolve => { releaseHiddenHistory = resolve; });
        const freshHistoryRelease = new Promise(resolve => { releaseFreshHistory = resolve; });
        await page.route(scopedHistory, async (route) => {
          if (route.request().method() !== "GET") return route.continue();
          if (++visibilityReads !== 1) {
            await freshHistoryRelease;
            return route.fulfill({json: history});
          }
          await hiddenHistoryRelease;
          return route.fulfill({json: {...history, data: [{...closure, note: "Late private repair history"}]}});
        });
        try {
          await page.evaluate(() => dispatchEvent(new Event("pagehide")));
          assert.equal(await evidenceClocks.count(), 0);
          assert.equal(visibilityReads, 0);
          await Promise.all([
            page.waitForRequest(request =>
              request.method() === "GET" && scopedHistory(new URL(request.url()))),
            historyButton.click(),
          ]);
          await page.evaluate(() => {
            for (const hidden of [true, false]) {
              Object.defineProperty(document, "hidden", {configurable: true, value: hidden});
              document.dispatchEvent(new Event("visibilitychange"));
            }
          });
          assert.equal(await englishHistory.textContent(), "");
          assert.equal(visibilityReads, 1);
          await historyButton.click();
          await poll(() => visibilityReads === 2, "explicit repair history reopening starts a new read");
          await poll(() => historyButton.isDisabled(), "the replacement repair history read owns the button");
          const retiredReply = page.waitForResponse(response =>
            response.request().method() === "GET" && scopedHistory(new URL(response.url())));
          releaseHiddenHistory();
          assert.match(await (await retiredReply).text(), /Late private repair history/);
          assert.equal(await englishHistory.getByText("Late private repair history", {exact: true}).count(), 0);
          assert.equal(await historyButton.isDisabled(), true);
          releaseFreshHistory();
          await englishHistory.getByText("Historical source recovery recorded", {exact: true}).waitFor();
          await poll(() => historyButton.isEnabled(), "the replacement repair history read settled");
          assert.equal(await evidenceClocks.count(), 3);
          assert.equal(visibilityReads, 2);
        } finally {
          releaseHiddenHistory();
          releaseFreshHistory();
          await page.unroute(scopedHistory);
        }
        assert.equal(
          charger.commands.some((command) =>
            [
              "Reset",
              "ChangeAvailability",
              "SetVariables",
              "ChangeConfiguration",
              "RemoteStartTransaction",
              "RequestStartTransaction",
            ].includes(command.action),
          ),
          false,
        );
        await page.locator("#language").click();
        await panel
          .getByText("المصدر يبلغ عن الاتصال", { exact: true })
          .waitFor();
        assert.equal(
          await page.evaluate(
            () => document.documentElement.scrollWidth > innerWidth,
          ),
          false,
        );
        await repairs
          .getByRole("heading", { name: "أوامر الإصلاح", exact: true })
          .waitFor();
        for (const [key, , arabicPrefix] of evidenceLabels) {
          const event = closure.closure_evidence[key];
          await repairs
            .getByText(arabicPrefix + event.source_event_id, { exact: true })
            .waitFor();
          const clock = repairs.locator(`[data-repair-evidence-clock="${key}"][data-source-event-id="${event.source_event_id}"]`);
          const expected = await page.evaluate(
            (source) => window.EvStationTime.serverEventTime(source, "ar"),
            event.occurred_at,
          );
          assert.equal(await clock.textContent(), expected);
        }
        await charger.close();
        const offline = await poll(async () => {
          const r = await client.request(path);
          return r.source_online === false ? r : null;
        }, "source-backed disconnect");
        assert.equal(offline.commands_sent, false);
        await page.locator("#logout").click();
        await page.locator("#account [name=email]").waitFor();
        assert.equal(await ops.locator("[data-repair-orders]").count(), 0);
        if (process.env.EV_REPAIR_NATIVE === "1") {
          const dir = fs.mkdtempSync(
            pathUtil.join(os.tmpdir(), "ev-native-repair-"),
          );
          const input = pathUtil.join(dir, "fixture.json");
          fs.writeFileSync(
            input,
            JSON.stringify({
              ...f,
              owner: `canonical-owner-${run}@example.test`,
              customer: `canonical-customer-${run}@example.test`,
              password,
              alert_id: repairAlert.id,
              fixture_only: true,
            }),
            { mode: 0o600 },
          );
          try {
            await new Promise((resolve, reject) => {
              const child = spawn(
                "flutter",
                [
                  "test",
                  "test/live_charger_repairs_test.dart",
                  "--reporter",
                  "expanded",
                ],
                {
                  cwd: "apps/mobile",
                  stdio: "inherit",
                  env: { ...process.env, EV_NATIVE_REPAIR_FIXTURE: input },
                },
              );
              child.once("error", reject);
              child.once("exit", (code) =>
                code === 0
                  ? resolve()
                  : reject(Error("Native repair HTTP proof failed")),
              );
            });
          } finally {
            fs.rmSync(dir, { recursive: true, force: true });
          }
        }
        assert.deepEqual(errors, []);
      } finally {
        await browser.close();
      }
    } finally {
      await charger.close();
    }
    console.log(
      JSON.stringify({
        protocol: f.protocol,
        evidence: "SIMULATED_SOURCE",
        web_en_ar: true,
        fault_recovery: true,
        disconnect: true,
        commands_sent: false,
      }),
    );
  }
})().catch((e) => {
  console.error(e.message);
  process.exitCode = 1;
});
