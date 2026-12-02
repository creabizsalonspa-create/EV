// Real Chromium, mocked OCM boundary. No provider, charger, payment or GPS contacted.
const assert = require("node:assert/strict");
const { chromium } = require("playwright");

const base = process.env.EV_TEST_URL || "http://127.0.0.1:8000";
assert(["127.0.0.1", "localhost"].includes(new URL(base).hostname));

const point = {
  id: "ocm:12345",
  provider: "open_charge_map",
  name: "<img src=x onerror=alert(1)>",
  address: "Fixture lane",
  city: "Dubai",
  country: "AE",
  latitude: 25.2,
  longitude: 55.3,
  distance_km: 1.25,
  distance_basis: "great_circle",
  operator_label: "Unverified network",
  source_status_evidence: "OPEN_CHARGE_MAP_DISCOVERY_ONLY",
  reported_operational: true,
  reported_operational_evidence: "OPEN_CHARGE_MAP_CROWD_STATUS_UNVERIFIED",
  reported_access: "Membership Required",
  reported_membership_required: true,
  reported_access_key_required: false,
  reported_access_evidence: "OPEN_CHARGE_MAP_CROWD_ACCESS_UNVERIFIED",
  reported_cost_note: "Check <strong>operator</strong> app",
  reported_cost_evidence: "OPEN_CHARGE_MAP_CROWD_PRICE_UNVERIFIED",
  source_clock_evidence: "CROWD_REPORTED_TIME",
  source_age_minutes: 120,
  connections: [{ reported_connector_type: "Type 2", reported_power_kw: 22, availability: "unknown" }],
  data_license: "CC BY-SA 4.0",
  attribution: "Open Charge Map / Open-licensed contributor",
  source_url: "https://openchargemap.org/site/poi/details/12345",
  availability: "unknown",
  remote_control: false,
  reservable: false,
  billing_eligible: false,
};

const reply = {
  provider: "open_charge_map",
  evidence: "OPEN_LICENSED_DISCOVERY_ONLY",
  license_policy: "PER_RECORD_ATTRIBUTION_REQUIRED",
  availability: "unknown",
  remote_control: false,
  reservable: false,
  billing_eligible: false,
  quality_sample: {
    evidence: "FILTERED_LICENSED_CROWD_SAMPLE_ONLY",
    returned_count: 1,
    source_time_unknown_or_future_count: 0,
    source_older_than_24h_count: 0,
    operational_report_unknown_count: 0,
    max_source_sample: 25,
    complete_geographic_coverage: false,
    live_status_verified: false,
  },
  results: [point],
};

