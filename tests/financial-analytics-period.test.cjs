const assert = require("node:assert/strict");
const { readFileSync } = require("node:fs");
const { resolve } = require("node:path");
const { test } = require("node:test");
const { chromium } = require("playwright");

const source = readFileSync(resolve(
    __dirname, "../services/business-api/public/financial-analytics.js",
), "utf8");
const moduleUrl = "data:text/javascript;base64," + Buffer.from(source).toString("base64");

test("financial periods must be adjacent, equal-length UTC calendar ranges", async () => {
    const { validReportPeriod } = await import(moduleUrl);
    const period = {
        timezone: "UTC", from: "2024-03-01", to: "2024-03-02",
        previous_from: "2024-02-28", previous_to: "2024-02-29",
    };
    assert.equal(validReportPeriod(period), true);
    assert.equal(validReportPeriod({
        ...period, from: "2024-01-01", to: "2024-12-31",
        previous_from: "2022-12-31", previous_to: "2023-12-31",
    }), true);
    for (const invalid of [
        { timezone: "Asia/Dubai" }, { from: "2024-02-30" }, { to: "2024-02-29" },
        { previous_from: "2024-02-27" }, { previous_to: "2024-03-01" },
        { previous_from: "2024-02-27", previous_to: "2024-02-28" },
        { to: "2025-03-02", previous_from: "2023-02-28" },
    ]) assert.equal(validReportPeriod({ ...period, ...invalid }), false);
});

test("financial analytics suppresses stale exports and mismatched response filters", async () => {
    const browser = await chromium.launch({
        executablePath: process.env.EV_CHROMIUM_PATH || undefined,
        args: ["--no-sandbox"],
    });
    try {
        const page = await browser.newPage();
        await page.setContent('<main id="report"></main>');
        await page.evaluate(async url => {
            const { mountFinancialAnalytics } = await import(url);
            window.EV_MESSAGES = {};
            window.EvMoney = { format: amount => String(amount) };
            window.reportQueries = [];
            window.response = (query) => ({
                period: {
                    timezone: "UTC",
                    from: query.get("from") || "2026-12-01",
                    to: query.get("to") || "2026-12-07",
                    previous_from: "2026-11-24", previous_to: "2026-11-30",
                },
                groups: [], recurring_run_rates: [], points: { groups: [] },
            });
            mountFinancialAnalytics({
                container: document.querySelector("#report"),
                actor: () => ({ id: 42, role: "vendor" }),
                ui: (tag, text) => Object.assign(document.createElement(tag), { textContent: text }),
                api: async path => {
                    const query = new URL(path, "https://example.test").searchParams;
                    window.reportQueries.push(Object.fromEntries(query));
                    return window.response(query);
                },
            });
        }, moduleUrl);
        const csv = page.getByRole("link", { name: "Download report CSV" });
        await page.getByRole("button", { name: "Open financial analytics" }).click();
        await csv.waitFor();
        await page.evaluate(() => {
            const exact = window.response;
            window.response = query => {
                const report = exact(query);
                report.period.from = "2026-12-01";
                return report;
            };
        });
        const apply = page.getByRole("button", { name: "Apply financial filters" });
        await page.locator("[name=from]").fill("2026-12-02");
        assert.equal(await page.getByRole("link").count(), 0);
        assert.equal(await page.locator("[name=from]").evaluate(input => input === document.activeElement), true);
        await apply.click();
        await page.getByRole("status").getByText(/could not be loaded/).waitFor({ timeout: 2000 });
        assert.equal(await csv.count(), 0);
        assert.equal(await page.locator("[name=from]").inputValue(), "2026-12-02");

        await page.evaluate(() => {
            window.response = query => ({
                period: {
                    timezone: "UTC", from: query.get("from"), to: query.get("to"),
                    previous_from: "2026-11-26", previous_to: "2026-12-01",
                },
                groups: [], recurring_run_rates: [{ currency: "USD" }], points: { groups: [] },
            });
        });
        await page.locator("[name=currency]").fill("AED");
        await apply.click();
        await page.getByRole("status").getByText(/could not be loaded/).waitFor({ timeout: 2000 });
        assert.equal(await csv.count(), 0);

        await page.evaluate(() => {
            window.response = query => ({
                period: {
                    timezone: "UTC",
                    from: query.get("from"), to: query.get("to"),
                    previous_from: "2026-11-26", previous_to: "2026-12-01",
                },
                groups: [], recurring_run_rates: [], points: { groups: [] },
            });
        });
        await apply.click();
        await csv.waitFor();
        assert.match(await csv.getAttribute("href"), /from=2026-12-02&to=2026-12-07&currency=AED$/);
        await page.evaluate(() => {
            const exact = window.response;
            window.response = query => {
                const report = exact(query);
                report.period.previous_to = report.period.from;
                return report;
            };
        });
        await apply.click();
        await page.getByRole("status").getByText(/could not be loaded/).waitFor({ timeout: 2000 });
        assert.equal(await page.getByRole("link").count(), 0);
    } finally {
        await browser.close();
    }
});

test("financial comparisons reject duplicate, unsafe and unknown period facts", async () => {
    const { validComparisonRows } = await import(moduleUrl);
    const row = {
        category: "charging_collected", currency: "AED", minor_units: 2,
        state: "posted", evidence: "SIMULATED", period: "current",
        amount_minor: 1050, record_count: 1,
    };
    const valid = (rows, points = []) => validComparisonRows({ groups: rows, points: { groups: points } });
    assert.equal(valid([row, { ...row, period: "previous" }, { ...row, currency: "USD" }]), true);
    assert.equal(valid([row, { ...row, amount_minor: 300 }]), false);
    for (const bad of [
        { period: "estimate" }, { amount_minor: Number.MAX_SAFE_INTEGER + 1 },
        { record_count: 0 }, { minor_units: 4 }, { currency: "aed" },
    ]) assert.equal(valid([{ ...row, ...bad }]), false);
    assert.equal(valid([], [{ period: "previous", points: -20 }]), true);
    assert.equal(valid([], [{ period: "other", points: -20 }]), false);
    assert.equal(validComparisonRows({ groups: [] }), false);
});
