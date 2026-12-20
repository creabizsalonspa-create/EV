// Actual Laravel/browser evidence. All charging/payment identities and reward economics are synthetic.
const { chromium } = require("playwright");
const { execFileSync } = require("node:child_process");
const { randomBytes } = require("node:crypto");
const fs = require("node:fs");
const assert = require("node:assert/strict");
const { exerciseCoupons, verifyForeignCouponPrivacy } = require("./helpers/loyalty-coupons.cjs");
// Verify private history projection before exercising the connected browser.
function verifyHistoryContract(verify) {
  const expected = {id:42,user_id:9,reward_id:7,status:"pending"};
  const data = {redemption:{...expected},reward:{id:7,name:"Synthetic",name_ar:"اختبار"},
    events:[{id:1,redemption_id:42,actor_id:9,action:"requested",reason:"Synthetic request",created_at:"2026-11-29 00:00:00"}]};
  assert.equal(verify(data,expected),data);
  const complete = {...data,redemption:{...expected,status:"fulfilled"},
    events:[...data.events,{...data.events[0],id:2,actor_id:10,action:"fulfilled"}]};
  assert.equal(verify(complete,expected),complete);
  for (const invalid of [
    {...data,redemption:{...expected,user_id:10}},
    {...data,redemption:{...expected,reward_id:8},reward:{...data.reward,id:8}},
    {...data,events:[{...data.events[0],redemption_id:99}]},
    {...data,events:[]},
    {...data,events:[{...data.events[0],action:"fulfilled"}]},
    {...complete,events:[data.events[0],{...complete.events[1],id:1}]},
    {...complete,events:[data.events[0]]},
    {...data,events:[...data.events,{...data.events[0],id:2,action:"pending"}]},
    {...data,events:[{...data.events[0],reason:"x".repeat(256)}]},
    {...data,events:[{...data.events[0],actor_id:0}]},
  ]) assert.throws(()=>verify(invalid,expected),/Unreadable reward decision history/);
}

