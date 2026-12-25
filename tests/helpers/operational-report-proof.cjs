const assert = require("node:assert/strict");
const { chromium } = require("playwright");
const { spawn } = require("node:child_process");
const fs = require("node:fs"),
  os = require("node:os"),
  path = require("node:path");
module.exports = async function (fixture, clients) {
  const reportPath = `vendor-ops/companies/${fixture.company_id}/operational-analytics`;
  const report = await clients.vendor.request(reportPath);
  assert.equal(report.evidence, "SIMULATED_SOURCE");
  assert.equal(report.physical_uptime_verified, false);
  assert.equal(report.physical_site_demand_verified, false);
  for (const site of report.sites) {
    assert(
      site.maximum_observed_site_interval_average_w === null ||
        Number.isSafeInteger(site.maximum_observed_site_interval_average_w),
    );
    assert(Number.isSafeInteger(site.demand_observed_seconds));
    assert(Number.isSafeInteger(site.demand_ambiguous_evse_seconds));
    assert.equal(site.possible_connector_seconds, site.mapped_connectors * report.window_seconds);
    assert.equal(site.possible_evse_seconds, site.mapped_evses * report.window_seconds);
    assert.equal(site.reported_downtime_seconds, site.reported_fault_seconds + site.reported_non_fault_unavailable_seconds);
    assert.equal(site.other_known_status_seconds + site.reported_downtime_seconds, site.status_known_seconds);
  }
  assert.equal(report.billing_authority, false);
  assert.equal(report.sites.length, 2);
  assert(
    report.sites.every(
      (s) =>
        s.source_completed === 1 &&
        s.completed_energy_wh > 0 &&
        s.observed_busy_seconds > 0,
    ),
  );
  assert.equal(
    report.invoice_facts.reduce((n, x) => n + x.invoices, 0),
    2,
  );
  const admin = await clients.admin.request(reportPath);
  assert.deepEqual(
    admin.sites.map((s) => s.completed_energy_wh),
    report.sites.map((s) => s.completed_energy_wh),
  );
  await assert.rejects(clients.customer.request(reportPath), /failed \(404\)/);
  const browser = await chromium.launch({
    headless: true,
    executablePath: process.env.EV_CHROMIUM_PATH || undefined,
    args: ["--no-sandbox"],
  });
  try {
    const context = await browser.newContext({
      viewport: { width: 390, height: 844 },
    });
    const page = await context.newPage(),
      errors = [];
    page.on("pageerror", (e) => errors.push(e.message));
    const failedReads = [];
    page.on("response", (response) => {
      const pathname = new URL(response.url()).pathname;
      if (
        response.request().method() === "GET" &&
        response.status() >= 400 &&
        [
          "/api/vendor-ops/companies",
          "/api/support",
          "/api/regions",
          "/api/me",
        ].some((path) => pathname === path || pathname.startsWith(path + "/"))
      ) {
        failedReads.push({ path: pathname, status: response.status() });
        if (failedReads.length > 12) failedReads.shift();
      }
    });
    await page.goto(clients.vendor.base);
    // Logout must exercise a separate browser session, never revoke the CLI
    // vendor session needed by the following source-review assertions.
    await page
      .locator("#account [name=email]")
      .fill(fixture.accounts.vendor.email);
    await page
      .locator("#account [name=password]")
      .fill(fixture.accounts.vendor.password);
    const login = page.waitForResponse(
      (r) =>
        new URL(r.url()).pathname === "/api/login" &&
        r.request().method() === "POST",
    );
    await page.locator("button[value=login]").click();
    assert.equal((await login).status(), 200);

    const ops = page.locator("#vendor-operations");
    try {
      await ops
        .locator("article")
        .filter({
          has: page.getByRole("heading", {
            name: `Synthetic charging lab ${fixture.run}`,
            exact: true,
          }),
        })
        .first()
        .getByRole("button", { name: "Open company", exact: true })
        .click();
    } catch (error) {
      throw new Error(
        error.message +
          "\nCompany bootstrap failed reads (paths/status only): " +
          JSON.stringify(failedReads),
      );
    }
    await ops
      .getByRole("button", {
        name: "Charging operational analytics",
        exact: true,
      })
      .click();
    const panel = ops.locator("[data-operational-analytics]");
    await panel
      .getByText(/Operational metric: Completed energy/)
      .first()
      .waitFor();
    const csvLink = panel.getByRole("link", {
      name: "Download report CSV",
      exact: true,
    });
    const csv = await context.request.get(
      new URL(await csvLink.getAttribute("href"), clients.vendor.base).href,
    );
    assert.equal(csv.status(), 200);
    assert((await csv.text()).includes("completed_energy_wh"));
    assert((csv.headers()["cache-control"] || "").includes("no-store"));
    const pdf = await context.request.get(
      clients.vendor.base +
        (await panel
          .getByRole("link", { name: "Download report PDF", exact: true })
          .getAttribute("href")),
    );
    assert.equal(pdf.status(), 200);
    assert((await pdf.body()).subarray(0, 5).equals(Buffer.from("%PDF-")));
    const reportUrl = (url) => url.pathname === "/api/" + reportPath;
    const apply = panel.getByRole("button", { name: "Apply and refresh", exact: true });
    const siteFilter = panel.locator("[name=operational_site_id]");
    await siteFilter.fill(String(report.sites[0].site_id));
    assert.equal(await panel.locator("article").count(), report.sites.length);
    for (const href of await panel.locator("a").evaluateAll(links => links.map(link => link.href))) {
      assert.equal(new URL(href).searchParams.has("site_id"), false);
    }
    assert.equal(await panel.locator("a").count(), 2);
    // Hold the response at the fetch boundary, not a Playwright Route:
    // aborting the browser request can dispose a Route before fulfill().
    await page.evaluate((reportPathname) => {
      const original = window.fetch;
      let release;
      const gate = new Promise(resolve => { release = resolve; });
      const state = { entered: false, finished: false, release, original };
      window.__operationalReportGate = state;
      window.fetch = async function (...args) {
        const url = new URL(typeof args[0] === "string" ? args[0] : args[0].url || String(args[0]), location.href);
        if (!state.entered && url.pathname === reportPathname) {
          state.entered = true;
          try {
            const response = await original.apply(this, args);
            await gate;
            return response;
          } finally {
            state.finished = true;
          }
        }
        return original.apply(this, args);
      };
    }, "/api/" + reportPath);
    try {
      await siteFilter.fill("");
      await Promise.all([page.waitForRequest(request => reportUrl(new URL(request.url())) && request.method() === "GET"), apply.click()]);
      await page.waitForFunction(() => window.__operationalReportGate.entered);
      await siteFilter.fill(String(report.sites[1].site_id));
      assert.equal(await apply.isEnabled(), true);
      assert.equal(await panel.locator("article, a").count(), 0);
    } finally {
      await page.evaluate(() => {
        const state = window.__operationalReportGate;
        window.fetch = state.original;
        state.release();
      });
      await page.waitForFunction(() => window.__operationalReportGate.finished);
      await page.evaluate(() => { delete window.__operationalReportGate; });
    }
    assert.equal(await panel.locator("article, a").count(), 0);
    await siteFilter.fill("");
    const unavailable = panel.getByText("Operational report unavailable. Apply filters to retry.", { exact: true });
    const forge = async (mutate) => {
      const handler = async (route) => {
        const response = await route.fetch();
        assert.equal(response.status(), 200);
        const data = await response.json();
        mutate(data);
        await route.fulfill({ response, json: data });
      };
      await page.route(reportUrl, handler);
      try {
        await apply.click();
        await unavailable.waitFor();
        assert.equal(await csvLink.count(), 0);
        assert.equal(await panel.getByRole("link", { name: "Download report PDF", exact: true }).count(), 0);
        assert.equal(await panel.getByText(/Operational metric: Completed energy/).count(), 0);
      } finally {
        await page.unroute(reportUrl, handler);
      }
    };
    // Laravel emits one nonempty rollup per simulated currency and precision.
    await forge((data) => { data.invoice_facts.push({ ...data.invoice_facts[0] }); });
    await forge((data) => { data.invoice_facts[0].invoices = 0; });
    await forge((data) => { data.invoice_facts[0].vendor_allocated_minor = -1; });
    await forge((data) => { data.invoice_facts[0].invoiced_minor = -1; });
    await forge((data) => { data.invoice_facts[0].currency = ["AED"]; });
    // Even internally balanced coverage must agree with mapped equipment.
    await forge((data) => {
      data.sites[0].possible_connector_seconds++;
      data.sites[0].status_unknown_seconds++;
    });
    const legacyStatus = async (route) => {
      const response = await route.fetch();
      assert.equal(response.status(), 200);
      const data = await response.json();
      for (const site of data.sites) {
        site.reported_downtime_seconds = site.reported_fault_seconds;
        site.other_known_status_seconds = site.status_known_seconds - site.reported_fault_seconds;
        delete site.reported_non_fault_unavailable_seconds;
      }
      await route.fulfill({ response, json: data });
    };
    await page.route(reportUrl, legacyStatus);
    try {
      await apply.click();
      await panel.getByText(/Reported unavailable seconds without a fault — Unknown/).first().waitFor();
      assert.equal(await csvLink.count(), 1);
    } finally {
      await page.unroute(reportUrl, legacyStatus);
    }
    await forge((data) => {
      data.sites[0].reported_non_fault_unavailable_seconds = null;
    });
    await panel.locator("[name=operational_site_id]").fill(String(report.sites[0].site_id));
    // A real response for the selected site must not be replaced with another site.
    await forge((data) => { data.sites[0].site_id = report.sites[1].site_id; });
    await panel.locator("[name=operational_site_id]").fill("");
    await apply.click();
    await panel.getByText(/Operational metric: Completed energy/).first().waitFor();
    const prior = await csvLink.getAttribute("href");
    await siteFilter.fill("999999");
    assert.equal(await csvLink.getAttribute("href"), prior);
    assert.equal(await panel.locator("a").count(), 2);
    await siteFilter.fill("");
    await apply.click();
    await csvLink.waitFor();
    await panel.locator("form").evaluate((form) => form.reset());
    assert.equal(await panel.locator("article, a").count(), 0);
    await apply.click();
    await csvLink.waitFor();
    await page.locator("#language").click();
    await panel
      .getByText(/مقياس التشغيل: الطاقة المكتملة/)
      .first()
      .waitFor();
    assert.equal(
      await page.evaluate(
        () => document.documentElement.scrollWidth > innerWidth,
      ),
      false,
    );
    await page.locator("#logout").click();
    await page.locator("#account [name=email]").waitFor();
    assert.equal(await ops.locator("[data-operational-analytics]").count(), 0);
    assert.deepEqual(errors, []);
    assert.equal(
      (await clients.vendor.request(reportPath)).evidence,
      "SIMULATED_SOURCE",
      "Browser logout must not invalidate the independent CLI vendor session",
    );
  } finally {
    await browser.close();
  }
  if (process.env.EV_OPERATIONAL_NATIVE === "1") {
    const dir = fs.mkdtempSync(
        path.join(os.tmpdir(), "ev-operational-native-"),
      ),
      input = path.join(dir, "fixture.json");
    fs.writeFileSync(
      input,
      JSON.stringify({
        fixture_only: true,
        company_id: fixture.company_id,
        accounts: fixture.accounts,
      }),
      { mode: 0o600 },
    );
    try {
      await new Promise((resolve, reject) => {
        const child = spawn(
          "flutter",
          [
            "test",
            "test/live_operational_analytics_test.dart",
            "--reporter",
            "expanded",
          ],
          {
            cwd: "apps/mobile",
            stdio: "inherit",
            env: { ...process.env, EV_NATIVE_OPERATIONAL_FIXTURE: input },
          },
        );
        child.once("error", reject);
        child.once("exit", (code) =>
          code === 0
            ? resolve()
            : reject(Error("Native operational analytics proof failed")),
        );
      });
    } finally {
      fs.rmSync(dir, { recursive: true, force: true });
    }
  }
  console.log(
    "PASS: actual dual-protocol charging -> operational energy/utilization/invoice reporting, scoped web CSV/PDF, Arabic phone layout and logout privacy.",
  );
};
