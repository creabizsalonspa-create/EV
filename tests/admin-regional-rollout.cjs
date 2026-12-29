'use strict';

const assert = require('node:assert/strict');
const fs = require('node:fs');
const { test } = require('node:test');
const vm = require('node:vm');

class Element extends EventTarget {
    constructor(tag, textContent = '') {
        super();
        this.tag = tag;
        this.label = textContent;
        this.dataset = {};
        this.attributes = new Map();
        this.children = [];
        this.isConnected = true;
    }

    append(...nodes) {
        this.children.push(...nodes.map(node => typeof node === 'string' ? new Element('#text', node) : node));
    }
    get textContent() { return this.label + this.children.map(node => node.textContent).join(''); }
    set textContent(value) { this.label = value; this.replaceChildren(); }
    replaceChildren(...nodes) {
        for (const child of this.children) child.isConnected = false;
        this.children = nodes;
    }
    contains(node) { return this === node || this.children.some(child => child.contains(node)); }
    setAttribute(name, value) { this.attributes.set(name, value); }
}

const find = (node, tag) => [node, ...node.children.flatMap(child => find(child, tag))]
    .filter(element => element.tag === tag);
const flush = () => new Promise(resolve => setImmediate(resolve));
const source = fs.readFileSync('services/business-api/public/platform.js', 'utf8');
const helper = source.slice(source.indexOf('function regionalRolloutReview('), source.indexOf('async function regions()'));
const regions = source.slice(source.indexOf('async function regions()'), source.indexOf('// The server owns tenant scope'));
const stationTime = fs.readFileSync('services/business-api/public/station-time.js', 'utf8');

test('regional settings stay on the latest review revision during overlapping refreshes', async () => {
    const root = new Element('div');
    const requests = [];
    const sandbox = {
        client: {sessionEpoch: 1}, user: {role: 'admin'}, regionalReadGeneration: 0,
        el: () => root,
        api: path => {
            assert.equal(path, 'regions');
            return new Promise((resolve, reject) => requests.push({resolve, reject}));
        },
        EvLanguages: {refresh: async () => {}},
        ui: (tag, key, row) => new Element(tag, row.currency),
        batteryNode: (tag, en) => new Element(tag, en),
        regionalRolloutReview: (row) => new Element('article', String(row.configuration_revision)),
    };
    const refresh = vm.runInNewContext(regions + '\nregions', sandbox);
    const old = refresh(), rejected = refresh(), current = refresh();
    requests[2].resolve([{country:'AE',currency:'AED',configuration_revision:3,review_intake_enabled:true}]);
    await current;
    const [control] = find(root, 'button');
    requests[0].resolve([{country:'AE',currency:'USD',configuration_revision:2,review_intake_enabled:false}]);
    await old;
    assert.equal(find(root, 'article')[0].textContent, '3');
    assert.equal(find(root, 'p')[0].textContent, 'AED');
    assert.equal(find(root, 'button')[0], control);
    assert.match(find(root, 'button').at(-1).textContent, /Pause/);
    requests[1].reject(Error('Superseded network error'));
    await rejected;

    const failure = refresh();
    requests[3].reject(Error('Current network error'));
    await assert.rejects(failure, /Current network error/);
    assert.equal(find(root, 'button')[0], control);
});

function fixture(api) {
    const element = (tag, value) => {
        const node = new Element(tag, value);
        node.focus = () => { if (node.isConnected) document.activeElement = node; };
        return node;
    };
    const document = Object.assign(new EventTarget(), {
        hidden:false, documentElement:{lang:'en'}, createElement:element,
    });
    const sandbox = {
        window:new EventTarget(), document, Event,
        el:() => ({querySelectorAll:() => find(panel, 'div').filter(node => 'regionalReviewHistory' in node.dataset)}),
        batteryNode: element, api,
        client: {sessionEpoch: 1}, user: {role: 'admin'}, URLSearchParams,
    };
    const panel = vm.runInNewContext(stationTime + helper + '\nregionalRolloutReview({country: "AE", configuration_revision: 1}, 1)', sandbox);
    return {panel, sandbox};
}

function report(changes = {}) {
    const checks = ['legal', 'payments', 'tax', 'telecom', 'charging_partners'].map(domain => ({
        domain, review_id: null, decision: 'pending', evidence_reference: null,
    }));
    return {country: 'AE', configuration_revision: 1, checks,
        external_evidence_verified: false, rollout_authorized: false, ...changes};
}