const historyContext = {window:{}};
require("node:vm").runInNewContext(fs.readFileSync("services/business-api/public/loyalty.js","utf8"),historyContext);
verifyHistoryContract(historyContext.verifyLoyaltyDecisionHistory);
(async () => {
  const base = process.env.EV_TEST_URL || "http://127.0.0.1:8000";
  assert(["localhost", "127.0.0.1"].includes(new URL(base).hostname));
  const run = randomBytes(4).toString("hex"),
    password = randomBytes(24).toString("hex") + "aA9!";
  const fixture = JSON.parse(
    execFileSync(
      "./scripts/php",
      ["tests/Fixtures/loyalty-browser.php", "create", run, password],
      { encoding: "utf8" },
    ),
  );
  const browser = await chromium.launch({
    headless: true,
    executablePath: process.env.EV_CHROMIUM_PATH || undefined,
    args: ["--no-sandbox"],
  });
  const errors = [],
    artifacts = "artifacts/finance-v3/loyalty";
  fs.mkdirSync(artifacts, { recursive: true });
  try {
    async function login(role) {
      const context = await browser.newContext(),
        p = await context.newPage();
      p.setDefaultTimeout(20000);
      p.on("pageerror", (e) => errors.push(e.message));
      await p.goto(base);
      await p
        .locator("#account [name=email]")
        .fill(`loyalty-${role}-${run}@example.test`);
      await p.locator("#account [name=password]").fill(password);
      async function attempt() {
        const pending = p.waitForResponse(
          (r) =>
            r.url().endsWith("/api/login") && r.request().method() === "POST",
        );
        await p.locator("button[value=login]").click();
        return pending;
      }
      let response = await attempt();
      if (response.status() === 429) {
        const seconds = Number(response.headers()["retry-after"]);
        assert(Number.isInteger(seconds) && seconds >= 1 && seconds <= 60);
        await p.waitForTimeout((seconds + 1) * 1000);
        response = await attempt();
      }
      assert.equal(response.status(), 200);
      await p.locator('a[href="#commercial-finance"]').click();
      await p
        .locator("[data-loyalty]")
        .getByRole("button", { name: "Open loyalty & rewards", exact: true })
        .waitFor();
      return p;
    }
    async function mutation(p, path, click, status = 201) {
      const pending = p.waitForResponse(
        (r) =>
          new URL(r.url()).pathname.endsWith("/commercial/loyalty/" + path) &&
          r.request().method() === "POST",
      );
      await click();
      const response = await pending;
      assert.equal(response.status(), status, await response.text());
      return response.json();
    }
    const admin = await login("admin"),
      ap = admin.locator("[data-loyalty]");
    await ap
      .getByRole("button", { name: "Open loyalty & rewards", exact: true })
      .click();
    await ap
      .getByRole("button", { name: "Points policies", exact: true })
      .click();
    const policyForm = ap.locator(
      '[data-loyalty-form="Publish points policy"]',
    );
    await policyForm.locator("[name=enabled]").selectOption("true");
    const effective = await admin.evaluate((raw) => {
      const d = new Date(raw);
      // Chromium/Playwright rejects redundant ":00" seconds when filling a
      // datetime-local control. A minute-form local timestamp is canonical
      // and remains at or before the seeded invoice's creation instant.
      return new Date(d.getTime() - d.getTimezoneOffset() * 60000)
        .toISOString()
        .slice(0, 16);
    }, fixture.invoice_created_at);
    await policyForm.locator("[name=effective_from]").fill(effective);
    await mutation(admin, "policies", () =>
      policyForm
        .getByRole("button", { name: "Publish points policy", exact: true })
        .click(),
    );
    await ap
      .getByRole("button", { name: "Reward catalog", exact: true })
      .click();
    const rewardForm = ap.locator(
      '[data-loyalty-form="Publish loyalty reward"]',
    );
    await rewardForm.locator("[name=name]").fill("Synthetic reward " + run);
    await rewardForm.locator("[name=name_ar]").fill("مكافأة تجريبية " + run);
    await rewardForm
      .locator("[name=description]")
      .fill(
        "Synthetic non-monetary manual fulfillment <img src=x onerror=alert(1)>",
      );
    await rewardForm
      .locator("[name=description_ar]")
      .fill("مكافأة غير نقدية بتسليم يدوي للاختبار فقط");
    await rewardForm.locator("[name=points_cost]").fill("10");
    await rewardForm.locator("[name=stock]").fill("4");
    await rewardForm.locator("[name=per_user_limit]").fill("4");
    const published = await mutation(admin, "rewards", () =>
      rewardForm
        .getByRole("button", { name: "Publish loyalty reward", exact: true })
        .click(),
    );
    const customer = await login("customer"),
      cp = customer.locator("[data-loyalty]");
    await cp
      .getByRole("button", { name: "Open loyalty & rewards", exact: true })
      .click();
    const earn = cp.locator(
      '[data-loyalty-form="Earn points from paid invoice"]',
    );
    await earn.locator("[name=invoice_id]").fill(String(fixture.invoice_id));
    const earned = await mutation(
      customer,
      `invoices/${fixture.invoice_id}/earn`,
      () =>
        earn
          .getByRole("button", {
            name: "Earn points from paid invoice",
            exact: true,
          })
          .click(),
    );
    assert.equal(earned.award.points, 100);
    assert.equal(earned.account.spendable_points, 100);
    assert.equal(earned.account.cash_value, false);
    const redemptions = [];
    for (let attempt = 0; attempt < 2; attempt++) {
      await cp
        .getByRole("button", { name: "Reward catalog", exact: true })
        .click();
      const reward = cp.locator(".finance-row").filter({
        has: customer.getByRole("heading", {
          name: "Synthetic reward " + run,
          exact: true,
        }),
      });
      assert.equal(await reward.locator("img").count(), 0);
      await reward.locator("[type=checkbox]").check();
      const result = await mutation(
        customer,
        `rewards/${published.reward.id}/redeem`,
        () =>
          reward
            .getByRole("button", {
              name: "Request reward with points",
              exact: true,
            })
            .click(),
      );
      assert.equal(result.redemption.status, "pending");
      redemptions.push(result.redemption.id);
    }
    await ap
      .getByRole("button", { name: "Reward requests", exact: true })
      .click();
    const filters = ap.locator('[data-loyalty-form="Apply reward review filters"]');
    await filters.locator("[name=status]").selectOption("pending");
    await filters.locator("[name=reward_id]").fill(String(published.reward.id));
    const filtered = admin.waitForResponse(r => {
      const url = new URL(r.url());
      return url.pathname.endsWith("/commercial/loyalty/redemptions") &&
        url.searchParams.get("status") === "pending" &&
        url.searchParams.get("reward_id") === String(published.reward.id);
    });
    await filters.getByRole("button", {name:"Apply reward review filters",exact:true}).click();
    const scoped = await (await filtered).json();
    assert.equal(scoped.scope.status, "pending");
    assert.equal(scoped.scope.reward_id, published.reward.id);
    assert.equal(scoped.total, 2);
    await ap.getByRole("heading", {name:"Reward request #" + redemptions[0],exact:true}).waitFor();
    // Keep the pending filter while deciding both rows, then clear it so
    // subsequent unrelated coupon governance is not accidentally narrowed.
    for (const [index, action] of [
      [0, "fulfill"],
      [1, "reject"],
    ]) {
      const row = ap.locator(".finance-row").filter({
        has: admin.getByRole("heading", {
          name: "Reward request #" + redemptions[index],
          exact: true,
        }),
      });
      const decision = row.locator(
        '[data-loyalty-form="Record manual reward decision"]',
      );
      await decision.locator("[name=action]").selectOption(action);
      await decision
        .locator("[name=reason]")
        .fill(
          action === "fulfill"
            ? "Synthetic manual reward delivered in browser regression"
            : "Synthetic rejection releases unfulfilled points",
        );
      const decided = await mutation(
        admin,
        `redemptions/${redemptions[index]}/${action}`,
        () =>
          decision
            .getByRole("button", {
              name: "Record manual reward decision",
              exact: true,
            })
            .click(),
        200,
      );
      assert.equal(
        decided.redemption.status,
        action === "fulfill" ? "fulfilled" : "rejected",
      );
    }
    await filters.locator("[name=status]").selectOption("");
    await filters.locator("[name=reward_id]").fill("");
    await filters.getByRole("button", {name:"Apply reward review filters",exact:true}).click();
    await ap.getByRole("heading", {name:"Reward request #" + redemptions[0],exact:true}).waitFor();
    await cp
      .getByRole("button", { name: "Points & membership", exact: true })
      .click();
    const couponKey = await exerciseCoupons({
      admin, customer, reward: published.reward, run,
      decide: async (redemptionId) => {
        await ap.getByRole("button", { name: "Reward requests", exact: true }).click();
        const decision = ap.locator(".finance-row").filter({
          has: admin.getByRole("heading", { name: "Reward request #" + redemptionId, exact: true }),
        }).locator('[data-loyalty-form="Record manual reward decision"]');
        await decision.locator("[name=action]").selectOption("fulfill");
        await decision.locator("[name=reason]").fill("Synthetic coupon reward delivery");
        const result = await mutation(admin, `redemptions/${redemptionId}/fulfill`, () =>
          decision.getByRole("button", { name: "Record manual reward decision", exact: true }).click(), 200);
        assert.equal(result.redemption.status, "fulfilled");
      },
    });
    const beforeRefund = await customer.evaluate(() =>
      api("commercial/loyalty/account"),
    );
    assert.equal(beforeRefund.balance_points, 90);
    execFileSync(
      "./scripts/php",
      ["tests/Fixtures/loyalty-browser.php", "refund", run],
      { encoding: "utf8" },
    );
    const reconciled = await mutation(
      customer,
      "reconcile",
      () =>
        cp
          .getByRole("button", {
            name: "Reconcile point reversals and expiry",
            exact: true,
          })
          .click(),
      200,
    );
    assert.equal(reconciled.account.balance_points, -10);
    assert.equal(reconciled.account.spendable_points, 0);
    await cp
      .getByText(
        "Refund reversals exceed the remaining points balance. New points must cover this non-monetary deficit before further rewards.",
        { exact: true },
      )
      .waitFor();
    await cp
      .getByRole("button", { name: "Points history", exact: true })
      .click();
    await cp
      .getByText("Refund or chargeback reversal", { exact: true })
      .waitFor();
    // A source read failure must not leave the previous refund/points
    // history visible, and retry must load the canonical ledger again.
    const failLedger = async (route) => {
      if (route.request().method() !== "GET") return route.continue();
      await route.fulfill({
        status: 503,
        contentType: "application/json",
        body: JSON.stringify({ message: "Synthetic private ledger read failure" }),
      });
    };
    await customer.route("**/api/commercial/loyalty/ledger?page=1", failLedger);
    await cp.getByRole("button", { name: "Refresh loyalty", exact: true }).click();
    await cp.getByText(
      "Loyalty records unavailable. Retry to verify points and rewards.",
      { exact: true },
    ).waitFor();
    assert.equal(await cp.getByText(
      "Refund or chargeback reversal", { exact: true },
    ).count(), 0);
    await customer.unroute("**/api/commercial/loyalty/ledger?page=1", failLedger);
    await cp.getByRole("button", { name: "Retry loyalty records", exact: true }).click();
    await cp.getByText("Refund or chargeback reversal", { exact: true }).waitFor();
    const foreign = await login("foreign");
    await verifyForeignCouponPrivacy(foreign, couponKey);
    const denialStatus = await foreign.evaluate(async (id) => {
      try {
        await api(`commercial/loyalty/redemptions/${id}`);
        return 200;
      } catch (error) {
        return error.status;
      }
    }, redemptions[0]);
    assert.equal(denialStatus, 404);
    const foreignAccount = await foreign.evaluate(() =>
      api("commercial/loyalty/account"),
    );
    assert.equal(foreignAccount.balance_points, 0);
    await cp
      .getByRole("button", { name: "Points & membership", exact: true })
      .click();
    for (const width of [390, 768, 1440]) {
      await customer.setViewportSize({ width, height: 1000 });
      for (const theme of ["light", "dark"]) {
        await customer.locator("#theme-choice").selectOption(theme);
        await cp.evaluate((n) => n.scrollIntoView({ block: "start" }));
        assert(
          await customer.evaluate(
            () => document.documentElement.scrollWidth <= innerWidth + 1,
          ),
        );
        await customer.screenshot({
          path: `${artifacts}/${theme}-${width}.png`,
        });
      }
    }
    await customer.locator("#language").click();
    await cp
      .getByRole("heading", { name: "نقاط العضوية ومكافآتها", exact: true })
      .waitFor();
    assert.equal(await customer.locator("html").getAttribute("dir"), "rtl");
    await customer.setViewportSize({ width: 390, height: 1000 });
    for (const theme of ["light", "dark"]) {
      await customer.locator("#theme-choice").selectOption(theme);
      await cp.evaluate((n) => n.scrollIntoView({ block: "start" }));
      assert(
        await customer.evaluate(
          () => document.documentElement.scrollWidth <= innerWidth + 1,
        ),
      );
      await customer.screenshot({ path: `${artifacts}/${theme}-ar-390.png` });
    }
    await customer.locator("#logout").click();
    await customer.waitForFunction(
      () => document.querySelector("#commercial-finance").hidden,
    );
    assert.equal(
      await customer.locator("#commercial-finance").textContent(),
      "",
    );
    assert.deepEqual(errors, []);
    console.log(
      "PASS actual Laravel loyalty browser: admin policy/reward publishing, qualified immutable paid invoice earns 100 points, two redemptions, manual fulfill/reject, canonical refund creates -10 non-monetary debt after reconcile, private foreign scope, literal text, Light/Dark three widths, Arabic RTL both themes, logout cleanup. Verified listed/private coupon publication, discovery, claim, revocation, lost-response receipt recovery, fulfillment, refresh and foreign isolation in English and Arabic. Synthetic economics only; no partner reward or cash-value verification.",
    );
  } finally {
    await browser.close();
  }
})().catch((e) => {
  console.error(e);
  process.exitCode = 1;
});
