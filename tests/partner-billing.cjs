const withSource = require("./helpers/ocpi-unpaid-credit-local.cjs");
const { BusinessClient } = require("./helpers/business-client.cjs");
const { chromium } = require("playwright");
const assert = require("node:assert/strict");
const { randomUUID } = require("node:crypto");
withSource(async (f) => {
  const owner = new BusinessClient({ base: f.base });
  owner.csrf = (await owner.request("csrf")).token;
  await owner.request("login", "POST", {
    email: f.owner,
    password: f.password,
  });
  owner.csrf = (await owner.request("csrf")).token;
  const path = `ocpi/providers/${f.provider_id}/billing-reconciliation`;
  let report = await owner.request(path);
  assert.equal(report.read_only, true);
  assert.equal(report.payment_execution, false);
  assert.equal(report.data.length, 2);
  assert.equal(report.data[0].billing.state, "unpaid");
  const denied = await fetch(f.base + "/api/" + path, {
    headers: {
      Cookie: [...f.driverClient.cookies]
        .map(([k, v]) => `${k}=${v}`)
        .join("; "),
      Accept: "application/json",
    },
  });
  assert.equal(denied.status, 404);
  await owner.request(
    `finance/invoices/${f.invoice.id}/unpaid-credit`,
    "POST",
    {
      idempotency_key: randomUUID(),
      credit_record_id: f.credit.id,
      reason: "Full partner correction for source reconciliation",
      consent: true,
      expected_actor_id: (await owner.request("me")).id,
      expected_invoice_number: f.invoice.number,
      expected_total_minor: f.invoice.total_minor,
      expected_currency: f.invoice.currency,
      expected_minor_units: f.invoice.minor_units,
    },
  );
  report = await owner.request(path + "?kind=credits");
  assert.equal(report.data.length, 1);
  assert.equal(report.data[0].billing.state, "credited");
  assert.equal(report.data[0].billing.paid_minor, 0);
  assert.equal(report.data[0].billing.refunded_minor, 0);
  assert.equal(report.data[0].billing.due_minor, 0);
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
      [...owner.cookies].map(([name, value]) => ({ name, value, url: f.base })),
    );
    const page = await context.newPage(),
      errors = [];
    page.on("pageerror", (e) => errors.push(e.message));
    let arabicEnabled = false;
    let policyRevision = 1;
    await page.route(/\/api\/regions\?include=languages$/, (route) =>
      route.fulfill({
        json: {
          default_language: "en",
          enabled_languages: arabicEnabled ? ["en", "ar"] : ["en"],
          revision: policyRevision,
        },
      }),
    );
    const updateArabicPolicy = async (enabled) => {
      arabicEnabled = enabled;
      policyRevision++;
      await page.evaluate(() => window.EvLanguages.refresh({ force: true }));
    };
    await page.goto(f.base + "#roaming-operations");
    const ops = page.locator("#roaming-operations");
    await ops
      .getByRole("button", {
        name: "Partner billing reconciliation",
        exact: true,
      })
      .click();
    const panel = ops.locator("[data-partner-billing]");
    await panel.getByText(f.invoice.number, { exact: true }).first().waitFor();
    assert(
      (await panel.textContent()).includes("Credited without cash collection"),
    );
    await panel.locator("select[name=kind]").selectOption("credits");
    await panel
      .getByRole("button", { name: "Apply filters", exact: true })
      .click();
    await panel.getByText(f.credit.external_id, { exact: false }).waitFor();
    assert.equal(await panel.locator("article").count(), 1);
    assert(
      (await panel.textContent()).includes("Refunded in TEST ledger: EUR 0.00"),
    );
    assert.equal(
      await page.evaluate(
        () => document.documentElement.scrollWidth > innerWidth + 1,
      ),
      false,
    );
    for (const format of ["CSV", "PDF"]) {
      const link = panel.getByRole("link", {
        name: `Download filtered ${format}`,
        exact: true,
      });
      const href = await link.getAttribute("href");
      assert(new URL(href, f.base).searchParams.get("kind") === "credits");
      const exported = await context.request.get(new URL(href, f.base).href);
      assert.equal(exported.status(), 200);
      assert.equal(exported.headers()["cache-control"], "no-store, private");
      if (format === "PDF")
        assert((await exported.body()).subarray(0, 5).toString() === "%PDF-");
      else {
        const csv = await exported.text();
        assert(csv.includes("credit_reference"));
        assert(csv.includes(f.invoice.number));
        assert.equal(csv.trim().split("\n").length, 2);
      }
    }
    let repeatedReads = 0;
    page.on("request", (request) => {
      if (new URL(request.url()).pathname.endsWith("/billing-reconciliation"))
        repeatedReads++;
    });
    const currency = panel.locator("input[name=currency]");
    await currency.fill("AED");
    const language = page.locator("#language");
    await language.waitFor({ state: "attached" });
    await language.waitFor({ state: "hidden" });
    assert.equal(await page.locator("html").getAttribute("lang"), "en");
    await updateArabicPolicy(true);
    await language.waitFor({ state: "visible" });
    // Activate without moving browser focus off the edited control.
    await language.evaluate((control) => control.click());
    await panel
      .getByText("تمت التسوية دون تحصيل نقدي", { exact: true })
      .first()
      .waitFor();
    assert.equal(await page.locator("html").getAttribute("dir"), "rtl");
    assert.equal(await currency.inputValue(), "AED");
    assert.equal(await currency.evaluate((node) => node === document.activeElement), true);
    const arabicCsv = await panel.getByRole("link", { name: "تنزيل CSV المرشح", exact: true }).getAttribute("href");
    const exportParams = new URL(arabicCsv, f.base).searchParams;
    assert.equal(exportParams.get("locale"), "ar");
    assert.equal(exportParams.get("kind"), "credits");
    assert.equal(exportParams.has("currency"), false);
    await updateArabicPolicy(false);
    await language.waitFor({ state: "hidden" });
    assert.equal(await page.locator("html").getAttribute("lang"), "en");
    await panel.getByText("Credited without cash collection", { exact: true }).first().waitFor();
    const englishCsv = await panel
      .getByRole("link", { name: "Download filtered CSV", exact: true })
      .getAttribute("href");
    assert.equal(new URL(englishCsv, f.base).searchParams.get("locale"), "en");

    await updateArabicPolicy(true);
    await language.waitFor({ state: "visible" });
    await panel.getByText("تمت التسوية دون تحصيل نقدي", { exact: true }).first().waitFor();
    assert.equal(await page.locator("html").getAttribute("lang"), "ar");
    assert.equal(await currency.inputValue(), "AED");
    assert.equal(await currency.evaluate((node) => node === document.activeElement), true);
    assert.equal(repeatedReads, 0);
    await page.evaluate(() => {
      Object.defineProperty(document, "hidden", {
        value: true,
        configurable: true,
      });
      document.dispatchEvent(new Event("visibilitychange"));
    });
    assert.equal(await panel.textContent(), "");
    await page.evaluate(() => {
      Object.defineProperty(document, "hidden", {
        value: false,
        configurable: true,
      });
      document.dispatchEvent(new Event("visibilitychange"));
    });
    await panel.getByRole("button", { name: "تحديث", exact: true }).click();
    await panel.getByText(f.invoice.number, { exact: true }).first().waitFor();
    await page.locator("#logout").click();
    await page.waitForFunction(
      () => document.querySelector("#roaming-operations").hidden,
    );
    assert.equal(await ops.textContent(), "");
    assert.deepEqual(errors, []);
    await context.close();
  } finally {
    await browser.close();
  }
  console.log(
    "PASS actual synthetic CPO -> canonical unpaid invoice/noncash credit -> scoped vendor billing workbench, no collection/refund, EN/AR phone/logout privacy",
  );
}).catch((e) => {
  console.error(e);
  process.exitCode = 1;
});