(async () => {
  const browser = await chromium.launch({
    executablePath: process.env.EV_CHROMIUM_PATH || undefined,
    headless: true,
    args: ["--no-sandbox", "--disable-dev-shm-usage"],
  });
  try {
    for (const mode of ["disabled", "enabled", "mobile-ar", "copy", "unicode", "overlong", "unsafe", "bad-quality", "invalid-geometry", "duplicate-source", "late", "late-filter", "late-consent", "federated", "federated-unavailable", "federated-invalid", "federated-late"]) {
      const context = await browser.newContext({
        permissions: [],
        ...(mode === "mobile-ar" ? { viewport: { width: 390, height: 844 } } : {}),
      });
      const page = await context.newPage();
      if (mode === "late" || mode === "late-filter" || mode === "late-consent" || mode === "federated-late") await page.addInitScript(() => {
        const original = Response.prototype.json;
        Response.prototype.json = function(...args) {
          if (this.url.includes("/api/discovery/open-charge-map/search") || this.url.includes("/api/discovery/federated-nearby")) {
            return new Promise((resolve, reject) => {
              window.__releaseOcmJson = async () => {
                try { resolve(await original.apply(this, args)); }
                catch (error) { reject(error); }
              };
            });
          }
          return original.apply(this, args);
        };
      });
      const pageErrors = [];
      const searchRequests = [];
      page.on("pageerror", (error) => pageErrors.push(error.message));
      await page.route("https://tile.openstreetmap.org/**", (route) => route.abort());
      await page.route("**/api/discovery/open-charge-map/capabilities", (route) =>
        route.fulfill({
          json: {
            provider: "open_charge_map",
            enabled: mode !== "disabled",
            requires_explicit_consent: true,
            availability: "unknown",
            remote_control: false,
            reservable: false,
          },
        }),
      );
      await page.route("**/api/discovery/open-charge-map/search", (route) => {
        searchRequests.push({
          method: route.request().method(),
          body: route.request().postDataJSON(),
        });
        return route.fulfill({
          json: mode === "bad-quality" ? {
            ...reply,
            quality_sample: { ...reply.quality_sample, complete_geographic_coverage: true },
          } : mode === "unsafe" ? {
            ...reply,
            results: [{ ...point, remote_control: true }],
          } : mode === "invalid-geometry" ? {
            ...reply,
            results: [{ ...point, latitude: null }],
          } : mode === "duplicate-source" ? {
            ...reply,
            results: [point, point],
          } : mode === "unicode" ? {
            ...reply,
            results: [{ ...point, reported_cost_note: "🔌".repeat(240) }],
          } : mode === "overlong" ? {
            ...reply,
            results: [{ ...point, reported_cost_note: "🔌".repeat(241) }],
          } : mode === "mobile-ar" ? {
            ...reply,
            results: [{ ...point, reported_cost_note: "ش".repeat(240) }],
          } : reply,
        });
      });
      const federatedRequests = [];
      await page.route("**/api/discovery/federated-nearby", (route) => {
        federatedRequests.push({ method: route.request().method(), body: route.request().postDataJSON() });
        const partner = {
          kind: "partner", key: "partner:8", record_id: 8, location: { name: "Partner fixture" },
          evidence: "PARTNER_REPORTED_UNVERIFIED", availability: "unknown",
          reservable: false, remote_control: mode === "federated-invalid",
        };
        return route.fulfill({ json: {
          evidence: "FEDERATED_GEOGRAPHIC_DISCOVERY_ONLY",
          distance_basis: "great_circle", complete_geographic_coverage: false,
          live_status_verified: false, combined_total: null,
          published: { data: [
            { kind: "catalog", key: "catalog:1", station: { id: 1, name: "Platform fixture" } },
            partner,
          ], total: 26, per_page: 25, current_page: 1, last_page: 2 },
          licensed: mode === "federated-unavailable"
            ? { state: "unavailable", reason: "not_configured", sample: null }
            : { state: "observed", sample: reply },
        } });
      });
      await page.goto(base);
      const root = page.locator("#open-charge-map-discovery");
      await root.waitFor({ state: "attached" });
      if (mode === "disabled") {
        assert.equal(await root.isHidden(), true);
        assert.equal(searchRequests.length, 0, "Disabled source must not transmit coordinates");
        assert.equal(await root.locator("article").count(), 0);
        await context.close();
        continue;
      }
      await root.waitFor({ state: "visible" });
      // Wait for the app's asynchronous initial identity resolution. An
      // unauthenticated identity clears maps once; it must not wipe a form
      // the visitor started filling after initialization completed.
      await page.waitForFunction(() => {
        const status = document.querySelector("#catalog-state");
        const stations = document.querySelector("#stations");
        return status && status.textContent.trim() !== "" &&
          stations && !stations.hasAttribute("aria-busy");
      });
      if (mode.startsWith("federated")) {
        const submit = root.getByRole("button", { name: "Search nearby across published and licensed sources" });
        const consent = root.locator('input[type="checkbox"]');
        const published = root.locator("#federated-published-results");
        await root.locator('[name="ocm_latitude"]').fill("25.2");
        await root.locator('[name="ocm_longitude"]').fill("55.3");
        await root.locator('[name="ocm_country"]').fill("AE");
        await submit.click();
        assert.equal(federatedRequests.length, 0, "Consent is required");
        const filter = root.locator('[name="ocm_operator_contains"]');
        await filter.fill("some operator");
        await consent.check();
        await submit.click();
        await root.getByText(/Clear crowd-report filters/).waitFor();
        assert.equal(federatedRequests.length, 0, "Source-only filters may not be silently ignored");
        await filter.clear();
        await consent.check();
        await submit.click();
        if (mode === "federated-late") {
          await page.waitForFunction(() => typeof window.__releaseOcmJson === "function");
          await page.evaluate(async () => {
            window.dispatchEvent(new Event("catalog-map-clear"));
            await window.__releaseOcmJson();
          });
          assert.equal(await published.locator("li").count(), 0, "Old identity results must stay cleared");
          assert.equal(await root.locator("article").count(), 0);
        } else if (mode === "federated-invalid") {
          await root.getByText(/Nearby search is unavailable/).waitFor();
          assert.equal(await published.locator("li").count(), 0);
          assert.equal(await root.locator("article").count(), 0);
        } else {
          await published.getByText("Platform catalog · Platform fixture").waitFor();
          assert.match(await published.textContent(), /Showing 2 of 26 published results/);
          assert.equal(await published.locator("button, a").count(), 0);
          if (mode === "federated-unavailable") {
            await root.getByText(/Licensed crowd reports are unavailable/).waitFor();
            assert.equal(await root.locator("article").count(), 0);
          } else {
            await root.locator("article").waitFor();
          }
          await root.locator('[name="ocm_latitude"]').fill("25.3");
          assert.equal(await published.locator("li").count(), 0);
          assert.equal(await root.locator("article").count(), 0);
        }
        assert.deepEqual(federatedRequests, [{ method: "POST",
          body: { consent: true, latitude: 25.2, longitude: 55.3, radius_km: 25, country: "AE" },
        }]);
        assert.equal(searchRequests.length, 0);
        assert.deepEqual(pageErrors, []);
        await context.close();
        continue;
      }
      if (mode === "mobile-ar") {
        await page.locator("#language").click();
        assert.equal(await page.locator("html").getAttribute("dir"), "rtl");
        await root.locator('[name="ocm_latitude"]').fill("25.2");
        await root.locator('[name="ocm_longitude"]').fill("55.3");
        await root.locator('input[type="checkbox"]').check();
        assert.equal(searchRequests.length, 0, "RTL mobile form may not send coordinates before click");
        await root.getByRole("button", { name: "البحث في المواقع ذات البيانات المفتوحة" }).click();
        await root.locator("article").waitFor();
        await root.locator(".ocm-quality-sample").waitFor();
        assert.match(await root.locator(".ocm-quality-sample").textContent(), /هذه عينة وليست تغطية جغرافية شاملة/);
        assert.equal(searchRequests.length, 1);
        assert.equal(await root.locator("article").textContent().then(s => s.includes("ش".repeat(240))), true);
        const bounds = await root.evaluate(el => ({
          scroll: el.scrollWidth,
          client: el.clientWidth,
          right: el.getBoundingClientRect().right,
          viewport: window.innerWidth,
        }));
        assert(bounds.scroll <= bounds.client + 2,
          "OCM mobile RTL source card must not overflow its own panel: " + JSON.stringify(bounds));
        assert(bounds.right <= bounds.viewport + 2, "OCM panel must fit 390px viewport");
        assert.equal(await root.getByRole("button", { name: "Request charge" }).count(), 0);
        assert.deepEqual(pageErrors, []);
        await context.close();
        continue;
      }
      await page.getByRole("button", { name: "Enable interactive map" }).click();
      const layer = page.locator("#show-ocm-map-pins");
      assert.equal(await layer.isHidden(), true, "OCM overlay should not appear before a licensed search");
      await root.locator('[name="ocm_latitude"]').fill("25.2");
      await root.locator('[name="ocm_longitude"]').fill("55.3");
      await root.locator('[name="ocm_radius_km"]').fill("10");
      await root.locator('[name="ocm_min_reported_power_kw"]').fill("20");
      await root.locator('[name="ocm_reported_connector"]').fill("Type 2");
      await root.locator('[name="ocm_operator_contains"]').fill("Unverified");
      await root.locator('[name="ocm_address_contains"]').fill("Dubai");
      await root.locator('[name="ocm_access_contains"]').fill("Membership");
      await root.locator('[name="ocm_reported_operational"]').selectOption("true");
      await root.locator('[name="ocm_reported_membership_required"]').selectOption("true");
      await root.locator('[name="ocm_max_source_age_hours"]').fill("3");
      await root.locator('[name="ocm_country"]').fill("ae");
      assert.equal(await root.locator('[name="ocm_country"]').inputValue(), "AE");
      assert.equal(searchRequests.length, 0, "Filling coordinates must not start a partner request");
      await root.locator('input[type="checkbox"]').check();
      await root.getByRole("button", { name: "Search open-licensed locations" }).click();
      if (mode === "late" || mode === "late-filter" || mode === "late-consent") {
        await page.waitForFunction(() => typeof window.__releaseOcmJson === "function", { timeout: 6000 });
        if (mode === "late") {
          await page.evaluate(() => window.dispatchEvent(new CustomEvent("catalog-map-clear")));
        } else if (mode === "late-consent") {
          await root.locator('input[type="checkbox"]').uncheck();
        } else {
          await root.locator('[name="ocm_min_reported_power_kw"]').fill("40");
        }
        await page.evaluate(() => window.__releaseOcmJson());
        await page.waitForTimeout(200);
        assert.equal(await root.locator("article").count(), 0);
        assert.equal(await page.locator(".ocm-map-pin").count(), 0,
          "Delayed JSON after identity switch leaked stale licensed-source data");
        assert.equal(await root.getByRole("button", { name: "Search open-licensed locations" }).isEnabled(), true,
          "Aborted source query must not permanently disable search");
        if (mode === "late-filter" || mode === "late-consent") {
          assert.equal(await root.locator('input[type="checkbox"]').isChecked(), false);
          assert.match(await root.textContent(), /Filters changed\. Results cleared/);
        }
        assert.deepEqual(pageErrors, []);
        await context.close();
        continue;
      }
      await page.waitForFunction(() => {
        const el = document.querySelector("#open-charge-map-discovery");
        return el && (el.querySelector("article") || el.textContent.includes("Licensed source unavailable"));
      });
      if (mode === "unicode") {
        await page.locator(".ocm-map-pin").waitFor();
        assert.equal(await root.locator("article").count(), 1,
          "A valid 240-codepoint non-BMP cost note must render without rejection");
        assert.match(await root.locator("article").textContent(), /🔌🔌🔌/);
        assert.deepEqual(pageErrors, []);
        await context.close();
        continue;
      }
      if (mode === "overlong") {
        assert.equal(await root.locator("article").count(), 0);
        assert.equal(await page.locator(".ocm-map-pin").count(), 0,
          "More than 240 reported cost codepoints must fail closed");
        assert.deepEqual(pageErrors, []);
        await context.close();
        continue;
      }
      if (["bad-quality", "invalid-geometry", "duplicate-source"].includes(mode)) {
        assert.equal(await root.locator("article").count(), 0);
        assert.equal(await page.locator(".ocm-map-pin").count(), 0,
          "Forged coverage authority must not draw licensed-source pins");
        assert.deepEqual(pageErrors, []);
        await context.close();
        continue;
      }
      if (mode === "copy") {
        await page.locator(".ocm-map-pin").waitFor();
        await page.evaluate(() => {
          const source = document.getElementById("filters");
          source.elements.latitude.value = "25.3";
          source.elements.longitude.value = "55.4";
        });
        await root.getByRole("button", { name: "Copy chosen map point" }).click();
        assert.equal(await root.locator('[name="ocm_latitude"]').inputValue(), "25.3");
        assert.equal(await root.locator('[name="ocm_longitude"]').inputValue(), "55.4");
        assert.equal(await root.locator("article").count(), 0);
        assert.equal(await page.locator(".ocm-map-pin").count(), 0,
          "Copying a different map point cannot retain old source markers");
        assert.equal(await root.locator('input[type="checkbox"]').isChecked(), false);
        assert.equal(searchRequests.length, 1, "Copying coordinates must not call OCM without consent");
        assert.deepEqual(pageErrors, []);
        await context.close();
        continue;
      }
      assert.equal(searchRequests.length, 1);
      assert.equal(searchRequests[0].method, "POST");
      assert.deepEqual(searchRequests[0].body, {
        consent: true,
        latitude: 25.2,
        longitude: 55.3,
        radius_km: 10,
        country: "AE",
        min_reported_power_kw: 20,
        reported_connector: "Type 2",
        operator_contains: "Unverified",
        address_contains: "Dubai",
        access_contains: "Membership",
        reported_membership_required: true,
        reported_operational: true,
        max_source_age_hours: 3,
      });
      assert.equal(await root.locator('input[type="checkbox"]').isChecked(), false);
      if (mode === "enabled") {
        assert.equal(await root.locator("article").count(), 1);
        const sample = await root.locator(".ocm-quality-sample").textContent();
        assert.match(sample, /Quality of 1 returned filtered crowd reports/);
        assert.match(sample, /not full geographic coverage or live charger availability/);
        assert.equal(await root.locator("article img").count(), 0, "Raw contributor title became HTML");
        assert.equal(await root.locator("article").textContent().then(s => s.includes("CC BY-SA 4.0")), true);
        assert.equal(await root.locator("article").textContent().then(s => s.includes("Type 2") && s.includes("22 kW")), true);
        await root.getByText("Crowd-reported operational at last update; unverified and not live.", { exact: true }).waitFor();
        await root.getByText("Reported operator (unverified): Unverified network", { exact: true }).waitFor();
        await root.getByText("Crowd report: membership required; unverified.", { exact: true }).waitFor();
        await root.getByText("Crowd-reported cost note (unverified, not a quote): Check <strong>operator</strong> app · Confirm prices with the operator.", { exact: true }).waitFor();
        assert.equal(await root.locator("article strong").count(), 0, "Cost notes cannot render as markup");
        await root.getByText("Crowd-reported access (unverified): Membership Required · confirm with operator, not live.", { exact: true }).waitFor();
        assert.equal(await root.getByRole("button", { name: "Request charge" }).count(), 0);
        const source = root.getByRole("link", { name: "View source and license" });
        assert.equal(await source.getAttribute("href"), "https://openchargemap.org/site/poi/details/12345");
        assert.equal(await source.getAttribute("rel"), "noopener noreferrer");
        const directions = root.getByRole("link", { name: "Open source location in Google Maps" });
        assert.equal(await directions.getAttribute("href"),
          "https://www.google.com/maps/dir/?api=1&destination=25.2%2C55.3");
        assert.equal(await directions.getAttribute("rel"), "noopener noreferrer");
        const consentMessages = [];
        page.on("dialog", async dialog => {
          consentMessages.push(dialog.message());
          await dialog.dismiss();
        });
        await directions.click();
        assert.equal(consentMessages.length, 1);
        assert.match(consentMessages[0], /No route, ETA or live charger availability is verified/);
        assert.equal(searchRequests.length, 1, "Denied directions consent must not query OCM");
        await page.locator(".ocm-map-pin").waitFor();
        assert.equal(await page.locator(".ocm-map-pin").count(), 1);
        assert.equal(await page.locator(".ocm-map-pin").getAttribute("title"),
          "Open Charge Map — unverified discovery");
        // First-party pins intentionally have higher z-index than overlapping
        // crowd reports. Reveal the OCM pin using the real map-layer control
        // rather than forcing a click through the platform station marker.
        const platformLayer = page.locator("#show-platform-map-pins");
        assert.equal(await platformLayer.isChecked(), true);
        await platformLayer.uncheck();
        assert.equal(
          await page.locator(".station-map-pin:not(.partner-map-pin):not(.ocm-map-pin)").count(),
          0,
          "Hiding platform pins must expose crowd reports without changing OCM results",
        );
        // New licensed results do not silently move the user's map camera.
        // Fit with the actual user control before selecting a clipped marker.
        await page.getByRole("button", { name: "Show loaded locations on map", exact: true }).click();
        await page.locator("#station-map").scrollIntoViewIfNeeded();
        assert.equal(searchRequests.length, 1, "Fitting loaded markers cannot query the licensed source");
        await page.locator(".ocm-map-pin").click();
        const popup = page.locator(".leaflet-popup-content");
        await popup.getByText(
          "Open Charge Map crowd report (licensed source). Live availability unverified; no booking, charging or payment.",
          { exact: true },
        ).waitFor();
        await popup.getByText(
          "Crowd report: this location was operational at last update; not live.",
          { exact: true },
        ).waitFor();
        await popup.getByText(
          "Crowd-reported access (unverified): Membership Required. Check with operator.",
          { exact: true },
        ).waitFor();
        await popup.getByText("Crowd-reported operator (unverified): Unverified network", { exact: true }).waitFor();
        await popup.getByText("Crowd report: membership required; unverified.", { exact: true }).waitFor();
        await popup.getByText("Crowd-reported cost note (unverified, not a quote): Check <strong>operator</strong> app. Check current operator tariff.", { exact: true }).waitFor();
        assert.equal(await popup.locator("strong").count(), 1, "Untrusted cost note cannot create markup");
        assert.equal(await popup.getByRole("button", { name: "Add charging stop" }).count(), 0);
        assert.equal(await popup.getByRole("button", { name: "Request charge" }).count(), 0);
        assert.equal(await popup.getByRole("link", { name: "View Open Charge Map source" }).getAttribute("href"),
          "https://openchargemap.org/site/poi/details/12345");
        const mapDirections = popup.getByRole("link", { name: "Open crowd location in Google Maps" });
        assert.equal(await mapDirections.getAttribute("href"),
          "https://www.google.com/maps/dir/?api=1&destination=25.2%2C55.3");
        await mapDirections.click();
        assert.equal(consentMessages.length, 2);
        assert.match(consentMessages[1], /No route, ETA or live charger status verified/);
        const noSearchOnToggle = searchRequests.length;
        await layer.uncheck();
        assert.equal(await page.locator(".ocm-map-pin").count(), 0);
        await layer.check();
        assert.equal(await page.locator(".ocm-map-pin").count(), 1);
        assert.equal(searchRequests.length, noSearchOnToggle,
          "OCM source layer toggle must not request new coordinates or external data");
        const beforeEvidence = searchRequests.length;
        await page.evaluate(record => window.dispatchEvent(new CustomEvent("open-charge-map-data", {
          detail: [{ ...record, source_age_minutes: 2000, source_clock_evidence: "CROWD_REPORTED_TIME" }],
        })), point);
        await page.locator(".ocm-map-pin.ocm-pin-stale").waitFor();
        assert.equal(await page.locator(".ocm-map-pin").getAttribute("title"), "Open Charge Map — old crowd report");
        await page.locator(".ocm-map-pin").click();
        await page.locator(".leaflet-popup-content")
          .getByText("Crowd source age: 2000 min; not live.", { exact: true }).waitFor();
        await page.evaluate(record => window.dispatchEvent(new CustomEvent("open-charge-map-data", {
          detail: [{ ...record, source_age_minutes: null, source_clock_evidence: "SOURCE_CLOCK_AHEAD" }],
        })), point);
        await page.locator(".ocm-map-pin.ocm-pin-uncertain").waitFor();
        assert.equal(await page.locator(".ocm-map-pin").getAttribute("title"), "Open Charge Map — source time unknown");
        await page.evaluate(record => window.dispatchEvent(new CustomEvent("open-charge-map-data", {
          detail: [{ ...record, latitude: 89.99 }],
        })), point);
        assert.equal(await page.locator(".ocm-map-pin").count(), 0,
          "Polar crowd sources must remain list-only outside Mercator projection");
        await page.evaluate(record => window.dispatchEvent(new CustomEvent("open-charge-map-data", {
          detail: [record],
        })), point);
        await page.locator(".ocm-map-pin.ocm-pin-reported").waitFor();
        assert.equal(searchRequests.length, beforeEvidence, "Map rendering must not transmit coordinates");
        const requestCountBeforeLocale = searchRequests.length;
        await page.locator("#language").click();
        assert.equal(await page.locator("html").getAttribute("dir"), "rtl");
        await root.getByText("المسافة المباشرة: 1.25 km", { exact: true }).waitFor();
        await root.getByText("عرض المصدر والترخيص", { exact: true }).waitFor();
        assert.equal(searchRequests.length, requestCountBeforeLocale, "Locale switch must not refetch OCM coordinates");
        await page.locator("#language").click();
        await root.getByText("Straight-line distance: 1.25 km", { exact: true }).waitFor();
        const queriesBeforeEdit = searchRequests.length;
        await root.locator('[name="ocm_reported_connector"]').fill("CCS");
        assert.equal(await root.locator("article").count(), 0,
          "Changing a connector filter must invalidate previously submitted results");
        assert.equal(await page.locator(".ocm-map-pin").count(), 0,
          "Changing a filter must clear mismatched map markers");
        assert.equal(await layer.isHidden(), true);
        assert.equal(await root.locator('input[type="checkbox"]').isChecked(), false);
        assert.match(await root.textContent(), /Filters changed\. Results cleared/);
        assert.equal(searchRequests.length, queriesBeforeEdit,
          "Editing filters must not silently call provider or transmit coordinates");
        await page.evaluate(() => window.dispatchEvent(new CustomEvent("catalog-map-clear")));
        assert.equal(await root.locator("article").count(), 0);
        assert.equal(await page.locator(".ocm-map-pin").count(), 0,
          "Identity clear must remove all stale OCM map markers");
        assert.equal(await layer.isHidden(), true);
        assert.equal(await root.locator('[name="ocm_latitude"]').inputValue(), "");
        assert.equal(await root.locator('[name="ocm_min_reported_power_kw"]').inputValue(), "");
        assert.equal(await root.locator('[name="ocm_reported_connector"]').inputValue(), "");
        assert.equal(await root.locator('[name="ocm_operator_contains"]').inputValue(), "");
        assert.equal(await root.locator('[name="ocm_address_contains"]').inputValue(), "");
        assert.equal(await root.locator('[name="ocm_access_contains"]').inputValue(), "");
        assert.equal(await root.locator('[name="ocm_reported_operational"]').inputValue(), "");
        assert.equal(await root.locator('[name="ocm_reported_membership_required"]').inputValue(), "");
        assert.equal(await root.locator('[name="ocm_max_source_age_hours"]').inputValue(), "");
      } else {
        assert.equal(await root.locator("article").count(), 0);
        assert.equal(await page.locator(".ocm-map-pin").count(), 0,
          "Rejected actionable OCM results must never appear as markers");
        assert.match(await root.textContent(), /Licensed source unavailable or invalid/);
      }
      assert.deepEqual(pageErrors, []);
      await context.close();
    }
    console.log("PASS real Chromium OCM disabled/default privacy, explicit consent, source licenses, no HTML injection, fail-closed capability and identity reset (synthetic data)");
  } finally {
    await browser.close();
  }
})().catch((error) => {
  console.error(error);
  process.exitCode = 1;
});
