// Actual isolated Laravel customer UI; no erasure, export or financial mutation.
const { chromium } = require("playwright");
const assert = require("node:assert/strict");
const { withPrivacyFixture } = require("./helpers/privacy-local.cjs");
withPrivacyFixture(async (fixture) => {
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
    await page.goto(fixture.base);
    await page
      .locator("#account [name=email]")
      .fill(fixture.accounts.customer.email);
    await page
      .locator("#account [name=password]")
      .fill(fixture.accounts.customer.password);
    const login = page.waitForResponse(
      (r) =>
        new URL(r.url()).pathname === "/api/login" &&
        r.request().method() === "POST",
    );
    await page.locator("button[value=login]").click();
    assert.equal((await login).status(), 200);
    const root = page.locator("#account-privacy");
    const form = root.getByRole("form", {
      name: "Personal privacy rights request",
    });
    await form.waitFor();
    await form.getByLabel("Request kind").selectOption("erasure");
    await form
      .getByLabel("Private request details")
      .fill("Review my retained <b>personal</b> data.");
    let attempts = 0,
      firstId;
    const identities = [];
    await page.route("**/api/account/privacy-requests", async (route) => {
      if (route.request().method() !== "POST") return route.continue();
      attempts++;
      identities.push(route.request().postDataJSON().idempotency_key);
      if (attempts === 1) {
        const reply = await route.fetch();
        assert.equal(reply.status(), 201);
        firstId = (await reply.json()).id;
        return route.abort("failed");
      }
      return route.continue();
    });
    await form.locator("button[type=submit]").click();
    await root
      .getByText(
        "Request could not be confirmed. Check history or retry the unchanged request safely.",
        { exact: true },
      )
      .waitFor();
    await page.locator("#language").click();
    const arabicForm = root.getByRole("form", {
      name: "طلب ممارسة حقوق الخصوصية الشخصية",
    });
    await arabicForm.getByRole("button", {
      name: "إرسال طلب الخصوصية", exact: true,
    }).waitFor();
    await root.getByText(
      "تعذّر تأكيد الطلب. تحقّق من السجل أو أعد إرسال الطلب دون تغيير.",
      { exact: true },
    ).waitFor();
    assert.equal(await arabicForm.getByLabel("نوع الطلب", { exact: true }).inputValue(), "erasure");
    assert.equal(
      await arabicForm.getByLabel("تفاصيل الطلب الخاص", { exact: true }).inputValue(),
      "Review my retained <b>personal</b> data.",
    );
    assert.equal(attempts, 1);
    await page.locator("#language").click();
    await form.locator("button[type=submit]").click();
    await root
      .getByText(
        "Request recorded for manual review. No data has been automatically deleted.",
        { exact: true },
      )
      .waitFor();
    assert.equal(attempts, 2);
    assert.equal(identities[0], identities[1]);
    assert.match(identities[0], /^[0-9a-f-]{36}$/);
    const card = root
      .locator("article")
      .filter({ hasText: `Request #${firstId} ·` });
    assert.equal(await root.locator("article").count(), 1);
    assert.equal(await card.locator("b").count(), 0);
    // A failed authoritative refresh must immediately remove stale private
    // withdrawal controls, not leave a previously authorized action exposed.
    const failHistory = async (route) => {
      if (route.request().method() !== "GET") return route.continue();
      await route.fulfill({
        status: 503,
        contentType: "application/json",
        body: JSON.stringify({message:"Synthetic private history read failure"}),
      });
    };
    await page.route("**/api/account/privacy-requests*", failHistory);
    const refresh = root.getByRole("button", {
      name: "Refresh requests", exact: true,
    });
    await refresh.click();
    await root.getByText(/Could not load your request history/).waitFor();
    assert.equal(await root.getByRole("button", {
      name: "Withdraw request", exact: true,
    }).count(), 0);
    assert.equal(await root.locator("article").count(), 0);
    await page.unroute("**/api/account/privacy-requests*", failHistory);
    await refresh.click();
    await card.getByRole("button", {
      name: "Withdraw request", exact: true,
    }).waitFor();
    await card
      .getByRole("button", {
        name: "Withdraw request",
        exact: true,
      })
      .click();
    await card.getByText(/Withdrawn/).waitFor();
    assert.equal(
      await root
        .getByRole("button", {
          name: "Withdraw request",
          exact: true,
        })
        .count(),
      0,
    );
    const me = await page.request.get(fixture.base + "/api/me");
    assert.equal(me.status(), 200);
    await page.locator("#language").click();
    assert.equal(await page.locator("html").getAttribute("dir"), "rtl");
    await root.getByRole("button", {
      name: "تحديث الطلبات", exact: true,
    }).waitFor();
    assert.equal(await refresh.count(), 0);
    await root.getByText(`الطلب رقم ${firstId} · طلب مراجعة الحذف · مسحوب`, {
      exact: true,
    }).waitFor();
    await page.locator("#logout").click();
    await page.locator("#account").waitFor({ state: "visible" });
    assert.equal(await root.innerText(), "");
    assert.deepEqual(errors, []);
    console.log(
      "PASS actual canonical customer privacy UI: committed lost response, same-key retry, owner history, withdrawal, account retention and logout/RTL privacy. No erasure/payment.",
    );
  } finally {
    await browser.close();
  }
}).catch((e) => {
  console.error(e.message);
  process.exitCode = 1;
});
