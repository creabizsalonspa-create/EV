const { chromium } = require("playwright");
const { execFileSync } = require("node:child_process");
const { randomBytes } = require("node:crypto");
const assert = require("node:assert/strict");
(async () => {
  const run = randomBytes(4).toString("hex"),
    password = randomBytes(24).toString("hex") + "aA9!";
  const f = JSON.parse(
    execFileSync(
      "./scripts/php",
      ["tests/Fixtures/reservation-lifecycle.php", run, password],
      { encoding: "utf8" },
    ),
  );
  const expiry = JSON.parse(
    execFileSync(
      "./scripts/php",
      ["artisan", "reservations:expire-unused", `--reservation=${f.unused}`],
      { encoding: "utf8" },
    ),
  );
  assert.equal(expiry.expired, 1);
  const browser = await chromium.launch({
    headless: true,
    executablePath: process.env.EV_CHROMIUM_PATH || undefined,
    args: ["--no-sandbox"],
  });
  try {
    const errors = [];
    async function signIn(account) {
      const page = await browser.newPage({
        viewport: { width: 390, height: 844 },
      });
      page.on("pageerror", (e) => errors.push(e.message));
      await page.goto("http://127.0.0.1:8000");
      await page
        .locator("#account [name=email]")
        .fill(`canonical-${account}-${run}@example.test`);
      await page.locator("#account [name=password]").fill(password);
      const logged = page.waitForResponse(
        (r) =>
          new URL(r.url()).pathname === "/api/login" &&
          r.request().method() === "POST",
      );
      await page.locator("button[value=login]").click();
      assert.equal((await logged).status(), 200);
      await page.locator("#notice").getByText("Signed in.", { exact: true }).waitFor();
      return page;
    }
    const page = await signIn("customer");
    const status = page.locator('#reservation-status[role="status"]');
    await status.getByText(/^Page 1 of /).waitFor();
    const isReservationRead = (response) =>
      new URL(response.url()).pathname === "/api/reservations" &&
      response.request().method() === "GET";
    const refresh = page.locator('[data-reservation-page-action="refresh"]');
    await refresh.focus();
    const reservationRefresh = page.waitForResponse(isReservationRead);
    await page.keyboard.press('Enter');
    const customerResponse = await reservationRefresh;
    assert.equal(customerResponse.status(), 200);
    const customerRows = (await customerResponse.json()).data;
    const expiredReceipt = customerRows.find(({ id }) => id === f.unused);
    assert.equal(expiredReceipt?.status, "expired_unused");
    assert.match(expiredReceipt.expired_unused_at, /Z$/);
    assert.equal(customerRows.find(({ id }) => id === f.unused_legacy)?.expired_unused_at, null);
    await status.getByText(/^Page 1 of /).waitFor();
    assert.equal(await refresh.evaluate(button => document.activeElement === button), true);
    async function verifyExpiryClock(client, row, receipt, locale) {
      const stamp = await client.evaluate(({ value, zone, language }) => {
        const clock = window.EvStationTime;
        return clock.displayStationTime(value, zone, language) ||
          clock.displayStationTime(value, "UTC", language);
      }, {
        value: receipt.expired_unused_at, zone: receipt.station_timezone, language: locale,
      });
      assert(stamp, "Connected expiry receipt must have a valid source instant");
      const label = locale === "ar" ? "سُجّل انتهاء الحجز" : "Expiry recorded";
      await row.getByText(label + " · " + stamp, { exact: true }).waitFor();
    }
    const reservation = (target, id) => target.locator("#reservation-list article")
      .filter({ hasText: new RegExp(`^#${id} · `) });
    const current = reservation(page, f.current);
    const button = current.getByRole("button", { name: "Check in", exact: true });
    await button.waitFor();
    page.once("dialog", async (dialog) => {
      assert.match(dialog.message(), /self-reported/);
      await dialog.dismiss();
    });
    await button.click();
    const response = page.waitForResponse(
      (r) =>
        new URL(r.url()).pathname === `/api/reservations/${f.current}/check-in`,
    );
    page.once("dialog", (dialog) => dialog.accept());
    await button.click();
    const reply = await response;
    assert.equal(reply.status(), 201);
    const data = await reply.json();
    assert.equal(data.physical_presence_verified, false);
    await current.getByText(/^Self-reported arrival · /).waitFor();
    assert.equal(await button.count(), 0);
    const unused = reservation(page, f.unused);
    assert.match(await unused.innerText(), /Reservation window ended/);
    await unused.getByText(
      "The slot expired without a linked charging session. The no-show fee is zero, and the record does not verify physical attendance.",
      { exact: true },
    ).waitFor();
    assert.equal(await unused.getByRole("button", { name: "Check in", exact: true }).count(), 0);
    assert.equal(await unused.getByRole("button", { name: "Start simulator", exact: true }).count(), 0);
    await verifyExpiryClock(page, unused, expiredReceipt, "en");
    const legacy = reservation(page, f.unused_legacy);
    await legacy.getByText("An unused expiry receipt is unavailable.", { exact: true }).waitFor();
    await legacy.getByText(/Reservation window ended$/).waitFor();
    assert.equal(await legacy.getByText(/without a linked charging session/).count(), 0);
    assert.equal(await legacy.getByText(/^Expiry recorded · /).count(), 0);
    await page.locator("#language").click();
    await unused.getByText(
      "انتهت مدة الحجز دون جلسة شحن مرتبطة. رسوم عدم الحضور صفر ولا يثبت السجل الحضور الفعلي.",
      { exact: true },
    ).waitFor();
    await verifyExpiryClock(page, unused, expiredReceipt, "ar");
    await legacy.getByText("لا يتوفر سجل لانتهاء الحجز غير المستخدم.", { exact: true }).waitFor();
    await legacy.getByText(/انتهى موعد الحجز$/).waitFor();
    assert.equal(await legacy.getByText(/دون جلسة شحن مرتبطة/).count(), 0);
    assert.equal(
      await page.evaluate(
        () => document.documentElement.scrollWidth > innerWidth,
      ),
      false,
    );
    await page.close();

    const vendor = await signIn("owner");
    const vendorRefresh = vendor.waitForResponse(isReservationRead);
    await vendor.locator('[data-reservation-page-action="refresh"]').click();
    const vendorResponse = await vendorRefresh;
    assert.equal(vendorResponse.status(), 200);
    const vendorRows = (await vendorResponse.json()).data;
    const vendorReceipt = vendorRows.find(({ id }) => id === f.unused);
    assert.equal(vendorReceipt?.expired_unused_at, expiredReceipt.expired_unused_at);
    const vendorLegacyReceipt = vendorRows.find(({ id }) => id === f.unused_legacy);
    assert.equal(vendorLegacyReceipt?.expired_unused_at, null);
    assert.equal(vendorLegacyReceipt.reservation_terms_snapshot, null);
    for (const id of [f.current, f.unused, f.unused_legacy]) {
      const row = vendorRows.find((item) => item.id === id);
      assert.equal(row?.can_check_in, false);
      assert.equal(row.physical_presence_verified, false);
      assert.equal(Object.hasOwn(row, "vehicle_id"), false);
    }
    const vendorUnused = reservation(vendor, f.unused);
    const vendorLegacy = reservation(vendor, f.unused_legacy);
    await verifyExpiryClock(vendor, vendorUnused, vendorReceipt, "en");
    await vendorLegacy.getByText("An unused expiry receipt is unavailable.", { exact: true }).waitFor();
    await vendorLegacy.getByText(/Reservation window ended$/).waitFor();
    assert.equal(await vendorLegacy.getByText(/without a linked charging session/).count(), 0);
    assert.equal(await vendorLegacy.getByText(/^Expiry recorded · /).count(), 0);
    const vendorCurrent = reservation(vendor, f.current);
    await vendorCurrent.getByText(/^Self-reported arrival · /).waitFor();
    for (const row of [vendorCurrent, vendorUnused, vendorLegacy]) {
      assert.equal(await row.locator("button").count(), 0);
    }
    await vendor.locator("#language").click();
    await verifyExpiryClock(vendor, vendorUnused, vendorReceipt, "ar");
    await vendorLegacy.getByText("لا يتوفر سجل لانتهاء الحجز غير المستخدم.", { exact: true }).waitFor();
    await vendorLegacy.getByText(/انتهى موعد الحجز$/).waitFor();
    assert.equal(await vendorLegacy.getByText(/دون جلسة شحن مرتبطة/).count(), 0);
    assert.deepEqual(errors, []);
    console.log(
      "PASS: real-Laravel unused expiry, explicit self-reported arrival, authoritative refresh, 390px customer and vendor receipt history; no device or financial action",
    );
  } finally {
    await browser.close();
  }
})().catch((e) => {
  console.error(e);
  process.exitCode = 1;
});
