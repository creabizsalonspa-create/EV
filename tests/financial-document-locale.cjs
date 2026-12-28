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
    append(...nodes) { this.children.push(...nodes); }
    replaceChildren() { this.children = []; }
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
    const document = {
        hidden: false,
        documentElement: {},
        createElement: tag => new Element(tag),
        querySelectorAll: selector => container.querySelectorAll(selector),
        querySelector: () => null,
        getElementById: () => null,
        addEventListener() {},
    };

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
    window.mountFinancialDocuments({
        container,
        actor: () => actor,
        ui: (tag, key) => window.EvLocale.bind(document.createElement(tag), key),
        api: async path => {
            calls.push(path);
            return { current_page: 1, last_page: 1, data: [] };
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
    await refresh(true, 2);
    assert.equal(control.value, "ar");
    assert.equal(arabicOption.hidden, false);
    assert.equal(arabicOption.disabled, false);
    await refresh(false, 3);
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
});
