import assert from "node:assert/strict";
import { readFile } from "node:fs/promises";
import test from "node:test";

const source = await readFile(new URL("../services/business-api/public/financial-analytics.js", import.meta.url));
const { validRunRates } = await import("data:text/javascript;base64," + source.toString("base64"));
const rate = {
    currency: "AED", minor_units: 2, evidence: "TEST", subscriptions: 1,
    annual_equivalent_minor: 18, monthly_equivalent_minor: 2,
};

test("3.6.2 preserves distinct evidence and exact half-up equivalents", () => {
    assert.ok(validRunRates([]));
    assert.ok(validRunRates([rate, { ...rate, evidence: "SANDBOX" }]));
    assert.ok(validRunRates([{ ...rate, annual_equivalent_minor: 17, monthly_equivalent_minor: 1 }]));
    assert.ok(validRunRates([{ ...rate, annual_equivalent_minor: Number.MAX_SAFE_INTEGER,
        monthly_equivalent_minor: 750599937895083 }]));
});

test("3.6.2 refuses ambiguous or invalid recurring figures before display and export", () => {
    for (const invalid of [null, [null], [rate, { ...rate }]]) assert.equal(validRunRates(invalid), false);
    for (const change of [
        { currency: "aed" }, { minor_units: 4 }, { evidence: " " }, { subscriptions: 0 },
        { annual_equivalent_minor: -1 }, { annual_equivalent_minor: 2 ** 53 },
        { monthly_equivalent_minor: 1 }, { monthly_equivalent_minor: "2" },
    ]) assert.equal(validRunRates([{ ...rate, ...change }]), false);
});
