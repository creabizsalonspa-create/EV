const { chromium } = require("playwright"),
  { execFileSync } = require("node:child_process"),
  { randomBytes } = require("node:crypto"),
  assert = require("node:assert/strict");
(async () => {
  const run = randomBytes(4).toString("hex"),
    password = randomBytes(24).toString("hex") + "aA9!";
  const f = JSON.parse(
    execFileSync(
      "./scripts/php",
      ["tests/Fixtures/recurring-payments.php", run, password],
      { encoding: "utf8" },
    ),
  );
  assert(f.fixture_only);
  const browser = await chromium.launch({
    headless: true,
    executablePath: process.env.EV_CHROMIUM_PATH || undefined,
    args: ["--no-sandbox"],
  });
  try {
    const page = await browser.newPage({
        viewport: { width: 390, height: 844 },
      }),
      errors = [];
    page.on("pageerror", (e) => errors.push(e.message));
    await page.goto("http://127.0.0.1:8000");
    await page
      .locator("#account [name=email]")
      .fill(`invoices-customer-${run}@example.test`);
    await page.locator("#account [name=password]").fill(password);
    await page.locator("button[value=login]").click();
    await page
      .locator("#notice")
      .getByText("Signed in.", { exact: true })
      .waitFor();
    await page.locator('a[href="#commercial-finance"]').click();
    await page
      .getByRole("button", { name: "Open saved authorizations", exact: true })
      .click();
    await page
      .getByRole("heading", { name: "visa •••• 4242", exact: true })
      .waitFor();
    await page
      .getByRole("button", { name: "Revoke authorization", exact: true })
      .click();
    await page
      .getByRole("button", { name: "Remove from provider", exact: true })
      .waitFor();
    await page
      .getByRole("button", { name: "Renewal collection", exact: true })
      .click();
    await page
      .getByText("Automatic collection disabled", { exact: true })
      .waitFor();
    await page.locator("#language").click();
    await page.waitForFunction(() => document.documentElement.dir === "rtl");
    await page.getByText("التحصيل التلقائي معطّل", { exact: true }).waitFor();
    await page
      .getByRole("button", { name: "سجل التفويض", exact: true })
      .click();
    await page.getByText("revoked", { exact: true }).waitFor();
    await page.locator("#logout").click();
    await page
      .locator("#notice")
      .getByText("تم تسجيل الخروج.", { exact: true })
      .waitFor();
    assert.equal(
      await page.getByText("visa •••• 4242", { exact: true }).count(),
      0,
    );
    assert.deepEqual(errors, []);
    // Isolated hosted-flow browser contracts. No external PSP request or credential.
    await page.goto("http://127.0.0.1:8000");
    await page.waitForFunction(
      () => typeof window.mountRecurringPayments === "function",
    );
    await page.evaluate(() => {
      document.documentElement.lang = "en";
      document.body.replaceChildren();
      const root = document.createElement("section");
      document.body.append(root);
      window.EV_MESSAGES = {};
      window.contractCalls = [];
      const state = {
        methods: {
          data: [{ id: 8, brand: "visa", last_four: "4242", exp_month: 1, exp_year: 2031,
            status: "active", consent_expires_at: "2030-01-02T01:15:00+04:00" }],
          current_page: 1,
          last_page: 1,
        },
        version: 0,
        consent_version: "recurring-v1",
        hosted_available: true,
        collection_available: true,
      };
      mountRecurringPayments({
        container: root,
        actor: () => ({ id: 99 }),
        ui: (tag, en) => {
          const n = document.createElement(tag);
          n.textContent = en;
          return n;
        },
        api: async (path, method = "GET", body) => {
          window.contractCalls.push({ path, method, body });
          if (method === "POST")
            return {
              id: 9,
              status: "pending",
              hosted_url: "https://checkout.stripe.com/c/pay/test",
            };
          const pageOf = (...data) => ({ data, current_page: 1, last_page: 1 });
          switch (path.split("?")[0]) {
            case "commercial/payment-methods":
              return state;
            case "commercial/payment-enrollments":
              return pageOf({ id: 9, status: "pending", expires_at: "2030-01-01T12:30:00+04:00" });
            case "commercial/recurring-subscriptions":
              return pageOf(
                { id: 10, status: "active", latest_collection: { state: "queued", next_attempt_at: "2030-01-03 08:00:00" } },
                { id: 11, status: "active", latest_collection: { state: "done", next_attempt_at: null } },
              );
            case "commercial/recurring-events":
              return pageOf({ subject: "consent", kind: "recorded", created_at: "2030-02-30T10:00:00Z" });
            default:
              throw new Error("Unexpected fixture request");
          }
        },
      });
    });
    await page
      .getByRole("button", { name: "Open saved authorizations", exact: true })
      .click();
    const consentExpiry = page.locator('time[datetime="2030-01-01T21:15:00.000Z"]');
    await consentExpiry.waitFor();
    const expectedConsent = await page.evaluate(() =>
      window.EvStationTime.serverEventTime("2030-01-01T21:15:00Z", "ar"),
    );
    assert.equal(await consentExpiry.getAttribute("data-ar"), expectedConsent);
    await page.getByRole("checkbox").check();
    await page
      .getByRole("button", { name: "Add with hosted provider", exact: true })
      .click();
    const link = page.getByRole("link", {
      name: "Continue securely with provider",
      exact: true,
    });
    await link.waitFor();
    assert.equal(
      await link.getAttribute("href"),
      "https://checkout.stripe.com/c/pay/test",
    );
    assert.equal(await link.getAttribute("rel"), "noopener noreferrer");
    await page.getByText("Enrollment expires", { exact: true }).waitFor();
    const expiry = page.locator('time[datetime="2030-01-01T08:30:00.000Z"]');
    const expectedExpiry = await page.evaluate(() => window.EvStationTime.serverEventTime(
      "2030-01-01T08:30:00Z", document.documentElement.lang,
    ));
    assert.equal(await expiry.textContent(), expectedExpiry);
    assert.equal(await page.getByText("2030-01-01T12:30:00+04:00", { exact: true }).count(), 0);
    await page.getByRole("button", { name: "Renewal collection", exact: true }).click();
    await page.locator('time[datetime="2030-01-03T08:00:00.000Z"]').waitFor();
    assert.equal(await page.locator("time").count(), 1);

    await page.getByRole("button", { name: "Consent history", exact: true }).click();
    const consentEvent = page.locator("article").filter({
      has: page.getByText("recorded", { exact: true }),
    });
    const unavailable = consentEvent.locator("time");
    await unavailable.waitFor();
    const clock = await unavailable.evaluate((node) => ({
      datetime: node.getAttribute("datetime"),
      english: node.dataset.en,
      arabic: node.dataset.ar,
      visible: node.textContent,
    }));
    assert.equal(clock.datetime, null);
    assert.equal(clock.english, "Event time unavailable");
    assert.equal(clock.arabic, "وقت الحدث غير متاح");
    assert.ok([clock.english, clock.arabic].includes(clock.visible));

    const calls = await page.evaluate(() =>
      contractCalls.filter((c) => c.method === "POST"),
    );
    assert.equal(calls.length, 1);
    assert.equal(calls[0].body.consent, true);
    assert.equal("payment_method" in calls[0].body, false);
    console.log(
      "PASS recurring web: actual Laravel masked methods, versioned revocation, policy disable, consent audit, EN/AR390px RTL/logout; isolated hosted enrollment contract and safe external link. No live PSP acceptance.",
    );
  } finally {
    await browser.close();
  }
})().catch((e) => {
  console.error(e);
  process.exitCode = 1;
});
