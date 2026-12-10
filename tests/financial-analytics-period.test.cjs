const assert = require("node:assert/strict");
const { readFileSync } = require("node:fs");
const { resolve } = require("node:path");
const { test } = require("node:test");
const { chromium } = require("playwright");

test("financial analytics suppresses stale exports and mismatched response filters", async () => {
    const browser = await chromium.launch({
        executablePath: process.env.EV_CHROMIUM_PATH || undefined,
        args: ["--no-sandbox"],
    });
    try {
        const page = await browser.newPage();
        await page.setContent('<main id="report"></main>');
        const source = readFileSync(resolve(
            __dirname, "../services/business-api/public/financial-analytics.js",
        ), "utf8");
        const moduleUrl = "data:text/javascript;base64," + Buffer.from(source).toString("base64");
        await page.evaluate(async url => {
            const { mountFinancialAnalytics } = await import(url);
            window.EV_MESSAGES = {};
            window.EvMoney = { format: amount => String(amount) };
            window.reportQueries = [];
            window.response = (query) => ({
                period: {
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
                report.period.from = "2026-11-01";
                return report;
            };
        });
        const apply = page.getByRole("button", { name: "Apply financial filters" });
        await page.locator("[name=from]").fill("2026-12-02");
        await apply.click();
        await page.getByRole("status").getByText(/could not be loaded/).waitFor({ timeout: 2000 });
        assert.equal(await csv.count(), 0);
        assert.equal(await page.locator("[name=from]").inputValue(), "2026-12-02");

        await page.evaluate(() => {
            window.response = query => ({
                period: { from: query.get("from"), to: query.get("to") },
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
                    from: query.get("from"), to: query.get("to"),
                    previous_from: "2026-11-26", previous_to: "2026-12-01",
                },
                groups: [], recurring_run_rates: [], points: { groups: [] },
            });
        });
        await apply.click();
        await csv.waitFor();
        assert.match(await csv.getAttribute("href"), /from=2026-12-02&to=2026-12-07&currency=AED$/);
    } finally {
        await browser.close();
    }
});
