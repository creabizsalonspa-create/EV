// Browser contract only: source data is synthetic; Laravel scope is tested separately.
const assert = require("node:assert/strict");
const { chromium } = require("playwright");
const path = require("node:path");
async function verifyRiderAccessHistory() {
  const browser = await chromium.launch({
    headless: true,
    executablePath: process.env.EV_CHROMIUM_PATH || undefined,
    args: ["--no-sandbox"],
  });
  try {
    const page = await browser.newPage({
      viewport: { width: 390, height: 844 },
    });
    await page.route("https://rider-history.example.test/**", (route) =>
      route.fulfill({
        contentType: "text/html",
        body: '<a href="#rider-access"></a><main id="access"></main>',
      }),
    );
    await page.route("**/api/regions?include=languages", route => route.fulfill({
      json: { default_language: "en", enabled_languages: ["en", "ar"], revision: 1 },
    }));
    await page.goto("https://rider-history.example.test/");
    await page.addScriptTag({
      path: path.resolve("services/business-api/public/locale-data.js"),
    });
    for (const file of ["language-activation.js", "locale.js", "station-time.js"]) {
      await page.addScriptTag({ path: path.resolve("services/business-api/public", file) });
    }
    await page.addScriptTag({
      path: path.resolve("services/business-api/public/rider-access.js"),
    });
    await page.evaluate(async () => {
      window.calls = [];
      await EvLanguages.refresh();
      const ui = (tag, key) => EvLocale.bind(document.createElement(tag), key);
      window.workspace = window.createRiderAccessWorkspace({
        root: document.querySelector("#access"),
        ui,
        expired: () => {},
        notice: (e) => {
          throw e;
        },
        api: async (route, method) => {
          window.calls.push({ route, method });
          const url = new URL(route, "https://fixture.invalid");
          const kind = url.searchParams.get("kind") || "events";
          return {
            read_only: true,
            hardware_verified: false,
            kind,
            current_page: 1,
            last_page: 1,
            data:
              route === "rider-access/tokens?page=1"
                ? [
                    {
                      id: 4,
                      label: "<img src=x onerror=alert(1)>",
                      token_type: "ISO14443",
                      suffix: "3456",
                      expires_at: "2099-01-01",
                      provisioning_state: "unregistered",
                      revoked_at: "2026-11-07",
                    },
                  ]
                : kind === "events"
                  ? [
                      {
                        id: 1,
                        action: "grant.approved",
                        created_at: "2026-11-07T12:00:00+04:00",
                      },
                    ]
                  : [
                      {
                        id: 2,
                        state: "awaiting_source",
                        charging_session_id: 8,
                        protocol: "2.0.1",
                        created_at: "2026-02-30T12:00:00Z",
                      },
                    ],
          };
        },
      });
      await window.workspace.setActor({ id: 1, role: "customer" });
    });
    assert.equal(await page.locator("[data-rider-token] img").count(), 0);
    await page
      .getByRole("button", { name: "Charging access activity", exact: true })
      .click();
    await page.getByText("Operator approved access", { exact: true }).waitFor();
    await page.getByText(/08:00 \(UTC\)/).waitFor();
    assert.equal(await page.getByText("2026-11-07T12:00:00+04:00", {exact:true}).count(), 0);
    await page
      .getByRole("button", { name: "Card charging attempts", exact: true })
      .click();
    await page
      .getByText("Awaiting source transaction", { exact: true })
      .waitFor();
    await page.getByText("Event time unavailable", {exact:true}).waitFor();
    assert.equal(
      await page.getByText("Source start observed", { exact: true }).count(),
      0,
    );
    const field = async key => page.getByLabel(
      await page.evaluate(label => EvLocale.text(label), key), { exact: true },
    );
    const labelInput = await field("Token label");
    const tokenType = page.locator("select[name=token_type]");
    await labelInput.fill("Saved rider draft");
    await tokenType.selectOption("ISO15693");
    await labelInput.focus();
    const callsBeforeLocale = await page.evaluate(() => window.calls.length);
    await page.evaluate(() => EvLocale.set("ar"));
    assert.equal(await page.evaluate(() => EvLocale.language), "ar");
    const retainedInput = await field("Token label");
    assert.equal(await retainedInput.inputValue(), "Saved rider draft");
    assert.equal(await retainedInput.evaluate(input => input === document.activeElement), true);
    assert.equal(await tokenType.inputValue(), "ISO15693");
    assert.equal(await tokenType.evaluate(select => select.labels[0].querySelector("span").textContent),
      await page.evaluate(() => EvLocale.text("Token type")));
    assert.equal(await page.evaluate(() => window.calls.length), callsBeforeLocale);
    await page
      .getByRole("button", { name: await page.evaluate(() => EvLocale.text("Access lifecycle")), exact: true })
      .click();
    await page.getByText("وافق المشغل على الوصول", { exact: true }).waitFor();
    await page.getByText(/\(UTC\)/).waitFor();
    assert.equal(
      await page.evaluate(
        () => document.documentElement.scrollWidth <= innerWidth,
      ),
      true,
    );
    await page.evaluate(() => {
      Object.defineProperty(document, "hidden", {
        configurable: true,
        value: true,
      });
      document.dispatchEvent(new Event("visibilitychange"));
    });
    assert.equal(
      await page.getByText("وافق المشغل على الوصول", { exact: true }).count(),
      0,
    );
    await page.evaluate(() => {
      window.oldRefresh = [...document.querySelectorAll("#access button")]
        .find(b => b.textContent === window.EvLocale.text("Refresh") || b.textContent === "Refresh").onclick;
      window.oldActivity = [...document.querySelectorAll("#access button")]
        .find(b => b.textContent === window.EvLocale.text("Charging access activity") || b.textContent === "Charging access activity").onclick;
      Object.defineProperty(document, "hidden", { configurable: true, value: false });
    });
    await page.evaluate(async () => {
      await window.workspace.setActor({ id: 2, role: "customer" });
      const count = window.calls.length;
      await window.oldRefresh();
      await window.oldActivity();
      if (window.calls.length !== count) throw new Error("Retired actor dispatched a request");
    });
    await page.evaluate(() => window.workspace.clear());
    assert.equal(await page.locator("#access").textContent(), "");
    assert.equal(
      await page.evaluate(() => window.calls.every((c) => c.method === "GET")),
      true,
    );
    console.log(
      "PASS: synthetic browser history navigation, Arabic phone layout, translated form labels and retained focus and drafts, no inferred charging, private background/logout clearing, GET-only requests",
    );
  } finally {
    await browser.close();
  }
}
module.exports = verifyRiderAccessHistory;
if (require.main === module)
  verifyRiderAccessHistory().catch((e) => {
    console.error(e);
    process.exitCode = 1;
  });
