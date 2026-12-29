'use strict';

const assert = require('node:assert/strict');
const fs = require('node:fs');
const { test } = require('node:test');
const vm = require('node:vm');

class Node {
    constructor(tag, value = '') {
        this.tag = tag;
        this.value = value;
        this.children = [];
        this.dataset = {};
        this.isConnected = true;
    }
    set textContent(value) { this.value = value; }
    get textContent() { return this.value + this.children.map((child) => child.textContent).join(''); }
    append(...children) { this.children.push(...children); }
    replaceChildren(...children) { this.children = children; }
    setAttribute(name, value) { this.attributes ||= {}; this.attributes[name] = value; }
    querySelectorAll() { return this.children.flatMap(child => [child, ...child.querySelectorAll()]); }
}

const source = fs.readFileSync('services/business-api/public/partner-billing.js', 'utf8');
const provider = { id: 9 };

function cdr(id, billing) {
    return {
        id,
        external_id: `SYNTHETIC-CDR-${id}`,
        country_code: 'AE',
        party_id: 'EVX',
        currency: 'AED',
        credit: false,
        received_at: '2026-12-01T00:00:00Z',
        source: { status: 'source_consistent' },
        billing,
    };
}

function invoice(id) {
    return {
        status: 'test_invoice_linked',
        state: 'unpaid',
        invoice: { id, number: `PRIVATE-TEST-${id}`, currency: 'AED', minor_units: 2, total_minor: 2500 },
        paid_minor: 0,
        refunded_minor: 0,
        unpaid_credited_minor: 0,
        due_minor: 2500,
        refund_review_count: 0,
        ledger_balanced: true,
    };
}

function page(data) {
    return {
        schema_version: 1, provider_id: provider.id, read_only: true,
        billing_authority: false, payment_execution: false,
        current_page: 1, last_page: 1, per_page: 25, total: data.length, data,
    };
}

async function render(report, language = 'en', arabicEnabled = language === 'ar') {
    const root = new Node('section');
    const mounts = [];
    const calls = [];
    const window = new EventTarget();
    window.mountFinancialDocuments = ({ sourceId }) => mounts.push(sourceId);
    const preferences = new Map([['creabiz.locale', language]]);
    const localStorage = {
        getItem: (key) => preferences.get(key) ?? null,
        setItem: (key, value) => preferences.set(key, value),
    };
    let revision = 1;
    const fetch = async () => ({
        ok: true,
        json: async () => ({ default_language: 'en', enabled_languages: arabicEnabled ? ['en', 'ar'] : ['en'], revision }),
    });
    const document = {
        documentElement: { lang: language }, hidden: false,
        createElement: (tag) => new Node(tag),
        createTextNode: (text) => new Node('#text', text),
        addEventListener() {},
        querySelectorAll: () => root.querySelectorAll(),
        getElementById: () => null,
        querySelector: () => null,
    };
    const context = vm.createContext({
        window, document, Event, Element: Node, URLSearchParams, AbortSignal, localStorage, fetch,
        EvMoney: { format: (n) => String(n) },
    });
    const loadScript = (name) => vm.runInContext(fs.readFileSync(`services/business-api/public/${name}`, 'utf8'), context);
    loadScript('locale-data.js');
    loadScript('language-activation.js');
    const EvLanguages = window.EvLanguages;
    context.EvLanguages = EvLanguages;
    loadScript('locale.js');
    await EvLanguages.refresh();
    const applyArabicPolicy = (enabled) => {
        arabicEnabled = enabled;
        revision += 1;
        return EvLanguages.refresh({ force: true });
    };
    vm.runInContext(source, context);
    window.mountPartnerBilling({
        root, provider, valid: () => true, actor: () => ({ id: 2, role: 'vendor' }),
        signal: new AbortController().signal,
        api: async (path, method) => { calls.push({ path, method }); return report; },
    });
    await new Promise((resolve) => setImmediate(resolve));
    assert.deepEqual(calls, [{ path: 'ocpi/providers/9/billing-reconciliation?page=1', method: 'GET' }]);
    return { root, mounts, calls, applyArabicPolicy, document, preferences };
}

