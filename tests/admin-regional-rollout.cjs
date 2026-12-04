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

test('retained forms cannot submit after a refreshed rollout review', async () => {
    const calls=[];
    const {panel}=fixture(async (...args)=>{calls.push(args);return report();});
    await find(panel,'button')[0].onclick();
    const form=find(panel,'form')[0];
    find(form,'input')[0].value='LEGAL-STALE';
    await find(panel,'button')[0].onclick();
    form.onsubmit({preventDefault(){}});
    await flush();
    assert.equal(calls.length,2);
    const fresh=find(panel,'form')[0];
    find(fresh,'input')[0].value='https://private.example';
    fresh.onsubmit({preventDefault(){}});
    await flush();
    assert.equal(calls.length,2);
});

test('unchanged review does not issue redundant mutation; genuine revision advances receipt',async()=>{
    const calls=[];
    const initial=report();
    initial.checks[0]={...initial.checks[0],decision:'reviewed',review_id:7,evidence_reference:'LEGAL-OLD'};
    const {panel}=fixture(async(...args)=>{
        calls.push(args);
        if(args[1]==='POST'){
            const next=report();
            next.checks[0]={...initial.checks[0],review_id:8,evidence_reference:'LEGAL-NEW'};
            return next;
        }
        return initial;
    });
    await find(panel,'button')[0].onclick();
    const form=find(panel,'form')[0];
    form.onsubmit({preventDefault(){}});
    await flush();
    assert.equal(calls.length,1);
    find(form,'input')[0].value='LEGAL-NEW';
    form.onsubmit({preventDefault(){}});
    await flush();
    assert.equal(calls.length,2);
    assert.equal(calls[1][2].expected_review_id,7);
    assert.equal(find(panel,'input')[0].value,'LEGAL-NEW');
});

test('configuration history displays exact revisions, distinguishes missing evidence and rejects a foreign receipt',async()=>{
    let foreign=false;
    const calls=[];
    const {panel}=fixture(async(...args)=>{
        calls.push(args);
        return {country:foreign?'US':'AE',current_configuration_revision:1,before_revision:null,
            first_recorded_revision:1,history_complete:false,rollout_authorized:false,next_before_revision:null,
            entries:[{configuration_revision:1,currency:'AED',minor_units:2,timezone:'Asia/Dubai',tax_bps:500,recorded_at:'2026-12-02T00:00:00Z'}]};
    });
    const button=find(panel,'button').find(x=>x.textContent==='Configuration history');
    await button.onclick();
    assert.equal(calls[0][0],'admin/regions/AE/configuration-history?expected_revision=1');
    assert.match(find(panel,'li')[0].textContent,/Revision 1 · AED · 2 · Asia\/Dubai · 5%/);
    assert.ok(find(panel,'p').some(x=>x.textContent.includes('Earlier configuration evidence is incomplete')));
    foreign=true;
    await button.onclick();
    assert.equal(find(panel,'li').length,0);
    assert.ok(find(panel,'p').some(x=>x.textContent.includes('Configuration history unavailable')));
});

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


test('independent packet confirmation requires explicit consent and exact current receipt', async()=>{
    const calls=[];
    const packet={country:'AE',configuration_revision:1,configuration:{currency:'AED',minor_units:2,timezone:'Asia/Dubai',tax_bps:500},
        configuration_evidence_current:true,configuration_valid:true,ready_for_internal_review:true,
        independent_reviewer:true,internal_review_recorded:false,packet_hash:'a'.repeat(64),
        checks:report().checks.map((c,i)=>({...c,decision:'reviewed',review_id:i+1,evidence_reference:'EVIDENCE-'+i})),
        external_evidence_verified:false,rollout_authorized:false};
    const {panel}=fixture(async(...args)=>{
        calls.push(args);
        return args[1]==='POST'?{...packet,internal_review_recorded:true}:packet;
    });
    await find(panel,'button').find(x=>x.textContent==='Inspect rollout readiness').onclick();
    const confirm=find(panel,'button').find(x=>x.textContent==='Record independent review');
    assert.match(find(panel,'li')[0].textContent,/EVIDENCE-0/);
    await confirm.onclick();
    assert.equal(calls.length,1);
    find(panel,'input').find(x=>x.type==='checkbox').checked=true;
    await confirm.onclick();
    assert.equal(calls.length,2);
    assert.equal(calls[1][2].packet_hash,'a'.repeat(64));
    assert.ok(find(panel,'p').some(x=>x.textContent==='Independent internal review recorded.'));
    await confirm.onclick();
    assert.equal(calls.length,2);
});


