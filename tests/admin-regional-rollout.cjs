'use strict';

const assert = require('node:assert/strict');
const fs = require('node:fs');
const { test } = require('node:test');
const vm = require('node:vm');

class Element {
    constructor(tag, textContent = '') {
        this.tag = tag;
        this.textContent = textContent;
        this.dataset = {};
        this.children = [];
        this.isConnected = true;
    }

    append(...nodes) { this.children.push(...nodes); }
    replaceChildren(...nodes) {
        for (const child of this.children) child.isConnected = false;
        this.children = nodes;
    }
    setAttribute() {}
}

const find = (node, tag) => [node, ...node.children.flatMap(child => find(child, tag))]
    .filter(element => element.tag === tag);
const flush = () => new Promise(resolve => setImmediate(resolve));
const source = fs.readFileSync('services/business-api/public/platform.js', 'utf8');
const helper = source.slice(source.indexOf('function regionalRolloutReview('), source.indexOf('async function regions()'));

function fixture(api, revision = 1) {
    const sandbox = {
        document: {createElement: tag => new Element(tag)},
        batteryNode: (tag, en) => new Element(tag, en), api,
        client: {sessionEpoch: 1}, user: {role: 'admin'}, URLSearchParams, revision,
    };
    const panel = vm.runInNewContext(helper + '\nregionalRolloutReview({country: "AE", configuration_revision: revision}, 1)', sandbox);
    return {panel, sandbox};
}

function report(changes = {}) {
    const checks = ['legal', 'payments', 'tax', 'telecom', 'charging_partners'].map(domain => ({
        domain, review_id: null, decision: 'pending', evidence_reference: null,
    }));
    return {country: 'AE', configuration_revision: 1, checks,
        external_evidence_verified: false, rollout_authorized: false, ...changes};
}

test('a newer region refresh keeps the current rollout revision when an older read finishes last', async () => {
    const root = new Element('div');
    const replies = [];
    const sandbox = {
        el: () => root,
        api: () => new Promise((resolve, reject) => replies.push({resolve, reject})),
        ui: tag => new Element(tag),
        batteryNode: tag => new Element(tag),
        regionalRolloutReview: region => new Element('section', String(region.configuration_revision)),
        client: {sessionEpoch: 1},
        user: {role: 'admin'},
    };
    const start = source.indexOf('async function regions()');
    const end = source.indexOf('// The server owns tenant scope', start);
    const load = vm.runInNewContext('let regionsGeneration = 0;\n' + source.slice(start, end) + '\nregions', sandbox);
    const outdated = load();
    const latest = load();
    replies[1].resolve([{country: 'AE', configuration_revision: 2}]);
    await latest;
    replies[0].resolve([{country: 'AE', configuration_revision: 1}]);
    await outdated;
    assert.equal(find(root, 'section')[0].textContent, '2');

    const obsoleteFailure = load();
    const pending = load();
    replies[2].reject(Error('outdated fetch'));
    await obsoleteFailure;
    replies[3].reject(Error('current fetch failed'));
    await assert.rejects(pending, /current fetch failed/);
});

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

function history(changes = {}) {
    return {country: 'AE', configuration_revision: 1, current_configuration_revision: 1,
        domain: 'legal', before_id: null, entries: [
            {review_id: 7, decision: 'reviewed', evidence_reference: 'LEGAL-AE-007', recorded_at: '2026-11-29T00:00:00Z'},
        ], next_before_id: null, external_evidence_verified: false, rollout_authorized: false, ...changes};
}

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

test('regional reviewers can open prior revisions without reviving stale history', async () => {
    const calls = [];
    let finishCurrent;
    const {panel} = fixture(async url => {
        calls.push(url);
        if (!url.includes('/history?')) return report({configuration_revision: 2});
        if (url.includes('configuration_revision=2')) return new Promise(resolve => { finishCurrent = resolve; });
        return history({current_configuration_revision: 2});
    }, 2);
    await find(panel, 'button')[0].onclick();
    const control = find(panel, 'button').find(button => button.textContent === 'Review history');
    const revision = find(panel, 'input').find(input => input.type === 'number');
    const stale = control.onclick();
    revision.value = '1';
    revision.oninput();
    await control.onclick();
    assert.match(calls.at(-1), /configuration_revision=1&domain=legal$/);
    assert.match(find(panel, 'li')[0].textContent, /LEGAL-AE-007/);
    finishCurrent(history({configuration_revision: 2, current_configuration_revision: 2, entries: []}));
    await stale;
    assert.match(find(panel, 'li')[0].textContent, /LEGAL-AE-007/);

    revision.value = '3';
    revision.oninput();
    await control.onclick();
    assert.equal(calls.length, 3);
    assert.equal(find(panel, 'li').length, 0);
    assert(find(panel, 'p').some(node => /valid configuration revision/.test(node.textContent)));
});

test('stale configuration and cross-domain history are not displayed', async () => {
    for (const changes of [{current_configuration_revision: 2}, {domain: 'payments'}]) {
        const {panel} = fixture(async url => url.includes('/history?') ? history(changes) : report());
        await find(panel, 'button')[0].onclick();
        await find(panel, 'button').find(button => button.textContent === 'Review history').onclick();
        assert.equal(find(panel, 'li').length, 0);
        assert.ok(find(panel, 'p').some(p => /History unavailable/.test(p.textContent)));
    }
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
