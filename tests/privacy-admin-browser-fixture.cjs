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
    // Serve the fixture on a synthetic loopback origin so the browser's
    // real secure-context APIs are available to the private request form.
    const fixtureUrl = "http://127.0.0.1:8000/privacy-renderer-fixture";
    await page.route(fixtureUrl, (route) => route.fulfill({
      contentType: "text/html",
      body: '<!doctype html><html><body><section id="account-privacy"></section><section id="admin-privacy"></section></body></html>',
    }));
    await page.goto(fixtureUrl);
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
    await page.evaluate(() => {
      const fixture = window.fixture;
      fixture.selfPosts = [];
      fixture.selfReads = 0;
      let rows = [];
      const selfApi = async (path, method = "GET", body) => {
        if (method === "POST" && path === "account/privacy-requests") {
          fixture.selfPosts.push(body);
          rows = [{ id: 23, kind: body.kind, status: "pending",
            details: body.details, created_at: "2026-11-07T12:00:00Z" }];
          if (fixture.selfPosts.length === 1) throw Error("Synthetic lost acknowledgement");
          return { id: 23 };
        }
        if (method !== "GET" || path !== "account/privacy-requests")
          throw Error("Unexpected synthetic privacy action");
        fixture.selfReads++;
        return { data: rows, current_page: 1, last_page: 1, total: rows.length };
      };
      window.EvPrivacyRequests.setSelfActor({ id: 2, role: "vendor" }, selfApi);
    });
    const privacy = page.locator("#account-privacy");
    const englishForm = privacy.getByRole("form", {
      name: "Personal privacy rights request", exact: true,
    });
    const privateDraft = "Keep this private test draft during language updates.";
    await englishForm.getByLabel("Request kind", { exact: true }).selectOption("correction");
    const englishDetails = englishForm.getByLabel("Private request details", { exact: true });
    await englishDetails.fill(privateDraft);
    await englishForm.getByRole("button", { name: "Submit privacy request", exact: true }).click();
    const englishNotice = privacy.getByText(
      "Request could not be confirmed. Check history or retry the unchanged request safely.",
      { exact: true },
    );
    await englishNotice.waitFor();
    await englishDetails.focus();

    async function setArabicPolicy(enabled, revision) {
      await page.evaluate(async ({ enabled, revision }) => {
        window.fixture.languagePolicy = {
          default_language: "en",
          enabled_languages: enabled ? ["en", "ar"] : ["en"],
          revision,
        };
        await window.EvLocale.refreshLanguages();
      }, { enabled, revision });
    }
    const arabicForm = privacy.getByRole("form", {
      name: "طلب ممارسة حقوق الخصوصية الشخصية", exact: true,
    });
    const arabicDetails = arabicForm.getByLabel("تفاصيل الطلب الخاص", { exact: true });
    const arabicNotice = privacy.getByText(
      "تعذّر تأكيد الطلب. تحقّق من السجل أو أعد إرسال الطلب دون تغيير.",
      { exact: true },
    );
    await setArabicPolicy(true, 4);
    await arabicNotice.waitFor();
    assert.equal(await arabicDetails.inputValue(), privateDraft);
    assert(await arabicDetails.evaluate((field) => field === document.activeElement));
    await setArabicPolicy(false, 5);
    await englishNotice.waitFor();
    assert.equal(await page.locator("html").getAttribute("dir"), "ltr");
    assert(await englishDetails.evaluate((field) => field === document.activeElement));
    await setArabicPolicy(true, 6);
    await arabicNotice.waitFor();
    assert.equal(await page.locator("html").getAttribute("dir"), "rtl");
    assert.equal(await arabicDetails.inputValue(), privateDraft);
    assert.equal(await arabicForm.getByLabel("نوع الطلب", { exact: true }).inputValue(), "correction");
    assert.deepEqual(await page.evaluate(() => [window.fixture.selfReads, window.fixture.selfPosts.length]), [1, 1]);
    await arabicForm.getByRole("button", { name: "إرسال طلب الخصوصية", exact: true }).click();
    await privacy.getByText(
      "سُجّل الطلب للمراجعة اليدوية. لم تُحذف أي بيانات تلقائيًا.",
      { exact: true },
    ).waitFor();
    const posts = await page.evaluate(() => window.fixture.selfPosts);
    assert.equal(posts.length, 2);
    assert.deepEqual(posts[0], posts[1]);
    assert.match(posts[0].idempotency_key, /^[0-9a-f-]{36}$/);
    assert.equal(await privacy.locator("article").count(), 1);
    await privacy.getByText("الطلب رقم 23 · تصحيح البيانات · قيد الانتظار", {
      exact: true,
    }).waitFor();
    await privacy.getByRole("button", { name: "سحب الطلب", exact: true }).waitFor();
    assert.equal(await arabicDetails.inputValue(), "");

    await page.evaluate(() => {
      window.fixture.contactActions = [];
      window.EvPrivacyRequests.setSelfActor({ id: 2, role: "vendor" }, async (path, method) => {
        window.fixture.contactActions.push([path, method]);
        if (path !== "account/privacy-requests" || method !== "GET")
          throw Error("Language changes must not send private mutations");
        return { current_page: 1, last_page: 1, total: 1, data: [{
          id: 24, kind: "erasure", status: "reviewing", created_at: "2026-11-07T12:00:00Z",
        }] };
      }, () => { throw Error("The synthetic draft must keep its session"); });
    });
    await privacy.getByRole("button", {
      name: "إزالة بيانات الهاتف الاختيارية", exact: true,
    }).click();
    const arabicContact = privacy.getByRole("form", {
      name: "تقليل بيانات الاتصال الاختيارية", exact: true,
    });
    const arabicPassword = arabicContact.getByLabel("كلمة المرور الحالية", { exact: true });
    await arabicPassword.fill("synthetic focus fixture");
    const arabicConsent = arabicContact.getByLabel("أوافق على إزالة بيانات الهاتف الاختيارية", { exact: true });
    await arabicConsent.check();
    await arabicPassword.focus();
    await setArabicPolicy(false, 7);
    const englishContact = privacy.getByRole("form", {
      name: "Optional contact minimization", exact: true,
    });
    const englishPassword = englishContact.getByLabel("Current password", { exact: true });
    assert(await englishPassword.evaluate((field) => field === document.activeElement));
    assert.equal(await englishPassword.inputValue(), "synthetic focus fixture");
    assert.equal(await englishContact.getByLabel("I agree to remove optional phone data", { exact: true }).isChecked(), true);
    await setArabicPolicy(true, 8);
    assert(await arabicPassword.evaluate((field) => field === document.activeElement));
    assert.equal(await arabicConsent.isChecked(), true);
    await privacy.getByRole("button", { name: "تأمين الحساب قبل الحذف", exact: true }).click();
    const arabicSecurity = privacy.getByRole("form", {
      name: "خطوة أمان اختيارية قبل الحذف", exact: true,
    });
    const arabicSecurityPassword = arabicSecurity.getByLabel("كلمة المرور الحالية", { exact: true });
    await arabicSecurityPassword.fill("synthetic security focus fixture");
    const arabicSecurityConsent = arabicSecurity.getByLabel("أوافق على إتلاف النسخ وإلغاء الجلسات", { exact: true });
    await arabicSecurityConsent.check();
    await arabicSecurityPassword.focus();
    await setArabicPolicy(false, 9);
    const englishSecurity = privacy.getByRole("form", {
      name: "Optional erasure security preparation", exact: true,
    });
    const englishSecurityPassword = englishSecurity.getByLabel("Current password", { exact: true });
    assert(await englishSecurityPassword.evaluate((field) => field === document.activeElement));
    assert.equal(await englishSecurityPassword.inputValue(), "synthetic security focus fixture");
    assert.equal(await englishSecurity.getByLabel("I agree to discard copies and revoke sessions", { exact: true }).isChecked(), true);
    await setArabicPolicy(true, 10);
    assert(await arabicSecurityPassword.evaluate((field) => field === document.activeElement));
    assert.equal(await arabicSecurityConsent.isChecked(), true);
    assert.deepEqual(await page.evaluate(() => window.fixture.contactActions), [
      ["account/privacy-requests", "GET"],
    ]);

    await page.evaluate(() => {
      window.fixture.copyActions = [];
      window.EvPrivacyRequests.setSelfActor({ id: 2, role: "vendor" }, async (path, method) => {
        window.fixture.copyActions.push([path, method]);
        if (path === "account/privacy-requests" && method === "GET")
          return { current_page: 1, last_page: 1, total: 1, data: [{
            id: 25, kind: "access", status: "closed_review", created_at: "2026-11-07T12:00:00Z",
            copy: { status: "available", expires_at: "2026-11-08T12:00:00Z" },
          }] };
        if (path === "account/privacy-requests/25/access-copy" && method === "POST")
          return { schema_version: 1, owner_id: 2, request_id: 25,
            scope: "self_service_account_copy", profile: { name: "Literal private الاسم" } };
        throw Error("Unexpected private copy request");
      });
    });
    const arabicPreview = privacy.getByRole("region", { name: "معاينة نسخة الحساب الخاصة", exact: true });
    const openCopy = privacy.getByRole("button", { name: "عرض نسخة الحساب الخاصة", exact: true });
    await openCopy.waitFor();
    assert.equal(await arabicPreview.count(), 0);
    await privacy.getByLabel("كلمة المرور الحالية", { exact: true }).fill("synthetic copy password");
    await openCopy.click();
    await arabicPreview.waitFor();
    await arabicPreview.focus();
    const verifiedCopy = await arabicPreview.textContent();
    assert.match(verifiedCopy, /Literal private الاسم/);
    await setArabicPolicy(false, 11);
    const englishPreview = privacy.getByRole("region", { name: "Private account copy preview", exact: true });
    assert(await englishPreview.evaluate((preview) => preview === document.activeElement));
    assert.equal(await englishPreview.textContent(), verifiedCopy);
    assert.equal(await privacy.getByRole("status").textContent(), "Your verified private account copy is ready to read.");
    assert.deepEqual(await page.evaluate(() => window.fixture.copyActions), [
      ["account/privacy-requests", "GET"], ["account/privacy-requests/25/access-copy", "POST"],
    ]);

    assert.deepEqual(errors, []);
    console.log(
      "PASS private Admin and vendor fixtures: review authorization, bilingual draft focus, and same-key retry. Synthetic API only.",
    );
  } finally {
    await browser.close();
  }
})().catch((e) => {
  console.error(e.message);
  process.exitCode = 1;
});
