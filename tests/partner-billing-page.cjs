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
    setAttribute() {}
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

async function render(report, language = 'en') {
    const root = new Node('section');
    const mounts = [];
    const calls = [];
    const window = { mountFinancialDocuments: ({ sourceId }) => mounts.push(sourceId) };
    const document = {
        documentElement: { lang: language }, hidden: false,
        createElement: (tag) => new Node(tag),
        createTextNode: (text) => new Node('#text', text),
        addEventListener() {},
    };
    vm.runInNewContext(source, { window, document, URLSearchParams, EvMoney: { format: (n) => String(n) } });
    window.mountPartnerBilling({
        root, provider, valid: () => true, actor: () => ({ id: 2, role: 'vendor' }),
        signal: new AbortController().signal,
        api: async (path, method) => { calls.push({ path, method }); return report; },
    });
    await new Promise((resolve) => setImmediate(resolve));
    assert.deepEqual(calls, [{ path: 'ocpi/providers/9/billing-reconciliation?page=1', method: 'GET' }]);
    return { root, mounts };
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
