// Real Laravel and browser. Internal encrypted evidence only; no live/provider submission.
const { chromium } = require("playwright"),
  { execFileSync } = require("node:child_process"),
  { randomBytes, createHash } = require("node:crypto"),
  fs = require("node:fs"),
  assert = require("node:assert/strict");
execFileSync(process.execPath, ["tests/case-evidence-client.cjs"], {
  stdio: "inherit",
});
(async () => {
  const run = randomBytes(4).toString("hex"),
    password = randomBytes(24).toString("hex") + "aA9!";
  const f = JSON.parse(
    execFileSync(
      "./scripts/php",
      ["tests/Fixtures/payment-case-evidence.php", run, password],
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
  try {
    async function login(role) {
      const context = await browser.newContext(),
        p = await context.newPage();
      p.setDefaultTimeout(25000);
      p.on("pageerror", (e) => errors.push(e.message));
      await p.goto("http://127.0.0.1:8000");
      await p
        .locator("#account [name=email]")
        .fill(`payout-${role}-${run}@example.test`);
      await p.locator("#account [name=password]").fill(password);
      const pending = p.waitForResponse(
        (r) =>
          r.url().endsWith("/api/login") && r.request().method() === "POST",
      );
      await p.locator("button[value=login]").click();
      assert.equal((await pending).status(), 200);
      await p.locator('a[href="#commercial-finance"]').click();
      await p.locator("[data-payment-case-evidence]").waitFor();
      return p;
    }
    async function open(p, checkCaseLanguage = false) {
      const panel = p.locator("[data-payment-case-evidence]");
      const card = panel.locator(`[data-case-id="${f.case_id}"]`);
      const listRequests = [];
      const recordListRequest = (request) => {
        const url = new URL(request.url());
        if (url.pathname === "/api/commercial/cases" && url.search === "?page=1")
          listRequests.push(request.method());
      };
      if (checkCaseLanguage) p.on("request", recordListRequest);
      await panel
        .getByRole("button", {
          name: "Open internal dispute evidence",
          exact: true,
        })
        .click();
      if (checkCaseLanguage) {
        const caseStatus = card.locator("[data-case-status]");
        const reason = card.getByText("Synthetic private evidence review", { exact: true });
        await caseStatus.filter({ hasText: /^Open internal case$/ }).waitFor();
        await p.locator("#language").click();
        await caseStatus.filter({ hasText: /^القضية الداخلية مفتوحة$/ }).waitFor();
        assert.equal(await p.locator("html").getAttribute("dir"), "rtl");
        assert.equal(await reason.isVisible(), true);
        await p.locator("#language").click();
        await caseStatus.filter({ hasText: /^Open internal case$/ }).waitFor();
        assert.equal(await p.locator("html").getAttribute("dir"), "ltr");
        assert.deepEqual(listRequests, ["GET"]);
        p.off("request", recordListRequest);
      }
      await card
        .getByRole("button", {
          name: "Open private case evidence",
          exact: true,
        })
        .click();
      await panel.locator("input[type=file]").waitFor();
      return panel;
    }
    const customer = await login("customer"),
      panel = await open(customer, true),
      file = Buffer.from("%PDF-1.4\nSynthetic private browser evidence");
    const path = `/api/commercial/cases/${f.case_id}/evidence`;
    const evidenceRequests = [];
    const uploadKeys = [];
    customer.on("request", (request) => {
      if (new URL(request.url()).pathname === path)
        evidenceRequests.push(request.method());
    });
    let lost = true,
      failedConfirmedRefresh = false,
      hidConfirmedReceipt = false,
      contradictedConfirmedReceipt = false,
      mismatchedConfirmedPage = false,
      mismatchedReceiptClock = false,
      original;
    await customer.route((url) => url.pathname === path, async (route) => {
      const request = route.request();
      if (request.method() === "GET" && uploadKeys.length === 2 && !failedConfirmedRefresh) {
        failedConfirmedRefresh = true;
        return route.abort("connectionfailed");
      }
      if (request.method() === "GET" && failedConfirmedRefresh && !hidConfirmedReceipt) {
        hidConfirmedReceipt = true;
        const response = await route.fetch();
        const page = await response.json();
        return route.fulfill({ response, json: { ...page, data: [], total: 0, can_upload: true } });
      }
      if (request.method() === "GET" && hidConfirmedReceipt && !contradictedConfirmedReceipt) {
        contradictedConfirmedReceipt = true;
        const response = await route.fetch();
        const page = await response.json();
        assert.equal(page.data[0].id, original);
        return route.fulfill({
          response,
          json: { ...page, data: [{ ...page.data[0], kind: "other" }] },
        });
      }
      if (request.method() === "GET" && contradictedConfirmedReceipt && !mismatchedConfirmedPage) {
        mismatchedConfirmedPage = true;
        const response = await route.fetch();
        const page = await response.json();
        assert.equal(page.current_page, 1);
        assert.equal(page.data[0].id, original);
        return route.fulfill({ response, json: { ...page, current_page: 2, last_page: 2 } });
      }
      if (request.method() === "GET" && mismatchedConfirmedPage && !mismatchedReceiptClock) {
        mismatchedReceiptClock = true;
        const response = await route.fetch();
        const page = await response.json();
        assert.equal(page.current_page, 1);
        assert.equal(page.data[0].id, original);
        assert.notEqual(page.data[0].created_at, "2000-01-01 00:00:00");
        return route.fulfill({
          response,
          json: { ...page, data: [{ ...page.data[0], created_at: "2000-01-01 00:00:00" }] },
        });
      }
      if (request.method() !== "POST") return route.continue();
      const submitted = await new Request(request.url(), {
        method: "POST",
        headers: { "content-type": request.headers()["content-type"] },
        body: request.postDataBuffer(),
      }).formData();
      assert.equal(submitted.get("kind"), "receipt");
      const key = submitted.get("idempotency_key");
      assert.equal(typeof key, "string");
      assert(key.length > 0);
      uploadKeys.push(key);
      const response = await route.fetch();
      assert.equal(response.status(), 201);
      const body = await response.json();
      original ??= body.id;
      if (lost) {
        lost = false;
        return route.abort("connectionfailed");
      }
      assert.equal(body.id, original);
      return route.fulfill({ response });
    });
    await panel.locator("select").selectOption("receipt");
    await panel.locator("input[type=file]").setInputFiles({
      name: "private.pdf",
      mimeType: "application/pdf",
      buffer: file,
    });
    await panel.locator("input[type=checkbox]").check();
    const caseList = (url) => url.pathname === "/api/commercial/cases" && url.search === "?page=1";
    let interruptedListReads = 0;
    const interruptCaseList = async (route) => {
      assert.equal(route.request().method(), "GET");
      interruptedListReads++;
      if (interruptedListReads === 1) return route.abort("connectionfailed");
      const response = await route.fetch();
      const page = await response.json();
      assert.equal(page.current_page, 1);
      return route.fulfill({
        response,
        json: { ...page, current_page: 2, last_page: 2 },
      });
    };
    await customer.route(caseList, interruptCaseList);
    await customer.locator("#language").click();
    await panel.getByRole("button", { name: "العودة إلى النزاعات", exact: true }).click();
    await panel.getByRole("status").getByText("الطلب غير مؤكد أو غير متاح. حدّث قبل إعادة المحاولة.", { exact: true }).waitFor();
    await panel.getByRole("button", { name: "العودة إلى النزاعات", exact: true }).click();
    await panel.getByRole("status").getByText("الطلب غير مؤكد أو غير متاح. حدّث قبل إعادة المحاولة.", { exact: true }).waitFor();
    await customer.unroute(caseList, interruptCaseList);
    assert.equal(interruptedListReads, 2);
    assert.equal(await panel.locator("input[type=checkbox]").isChecked(), true);
    assert.equal(await panel.locator("input[type=file]").evaluate((input) => input.files[0]?.name), "private.pdf");
    await customer.locator("#language").click();
    await panel
      .getByRole("button", { name: "Upload private evidence", exact: true })
      .click();
    const feedback = panel.getByRole("status");
    const englishWarning = "Request unconfirmed or unavailable. Refresh before retrying.";
    const arabicWarning = "الطلب غير مؤكد أو غير متاح. حدّث قبل إعادة المحاولة.";
    async function assertUploadFields(captions) {
      const form = panel.locator("form");
      for (const [control, caption] of captions) {
        const label = form.locator("label").filter({ has: customer.locator(control) });
        await label.getByText(caption, { exact: true }).waitFor();
      }
      const category = form.locator("select[name=kind]");
      assert.equal(await category.inputValue(), "receipt");
      assert.equal(await category.isDisabled(), true);
      assert.equal(await form.locator("input[name=consent]").isChecked(), true);
      assert.equal(
        await form.locator("input[name=document]").evaluate((input) => input.files[0]?.name),
        "private.pdf",
      );
    }
    await feedback.getByText(englishWarning, { exact: true }).waitFor();
    assert.equal(await panel.locator("select").isDisabled(), true);
    assert.deepEqual(evidenceRequests, ["POST"]);
    await customer.locator("#language").click();
    await feedback.getByText(arabicWarning, { exact: true }).waitFor();
    await assertUploadFields([
      ["select[name=kind]", "فئة الدليل"],
      ["input[name=document]", "اختيار دليل خاص حتى 4 ميبيبايت"],
      ["input[name=consent]", "أوافق على مشاركة الملف مع أطراف الفاتورة والمراجعين المصرح لهم."],
    ]);
    await customer.locator("#language").click();
    await feedback.getByText(englishWarning, { exact: true }).waitFor();
    await assertUploadFields([
      ["select[name=kind]", "Evidence category"],
      ["input[name=document]", "Choose private evidence up to 4 MiB"],
      ["input[name=consent]", "I consent to sharing this file with the invoice parties and authorized reviewers."],
    ]);
    assert.deepEqual(evidenceRequests, ["POST"]);
    assert.equal(uploadKeys.length, 1);
    await panel
      .getByRole("button", { name: "Upload private evidence", exact: true })
      .click();
    await feedback.getByText("Upload confirmed. Refresh the evidence list to view the receipt.", { exact: true }).waitFor();
    await panel.getByRole("button", { name: "Refresh evidence list", exact: true }).waitFor();
    assert.equal(await panel.locator("input[name=document]").isDisabled(), true);
    assert.deepEqual(evidenceRequests, ["POST", "POST", "GET"]);
    await customer.locator("#language").click();
    await feedback.getByText("تم تأكيد الرفع. حدّث قائمة الأدلة لعرض الإيصال.", { exact: true }).waitFor();
    assert.deepEqual(evidenceRequests, ["POST", "POST", "GET"]);
    await panel.getByRole("button", { name: "تحديث قائمة الأدلة", exact: true }).click();
    await feedback.getByText("تم تأكيد الرفع. حدّث قائمة الأدلة لعرض الإيصال.", { exact: true }).waitFor();
    assert.equal(await panel.locator("input[type=file]").isDisabled(), true);
    assert.equal(await panel.getByRole("button", { name: "رفع دليل خاص", exact: true }).count(), 0);
    assert.deepEqual(evidenceRequests, ["POST", "POST", "GET", "GET"]);
    await panel.getByRole("button", { name: "تحديث قائمة الأدلة", exact: true }).click();
    await feedback.getByText("تم تأكيد الرفع. حدّث قائمة الأدلة لعرض الإيصال.", { exact: true }).waitFor();
    assert.equal(await panel.getByRole("button", { name: "تنزيل دليل خاص متحقق منه", exact: true }).count(), 0);
    assert.deepEqual(evidenceRequests, ["POST", "POST", "GET", "GET", "GET"]);
    await panel.getByRole("button", { name: "تحديث قائمة الأدلة", exact: true }).click();
    await feedback.getByText("تم تأكيد الرفع. حدّث قائمة الأدلة لعرض الإيصال.", { exact: true }).waitFor();
    assert.equal(mismatchedConfirmedPage, true);
    assert.equal(await panel.getByRole("button", { name: "تنزيل دليل خاص متحقق منه", exact: true }).count(), 0);
    assert.equal(await panel.locator("input[type=file]").isDisabled(), true);
    assert.deepEqual(evidenceRequests, ["POST", "POST", "GET", "GET", "GET", "GET"]);
    await panel.getByRole("button", { name: "تحديث قائمة الأدلة", exact: true }).click();
    await feedback.getByText("تم تأكيد الرفع. حدّث قائمة الأدلة لعرض الإيصال.", { exact: true }).waitFor();
    assert.equal(mismatchedReceiptClock, true);
    assert.equal(await panel.locator("[data-case-evidence-time]").count(), 0);
    assert.equal(await panel.locator("input[type=file]").isDisabled(), true);
    assert.deepEqual(evidenceRequests, ["POST", "POST", "GET", "GET", "GET", "GET", "GET"]);
    await panel.getByRole("button", { name: "تحديث قائمة الأدلة", exact: true }).click();
    await panel.getByRole("button", { name: "تنزيل دليل خاص متحقق منه", exact: true }).waitFor();
    await customer.locator("#language").click();
    await panel
      .getByRole("button", {
        name: "Download verified private evidence",
        exact: true,
      })
      .waitFor();
    assert.deepEqual(evidenceRequests, ["POST", "POST", "GET", "GET", "GET", "GET", "GET", "GET"]);
    assert.deepEqual(uploadKeys, [uploadKeys[0], uploadKeys[0]]);
    const rows = await customer.evaluate(
      async (id) =>
        (await fetch(`/api/commercial/cases/${id}/evidence`)).json(),
      f.case_id,
    );
    assert.equal(rows.total, 1);
    assert.equal(rows.data[0].provider_submitted, false);
    async function assertEvidenceTime(page, evidence, language) {
      const time = page.locator(`[data-case-evidence-time="${evidence.id}"]`);
      const expected = await page.evaluate(
        ({ value, locale }) => window.EvStationTime.serverEventTime(value, locale),
        { value: evidence.created_at, locale: language },
      );
      assert.match(expected, /\(UTC\)$/);
      await page.waitForFunction(
        ({ id, label }) =>
          document.querySelector(`[data-case-evidence-time="${id}"]`)
            ?.textContent === label,
        { id: evidence.id, label: expected },
      );
      const source = evidence.created_at;
      const explicitUtc = /^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}(?:\.\d{1,6})?$/.test(source)
        ? source.replace(" ", "T") + "Z"
        : source;
      assert.equal(
        await time.getAttribute("datetime"),
        new Date(explicitUtc).toISOString(),
      );
      return expected;
    }
    const englishTime = await assertEvidenceTime(customer, rows.data[0], "en");
    assert.equal(rows.data[0].kind, "receipt");
    await panel.locator("[data-case-evidence-category]")
      .filter({ hasText: /^Receipt$/ }).waitFor();
    assert(!("storage_path" in rows.data[0]));
    const download = customer.waitForEvent("download");
    await panel
      .getByRole("button", {
        name: "Download verified private evidence",
        exact: true,
      })
      .click();
    const received = await download;
    const saved = await received.path();
    assert.equal(
      createHash("sha256").update(fs.readFileSync(saved)).digest("hex"),
      rows.data[0].sha256,
    );
    const vendor = await login("vendor"),
      vp = await open(vendor);
    await vp
      .getByRole("button", {
        name: "Download verified private evidence",
        exact: true,
      })
      .waitFor();
    await vendor.setViewportSize({ width: 390, height: 844 });
    for (const theme of ["light", "dark"]) {
      await vendor.locator("#theme-choice").selectOption(theme);
      assert.equal(
        await vendor.evaluate(
          () => document.documentElement.scrollWidth <= innerWidth + 1,
        ),
        true,
      );
    }
    await vendor.locator("#language").click();
    await vendor.waitForFunction(() => document.documentElement.dir === "rtl");
    assert.equal(await vp.locator("[data-case-evidence-time]").count(), 1);
    await vp.locator("[data-case-evidence-category]")
      .filter({ hasText: /^إيصال$/ }).waitFor();
    assert.notEqual(
      await assertEvidenceTime(vendor, rows.data[0], "ar"),
      englishTime,
    );
    assert.equal(
      await vendor.evaluate(
        () => document.documentElement.scrollWidth <= innerWidth + 1,
      ),
      true,
    );
    const vendorDownloadPath = path + "/" + rows.data[0].id;
    const downloadFailures = [503, 404];
    const failVendorDownload = (route) => {
      assert.equal(route.request().method(), "GET");
      const status = downloadFailures.shift();
      assert([503, 404].includes(status));
      return route.fulfill({ status });
    };
    const vendorDownload = (url) => url.pathname === vendorDownloadPath;
    await vendor.route(vendorDownload, failVendorDownload);
    const arabicDownload = vp.getByRole("button", {
      name: "تنزيل دليل خاص متحقق منه", exact: true,
    });
    const vendorStatus = vp.getByRole("status");
    await arabicDownload.focus();
    await vendor.keyboard.press("Enter");
    await vendorStatus.getByText(arabicWarning, { exact: true }).waitFor();
    assert.equal(await vp.locator("[data-case-evidence-time]").count(), 1);
    assert(await arabicDownload.evaluate((button) => button === document.activeElement));
    await vendor.keyboard.press("Enter");
    await vendorStatus.getByText(arabicWarning, { exact: true }).waitFor();
    assert.equal(await vp.locator("[data-case-evidence-time]").count(), 0);
    assert.equal(await arabicDownload.count(), 0);
    assert.equal(await vp.locator("input[type=file]").count(), 0);
    const openCases = vp.getByRole("button", {
      name: "فتح أدلة النزاعات الداخلية", exact: true,
    });
    assert(await openCases.evaluate((button) => button === document.activeElement));
    assert.deepEqual(downloadFailures, []);
    await vendor.unroute(vendorDownload, failVendorDownload);

    // Exercise the production settings endpoint on the disposable fixture
    // and restore its seeded Arabic policy before the other assertions.
    const admin = await login("maker");
    await admin.locator('a[href="#admin"]').click();
    const languageForm = admin.locator("#admin-language-form");
    const arabicSetting = languageForm.locator('[name="arabic_enabled"]');
    async function setArabicPolicy(enabled) {
      await admin.locator("#admin-language-refresh").click();
      await arabicSetting.waitFor();
      if ((await arabicSetting.isChecked()) === enabled) return;
      const saved = admin.waitForResponse((response) =>
        new URL(response.url()).pathname === "/api/admin/settings/languages" &&
        response.request().method() === "PUT"
      );
      await arabicSetting.setChecked(enabled);
      await languageForm.locator('button[type="submit"]').click();
      const response = await saved;
      assert.equal(response.status(), 200);
      const receipt = await response.json();
      assert.equal(receipt.default_language, "en");
      assert.equal(receipt.arabic_enabled, enabled);
      assert.deepEqual(receipt.enabled_languages, enabled ? ["en", "ar"] : ["en"]);
      await admin.locator("#admin-language-status")
        .getByText("Language settings saved.", { exact: true }).waitFor();
    }
    const scope = "/api/commercial/cases";
    const policyEvidenceRequests = [];
    const recordEvidenceRequest = (request) => {
      const pathname = new URL(request.url()).pathname;
      if (pathname === scope || pathname.startsWith(scope + "/"))
        policyEvidenceRequests.push(request.method());
    };
    vendor.on("request", recordEvidenceRequest);
    try {
      await setArabicPolicy(false);
      await vendor.evaluate(() => window.EvLocale.refreshLanguages());
      await vendorStatus.getByText(englishWarning, { exact: true }).waitFor();
      assert.equal(await vendor.locator("html").getAttribute("dir"), "ltr");
      await vendor.locator("#language").waitFor({ state: "hidden" });
      assert.equal(await vp.locator("[data-case-evidence-time]").count(), 0);
    } finally {
      await setArabicPolicy(true);
    }
    await vendor.evaluate(() => window.EvLocale.refreshLanguages());
    await vendorStatus.getByText(arabicWarning, { exact: true }).waitFor();
    await vendor.locator("#language").waitFor({ state: "visible" });
    assert.equal(await vendor.locator("html").getAttribute("dir"), "rtl");
    assert.equal(await vp.locator("[data-case-evidence-time]").count(), 0);
    assert.equal(await arabicDownload.count(), 0);
    assert.deepEqual(policyEvidenceRequests, []);
    vendor.off("request", recordEvidenceRequest);

    await vendor.locator("#language").click();
    await vendorStatus.getByText(englishWarning, { exact: true }).waitFor();
    await open(vendor);
    await vp.getByRole("button", {
      name: "Download verified private evidence", exact: true,
    }).waitFor();
    await assertEvidenceTime(vendor, rows.data[0], "en");
    await admin.locator('a[href="#commercial-finance"]').click();
    const ap = await open(admin);
    await ap
      .getByRole("button", {
        name: "Download verified private evidence",
        exact: true,
      })
      .waitFor();
    const foreign = await login("foreign"),
      fp = foreign.locator("[data-payment-case-evidence]");
    await fp
      .getByRole("button", {
        name: "Open internal dispute evidence",
        exact: true,
      })
      .click();
    await fp.getByText("No records.", { exact: true }).waitFor();
    const denied = await foreign.evaluate(
      async ({ id, evidence }) =>
        (await fetch(`/api/commercial/cases/${id}/evidence/${evidence}`))
          .status,
      { id: f.case_id, evidence: rows.data[0].id },
    );
    assert.equal(denied, 404);
    assert.deepEqual(errors, []);
    console.log(
      "PASS actual Laravel customer lost-ack evidence replay, one encrypted private record, verified download/hash, vendor/Admin review access, foreign denial, EN/AR RTL and Light/Dark390px. No provider submission or real refund.",
    );
  } finally {
    await browser.close();
  }
})().catch((e) => {
  console.error(e);
  process.exitCode = 1;
});
