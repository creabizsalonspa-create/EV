// Real Laravel synthetic OCPI records. No external operator requests are made.
const { chromium } = require("playwright");
const { execFileSync } = require("node:child_process");
const { randomBytes } = require("node:crypto");
const assert = require("node:assert/strict");
(async () => {
  const base = process.env.EV_TEST_URL || "http://127.0.0.1:8000";
  assert(["127.0.0.1", "localhost"].includes(new URL(base).hostname));
  const run = randomBytes(4).toString("hex"),
    password = randomBytes(24).toString("hex") + "aA9!";
  const fixture = (action) =>
    execFileSync(process.env.EV_TEST_PHP_RUNNER || "./scripts/php", [
      "tests/Fixtures/roaming-workspace.php",
      action,
      run,
      ...(action === "seed" ? [password] : []),
    ]);
  fixture("seed");
  const browser = await chromium.launch({
    headless: true,
    executablePath: process.env.EV_CHROMIUM_PATH || undefined,
    args: ["--no-sandbox"],
  });
  const errors = [];
  try {
    const context = await browser.newContext();
    context.setDefaultTimeout(15000);
    const page = await context.newPage();
    page.on("pageerror", (e) => errors.push(e.message));
    let observedLogin429 = false;
    async function login() {
      for (let attempt = 0; attempt < 2; attempt++) {
        const ready = page.waitForResponse(
          (response) =>
            new URL(response.url()).pathname === "/api/login" &&
            response.request().method() === "POST",
        );
        await page.locator("button[value=login]").click();
        const response = await ready;
        if (response.status() === 429 && attempt === 0) {
          observedLogin429 = true;
          const header = response.headers()["retry-after"];
          assert(
            /^\d+$/.test(header || ""),
            "Login throttle must supply numeric Retry-After.",
          );
          const seconds = Number(header);
          assert(
            seconds >= 0 && seconds <= 60,
            "Login retry must remain bounded.",
          );
          console.log(
            "Roaming QA: explicit login 429; waiting for the existing authentication budget.",
          );
          await page.waitForTimeout((seconds + 1) * 1000);
          continue;
        }
        assert.equal(
          response.status(),
          200,
          "Login failed; no transport/503 or unbounded retry is permitted.",
        );
        return;
      }
    }

    let initialCatalogLoads = 0;
    page.on("request", (request) => {
      const url = new URL(request.url());
      if (
        url.pathname === "/api/roaming/locations" &&
        (url.searchParams.get("page") || "1") === "1"
      )
        initialCatalogLoads++;
    });
    const startupFinished = page.waitForResponse((response) => {
      const url = new URL(response.url());
      // The language policy can respond before the roaming catalog starts.
      return url.pathname === "/api/regions" && !url.searchParams.has("include");
    });
    await page.goto(base);
    await startupFinished;
    assert.equal(
      initialCatalogLoads,
      1,
      "Startup must not replace an already rendered discovery page with a second load.",
    );
    const pub = page.locator("#roaming-discovery"),
      ops = page.locator("#roaming-operations");
    await pub
      .getByRole("heading", { name: "Partner locations", exact: true })
      .waitFor();
    await pub
      .getByText("Live availability is unknown.", { exact: true })
      .first()
      .waitFor();
    assert.equal(await pub.locator("img").count(), 0);
    assert.equal(
      await pub.getByRole("button", { name: /reserve|start|pay/i }).count(),
      0,
    );
    // Other integration suites intentionally publish their own synthetic partner
    // records in the shared local database. Scope the strict 26-record paging
    // assertion to this run instead of assuming exclusive ownership of the
    // global public catalog. Keep the server count and real rendered checks.
    const scopedCatalogResponse = page.waitForResponse((response) => {
      const url = new URL(response.url());
      return (
        url.pathname === "/api/roaming/locations" &&
        url.searchParams.get("q") === run &&
        url.searchParams.get("page") === "1"
      );
    });
    await pub
      .getByRole("textbox", { name: "Search partner locations", exact: true })
      .fill(run);
    await pub
      .getByRole("button", { name: "Search partner locations", exact: true })
      .click();
    const scopedCatalog = await scopedCatalogResponse;
    assert.equal(
      scopedCatalog.status(),
      200,
      `Scoped roaming catalog must return HTTP 200, got ${scopedCatalog.status()}.`,
    );
    const scopedPage = await scopedCatalog.json();
    assert.equal(scopedPage.current_page, 1, "Scoped catalog first page drift.");
    assert.equal(scopedPage.last_page, 2, "Scoped catalog page count drift.");
    assert.equal(scopedPage.total, 26, "Scoped synthetic catalog must contain 26 records.");
    assert.equal(scopedPage.data.length, 25, "Scoped first page must hold 25 records.");
    await pub
      .getByText("Page 1 of 2 · 26 records", { exact: true })
      .waitFor();
    await pub
      .getByText("Partner-reported ratings: Cable · DC · 800 V · 125 A · 95000 W", { exact: true })
      .first()
      .waitFor();
    await pub
      .getByText("Partner-reported EVSE capabilities: REMOTE_START_STOP_CAPABLE · RESERVABLE", { exact: true })
      .first()
      .waitFor();
    // Assert the actual HTTP and pagination contract before waiting on the DOM.
    // This distinguishes a throttled/failed catalog read from a render regression
    // without relaxing the original visible second-page assertion.
    const secondPageResponse = page.waitForResponse((response) => {
      const url = new URL(response.url());
      return (
        url.pathname === "/api/roaming/locations" &&
        url.searchParams.get("q") === run &&
        url.searchParams.get("page") === "2"
      );
    });
    await pub.getByRole("button", { name: "Next", exact: true }).click();
    const secondPage = await secondPageResponse;
    assert.equal(
      secondPage.status(),
      200,
      `Public roaming page 2 must return HTTP 200, got ${secondPage.status()} (Retry-After: ${secondPage.headers()["retry-after"] || "absent"}).`,
    );
    const secondPageData = await secondPage.json();
    assert.equal(secondPageData.current_page, 2, "Catalog page cursor drift.");
    assert.equal(secondPageData.last_page, 2, "Catalog page count drift.");
    assert.equal(secondPageData.total, 26, "Synthetic public catalog count drift.");
    assert.equal(secondPageData.data.length, 1, "Expected one final location.");
    await pub.getByText("Page 2 of 2 · 26 records", { exact: true }).waitFor();
    if (process.env.EV_ROAMING_VERIFY_RATE_LIMIT === "1") {
      const token = await page
        .locator("meta[name=csrf-token]")
        .getAttribute("content");
      for (let i = 0; i < 10; i++) {
        const response = await context.request.post(base + "/api/login", {
          headers: { Accept: "application/json", "X-CSRF-TOKEN": token },
          data: {
            email: `synthetic-throttle-${run}@example.test`,
            password: "synthetic-invalid-password",
          },
        });
        assert(
          [422, 429].includes(response.status()),
          "Only rejected synthetic logins may consume the test budget.",
        );
        if (response.status() === 429) break;
      }
    }
    await page
      .locator("#account [name=email]")
      .fill(`roaming-owner-${run}@example.test`);
    await page.locator("#account [name=password]").fill(password);
    await login();
    if (process.env.EV_ROAMING_VERIFY_RATE_LIMIT === "1")
      assert(
        observedLogin429,
        "The real authentication limiter must reject excess requests.",
      );
    await ops
      .getByRole("heading", { name: `Synthetic owner ${run}`, exact: true })
      .waitFor();
    assert.equal(
      await ops.getByText(`Synthetic other ${run}`, { exact: true }).count(),
      0,
    );
    assert.equal(
      await ops
        .getByRole("button", { name: "Revoke authorization", exact: true })
        .count(),
      0,
    );
    let failRecordLoad = true;
    await page.route(
      "**/api/ocpi/providers/*/records/locations?*",
      async (route) => {
        if (failRecordLoad) {
          failRecordLoad = false;
          await route.fulfill({
            status: 503,
            contentType: "application/json",
            body: '{"message":"Synthetic temporary outage"}',
          });
        } else await route.continue();
      },
    );
    await ops.getByRole("button", { name: "Locations", exact: true }).click();
    const detail = ops.locator("[data-roaming-detail]");
    await detail
      .getByText("Unable to load partner data. Please retry.", { exact: true })
      .waitFor();
    await detail.getByRole("button", { name: "Retry", exact: true }).click();

    await detail
      .getByText("Page 1 of 2 · 26 records", { exact: true })
      .waitFor();
    await detail.getByRole("button", { name: "Next", exact: true }).click();
    await detail
      .getByText("Page 2 of 2 · 26 records", { exact: true })
      .waitFor();
    await ops
      .getByRole("button", { name: "Charge detail records", exact: true })
      .click();
    await detail
      .getByText("Partner session and CDR agree", { exact: true })
      .waitFor();
    await detail
      .getByText("Partner reconciliation requires review", { exact: true })
      .waitFor();
    await detail
      .getByText("Session and CDR energy differ", { exact: true })
      .waitFor();
    assert.equal(
      await detail
        .getByText("Source comparison does not authorize billing", {
          exact: true,
        })
        .count(),
      2,
    );
    assert.equal(
      (await detail.textContent()).includes("PRIVATE-CDR-DRIVER-TOKEN"),
      false,
    );
    await page.locator("#language").click();
    await pub
      .getByRole("heading", { name: "مواقع شبكات التجوال", exact: true })
      .waitFor();
    assert.equal(await page.locator("html").getAttribute("dir"), "rtl");
    await pub
      .getByText("مواصفات الشريك المعلنة: كابل · DC · 800 فولت · 125 أمبير · 95000 واط", { exact: true })
      .first()
      .waitFor();
    assert.equal(
      await ops.getByText(`Synthetic owner ${run}`, { exact: true }).count(),
      1,
    );
    await page.setViewportSize({ width: 390, height: 844 });
    assert(
      await page.evaluate(
        () => document.documentElement.scrollWidth <= innerWidth + 1,
      ),
      "phone horizontal overflow",
    );
    await page.locator("#logout").click();
    await page.waitForFunction(
      () => document.querySelector("#roaming-operations").hidden,
    );
    assert.equal(await ops.textContent(), "");
    await page.locator("#language").click();
    await page
      .locator("#account [name=email]")
      .fill(`roaming-admin-${run}@example.test`);
    await page.locator("#account [name=password]").fill(password);
    await login();
    await ops.getByText(`Synthetic owner ${run}`, { exact: true }).waitFor();
    const card = ops
      .locator("article")
      .filter({
        has: page.getByText(`Synthetic owner ${run}`, { exact: true }),
      })
      .first();
    page.on("dialog", (dialog) => dialog.accept());
    // Revocation must remove every location from this run's already-scoped
    // public search. Other test suites may still publish unrelated locations.
    // Assert the real API is empty AND the correct filtered empty-state UI.
    // Login/locale refreshes may already have this identical URL in flight.
    // A response arriving after the click is not proof its read began after
    // revocation. Observe the server acknowledgement, then bind to a NEW read.
    let revocationAcknowledged = false;
    const postRevocationReads = new WeakSet();
    const isRevocation = response =>
      /^\/api\/ocpi\/providers\/\d+\/authorization$/.test(new URL(response.url()).pathname) &&
      response.request().method() === "PATCH";
    const observeRevocation = response => {
      if (isRevocation(response) && response.status() === 200) revocationAcknowledged = true;
    };
    const observeCatalog = request => {
      const url = new URL(request.url());
      if (revocationAcknowledged && request.method() === "GET" &&
          url.pathname === "/api/roaming/locations" &&
          url.searchParams.get("q") === run && url.searchParams.get("page") === "1") {
        postRevocationReads.add(request);
      }
    };
    page.on("response", observeRevocation);
    page.on("request", observeCatalog);
    const authorizationResponse = page.waitForResponse(isRevocation);
    const revokedCatalogResponse = page.waitForResponse(response =>
      postRevocationReads.has(response.request()));
    await card
      .getByRole("button", { name: "Revoke authorization", exact: true })
      .click();
    await card
      .getByText("Connection authorization revoked.", { exact: true })
      .waitFor();
    const authorization = await authorizationResponse;
    assert.equal(authorization.status(), 200, "Revocation must be acknowledged by the server.");
    assert.equal((await authorization.json()).authorized, false, "Server must retain the revoked authority.");
    const revokedCatalog = await revokedCatalogResponse;
    page.off("response", observeRevocation);
    page.off("request", observeCatalog);
    assert.equal(
      revokedCatalog.status(),
      200,
      "Revoked partner catalog must remain readable but empty.",
    );
    const revokedPage = await revokedCatalog.json();
    assert.equal(revokedPage.total, 0, "Revoked location still publicly visible.");
    assert.deepEqual(revokedPage.data, [], "Revoked records leaked to public search.");
    await pub
      .getByText("No matching partner locations", { exact: true })
      .waitFor();
    assert.deepEqual(errors, []);
    console.log(
      "PASS: real Laravel roaming pagination, failed-load recovery, owner isolation, revocation, safe text, Arabic RTL, phone layout and logout cleanup.",
    );
  } finally {
    await browser.close();
    fixture("clean");
  }
})().catch((e) => {
  console.error(e);
  process.exitCode = 1;
});
