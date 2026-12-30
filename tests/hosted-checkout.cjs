// Actual Laravel canonical checkout journeys; local mock is explicitly not PSP acceptance.
const { chromium } = require("playwright"),
  { execFileSync } = require("node:child_process"),
  { randomBytes } = require("node:crypto"),
  fs = require("node:fs"),
  assert = require("node:assert/strict");
async function verifyReturnLocale(browser) {
  const context = await browser.newContext();
  const page = await context.newPage();
  const origin = "https://hosted-return-locale.example.test";
  const reference = "00000000-0000-4000-8000-000000000001";
  const assets = new Set(["/language-activation.js", "/hosted-return.js"]);
  const view = fs.readFileSync(
    "services/business-api/resources/views/payments/hosted-return.blade.php", "utf8"
  ).replace(/\{\{ \$checkoutFamily \?\? 'invoice' \}\}/, "invoice")
    .replace(/@isset\(\$simulationCheckout\)[\s\S]*?@endisset/, "");
  let revision = 1, arabic = true, reads = 0;
  const methods = [];
  let release;
  const held = new Promise(resolve => { release = resolve; });
  let startRetired, startReplacement, releaseRetired, releaseReplacement;
  const retiredStarted = new Promise(resolve => { startRetired = resolve; });
  const replacementStarted = new Promise(resolve => { startReplacement = resolve; });
  const retiredResponse = new Promise(resolve => { releaseRetired = resolve; });
  const replacementResponse = new Promise(resolve => { releaseReplacement = resolve; });
  try {
    await page.addInitScript(() => {
      const originalFetch = window.fetch.bind(window);
      window.fetch = (url, options) => {
        // Model a transport finishing asynchronously despite local cancellation.
        if (typeof url === "string" && url.startsWith("/api/commercial/hosted-checkouts/")) {
          return originalFetch(url, {...options, signal: undefined});
        }
        return originalFetch(url, options);
      };
    });
    await context.route(origin + "/**", async route => {
      const path = new URL(route.request().url()).pathname;
      if (assets.has(path)) return route.fulfill({
        contentType: "text/javascript",
        body: fs.readFileSync("services/business-api/public" + path, "utf8"),
      });
      if (path === "/api/regions") return route.fulfill({json: {
        default_language: "en", revision, enabled_languages: arabic ? ["en", "ar"] : ["en"],
      }});
      if (path === "/payments/hosted-return")
        return route.fulfill({contentType: "text/html", body: view});
      if (!path.startsWith("/api/commercial/hosted-checkouts/"))
        return route.fulfill({status: 404, body: ""});
      const method = route.request().method();
      methods.push(method);
      if (method !== "GET") return route.fulfill({status: 405, body: ""});
      if (++reads === 2) {
        await held;
        return route.fulfill({status: 409, json: {}});
      }
      if (reads === 3) {
        startRetired();
        await retiredResponse;
      } else if (reads === 4) {
        startReplacement();
        await replacementResponse;
      }
      return route.fulfill({json: {
        id: 7, scope: "charging", status: "open", can_inspect: true,
        amount_minor: 250, currency: "AED", minor_units: 2,
        external_provider_verified: false, real_money_moved: false,
        evidence: "SYNTHETIC",
      }});
    });
    const status = page.locator("#return-status");
    const language = page.locator("#return-language");
    await page.goto(origin + "/payments/hosted-return");
    await language.waitFor();
    assert.match(await status.textContent(), /^No valid original checkout reference/);
    await language.click();
    assert.match(await status.textContent(), /^لا يوجد مرجع دفع أصلي صالح/);
    assert.equal(await page.locator("html").getAttribute("dir"), "rtl");
    await language.click();
    assert.match(await status.textContent(), /^No valid original checkout reference/);
    assert.equal(reads, 0);

    await page.goto(origin + "/payments/hosted-return?hosted_reference=" + reference);
    await language.waitFor();
    await page.getByText("AED 2.50", {exact: true}).waitFor();
    const inspect = page.locator("#return-inspect");
    assert.equal(await inspect.isEnabled(), true);
    await page.locator("#return-refresh").click();
    assert.equal(await status.textContent(), "Checking authoritative source…");
    await page.evaluate(() => EvLanguages.select("ar"));
    assert.equal(await status.textContent(), "جار التحقق من المصدر…");
    assert.equal(await inspect.isDisabled(), true);
    assert.equal(await page.locator("html").getAttribute("dir"), "rtl");
    revision++;
    arabic = false;
    await page.evaluate(() => EvLanguages.refresh({force: true}));
    assert.equal(await status.textContent(), "Checking authoritative source…");
    assert.equal(await inspect.isDisabled(), true);
    assert.equal(await language.isHidden(), true);
    assert.equal(await page.locator("html").getAttribute("dir"), "ltr");
    release();
    await status.getByText("Could not confirm the original payment", {exact: false}).waitFor();
    revision++;
    arabic = true;
    await page.evaluate(() => EvLanguages.refresh({force: true}));
    assert.match(await status.textContent(), /^تعذر تأكيد الدفع الأصلي/);
    assert.equal(await page.locator("#return-source").textContent(), "");
    assert.equal(await inspect.isDisabled(), true);
    await inspect.evaluate(button => button.onclick());
    assert.deepEqual(methods, ["GET", "GET"]);

    const refresh = page.locator("#return-refresh");
    await page.evaluate(() => {
      window.retiredRefresh = document.getElementById("return-refresh").onclick();
    });
    await retiredStarted;
    await page.evaluate(() => {
      Object.defineProperty(document, "hidden", {configurable: true, value: true});
      document.dispatchEvent(new Event("visibilitychange"));
      delete document.hidden;
      document.dispatchEvent(new Event("visibilitychange"));
    });
    await replacementStarted;
    releaseRetired();
    await page.evaluate(() => window.retiredRefresh);
    assert.equal(await refresh.isDisabled(), true);
    assert.equal(await inspect.isDisabled(), true);
    await refresh.evaluate(button => button.onclick());
    assert.deepEqual(methods, ["GET", "GET", "GET", "GET"]);
    releaseReplacement();
    await page.getByText("AED 2.50", {exact: true}).waitFor();
    assert.equal(await inspect.isEnabled(), true);
  } finally {
    release();
    releaseRetired();
    releaseReplacement();
    await context.close();
  }
}

