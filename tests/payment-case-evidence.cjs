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
      const launcher = panel.getByRole("button", {
        name: "Open internal dispute evidence",
        exact: true,
      });
      await launcher.press("Enter");
      if (checkCaseLanguage) {
        await panel.getByRole("heading", { name: "Internal disputes", exact: true })
          .and(p.locator(":focus")).waitFor();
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
        .press("Enter");
      await panel.getByRole("heading", { name: `Private evidence for case #${f.case_id}`, exact: true })
        .and(p.locator(":focus")).waitFor();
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
      contradictedConfirmedTime = false,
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
      if (request.method() === "GET" && contradictedConfirmedReceipt && !contradictedConfirmedTime) {
        contradictedConfirmedTime = true;
        const response = await route.fetch();
        const page = await response.json();
        assert.equal(page.data[0].id, original);
        assert.notEqual(page.data[0].created_at, "2000-01-01T00:00:00Z");
        return route.fulfill({
          response,
          json: { ...page, data: [{ ...page.data[0], created_at: "2000-01-01T00:00:00Z" }] },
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
    const interruptCaseList = (route) => {
      assert.equal(route.request().method(), "GET");
      interruptedListReads++;
      return route.abort("connectionfailed");
    };
    await customer.route(caseList, interruptCaseList);
    await customer.locator("#language").click();
    const backInArabic = panel.getByRole("button", { name: "العودة إلى النزاعات", exact: true });
    await backInArabic.press("Enter");
    await panel.getByRole("status").getByText("الطلب غير مؤكد أو غير متاح. حدّث قبل إعادة المحاولة.", { exact: true }).waitFor();
    await backInArabic.and(customer.locator(":focus")).waitFor();
    await customer.unroute(caseList, interruptCaseList);
    assert.equal(interruptedListReads, 1);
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
      .press("Enter");
    await feedback.getByText("Upload confirmed. Refresh the evidence list to view the receipt.", { exact: true }).waitFor();
    await panel.getByRole("button", { name: "Refresh evidence list", exact: true })
      .and(customer.locator(":focus")).waitFor();
    assert.deepEqual(evidenceRequests, ["POST", "POST", "GET"]);
    await customer.locator("#language").click();
    await feedback.getByText("تم تأكيد الرفع. حدّث قائمة الأدلة لعرض الإيصال.", { exact: true }).waitFor();
    assert.deepEqual(evidenceRequests, ["POST", "POST", "GET"]);
    const refreshInArabic = panel.getByRole("button", { name: "تحديث قائمة الأدلة", exact: true });
    await refreshInArabic.press("Enter");
    await feedback.getByText("تم تأكيد الرفع. حدّث قائمة الأدلة لعرض الإيصال.", { exact: true }).waitFor();
    await refreshInArabic.and(customer.locator(":focus")).waitFor();
    assert.equal(await panel.locator("input[type=file]").isDisabled(), true);
    assert.equal(await panel.getByRole("button", { name: "رفع مستندات خاصة", exact: true }).count(), 0);
    assert.deepEqual(evidenceRequests, ["POST", "POST", "GET", "GET"]);
    await customer.keyboard.press("Enter");
    await feedback.getByText("تم تأكيد الرفع. حدّث قائمة الأدلة لعرض الإيصال.", { exact: true }).waitFor();
    await refreshInArabic.and(customer.locator(":focus")).waitFor();
    assert.equal(await panel.getByRole("button", { name: "تنزيل دليل خاص متحقق منه", exact: true }).count(), 0);
    assert.deepEqual(evidenceRequests, ["POST", "POST", "GET", "GET", "GET"]);
    await customer.keyboard.press("Enter");
    await feedback.getByText("تم تأكيد الرفع. حدّث قائمة الأدلة لعرض الإيصال.", { exact: true }).waitFor();
    await refreshInArabic.and(customer.locator(":focus")).waitFor();
    assert.equal(await panel.locator("[data-case-evidence-time]").count(), 0);
    assert.equal(await panel.locator("input[type=file]").isDisabled(), true);
    assert.deepEqual(evidenceRequests, ["POST", "POST", "GET", "GET", "GET", "GET"]);
    await customer.keyboard.press("Enter");
    await panel.getByRole("button", { name: "تنزيل دليل خاص متحقق منه", exact: true }).waitFor();
    await panel.getByRole("heading", { name: `الأدلة الخاصة للقضية #${f.case_id}`, exact: true })
      .and(customer.locator(":focus")).waitFor();
    await customer.locator("#language").click();
    await panel
      .getByRole("button", {
        name: "Download verified private evidence",
        exact: true,
      })
      .waitFor();
    assert.deepEqual(evidenceRequests, ["POST", "POST", "GET", "GET", "GET", "GET", "GET"]);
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
    await panel.getByRole("button", { name: "Back to disputes", exact: true }).press("Enter");
    await panel.locator(`[data-case-id="${f.case_id}"]`)
      .getByRole("button", { name: "Open private case evidence", exact: true })
      .and(customer.locator(":focus")).waitFor();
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
    const vendorDownload = vp.getByRole("button", {
      name: "تنزيل دليل خاص متحقق منه",
      exact: true,
    });
    const vendorLauncher = vp.getByRole("button", {
      name: "فتح أدلة النزاعات الداخلية",
      exact: true,
    });
    const downloadPath = (url) => url.pathname === `${path}/${rows.data[0].id}`;
    let releaseDownload;
    const stalled = new Promise((resolve) => { releaseDownload = resolve; });
    const stallDownload = async (route) => {
      assert.equal(route.request().method(), "GET");
      await stalled;
      // The browser will have canceled the held request when the deadline passed.
      await route.abort().catch(() => {});
    };
    await vendor.route(downloadPath, stallDownload);
    try {
      const requested = vendor.waitForRequest((request) => downloadPath(new URL(request.url())));
      await vendorDownload.press("Enter");
      await requested;
      await vp.getByRole("status").getByText(arabicWarning, { exact: true })
        .waitFor({ timeout: 30_000 });
      await vendorDownload.and(vendor.locator(":focus")).waitFor();
      await assertEvidenceTime(vendor, rows.data[0], "ar");
    } finally {
      releaseDownload();
      await vendor.unroute(downloadPath, stallDownload);
    }
    let downloadStatus = 503;
    const denyDownload = (route) => {
      assert.equal(route.request().method(), "GET");
      return route.fulfill({ status: downloadStatus });
    };
    await vendor.route(downloadPath, denyDownload);
    await vendorDownload.press("Enter");
    await vp.getByRole("status").getByText(arabicWarning, { exact: true }).waitFor();
    await vendorDownload.and(vendor.locator(":focus")).waitFor();
    assert.equal(await vp.locator("[data-case-evidence-time]").count(), 1);
    for (const status of [403, 404]) {
      downloadStatus = status;
      await vendor.keyboard.press("Enter");
      await vendorLauncher.and(vendor.locator(":focus")).waitFor();
      assert.equal(await vp.locator("[data-case-evidence-time]").count(), 0);
      assert.equal(await vp.locator("input[type=file]").count(), 0);
      assert.equal(await vendorDownload.count(), 0);
      await vendor.keyboard.press("Enter");
      await vp.locator(`[data-case-id="${f.case_id}"]`)
        .getByRole("button", { name: "فتح أدلة النزاع الخاصة", exact: true })
        .press("Enter");
      await vendorDownload.waitFor();
      await assertEvidenceTime(vendor, rows.data[0], "ar");
      await vendorDownload.focus();
    }
    await vendor.unroute(downloadPath, denyDownload);
    const admin = await login("maker"),
      ap = await open(admin);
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