test('new review reads invalidate rendered and in-flight independent packets', async () => {
    const calls = [];
    let resolvePacket;
    const packet = {country: 'AE', configuration_revision: 1,
        configuration: {currency: 'AED', minor_units: 2, timezone: 'Asia/Dubai', tax_bps: 500},
        configuration_evidence_current: true, configuration_valid: true, ready_for_internal_review: true,
        independent_reviewer: true, internal_review_recorded: false, packet_hash: 'a'.repeat(64),
        checks: report().checks.map((c, i) => ({...c, decision: 'reviewed', review_id: i+1, evidence_reference: 'EVIDENCE-'+i})),
        external_evidence_verified: false, rollout_authorized: false};
    let delayed = false;
    const {panel} = fixture(async (...args) => {
        calls.push(args);
        if (!args[0].endsWith('/packet')) return report();
        if (delayed) return new Promise(resolve => { resolvePacket = resolve; });
        return packet;
    });
    const inspect = find(panel, 'button').find(x => x.textContent === 'Inspect rollout readiness');
    await inspect.onclick();
    const confirm = find(panel, 'button').find(x => x.textContent === 'Record independent review');
    find(panel, 'input').find(x => x.type === 'checkbox').checked = true;
    await find(panel, 'button')[0].onclick();
    await confirm.onclick();
    assert.equal(calls.length, 2);
    assert.equal(find(panel, 'button').filter(x => x.textContent === 'Record independent review').length, 0);
    delayed = true;
    const pending = inspect.onclick();
    await find(panel, 'button')[0].onclick();
    resolvePacket(packet);
    await pending;
    assert.equal(find(panel, 'button').filter(x => x.textContent === 'Record independent review').length, 0);
    assert.equal(calls.length, 4);
});


test('review intake rejects malformed authority, stale callbacks and unconfirmed receipts', async () => {
    const root = new Element('div');
    const calls = [], notices = [];
    let state = {country:'AE', review_intake_enabled:true, review_intake_revision:4};
    let receipt = {country:'US', review_intake_enabled:false, review_intake_revision:5};
    const sandbox = {el:()=>root, ui:tag=>new Element(tag), batteryNode:(tag,en)=>new Element(tag,en),
        regionalRolloutReview:()=>new Element('section'), client:{sessionEpoch:1}, user:{role:'admin'},
        notice:e=>notices.push(String(e)),
        api:async (...args)=>{calls.push(args); return args[1]==='PUT'?receipt:[state];}};
    const start = source.indexOf('async function regions()');
    const end = source.indexOf('// The server owns tenant scope', start);
    const load = vm.runInNewContext('let regionsGeneration = 0;\n'+source.slice(start,end)+'\nregions',sandbox);
    await load();
    const old = find(root,'button')[0];
    await old.onclick();
    assert.equal(calls.filter(x=>x[1]==='PUT').length,1);
    assert.equal(notices.length,1);
    assert.equal(old.disabled,true);
    await old.onclick();
    assert.equal(calls.filter(x=>x[1]==='PUT').length,1);
    state = {...state, review_intake_enabled:'false'};
    await load();
    assert.equal(find(root,'button').length,0);
    state = {...state,review_intake_enabled:1,review_intake_revision:5};
    await load();
    const fresh = find(root,'button')[0];
    receipt = {country:'AE',review_intake_enabled:false,review_intake_revision:6};
    state = {...state,review_intake_enabled:false,review_intake_revision:6};
    await fresh.onclick();
    assert.equal(notices.length,1);
    assert.equal(calls.filter(x=>x[1]==='PUT').length,2);
    assert.equal(find(root,'button')[0].textContent,'Allow new charging feedback');
});
