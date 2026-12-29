const assert = require("node:assert/strict");
const { readFileSync } = require("node:fs");
const { test } = require("node:test");
const { createContext, runInContext } = require("node:vm");

class Element {
    constructor(tag) {
        this.tag = tag;
        this.dataset = {};
        this.children = [];
        this.attributes = new Map();
        this.isConnected = true;
    }
    get textContent() {
        return (this.text || "") + this.children.map(child => child.textContent).join("");
    }
    set textContent(value) {
        this.replaceChildren();
        this.text = String(value);
    }
    append(...nodes) { this.children.push(...nodes); }
    prepend(...nodes) { this.children.unshift(...nodes); }
    replaceChildren(...children) {
        if (this.querySelectorAll("*").includes(this.ownerDocument?.activeElement))
            this.ownerDocument.activeElement = this.ownerDocument.body;
        this.children = children;
        this.text = "";
    }
    contains(node) { return this === node || this.querySelectorAll("*").includes(node); }
    focus() { this.ownerDocument.activeElement = this; }
    setAttribute(name, value) { this.attributes.set(name, value); }
    removeAttribute(name) { this.attributes.delete(name); }
    addEventListener() {}
    querySelector(selector) {
        if (selector === 'option[value="ar"]')
            return this.children.find(node => node.tag === "option" && node.value === "ar");
        if (selector === 'select[name="locale"]')
            return this.querySelectorAll("select").find(node => node.name === "locale");
        return null;
    }
    querySelectorAll(selector) {
        const descendants = this.children.flatMap(child => [child, ...child.querySelectorAll("*")]);
        if (selector === "*") return descendants;
        if (selector.includes("[data-i18n]"))
            return descendants.filter(node => node.dataset.i18n || node.dataset.i18nAria);
        return descendants.filter(node => selector.split(",").includes(node.tag));
    }
}