for (const language of ['en', 'ar']) {
    test(`valid partner reconciliation renders its authorized documents (${language})`, async () => {
        const {root, mounts} = await render(page([cdr(1, invoice(7)), cdr(2, {status:'not_invoiced'})]), language);
        assert.deepEqual(mounts, [7]);
        assert.match(root.textContent, /PRIVATE-TEST-7/);
        assert.match(root.textContent, language === 'ar' ? /تنزيل CSV/ : /Download filtered CSV/);
    });

    test(`a malformed later row prevents all rendering of private invoices (${language})`, async () => {
        const {root, mounts} = await render(page([
            cdr(1, invoice(7)),
            cdr(2, { ...invoice(8), due_minor: '2500' }),
        ]), language);
        assert.deepEqual(mounts, []);
        assert.doesNotMatch(root.textContent, /PRIVATE-TEST|SYNTHETIC-CDR|CSV/);
        assert.match(root.textContent, language === 'ar' ? /التقرير غير متاح/ : /Report unavailable/);
    });
}

test('invalid page counts, unexpected source fields and unlinked invoices never mount private documents', async () => {
    for (const malformed of [
        { ...page([cdr(1, invoice(7))]), current_page: 2 },
        { ...page([cdr(1, invoice(7))]), total: 25 },
        page([{ ...cdr(1, invoice(7)), payload: { token: 'PRIVATE-PEER-TOKEN' } }]),
        page([cdr(1, { ...invoice(7), status: 'not_invoiced' })]),
    ]) {
        const {root, mounts} = await render(malformed);
        assert.deepEqual(mounts, []);
        assert.doesNotMatch(root.textContent, /PRIVATE-|CSV/);
        assert.match(root.textContent, /Report unavailable/);
    }
});

test('mounted billing report follows language activation without a private reload', async () => {
    const {root, mounts, calls, applyArabicPolicy, document, preferences} = await render(page([cdr(1, invoice(7))]), 'ar', false);
    const input = root.querySelectorAll().find(node => node.name === 'currency');
    const kind = root.querySelectorAll().find(node => node.name === 'kind');
    const link = root.querySelectorAll().find(node => node.tag === 'a');
    input.value = 'KWD';
    assert.match(root.textContent, /Canonical TEST invoice linked/);
    assert.equal(new URLSearchParams(link.href.split('?')[1]).get('locale'), 'en');

    assert.equal(document.documentElement.dir, 'ltr');
    await applyArabicPolicy(true);
    assert.equal(document.documentElement.dir, 'rtl');
    assert.match(root.textContent, /تم ربط فاتورة الاختبار الأصلية/);
    assert.equal(kind.attributes['aria-label'], 'نوع سجل الشحن');
    assert.equal(new URLSearchParams(link.href.split('?')[1]).get('locale'), 'ar');
    assert.equal(root.querySelectorAll().find(node => node.name === 'currency'), input);
    assert.equal(input.value, 'KWD');
    assert.match(root.textContent, /PRIVATE-TEST-7/);

    await applyArabicPolicy(false);
    assert.equal(document.documentElement.dir, 'ltr');
    assert.equal(preferences.get('creabiz.locale'), 'ar');
    assert.match(root.textContent, /Canonical TEST invoice linked/);
    assert.equal(new URLSearchParams(link.href.split('?')[1]).get('locale'), 'en');

    await applyArabicPolicy(true);
    assert.equal(document.documentElement.dir, 'rtl');
    assert.match(root.textContent, /تم ربط فاتورة الاختبار الأصلية/);
    assert.equal(new URLSearchParams(link.href.split('?')[1]).get('locale'), 'ar');
    assert.equal(input.value, 'KWD');
    assert.equal(calls.length, 1);
    assert.deepEqual(mounts, [7]);
});