(async () => {
  const base = process.env.EV_TEST_URL || "http://127.0.0.1:8000";
  assert(["127.0.0.1", "localhost"].includes(new URL(base).hostname));
  const run = randomBytes(4).toString("hex"),
    password = randomBytes(24).toString("hex") + "aA9!";
  const f = JSON.parse(
    execFileSync(
      "./scripts/php",
      ["tests/Fixtures/hosted-browser.php", run, password],
      { encoding: "utf8" },
    ),
  );
  assert.equal(f.fixture_only, true);
  const browser = await chromium.launch({
    headless: true,
    executablePath: process.env.EV_CHROMIUM_PATH || undefined,
    args: ["--no-sandbox"],
  });
  const errors = [];
  fs.mkdirSync("artifacts/hosted-checkout/screenshots", { recursive: true });
  try {
    await verifyReturnLocale(browser);
    async function login(role, finance = true) {
      const c = await browser.newContext(),
        p = await c.newPage();
      p.setDefaultTimeout(20000);
      p.on("pageerror", (e) => errors.push(e.message));
      p.on("response", (r) => {
        if (r.status() >= 500)
          console.error("API failure", r.status(), r.url());
      });
      await p.goto(base);
      await p.locator("#account [name=email]").fill(f[role]);
      await p.locator("#account [name=password]").fill(password);
      const response = p.waitForResponse(
        (r) =>
          r.url().endsWith("/api/login") && r.request().method() === "POST",
      );
      await p.locator("button[value=login]").click();
      let r = await response;
      if (r.status() === 429) {
        const delay = Number(r.headers()["retry-after"]);
        assert(Number.isInteger(delay) && delay >= 1 && delay <= 60);
        for (let left = (delay + 1) * 1000; left > 0; left -= 30000)
          await p.waitForTimeout(Math.min(30000, left));
        const retry = p.waitForResponse(
          (r) =>
            r.url().endsWith("/api/login") && r.request().method() === "POST",
        );
        await p.locator("button[value=login]").click();
        r = await retry;
      }
      assert.equal(r.status(), 200);
      if (finance) {
        await p.locator('a[href="#commercial-finance"]').click();
        await p
          .getByRole("button", {
            name: "Hosted checkout & recovery",
            exact: true,
          })
          .waitFor();
      }
      return p;
    }
    async function api(p, path, method = "GET", body) {
      return p.evaluate(
        async ({ path, method, body }) => {
          const token =
            method === "GET"
              ? null
              : (
                  await (
                    await fetch("/api/csrf", {
                      headers: { Accept: "application/json" },
                    })
                  ).json()
                ).token;
          const r = await fetch("/api/" + path, {
            method,
            headers: {
              Accept: "application/json",
              "Content-Type": "application/json",
              "X-CSRF-TOKEN":
                token ||
                document.querySelector("meta[name=csrf-token]").content,
            },
            body: body ? JSON.stringify(body) : undefined,
          });
          return { status: r.status, data: await r.json() };
        },
        { path, method, body },
      );
    }
    const customer = await login("customer");
    await customer
      .getByRole("button", { name: "Secure hosted checkout", exact: true })
      .click();
    let panel = customer.locator("[data-hosted-checkout]");
    await panel.getByRole("checkbox").check();
    let resolveLost, rejectLost;
    const committed = new Promise((resolve, reject) => {
      resolveLost = resolve;
      rejectLost = reject;
    });
    await customer.route(
      "**/api/commercial/hosted-checkouts",
      async (route) => {
        if (route.request().method() !== "POST") return route.continue();
        try {
          const response = await route.fetch();
          assert.equal(response.status(), 201);
          const result = {
            checkout: (await response.json()).checkout,
            key: route.request().postDataJSON().idempotency_key,
          };
          await route.abort("failed");
          resolveLost(result);
        } catch (error) {
          rejectLost(error);
          await route.abort("failed");
        }
      },
    );
    await panel
      .getByRole("button", {
        name: "Create or recover original hosted checkout",
        exact: true,
      })
      .click();
    let lost;
    const lostTimeout = setTimeout(
      () =>
        rejectLost(
          new Error(
            "Hosted creation did not reach the backend within 20 seconds",
          ),
        ),
      20000,
    );
    try {
      lost = await committed;
    } finally {
      clearTimeout(lostTimeout);
    }
    const h = lost.checkout,
      originalKey = lost.key;
    await customer.unroute("**/api/commercial/hosted-checkouts");
    await panel
      .getByText("Payment was not confirmed.", { exact: false })
      .waitFor();
    assert.equal(await panel.locator("[data-hosted-id]").count(), 0);
    assert.equal(h.amount_minor, 1050);
    assert.equal(h.status, "open");
    assert.equal(h.evidence, "MOCK_HOSTED");
    assert.equal(h.real_money_moved, false);
    console.log(
      "Respecting unchanged platform request window before reload recovery.",
    );
    for (let left = 61000; left > 0; left -= 30000)
      await customer.waitForTimeout(Math.min(30000, left));
    await customer.reload();
    await customer.locator('a[href="#commercial-finance"]').click();
    await customer
      .getByRole("button", { name: "Secure hosted checkout", exact: true })
      .click();
    panel = customer.locator("[data-hosted-checkout]");
    await panel.getByRole("checkbox").check();
    const replay = customer.waitForResponse(
      (r) =>
        r.url().endsWith("/api/commercial/hosted-checkouts") &&
        r.request().method() === "POST",
    );
    await panel
      .getByRole("button", {
        name: "Create or recover original hosted checkout",
        exact: true,
      })
      .click();
    const replayed = await replay;
    assert.equal((await replayed.json()).checkout.id, h.id);
    assert.equal(
      replayed.request().postDataJSON().idempotency_key,
      originalKey,
    );
    const popup = customer.waitForEvent("popup");
    await panel
      .getByRole("link", {
        name: "Open clearly labeled local simulation",
        exact: true,
      })
      .click();
    const sim = await popup;
    await sim.waitForLoadState();
    await sim.locator("#return-consent").check();
    await sim.locator("#return-simulate").click();
    await sim.locator("#return-capture:not([hidden])").waitFor();
    assert.equal(
      (await api(customer, `finance/invoices/${f.invoice}`)).data.paid_minor,
      0,
    );
    sim.on("dialog", (d) => d.accept());
    await sim.locator("#return-capture").click();
    await sim
      .getByText("Captured in TEST accounting", { exact: true })
      .waitFor();
    const paid = await api(customer, `finance/invoices/${f.invoice}`);
    assert.equal(paid.data.paid_minor, 1050);
    assert.equal(paid.data.ledger_balanced, true);
    const replayCapture = await api(
      customer,
      `commercial/hosted-checkouts/${h.id}/capture`,
      "POST",
      {},
    );
    assert.equal(replayCapture.status, 200);
    assert.equal(
      (await api(customer, `finance/invoices/${f.invoice}`)).data.paid_minor,
      1050,
    );
    const ret = await customer.context().newPage();
    const returnPageResponse = await ret.goto(
      base +
        "/payments/hosted-return?hosted_reference=" +
        h.reference +
        "&success=paid",
    );
    assert.equal(returnPageResponse.status(), 200);
    const returnHeaders = returnPageResponse.headers();
    assert(returnHeaders["content-security-policy"].includes("base-uri 'none'"));
    assert(returnHeaders["content-security-policy"].includes("frame-ancestors 'none'"));
    assert.equal(returnHeaders["referrer-policy"], "no-referrer");
    assert.match(returnHeaders["cache-control"], /no-store/);
    assert.equal(returnHeaders["x-frame-options"], "DENY");
    await ret
      .getByText("Captured in TEST accounting", { exact: true })
      .waitFor();
    assert(!ret.url().includes("success="));
    assert.equal(
      new URL(ret.url()).searchParams.get("hosted_reference"),
      h.reference,
    );
    await ret.reload();
    await ret
      .getByText("Captured in TEST accounting", { exact: true })
      .waitFor();
    for (const width of [390, 768, 1440])
      for (const theme of ["light", "dark"]) {
        await ret.setViewportSize({ width, height: 950 });
        await ret.locator("#theme-choice").selectOption(theme);
        assert(
          await ret.evaluate(
            () => document.documentElement.scrollWidth <= innerWidth + 1,
          ),
        );
        await ret.screenshot({
          path: `artifacts/hosted-checkout/screenshots/return-${theme}-${width}.png`,
        });
      }
    await ret.locator("#return-language").click();
    assert.equal(await ret.locator("html").getAttribute("dir"), "rtl");
    await ret.setViewportSize({ width: 390, height: 950 });
    for (const theme of ["light", "dark"]) {
      await ret.locator("#theme-choice").selectOption(theme);
      assert(
        await ret.evaluate(
          () => document.documentElement.scrollWidth <= innerWidth + 1,
        ),
      );
      await ret.screenshot({
        path: `artifacts/hosted-checkout/screenshots/return-ar-${theme}-390.png`,
      });
    }
    await ret.close();
    await sim.close();
    console.log(
      "Respecting unchanged platform request window before subscription journey.",
    );
    for (let left = 61000; left > 0; left -= 30000)
      await customer.waitForTimeout(Math.min(30000, left));
    await customer.evaluate(() => localStorage.setItem("creabiz.locale", "en"));
    await customer.reload();
    await customer.locator('a[href="#commercial-finance"]').click();
    await customer
      .getByRole("button", { name: "Manage subscription", exact: true })
      .click();
    await customer
      .getByRole("button", { name: "Hosted subscription payment", exact: true })
      .click();
    panel = customer.locator("[data-hosted-checkout]");
    await panel.getByRole("checkbox").check();
    const subscriptionCreate = customer.waitForResponse(
      (r) =>
        r.url().endsWith("/api/commercial/hosted-checkouts") &&
        r.request().method() === "POST",
    );
    await panel
      .getByRole("button", {
        name: "Create or recover original hosted checkout",
        exact: true,
      })
      .click();
    const sh = (await (await subscriptionCreate).json()).checkout;
    assert.equal(sh.scope, "subscription");
    assert.equal(sh.subscription_id, f.subscription);
    assert.equal(
      (
        await api(
          customer,
          `commercial/hosted-checkouts/${sh.id}/simulate`,
          "POST",
          { consent: true, outcome: "authorized" },
        )
      ).status,
      200,
    );
    assert.equal(
      (
        await api(
          customer,
          `commercial/hosted-checkouts/${sh.id}/capture`,
          "POST",
          {},
        )
      ).status,
      200,
    );
    assert.equal(
      (await api(customer, `commercial/subscriptions/${f.subscription}`)).data
        .entitlements_active,
      true,
    );
    const vendor = await login("vendor");
    await vendor
      .getByRole("button", { name: "Manage subscription", exact: true })
      .click();
    await vendor
      .getByRole("button", { name: "Hosted subscription payment", exact: true })
      .click();
    const vendorPanel = vendor.locator("[data-hosted-checkout]");
    await vendorPanel.getByRole("checkbox").check();
    const vendorCreation = vendor.waitForResponse(
      (r) =>
        r.url().endsWith("/api/commercial/hosted-checkouts") &&
        r.request().method() === "POST",
    );
    await vendorPanel
      .getByRole("button", {
        name: "Create or recover original hosted checkout",
        exact: true,
      })
      .click();
    const vh = (await (await vendorCreation).json()).checkout;
    assert.equal(vh.scope, "subscription");
    assert.equal(vh.subscription_id, f.vendor_subscription);
    // Actual provider expiry is rendered from the canonical source, in both
    // languages, rather than exposing the raw timestamp or device timezone.
    const expiry = vendorPanel.locator("[data-hosted-expiry]");
    await expiry.waitFor();
    const expectedExpiry = await vendor.evaluate(value =>
      "Provider session expiry: " + window.EvStationTime.serverEventTime(value, "en"), vh.expires_at);
    assert.equal(await expiry.textContent(), expectedExpiry);
    await vendor.locator("#language").click();
    assert.equal(await expiry.textContent(), await vendor.evaluate(value =>
      "انتهاء جلسة المزود: " + window.EvStationTime.serverEventTime(value, "ar"), vh.expires_at));
    await vendor.locator("#language").click();
    // Creating a checkout refreshes the history list. That independent read
    // must not retire the current detail or require a second selection.
    await vendor.waitForFunction(() => {
      const panel = document.querySelector("[data-hosted-checkout]");
      return panel && !panel.hasAttribute("aria-busy");
    });
    const createdActivity = vendor.waitForResponse((r) => {
      const url = new URL(r.url());
      return url.pathname === `/api/commercial/hosted-checkouts/${vh.id}/events` &&
        url.searchParams.get("page") === "1" && r.request().method() === "GET";
    });
    await vendorPanel.getByRole("button", { name: "View checkout activity", exact: true }).click();
    assert.equal((await createdActivity).status(), 200);
    await vendorPanel.locator("[data-checkout-activity]").getByText("Checkout activity", { exact: true }).waitFor();
    assert.equal(
      (
        await api(
          vendor,
          `commercial/hosted-checkouts/${vh.id}/simulate`,
          "POST",
          { consent: true, outcome: "authorized" },
        )
      ).status,
      200,
    );
    await vendorPanel
      .getByRole("button", { name: "Refresh source status", exact: true })
      .click();
    vendor.on("dialog", (d) => d.accept());
    const vendorCapture = vendor.waitForResponse(
      (r) =>
        r.url().endsWith(`/api/commercial/hosted-checkouts/${vh.id}/capture`) &&
        r.request().method() === "POST",
    );
    await vendorPanel
      .getByRole("button", {
        name: "Confirm capture of authorized amount",
        exact: true,
      })
      .click();
    assert.equal((await vendorCapture).status(), 200);
    const activity = vendorPanel.locator("[data-checkout-activity]");
    await vendorPanel.getByRole("button", { name: "View checkout activity", exact: true }).click();
    await activity.getByText("Test capture recorded", { exact: true }).waitFor();
    // Malformed event pages cannot fabricate a timestamp or duplicate activity.
    const eventRoute = "**/api/commercial/hosted-checkouts/" + vh.id + "/events*";
    for (const defect of ["invalid-date", "missing-offset", "newline", "invalid-offset", "year-zero", "duplicate", "short-page", "wrong-page-size", "wrong-last-page", "ascending"]) {
      await vendor.route(eventRoute, (route) => {
        const row = {id: 1, hosted_checkout_id: vh.id, kind: "capture_observed",
          created_at: ({
            "invalid-date": "2026-02-30T04:30:00Z",
            "missing-offset": "2026-02-28T04:30:00",
            "newline": "2026-02-28T04:30:00Z\n",
            "invalid-offset": "2026-02-28T04:30:00+14:01",
            "year-zero": "0000-02-28T04:30:00Z",
          })[defect] ?? "2026-02-28 04:30:00.123456"};
        const data = defect === "duplicate" ? [row,row] : defect === "ascending" ? [row,{...row,id:2}] : [row];
        const total = defect === "short-page" ? 26 : data.length;
        return route.fulfill({json:{current_page:1,last_page:defect === "wrong-last-page" ? 2 : Math.max(1,Math.ceil(total/25)),per_page:defect === "wrong-page-size" ? 24 : 25,total,data}});
      });
      await activity.getByRole("button",{name:"Refresh activity",exact:true}).click();
      await activity.getByText("Could not load checkout activity.",{exact:true}).waitFor();
      assert.equal(await activity.getByText("Test capture recorded",{exact:true}).count(),0);
      await vendor.unroute(eventRoute);
    }
    await activity.getByRole("button",{name:"Refresh activity",exact:true}).click();
    await activity.getByText("Test capture recorded",{exact:true}).waitFor();
    // Explicit offsets and SQL UTC must describe the same localized event.
    for (const wire of ["2026-02-28T04:30:00.123456Z", "2026-02-28 04:30:00.123456",
      "2026-02-28T08:30:00.123456+04:00", "2026-02-27T23:30:00.123456-05:00"]) {
      await vendor.route(eventRoute, route => route.fulfill({json:{current_page:1,last_page:1,per_page:25,total:1,
        data:[{id:1,hosted_checkout_id:vh.id,kind:"capture_observed",created_at:wire}]}}));
      await activity.getByRole("button",{name:"Refresh activity",exact:true}).click();
      const clock = activity.locator("time");
      await clock.waitFor();
      assert.equal(await clock.getAttribute("datetime"), "2026-02-28T04:30:00.123Z");
      for (const lang of ["en","ar","en"]) {
        await vendor.evaluate(language => window.EvLocale.set(language),lang);
        const expected = await vendor.evaluate(({wire,lang})=>window.EvStationTime.serverEventTime(wire,lang),{wire,lang});
        assert.equal(await clock.textContent(),expected);
      }
      await vendor.unroute(eventRoute);
    }
    const held = [];
    await vendor.route(eventRoute, (route) => new Promise((resolve) => {
      held.push({route,resolve});
    }));
    const viewActivity = vendorPanel.getByRole("button", {name:"View checkout activity",exact:true});
    await viewActivity.click();
    for (let i=0; i<100 && held.length<1; i++) await new Promise(r=>setTimeout(r,20));
    assert.equal(held.length,1);
    await viewActivity.click();
    for (let i=0; i<100 && held.length<2; i++) await new Promise(r=>setTimeout(r,20));
    assert.equal(held.length,2);
    const eventPage = (kind) => ({current_page:1,last_page:1,per_page:25,total:1,data:[{id:1,hosted_checkout_id:vh.id,kind,created_at:"2026-02-28 04:30:00"}]});
    await held[1].route.fulfill({json:eventPage("capture_observed")}); held[1].resolve();
    await activity.getByText("Test capture recorded",{exact:true}).waitFor();
    await held[0].route.fulfill({json:eventPage("prepared")}); held[0].resolve();
    await vendor.evaluate(()=>new Promise(resolve=>requestAnimationFrame(()=>requestAnimationFrame(resolve))));
    assert.equal(await activity.getByText("Checkout prepared",{exact:true}).count(),0);
    assert.equal(await activity.getByRole("button",{name:"Refresh activity",exact:true}).count(),1);
    await vendor.unroute(eventRoute);
    await activity.getByRole("button",{name:"Refresh activity",exact:true}).click();
    await activity.getByText("Test capture recorded",{exact:true}).waitFor();
    await vendor.locator("#language").click();
    await activity.getByText("تم تسجيل تحصيل اختباري", { exact: true }).waitFor();
    await vendor.locator("#language").click();

    assert.equal(
      (await api(vendor, `commercial/subscriptions/${f.vendor_subscription}`))
        .data.entitlements_active,
      true,
    );
    assert.equal(
      (await api(vendor, `commercial/hosted-checkouts/${h.id}`)).status,
      200,
    );
    assert.equal(
      (await api(vendor, `commercial/hosted-checkouts/${h.id}`)).data.checkout
        .hosted_url,
      null,
    );
    assert.equal(
      (
        await api(
          vendor,
          `commercial/hosted-checkouts/${h.id}/capture`,
          "POST",
          {},
        )
      ).status,
      404,
    );
    const foreign = await login("foreign", false);
    assert.equal(
      (await api(foreign, `commercial/hosted-checkouts/${h.id}`)).status,
      404,
    );
    assert.equal(
      (await api(foreign, `commercial/hosted-checkouts/${h.id}/events?page=1`)).status,
      404,
    );
    assert.equal(
      (
        await api(
          foreign,
          `commercial/hosted-checkouts/by-reference/${h.reference}`,
        )
      ).status,
      404,
    );
    const guest = await browser.newPage();
    let posts = 0;
    guest.on("request", (r) => {
      if (r.method() === "POST") posts++;
    });
    await guest.goto(
      base +
        "/payments/hosted-return?hosted_reference=" +
        h.reference +
        "&success=paid",
    );
    await guest
      .getByText("Could not confirm the original payment.", { exact: false })
      .waitFor();
    assert.equal(posts, 0);
    assert.equal(await guest.locator("#return-source").innerText(), "");
    assert.equal(
      await guest
        .getByRole("link", { name: "Return to application", exact: true })
        .getAttribute("href"),
      "creabizev://payments/hosted-return",
    );
    assert.deepEqual(errors, []);
    console.log(
      "PASS actual Laravel hosted web: original identity reload/replay, explicit local mock authorization then canonical capture, no duplicate receipt, safe return query and private source, subscription activation, tenant/role controls, EN/AR RTL Light/Dark390/768/1440. No external PSP, 3DS or real-money acceptance.",
    );
  } catch (error) {
    console.error("Client errors:", JSON.stringify(errors));
    for (const c of browser.contexts())
      for (const p of c.pages())
        console.error(
          "Visible state:",
          await p.locator("html").getAttribute("lang"),
          (await p.locator("body").innerText()).slice(0, 6500),
        );
    throw error;
  } finally {
    await browser.close();
  }
})().catch((e) => {
  console.error(e.message);
  process.exitCode = 1;
});