test('review forms submit a revision-bound evidence reference and reject a mismatched receipt', async () => {
    const calls = [];
    const {panel} = fixture(async (...args) => { calls.push(args); return report(); });
    await find(panel, 'button')[0].onclick();
    const [form] = find(panel, 'form');
    find(form, 'input')[0].value = 'LEGAL-AE-001';
    form.onsubmit({preventDefault() {}});
    await flush();

    assert.equal(calls[0][0], 'admin/regions/AE/rollout');
    assert.equal(calls[1][1], 'POST');
    assert.deepEqual(JSON.parse(JSON.stringify(calls[1][2])), {
        configuration_revision: 1, domain: 'legal', decision: 'reviewed',
        evidence_reference: 'LEGAL-AE-001', expected_review_id: null,
    });
    assert.equal(find(panel, 'form').length, 0);
    assert.match(find(panel, 'span').at(-1).textContent, /could not be confirmed/);
});

test('stale account results cannot render private rollout evidence', async () => {
    let finish;
    const {panel, sandbox} = fixture(() => new Promise(resolve => { finish = resolve; }));
    const pending = find(panel, 'button')[0].onclick();
    sandbox.client.sessionEpoch++;
    finish(report());
    await pending;
    assert.equal(find(panel, 'form').length, 0);
});


test('saving a rollout review keeps other drafts bound to their original review', async () => {
    let current = report();
    const {panel} = fixture(async (url, method, values) => {
        if (method === 'POST') {
            current.checks[0] = {...current.checks[0], review_id: 8,
                decision: values.decision, evidence_reference: values.evidence_reference};
        }
        return current;
    });
    const refresh = find(panel, 'button')[0];
    await refresh.onclick();
    const [legal, payments] = find(panel, 'form');
    const paymentEvidence = find(payments, 'input')[0];
    paymentEvidence.value = 'PSP-AE-PENDING';
    paymentEvidence.oninput?.();
    const decision = find(payments, 'select')[0];
    decision.value = 'blocked';
    decision.onchange?.();
    find(legal, 'input')[0].value = 'LEGAL-AE-008';
    legal.onsubmit({preventDefault() {}});
    await flush();

    const [, retained] = find(panel, 'form');
    assert.equal(find(retained, 'input')[0].value, 'PSP-AE-PENDING');
    assert.equal(find(retained, 'select')[0].value, 'blocked');

    current.checks[1] = {...current.checks[1], review_id: 9,
        decision: 'reviewed', evidence_reference: 'PSP-AE-009'};
    await refresh.onclick();
    const [, updated] = find(panel, 'form');
    assert.equal(find(updated, 'input')[0].value, 'PSP-AE-009');
    assert.equal(find(updated, 'select')[0].value, 'reviewed');
});

function history(changes = {}) {
    return {country: 'AE', configuration_revision: 1, current_configuration_revision: 1,
        domain: 'legal', before_id: null, entries: [
            {review_id: 7, decision: 'reviewed', evidence_reference: 'LEGAL-AE-007', recorded_at: '2026-11-29T00:00:00Z'},
        ], next_before_id: null, external_evidence_verified: false, rollout_authorized: false, ...changes};
}

test('regional review receipts preserve identity for retries and advance for changed evidence', async () => {
    const original = report();
    original.checks[0] = {domain:'legal', review_id:7, decision:'reviewed', evidence_reference:'LEGAL-AE-007'};
    let receiptId = 7;
    const {panel} = fixture(async (_, method, values) => {
        if (method !== 'POST') return original;
        const receipt = report();
        receipt.checks[0] = {domain:'legal', review_id:receiptId, decision:values.decision,
            evidence_reference:values.evidence_reference};
        return receipt;
    });
    const open = find(panel, 'button')[0];
    const submit = async () => {
        find(panel, 'form')[0].onsubmit({preventDefault(){}});
        await flush();
    };
    await open.onclick();
    await submit();
    assert.match(panel.textContent, /Rollout reviews loaded/);
    let legal = find(panel, 'form')[0];
    find(legal, 'input')[0].value = 'LEGAL-AE-NEW';
    find(legal, 'select')[0].value = 'blocked';
    await submit();
    assert.match(panel.textContent, /could not be confirmed/);
    await open.onclick();
    legal = find(panel, 'form')[0];
    assert.equal(find(legal, 'input')[0].value, 'LEGAL-AE-NEW');
    assert.equal(find(legal, 'select')[0].value, 'blocked');
    receiptId = 6;
    await submit();
    assert.match(panel.textContent, /could not be confirmed/);
    await open.onclick();
    receiptId = 8;
    await submit();
    assert.match(panel.textContent, /Rollout reviews loaded/);
    assert.equal(find(find(panel, 'form')[0], 'input')[0].value, 'LEGAL-AE-NEW');
});

