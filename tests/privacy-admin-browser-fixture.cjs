// Actual Chromium rendering with a synthetic API; not server Admin acceptance.
const { chromium } = require("playwright");
const fs = require("node:fs"),
  assert = require("node:assert/strict");
(async () => {
  const browser = await chromium.launch({
    headless: true,
    executablePath: process.env.EV_CHROMIUM_PATH || undefined,
    args: ["--no-sandbox"],
  });
  try {
    const page = await browser.newPage({
      viewport: { width: 390, height: 844 },
    });
    const errors = [];
    page.on("pageerror", (e) => errors.push(e.name));
    await page.setContent(
      '<!doctype html><html><body><section id="account-privacy"></section><section id="admin-privacy"></section></body></html>',
    );
    await page.evaluate(() => {
      window.fixture = {
        releases: [], patches: 0, owner: 2, historyReads: 0, historyCase: 23,
        languagePolicy: {default_language: "en", enabled_languages: ["en"], revision: 1},
      };
      window.fetch = async (path) => {
        if (path !== "/api/regions?include=languages") throw Error("Unexpected fixture request");
        return new Response(JSON.stringify(window.fixture.languagePolicy));
      };
    });
    for (const script of ["locale-data.js", "language-activation.js", "locale.js",
      "station-time.js", "account-privacy.js"]) {
      await page.addScriptTag({
        content: fs.readFileSync("services/business-api/public/" + script, "utf8"),
      });
    }
    await page.evaluate(async () => {
      await window.EvLocale.refreshLanguages();
      const api = async (path, method = "GET", body) => {
        if (method === "PATCH") {
          window.fixture.patches++;
          return new Promise((resolve) =>
            window.fixture.releases.push(() =>
              resolve({ id: 22, status: body.status }),
            ),
          );
        }
        if (path === "admin/privacy-requests/22/reviews") {
          window.fixture.historyReads++;
          return {
            privacy_request_id: window.fixture.historyCase,
            through_review_id: 52,
            current_page: 1,
            last_page: 1,
            total: 1,
            data: [{ id: 52, from_status: "pending", to_status: "reviewing",
              note: "Synthetic private review note", created_at: "2026-11-07T12:00:00Z" }],
          };
        }
        return {
          data: [
            {
              id: 22,
              kind: "erasure",
              status: "pending",
              details: "<img src=x onerror=alert(1)> private fixture",
              owner: {
                id: window.fixture.owner,
                name: "Fixture",
                email: "fixture@example.invalid",
              },
            },
          ],
          current_page: 1,
          last_page: 1,
          total: 1,
        };
      };
      window.fixture.api = api;
      window.EvPrivacyRequests.setAdminActor({ id: 1, role: "admin" }, api);
    });
    const root = page.locator("#admin-privacy");
    await root
      .getByText("<img src=x onerror=alert(1)> private fixture", {
        exact: true,
      })
      .waitFor();
    assert.equal(await root.locator("img").count(), 0);
    const history = root.getByRole("button", { name: "Private review history", exact: true });
    await history.click();
    await root.getByText("Review history unavailable.", { exact: true }).waitFor();
    assert.equal(await root.getByText("Synthetic private review note", { exact: false }).count(), 0);
    await page.evaluate(() => { window.fixture.historyCase = 22; });
    await root.getByRole("button", {name: "Retry", exact: true}).click();
    const historyNote = root.getByText("Synthetic private review note", { exact: true });
    await historyNote.waitFor();
    await root.getByText("From Pending to Reviewing", { exact: true }).waitFor();
    const clock = root.locator("time");
    assert.equal(await clock.getAttribute("datetime"), "2026-11-07T12:00:00.000Z");
    const englishClock = await clock.innerText();
    await page.evaluate(async () => {
      window.fixture.languagePolicy = {default_language: "en", enabled_languages: ["en", "ar"], revision: 2};
      await window.EvLocale.refreshLanguages();
      window.EvLocale.set("ar");
    });
    await root.getByRole("button", {name: "سجل المراجعة الخاص", exact: true}).waitFor();
    await root.getByText("من قيد الانتظار إلى قيد المراجعة", { exact: true }).waitFor();
    assert.equal(await page.locator("html").getAttribute("dir"), "rtl");
    assert.equal(await historyNote.innerText(), "Synthetic private review note");
    assert.equal(await clock.getAttribute("datetime"), "2026-11-07T12:00:00.000Z");
    assert.notEqual(await clock.innerText(), englishClock);
    await page.evaluate(async () => {
      window.fixture.languagePolicy = {default_language: "en", enabled_languages: ["en"], revision: 3};
      await window.EvLocale.refreshLanguages();
    });
    await history.waitFor();
    assert.equal(await page.locator("html").getAttribute("dir"), "ltr");
    assert.equal(await historyNote.innerText(), "Synthetic private review note");
    assert.equal(await clock.innerText(), englishClock);
    assert.equal(await page.evaluate(() => window.fixture.historyReads), 2);
    assert.equal(await page.evaluate(() => window.fixture.patches), 0);
    const form = root.getByRole("form", { name: "Privacy review decision 22" });
    await form
      .locator("textarea")
      .fill("Independent synthetic review explanation.");
    await form.locator("button").click();
    await page.waitForFunction(() => window.fixture.patches === 1);
    await page.evaluate(() => {
      window.EvPrivacyRequests.setAdminActor(null, window.fixture.api);
      window.fixture.releases[0]();
    });
    assert.equal(await root.innerText(), "");
    await page.evaluate(() => {
      window.fixture.owner = 1;
      window.EvPrivacyRequests.setAdminActor(
        { id: 1, role: "admin" },
        window.fixture.api,
      );
    });
    await root.locator("article").waitFor();
    assert.equal(
      await root
        .getByRole("form", { name: "Privacy review decision 22" })
        .count(),
      0,
    );
    assert.deepEqual(errors, []);
    console.log(
      "PASS canonical private Admin fixture: text-only content, delayed receipt isolation and independent reviewer controls. Synthetic API only.",
    );
  } finally {
    await browser.close();
  }
})().catch((e) => {
  console.error(e.message);
  process.exitCode = 1;
});
