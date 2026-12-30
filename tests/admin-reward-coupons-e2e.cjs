const { chromium } = require("playwright");
const { execFileSync } = require("node:child_process");
const { randomBytes, createHash } = require("node:crypto");
const assert = require("node:assert/strict");
const fs = require("node:fs");
async function verifyCouponRevocation(browser, afterWrite) {
  const context = await browser.newContext();
  const page = await context.newPage();
  const peer = await context.newPage();
  let receiveRefresh, releaseRefresh;
  const refreshStarted = new Promise(resolve => { receiveRefresh = resolve; });
  const heldRefresh = new Promise(resolve => { releaseRefresh = resolve; });
  let accountReads = 0, couponReads = 0, writes = 0;
  try {
    await context.route("https://coupon-revocation.example.test/**", async route => {
      const path = new URL(route.request().url()).pathname;
      if (path === "/peer") return route.fulfill({contentType: "text/html", body: "<title>Other tab</title>"});
      if (["/language-activation.js", "/admin-reward-coupons.js"].includes(path)) {
        return route.fulfill({contentType: "text/javascript",
          body: fs.readFileSync("services/business-api/public" + path, "utf8")});
      }
      if (path === "/api/regions") {
        return route.fulfill({json: {default_language: "en", revision: 2, enabled_languages: ["en", "ar"]}});
      }
      if (path === "/api/me") {
        accountReads++;
        return route.fulfill({json: {id: 9, role: "admin", auth_epoch: 4}});
      }
      if (path === "/api/commercial/coupons") {
        if (route.request().method() === "POST") {
          writes++;
          assert.equal(route.request().postDataJSON().code, "SYNTHETIC-PRIVATE-COUPON");
          return route.fulfill({status: 201, json: {coupon: {id: 1}}});
        }
        const ordinal = ++couponReads;
        if (ordinal > 1) {
          receiveRefresh();
          await heldRefresh;
        }
        return route.fulfill({json: {current_page: 1, last_page: 1, data: [{
          id: ordinal, reward_id: 5, claims: 0, claim_limit: 1,
          starts_at: "2026-12-30T01:00:00Z", ends_at: "2026-12-31T01:00:00Z",
        }]}});
      }
      if (path !== "/") return route.fulfill({status: 404});
      return route.fulfill({contentType: "text/html",
        body: fs.readFileSync("services/business-api/resources/views/reward-coupons.blade.php", "utf8")});
    });
    await peer.goto("https://coupon-revocation.example.test/peer");
    await page.goto("https://coupon-revocation.example.test/");
    const status = page.locator("#status");
    await status.filter({hasText: "Current records loaded."}).waitFor();
    await page.waitForFunction(() => !document.querySelector("#language option[value=ar]").disabled);
    await page.locator("#editor").evaluate(editor => { editor.open = true; });
    const code = page.locator("#coupon-form [name=code]");
    await code.fill("SYNTHETIC-PRIVATE-COUPON");
    if (afterWrite) {
      await page.locator("#coupon-form").evaluate(form => {
        form.dispatchEvent(new Event("submit", {bubbles: true, cancelable: true}));
      });
    } else {
      await page.locator("#refresh").click();
    }
    await refreshStarted;
    const readsAtRevocation = [accountReads, couponReads];
    await peer.evaluate(() => localStorage.setItem("ev.session.revoked", "synthetic-coupon-revocation"));
    await page.locator("#workspace").waitFor({state: "hidden", timeout: 3000});
    assert.equal(await code.inputValue(), "");
    assert.equal(await page.locator("#editor").evaluate(editor => editor.open), false);
    assert.equal(await status.textContent(), "Session unavailable. Return to the workspace to sign in.");
    await page.evaluate(() => EvLanguages.select("ar"));
    assert.equal(await page.locator("html").getAttribute("dir"), "rtl");
    assert.equal(await status.textContent(), "الجلسة غير متاحة. عُد لمساحة العمل لتسجيل الدخول.");
    const response = page.waitForResponse(r => r.request().method() === "GET" &&
      new URL(r.url()).pathname === "/api/commercial/coupons");
    releaseRefresh();
    await response;
    await page.evaluate(() => new Promise(resolve => requestAnimationFrame(() => requestAnimationFrame(resolve))));
    assert.equal(await page.locator("#workspace").isHidden(), true);
    assert.equal(await status.textContent(), "الجلسة غير متاحة. عُد لمساحة العمل لتسجيل الدخول.");
    assert.equal(await page.locator("#coupons article").count(), 0);
    assert.deepEqual([accountReads, couponReads], readsAtRevocation);
    assert.equal(writes, afterWrite ? 1 : 0);
  } finally {
    releaseRefresh();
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
      ["tests/Fixtures/coupon-admin-browser.php", run, password],
      { encoding: "utf8" },
    ),
  );
  assert(f.fixture_only);
  const browser = await chromium.launch({
    headless: true,
    executablePath: process.env.EV_CHROMIUM_PATH || "/usr/bin/chromium",
    args: ["--no-sandbox"],
  });
  let checks = 0;
  const errors = [];
  try {
    await verifyCouponRevocation(browser, false);
    await verifyCouponRevocation(browser, true);
    async function login(role) {
      const context = await browser.newContext(),
        page = await context.newPage();
      page.on("pageerror", (e) => errors.push(e.message));
      await page.goto(base);
      const csrf = await page
        .locator('meta[name="csrf-token"]')
        .getAttribute("content");
      const r = await context.request.post(base + "/api/login", {
        data: { email: f.users[role], password },
        headers: { "X-CSRF-TOKEN": csrf, Accept: "application/json" },
      });
      assert.equal(r.status(), 200);
      checks++;
      return { context, page };
    }
    const admin = await login("admin"),
      a = admin.page;
    await a.goto(base + "/admin/reward-coupons");
    await a.locator("#workspace").waitFor({ state: "visible" });
    await a.locator("#editor summary").click();
    await a.locator("#rewards-refresh").click();
    const card = a
      .locator("#rewards article")
      .filter({
        hasText: "<img src=x onerror=alert(1)> Synthetic coupon reward",
      })
      .first();
    await card
      .getByRole("button", { name: "Choose this reward", exact: true })
      .click();
    assert.equal(await a.locator("#rewards img").count(), 0);
    checks++;
    const form = a.locator("#coupon-form"),
      code = "SYNTHETIC-" + run.toUpperCase() + "-REWARD";
    await form.locator("[name=code]").fill(code);
    await form.locator("[name=claim_limit]").fill("2");
    await form.locator("[name=per_user_limit]").fill("1");
    // A real committed publication loses its response. Resolve only by the
    // actor-bound receipt, without reposting or manufacturing another coupon.
    let posts = 0,
      publicationKey;
    await a.route("**/api/commercial/coupons", async (route) => {
      if (route.request().method() === "POST") {
        posts++;
        publicationKey = route.request().postDataJSON().idempotency_key;
        const response = await route.fetch();
        assert.equal(response.status(), 201);
        assert(!(await response.text()).includes(code));
        await route.abort("failed");
      } else await route.continue();
    });
    await form
      .getByRole("button", { name: "Publish coupon", exact: true })
      .click();
    await a.locator("#status").filter({ hasText: "Request failed." }).waitFor();
    await form
      .getByRole("button", { name: "Find saved publication", exact: true })
      .click();
    await a.locator("#status").filter({ hasText: "Saved." }).waitFor();
    assert.equal(posts, 1);
    assert.equal(await form.locator("[name=code]").inputValue(), "");
    checks++;
    const csrf = await a
      .locator('meta[name="csrf-token"]')
      .getAttribute("content");
    const receipt = await admin.context.request.post(
      base + "/api/commercial/coupons/publication-receipt",
      {
        headers: { "X-CSRF-TOKEN": csrf, Accept: "application/json" },
        data: { idempotency_key: publicationKey },
      },
    );
    assert.equal(receipt.status(), 200);
    const coupon = (await receipt.json()).coupon;
    assert(coupon.id > 0);
    checks++;
    const customer = await login("customer"),
      c = customer.page;
    await c.goto(base);
    const customerCsrf = await c
      .locator('meta[name="csrf-token"]')
      .getAttribute("content");
    const key = randomBytes(24).toString("hex");
    const payload = { code, idempotency_key: key };
    const claim = await customer.context.request.post(
      base + "/api/commercial/coupons/claim",
      {
        headers: { "X-CSRF-TOKEN": customerCsrf, Accept: "application/json" },
        data: payload,
      },
    );
    assert.equal(claim.status(), 200);
    const body = (await claim.json()).claim;
    assert.equal(body.points_cost, 0);
    assert.equal(body.cash_value, false);
    assert.equal(body.status, "pending");
    assert.equal(body.delivery_verified, false);
    checks++;
    const hash = (s) => createHash("sha256").update(s).digest("hex");
    const me = await customer.context.request.get(base + "/api/me");
    const user = (await me.json()).id;
    assert.equal(
      body.request_binding,
      hash(hash(code) + ":" + hash("coupon-claim:" + user + ":" + key)),
    );
    checks++;
    const published = a
      .locator("#coupons article")
      .filter({ hasText: `#${coupon.id}` });
    await published
      .locator("textarea")
      .fill("Synthetic audited stop of new claims");
    await published
      .getByRole("button", { name: "Stop new claims", exact: true })
      .click();
    await a
      .locator("#coupons")
      .getByText("Revoked", { exact: true })
      .first()
      .waitFor();
    checks++;
    const retry = await customer.context.request.post(
      base + "/api/commercial/coupons/claim",
      {
        headers: { "X-CSRF-TOKEN": customerCsrf, Accept: "application/json" },
        data: payload,
      },
    );
    assert.equal(retry.status(), 200);
    assert.equal((await retry.json()).claim.id, body.id);
    checks++;
    const denied = await customer.context.request.post(
      base + "/api/commercial/coupons/claim",
      {
        headers: { "X-CSRF-TOKEN": customerCsrf, Accept: "application/json" },
        data: { code, idempotency_key: "new-" + key },
      },
    );
    assert.equal(denied.status(), 409);
    checks++;
    await a.locator("#language").selectOption("ar");
    await a.locator("#workspace").waitFor({ state: "visible" });
    assert.equal(await a.locator("html").getAttribute("dir"), "rtl");
    await a.locator("#theme-choice").selectOption("dark");
    await a.setViewportSize({ width: 390, height: 844 });
    assert(
      await a.evaluate(
        () => document.documentElement.scrollWidth <= innerWidth,
      ),
    );
    checks++;
    fs.mkdirSync("artifacts/operational-browser/reward-coupons", {
      recursive: true,
    });
    await a.screenshot({
      path: "artifacts/operational-browser/reward-coupons/ar-dark-mobile.png",
      fullPage: true,
    });
    const forbidden = await customer.context.request.get(
      base + "/admin/reward-coupons",
    );
    assert.equal(forbidden.status(), 403);
    checks++;
    assert.deepEqual(errors, []);
    console.log(
      `Admin coupon actual-Laravel browser: ${checks} checks passed (private publication recovery, canonical noncash claim, revocation, request binding, EN/AR/RTL/theme/mobile, authority).`,
    );
  } finally {
    await browser.close();
  }
})().catch((e) => {
  console.error(e);
  process.exitCode = 1;
});
