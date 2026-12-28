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
    querySelectorAll(selector) {
        const descendants = this.children.flatMap(child => [child, ...child.querySelectorAll("*")]);
        if (selector === "*") return descendants;
        if (selector.includes("[data-i18n]"))
            return descendants.filter(node => node.dataset.i18n || node.dataset.i18nAria);
        return descendants.filter(node => selector.split(",").includes(node.tag));
    }
}

test("corporate pager exposes only the active language without refreshing billing data", async () => {
    const container = new Element("section");
    const window = new EventTarget();
    const document = {
        documentElement: {},
        createElement: tag => new Element(tag),
        querySelectorAll: selector => container.querySelectorAll(selector),
        querySelector: () => null,
        getElementById: () => null,
        addEventListener() {},
    };
    let arabic = false;
    let revision = 1;
    const locale = createContext({
        window, document, Event, Element, AbortController, AbortSignal,
        MutationObserver: class { observe() {} },
        crypto: require("node:crypto"),
        localStorage: { getItem: () => "ar", setItem() {} },
        fetch: async () => ({
            ok: true,
            json: async () => ({
                default_language: "en",
                enabled_languages: arabic ? ["en", "ar"] : ["en"],
                revision,
            }),
        }),
    });
    const script = name => runInContext(readFileSync("services/business-api/public/" + name, "utf8"), locale);
    script("locale-data.js");
    script("language-activation.js");
    locale.EvLanguages = window.EvLanguages;
    script("locale.js");
    script("corporate-billing.js");
    const calls = [];
    window.mountCorporateBilling({
        container,
        actor: () => ({ id: 1, role: "enterprise" }),
        ui: (tag, key) => window.EvLocale.bind(document.createElement(tag), key),
        api: async path => {
            calls.push(path);
            return { current_page: 1, last_page: 2, data: [{ id: 1, name: "Company", country: "AE" }] };
        },
    });
    await window.EvLanguages.refresh();
    await container.querySelectorAll("button")[0].onclick();
    const [pager] = container.querySelectorAll("nav");
    assert.equal(pager.attributes.get("aria-label"), "Corporate billing pages");

    arabic = true;
    revision++;
    await window.EvLanguages.refresh();
    assert.equal(document.documentElement.dir, "rtl");
    assert.equal(pager.attributes.get("aria-label"), "صفحات الفوترة المؤسسية");
    assert.equal(container.querySelectorAll("nav")[0], pager);

    arabic = false;
    revision++;
    await window.EvLanguages.refresh();
    assert.equal(document.documentElement.dir, "ltr");
    assert.equal(pager.attributes.get("aria-label"), "Corporate billing pages");
    assert.deepEqual(calls, ["fleets?page=1"]);
});