test('private review history is scoped to the exact country, revision and domain', async () => {
    const calls = [];
    const {panel} = fixture(async (url) => {
        calls.push(url);
        return url.includes('/history?') ? history() : report();
    });
    await find(panel, 'button')[0].onclick();
    await find(panel, 'button').find(button => button.textContent === 'Review history').onclick();
    assert.match(calls[1], /rollout\/history\?configuration_revision=1&domain=legal$/);
    assert.match(find(panel, 'li')[0].textContent, /LEGAL-AE-007/);
});

test('mounted review history follows the confirmed language with literal evidence intact', async () => {
    const requests = [];
    const window = new EventTarget();
    const document = Object.assign(new EventTarget(), {
        documentElement: {lang: 'en'},
        createElement: tag => new Element(tag),
        getElementById: () => null,
        querySelector: () => null,
        querySelectorAll: () => {
            const labels = root => [
                ...(root.dataset.en !== undefined ? [root] : []),
                ...root.children.flatMap(labels),
            ];
            return labels(panel);
        },
    });
    let revision = 1, enabled = false;
    const policy = () => ({default_language:'en', revision, enabled_languages:enabled ? ['en', 'ar'] : ['en']});
    const sandbox = vm.createContext({
        window, document, Element, Event, AbortSignal, URLSearchParams,
        el:() => ({querySelectorAll:() => find(panel, 'div').filter(node => 'regionalReviewHistory' in node.dataset)}),
        localStorage:{getItem:key => key === 'creabiz.locale' ? 'ar' : null},
        fetch:async () => ({ok:true, json:async () => policy()}),
        node:(tag, value) => new Element(tag, value),
        client:{sessionEpoch:1}, user:{role:'admin'},
        api:async url => { requests.push(url); return url.includes('/history?') ? history() : report(); },
    });
    for (const file of ['locale-data', 'language-activation', 'locale', 'station-time']) {
        vm.runInContext(fs.readFileSync(`services/business-api/public/${file}.js`, 'utf8'), sandbox);
        sandbox.EvLanguages = window.EvLanguages;
    }
    sandbox.EvLocale = window.EvLocale;
    const battery = source.slice(source.indexOf('function batteryText('), source.indexOf('function batteryNotification('));
    const panel = vm.runInContext(battery + helper + '\nregionalRolloutReview({country: "AE", configuration_revision: 1}, 1)', sandbox);
    await window.EvLanguages.refresh();
    const [open] = find(panel, 'button');
    const accessibleName = () => open.attributes.get('aria-label') ?? open.textContent;
    assert.equal(accessibleName(), 'Review country rollout · AE');
    await open.onclick();
    await find(panel, 'button').find(button => button.textContent === 'Review history').onclick();
    const [row] = find(panel, 'li');
    const [clock] = find(row, 'time');
    const expectedDateTime = '2026-11-29T00:00:00.000Z';
    const englishClock = new Intl.DateTimeFormat('en-GB', {timeZone:'UTC', dateStyle:'medium',
        timeStyle:'short', hourCycle:'h23'}).format(new Date(expectedDateTime)) + ' (UTC)';
    const arabicClock = new Intl.DateTimeFormat('ar', {timeZone:'UTC', dateStyle:'medium',
        timeStyle:'short', hourCycle:'h23'}).format(new Date(expectedDateTime)) + ' (UTC)';
    assert.equal(clock?.attributes.get('datetime'), expectedDateTime);
    assert.equal(row.textContent, '#7 · Reviewed · LEGAL-AE-007 · ' + englishClock);
    revision++; enabled = true;
    await window.EvLocale.refreshLanguages(policy());
    assert.equal(row.textContent, '#7 · تمت المراجعة · LEGAL-AE-007 · ' + arabicClock);
    assert.equal(accessibleName(), 'مراجعة الإطلاق في البلد · AE');
    revision++; enabled = false;
    await window.EvLocale.refreshLanguages(policy());
    assert.equal(row.textContent, '#7 · Reviewed · LEGAL-AE-007 · ' + englishClock);
    assert.equal(accessibleName(), 'Review country rollout · AE');
    assert.equal(find(panel, 'button')[0], open);
    assert.equal(find(panel, 'li')[0], row);
    assert.equal(find(row, 'time')[0], clock);
    assert.equal(clock.attributes.get('datetime'), expectedDateTime);
    assert.equal(requests.length, 2);
});