test("receipt language follows confirmed Admin decisions even when the public policy read fails", async () => {
    const container = new Element("section");
    const window = new EventTarget();
    const document = Object.assign(new EventTarget(), {
        hidden: false,
        documentElement: {},
        createElement: tag => Object.assign(new Element(tag), { ownerDocument: document }),
        createTextNode: text => Object.assign(new Element("#text"), { textContent: text, ownerDocument: document }),
        querySelectorAll: selector => container.querySelectorAll(selector),
        querySelector: () => null,
        getElementById: () => null,
    });

    document.body = document.createElement("body");
    document.activeElement = document.body;
    container.ownerDocument = document;
    const locale = createContext({
        window, document, Event, Element, AbortController, AbortSignal, URLSearchParams,
        MutationObserver: class { observe() {} },
        crypto: require("node:crypto"),
        localStorage: { getItem: () => "ar", setItem() {} },
        fetch: async () => { throw new Error("Public policy unavailable"); },
    });
    const script = name => runInContext(readFileSync("services/business-api/public/" + name, "utf8"), locale);
    script("locale-data.js");
    script("language-activation.js");
    locale.EvLanguages = window.EvLanguages;
    script("locale.js");
    script("financial-documents.js");
    const actor = { id: 1, role: "driver" };
    const calls = [];
    let failNext = false;
    let pauseNext;
    window.mountFinancialDocuments({
        container,
        actor: () => actor,
        ui: (tag, key) => window.EvLocale.bind(document.createElement(tag), key),
        api: async path => {
            calls.push(path);
            if (failNext) {
                failNext = false;
                throw new Error("Unknown request outcome");
            }
            if (pauseNext) {
                const pending = pauseNext;
                pauseNext = undefined;
                await pending;
            }
            const page = Number(new URLSearchParams(path.split("?")[1]).get("page"));
            return {
                current_page: page,
                last_page: 2,
                data: [{
                    id: page,
                    source_id: 7,
                    source_kind: "charging_invoice",
                    locale: "ar",
                    current_source_state: "simulated_paid",
                    number: "CB-TDOC-AE-P-2026-" + String(page).padStart(9, "0"),
                    pdf_sha256: "a".repeat(64),
                    csv_sha256: "b".repeat(64),
                    legal_status: "TEST_DOCUMENT_NOT_LEGALLY_APPROVED",
                    external_provider_verified: false,
                }],
            };
        },
    });
    await window.EvLanguages.refresh();
    await container.querySelectorAll("button")[0].onclick();
    const getLocale = () => container.querySelectorAll("select").find(node => node.name === "locale");
    const control = getLocale();
    const arabicOption = control.querySelector('option[value="ar"]');
    assert.equal(control.value, "en");
    assert.equal(arabicOption.hidden, true);
    assert.equal(arabicOption.disabled, true);
    const refresh = (enabled, revision) => window.EvLanguages.refresh({
        force: true,
        confirmedPolicy: { default_language: "en", enabled_languages: enabled ? ["en", "ar"] : ["en"], revision },
    });
    assert.match(container.querySelectorAll("article")[0].textContent, /Current source state · Simulated payment recorded/);
    await refresh(true, 2);
    assert.equal(getLocale(), control);
    assert.match(container.querySelectorAll("article")[0].textContent, /حالة السجل الحالية · سُجل دفع محاكى/);
    assert.equal(control.value, "ar");
    assert.equal(arabicOption.hidden, false);
    assert.equal(arabicOption.disabled, false);
    await refresh(false, 3);
    assert.equal(getLocale(), control);
    assert.match(container.querySelectorAll("article")[0].textContent, /Current source state · Simulated payment recorded/);
    assert.equal(control.value, "en");
    assert.equal(arabicOption.hidden, true);
    assert.equal(arabicOption.disabled, true);
    await refresh(true, 4);
    assert.equal(control.value, "ar");
    control.value = "en";
    control.onchange();
    await refresh(false, 5);
    await refresh(true, 6);
    assert.equal(control.value, "en");
    assert.equal(getLocale(), control);
    assert.deepEqual(calls, ["financial/documents?page=1"]);

    const next = container.querySelectorAll("button").find(
        button => button.dataset.i18n === "Next documents",
    );
    await next.onclick();
    assert.notEqual(getLocale(), control);
    assert.equal(getLocale().value, "en");
    assert.deepEqual(calls, ["financial/documents?page=1", "financial/documents?page=2"]);
    assert.equal(container.querySelectorAll("a")[0].href, "/api/financial/documents/2/download/pdf");

    document.hidden = true;
    document.dispatchEvent(new Event("visibilitychange"));
    assert.equal(getLocale(), undefined);
    document.hidden = false;
    document.dispatchEvent(new Event("visibilitychange"));
    await refresh(true, 7);
    await container.querySelectorAll("button")[0].onclick();
    assert.equal(getLocale().value, "ar");
    assert.deepEqual(calls, ["financial/documents?page=1", "financial/documents?page=2", "financial/documents?page=1"]);

    const nextAfterReopen = container.querySelectorAll("button").find(
        button => button.dataset.i18n === "Next documents",
    );
    nextAfterReopen.focus();
    failNext = true;
    await nextAfterReopen.onclick();
    const reopen = container.querySelectorAll("button")[0];
    assert.equal(document.activeElement, reopen);
    assert.equal(reopen.disabled, false);
    assert.equal(getLocale(), undefined);
    assert.equal(calls.at(-1), "financial/documents?page=2");
    await reopen.onclick();
    assert.equal(getLocale().value, "ar");
    assert.equal(calls.at(-1), "financial/documents?page=1");

    // Finish an old private read after hiding and explicitly reopening the pane
    // under a newer confirmed policy. The old view must never replace it.
    const nextBeforeHide = container.querySelectorAll("button").find(
        button => button.dataset.i18n === "Next documents",
    );
    const staleRead = Promise.withResolvers();
    pauseNext = staleRead.promise;
    const pendingRead = nextBeforeHide.onclick();
    document.hidden = true;
    document.dispatchEvent(new Event("visibilitychange"));
    assert.equal(getLocale(), undefined);
    document.hidden = false;
    document.dispatchEvent(new Event("visibilitychange"));
    await refresh(false, 8);
    await reopen.onclick();
    const currentLocale = getLocale();
    const currentDownload = container.querySelectorAll("a")[0];
    assert.equal(currentLocale.value, "en");
    assert.equal(currentLocale.querySelector('option[value="ar"]').disabled, true);
    assert.equal(currentDownload.href, "/api/financial/documents/1/download/pdf");

    staleRead.resolve();
    await pendingRead;
    assert.equal(getLocale(), currentLocale);
    assert.equal(currentLocale.value, "en");
    assert.equal(container.querySelectorAll("a")[0], currentDownload);
    assert.deepEqual(calls.slice(-2), ["financial/documents?page=2", "financial/documents?page=1"]);
});