test('an invalid source review clock has no machine-readable time or raw source text', async () => {
    const entry = {...history().entries[0], recorded_at:'2026-02-30T00:00:00Z'};
    const {panel} = fixture(async url => url.includes('/history?') ? history({entries:[entry]}) : report());
    await find(panel, 'button')[0].onclick();
    await find(panel, 'button').find(button => button.textContent === 'Review history').onclick();
    const [row] = find(panel, 'li');
    assert.equal(find(row, 'time').length, 0);
    assert.equal(row.textContent, '#7 · Reviewed · LEGAL-AE-007 · Event time unavailable');
});

test('a transient older-page failure can retry only the same private history cursor', async () => {
    const entry = history().entries[0];
    const entries = Array.from({length:25}, (_,index) => ({...entry, review_id:50-index}));
    const calls = [];
    let olderReads = 0;
    const {panel} = fixture(async url => {
        if (!url.includes('/history?')) return report();
        const cursor = new URL(url, 'https://example.test').searchParams.get('before_id');
        calls.push(cursor);
        if (cursor === null) return history({entries,next_before_id:26});
        if (++olderReads === 1) throw Object.assign(Error('Temporary outage'), {status:503});
        return history({before_id:26,entries:[entry]});
    });
    await find(panel, 'button')[0].onclick();
    const button = label => find(panel, 'button').find(element => element.textContent === label);
    await button('Review history').onclick();
    await button('Older reviews').onclick();
    assert.deepEqual(calls, [null,'26']);
    assert.equal(find(panel, 'li').length, 0);
    const retry = button('Retry this history page');
    assert.ok(retry);
    await retry.onclick();
    assert.deepEqual(calls, [null,'26','26']);
    assert.match(find(panel, 'li')[0].textContent, /^#7 · Reviewed/);
    assert.equal(button('Retry this history page'), undefined);
    await retry.onclick();
    assert.deepEqual(calls, [null,'26','26']);
});

test('stale configuration and cross-domain history are not displayed', async () => {
    for (const changes of [{current_configuration_revision: 2}, {domain: 'payments'}]) {
        const {panel} = fixture(async url => url.includes('/history?') ? history(changes) : report());
        await find(panel, 'button')[0].onclick();
        await find(panel, 'button').find(button => button.textContent === 'Review history').onclick();
        assert.equal(find(panel, 'li').length, 0);
        assert.ok(find(panel, 'p').some(p => /History unavailable/.test(p.textContent)));
        assert.ok(!find(panel, 'button').some(button => button.textContent === 'Retry this history page'));
    }
});

test('a definitive denial retires every rollout draft and history action', async () => {
    const calls = [];
    let historyFailure = 503;
    const {panel} = fixture(async (url, method) => {
        calls.push([url, method]);
        if (url.includes('/history?')) throw Object.assign(Error('Private reply'), {status:historyFailure});
        return report();
    });
    const open = find(panel, 'button')[0];
    await open.onclick();
    const [legal, payment] = find(panel, 'form');
    const draft = find(payment, 'input')[0];
    draft.value = 'PAYMENT-DRAFT';
    draft.oninput();
    const readHistory = find(panel, 'button').find(button => button.textContent === 'Review history');
    await readHistory.onclick();
    assert.equal(find(panel, 'form').length, 5);
    assert.equal(draft.value, 'PAYMENT-DRAFT');
    const retry = find(panel, 'button').find(button => button.textContent === 'Retry this history page');
    assert.ok(retry);
    historyFailure = 403;
    await retry.onclick();
    assert.equal(find(panel, 'form').length, 0);
    assert.doesNotMatch(panel.textContent, /PAYMENT-DRAFT|Private reply/);
    await readHistory.onclick();
    await retry.onclick();
    legal.onsubmit({preventDefault(){}});
    assert.equal(calls.length, 3);
    await open.onclick();
    assert.equal(find(find(panel, 'form')[1], 'input')[0].value, '');
    assert.equal(calls.length, 4);
    assert.ok(calls.every(([, method]) => method === 'GET'));
});

test('focused history recovery retains a stable target and respects focus moved elsewhere', async () => {
    let reads = 0;
    let settle;
    const {panel,sandbox} = fixture(async url => {
        if (!url.includes('/history?')) return report();
        if (++reads === 2) await new Promise(resolve => { settle = resolve; });
        throw Object.assign(Error('History unavailable'), {status:reads === 3 ? 403 : 503});
    });
    const [open] = find(panel, 'button');
    await open.onclick();
    const button = label => find(panel, 'button').find(node => node.textContent === label);
    const review = button('Review history');
    review.focus();
    await review.onclick();
    const output = sandbox.document.activeElement;
    assert.notEqual(output, review);
    assert.equal(output.attributes.get('aria-live'), 'polite');
    assert.equal(output.tabIndex, -1);

    const retry = button('Retry this history page');
    retry.focus();
    const pending = retry.onclick();
    assert.equal(sandbox.document.activeElement, output);
    const outside = sandbox.document.createElement('button');
    outside.focus();
    settle();
    await pending;
    assert.equal(sandbox.document.activeElement, outside);

    const finalRetry = button('Retry this history page');
    finalRetry.focus();
    await finalRetry.onclick();
    assert.equal(sandbox.document.activeElement, open);
    assert.equal(button('Retry this history page'), undefined);
    assert.equal(reads, 3);
});

test('refresh invalidates in-flight private history even within the same account', async () => {
    let finish;
    const {panel} = fixture(url => url.includes('/history?')
        ? new Promise(resolve => { finish = resolve; }) : Promise.resolve(report()));
    await find(panel, 'button')[0].onclick();
    const pending = find(panel, 'button').find(button => button.textContent === 'Review history').onclick();
    await find(panel, 'button')[0].onclick();
    finish(history());
    await pending;
    assert.equal(find(panel, 'li').length, 0);
});

test('backgrounding clears private regional history until a new explicit read', async () => {
    let reads = 0;
    const heldReads = [];
    const {panel,sandbox} = fixture(async url => {
        if (!url.includes('/history?')) return report();
        if (++reads >= 2) return new Promise(resolve => heldReads.push(resolve));
        return history();
    });
    const button = label => find(panel, 'button').find(node => node.textContent === label);
    await find(panel, 'button')[0].onclick();
    const [form] = find(panel, 'form');
    find(form,'input')[0].value = 'KEEP-DRAFT';
    const open = button('Review history');
    await open.onclick();
    assert.equal(find(panel, 'li').length, 1);
    sandbox.window.dispatchEvent(new Event('pagehide'));
    assert.equal(find(panel, 'li').length, 0);
    assert.equal(reads, 1);
    const pending = open.onclick();
    sandbox.document.hidden = true;
    sandbox.document.dispatchEvent(new Event('visibilitychange'));
    assert.equal(open.disabled, false);
    await open.onclick();
    assert.equal(reads, 2);
    sandbox.document.hidden = false;
    sandbox.document.dispatchEvent(new Event('visibilitychange'));
    assert.equal(reads, 2);
    const reopened = open.onclick();
    assert.equal(open.disabled, true);
    heldReads[0](history({entries:[{...history().entries[0], evidence_reference:'LATE-PRIVATE'}]}));
    await pending;
    assert.equal(open.disabled, true);
    assert.equal(find(panel, 'li').length, 0);
    await open.onclick();
    assert.equal(reads, 3);
    heldReads[1](history());
    await reopened;
    assert.equal(open.disabled, false);
    assert.equal(find(panel, 'li').length, 1);
    assert.doesNotMatch(panel.textContent, /LATE-PRIVATE/);
    assert.equal(find(form,'input')[0].value, 'KEEP-DRAFT');
});