test("confirmed Arabic leaves the mounted simulated invoice consent intact", async () => {
    const container = new Element("section");
    const window = new EventTarget();
    const document = Object.assign(new EventTarget(), {
        hidden: false,
        documentElement: {},
        createElement: tag => Object.assign(new Element(tag), { ownerDocument: document }),
        querySelectorAll: selector => container.querySelectorAll(selector),
        querySelector: () => null,
        getElementById: () => null,
    });
    container.ownerDocument = document;
    const context = createContext({
        window, document, Event, Element, AbortSignal,
        EvMoney: { format: String },
        localStorage: { getItem: () => "ar", setItem() {} },
        sessionStorage: { getItem: () => null },
        fetch: async () => { throw new Error("Public policy unavailable"); },
    });
    const load = name => runInContext(readFileSync("services/business-api/public/" + name, "utf8"), context);
    load("locale-data.js");
    load("language-activation.js");
    context.EvLanguages = window.EvLanguages;
    load("locale.js");
    load("ocpi-test-invoice.js");
    const requests = [];
    let existingOrder;
    const mountInvoice = () => window.mountOcpiTestInvoice({
        container,
        actor: () => ({ id: 1 }),
        current: () => true,
        orderId: 3,
        ui: (tag, key) => window.EvLocale.bind(document.createElement(tag), key),
        api: async (path, method) => {
            requests.push([path, method]);
            if (!path.endsWith("preview")) return existingOrder ?? { id: 3, local_invoice_created: false };
            return {
                evidence: "SIMULATED", physical_charging_verified: false,
                real_payment_processed: false, automatic_charge: false,
                terms_version: "ocpi-simulated-invoice-v1", currency: "AED",
                minor_units: 2, preview_token: "fixture",
                total_minor: 10, subtotal_minor: 10, tax_minor: 0, energy_wh: 10, rate_minor_per_kwh: 1, tax_bps: 0,
            };
        },
    });
    mountInvoice();
    await new Promise(setImmediate);
    const initialRequests = requests.slice();
    const checkbox = container.querySelectorAll("input")[0];
    assert.equal(checkbox.type, "checkbox");
    checkbox.checked = true;
    await window.EvLanguages.refresh({
        force: true,
        confirmedPolicy: { default_language: "en", enabled_languages: ["en", "ar"], revision: 2 },
    });
    assert.equal(document.documentElement.dir, "rtl");
    assert.equal(container.querySelectorAll("input")[0], checkbox);
    assert.equal(checkbox.checked, true);
    assert.match(container.querySelectorAll("label")[0].textContent, /أوافق على مبلغ هذه الفاتورة التجريبية/);
    await window.EvLanguages.refresh({
        force: true,
        confirmedPolicy: { default_language: "en", enabled_languages: ["en"], revision: 3 },
    });
    assert.equal(document.documentElement.dir, "ltr");
    assert.equal(container.querySelectorAll("input")[0], checkbox);
    assert.match(container.querySelectorAll("label")[0].textContent, /I accept this exact simulated invoice amount/);
    assert.ok(initialRequests.some(([path]) => path.endsWith("preview")));
    assert.deepEqual(requests, initialRequests);
    assert.ok(requests.every(([, method]) => method !== "POST"));

    const linked = {
        id: 3, local_invoice_created: true, test_invoice_id: 4,
        test_invoice_evidence: "SIMULATED_CANONICAL_LEDGER", real_payment_processed: false,
    };
    for (const invalid of [
        { ...linked, id: 99 },
        { ...linked, test_invoice_id: "4" },
        { ...linked, local_invoice_created: false },
    ]) {
        existingOrder = invalid;
        const requestCount = requests.length;
        mountInvoice();
        await new Promise(setImmediate);
        assert.doesNotMatch(container.textContent, /View simulated invoice/);
        assert.match(container.textContent, /Approved test invoice preview unavailable/);
        assert.equal(requests.length, requestCount + 1);
    }

    existingOrder = linked;
    const requestCount = requests.length;
    mountInvoice();
    await new Promise(setImmediate);
    assert.match(container.textContent, /View simulated invoice/);
    assert.equal(requests.length, requestCount + 1);
});
