'use strict';
const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');
const path = require('node:path');
const {test} = require('node:test');

class Element {
    constructor(tag) {
        this.tag = tag;
        this.children = [];
        this.parent = null;
        this.attributes = {};
        this.dataset = {};
        this.value = '';
        this._text = '';
        this.disabled = false;
    }
    get textContent() { return this._text + this.children.map(x => x.textContent).join(''); }
    set textContent(value) { this._text = String(value); this.children = []; }
    append(...nodes) {
        for (const n of nodes) { n.parent = this; this.children.push(n); }
    }
    replaceChildren(...nodes) {
        this._text = '';
        this.children = [];
        this.append(...nodes);
    }
    setAttribute(key, value) {
        this.attributes[key] = String(value);
        if (key === 'data-en' || key === 'data-ar') this.dataset[key.slice(5)] = String(value);
    }
    getAttribute(key) { return this.attributes[key] ?? null; }
    remove() {
        if (this.parent) this.parent.children = this.parent.children.filter(x => x !== this);
        this.parent = null;
    }
}
function fixture(language = 'en') {
    const root = new Element('div'), window = new EventTarget();
    const document = {
        documentElement: {lang: language},
        getElementById(id) { return id === 'admin-audit-trail' ? root : null; },
        createElement(tag) { return new Element(tag); },
        querySelector() { return null; },
        querySelectorAll() { return nodes(root); },
        addEventListener() {},
    };
    const policy = {language, updateSelector() {}};
    const context = vm.createContext({window, document, Element, Event, EvLanguages:policy, AbortController, URLSearchParams});
    for (const name of ['locale-data.js', 'locale.js', 'station-time.js', 'admin-audit-trail.js']) {
        vm.runInContext(fs.readFileSync(path.join(__dirname, '../services/business-api/public', name), 'utf8'), context);
    }
    function setLanguage(next) {
        policy.language = next;
        window.dispatchEvent(new Event('ev:language-activation'));
    }
    setLanguage(language);
    return {root, setLanguage, setActor:window.EvAdminAuditTrail.setActor};
}
function nodes(root, tag) {
    const items = [];
    function visit(n) {
        if (!tag || n.tag === tag) items.push(n);
        n.children.forEach(visit);
    }
    visit(root);
    return items;
}
const tick = () => new Promise(resolve => setImmediate(resolve));
const event = {
    id:31, action:'admin.account.suspended',
    actor_id:7, actor_name:'Admin One', subject:'account:25',
    created_at:'2026-11-07T08:00:00Z',
};
const page = (events = [event], more = false, before = null) => ({
    events, has_more:more, next_before_id:before, limit:25,
});

test('only Admin actor can request and view audit history', async () => {
    const ui = fixture(), paths = [];
    ui.setActor({role:'vendor'}, async p => { paths.push(p); return page(); });
    await tick();
    assert.equal(paths.length, 0);
    assert.equal(ui.root.children.length, 0);
    ui.setActor({role:'admin'}, async p => { paths.push(p); return page(); });
    await tick();
    assert.equal(paths.length, 1);
    assert.match(paths[0], /admin\/audit-events\?limit=25/);
    assert.match(ui.root.textContent, /admin.account.suspended/);
    const [clock] = nodes(ui.root, 'time');
    assert.equal(clock.dateTime, '2026-11-07T08:00:00.000Z');
    assert.match(clock.textContent, /08:00 \(UTC\)$/);
    assert.equal(clock.textContent, clock.dataset.en);
    assert.doesNotMatch(ui.root.textContent, /\p{Script=Arabic}/u);
    const filters = nodes(ui.root, 'form')[0];
    const [prefix] = nodes(filters, 'input');
    prefix.value = 'admin.account.';
    ui.setLanguage('ar');
    assert.equal(filters.getAttribute('aria-label'), 'تصفية سجل تدقيق الإدارة');
    assert.equal(prefix.value, 'admin.account.');
    assert.equal(clock.textContent, clock.dataset.ar);
    assert.match(ui.root.textContent, /تم تحميل 1 من الأحداث/);
    assert.match(ui.root.textContent, /Admin One/);
    assert.equal(nodes(ui.root).some(node => JSON.stringify(node.dataset).includes('Admin One')), false);
    assert.equal(paths.length, 1);
    ui.setActor(null, async () => { throw Error('cannot fetch'); });
    assert.equal(ui.root.children.length, 0);
    assert.equal(ui.root.textContent, '');
});

test('filters and cursor paging do not duplicate records or mutate the ledger', async () => {
    const ui = fixture(), requests = [];
    ui.setActor({role:'admin'}, async (p, method) => {
        requests.push({p, method});
        if (p.includes('before_id=31')) {
            return page([{...event,id:26,subject:'account:20'}], false);
        }
        return page([event], true, 31);
    });
    await tick();
    const form = nodes(ui.root, 'form')[0];
    const fields = nodes(form, 'input');
    fields[0].value = 'admin.account.';
    fields[1].value = '7';
    form.onsubmit({preventDefault() {}});
    await tick();
    assert.match(requests[1].p, /action_prefix=admin.account./);
    assert.match(requests[1].p, /actor_id=7/);
    const loadOlder = nodes(ui.root, 'button')
        .find(x => x.textContent.includes('Load older audit events'));
    assert.ok(loadOlder);
    await loadOlder.onclick();
    await tick();
    assert.match(requests[2].p, /before_id=31/);
    assert.equal(requests.every(x=>x.method === 'GET'), true);
    assert.equal(nodes(ui.root, 'article').length, 2);
    assert.equal(nodes(ui.root, 'button').filter(x=>x.textContent.includes('Load older audit events')).length, 0);
});

test('audit descriptions remain text-only even when they contain malicious-looking markup', async () => {
    const ui = fixture();
    ui.setActor({role:'admin'}, async () => page([{
        ...event, action:'<img src=x onerror=alert(1)>',
        subject:'<script>alert(2)</script>',
    }]));
    await tick();
    assert.match(ui.root.textContent, /<img src=x onerror=alert\(1\)>/);
    assert.match(ui.root.textContent, /<script>alert\(2\)<\/script>/);
    assert.equal(nodes(ui.root, 'img').length, 0);
    assert.equal(nodes(ui.root, 'script').length, 0);
});

test('a delayed audit reply cannot restore records after logout or actor replacement', async () => {
    const ui = fixture();
    let release;
    ui.setActor({role:'admin'}, () => new Promise(resolve => { release = resolve; }));
    assert.equal(typeof release, 'function');
    ui.setActor({role:'customer'}, async () => { throw Error('cannot fetch'); });
    release(page([{...event,subject:'PRIVATE-SUBJECT'}]));
    await tick();
    await tick();
    assert.equal(ui.root.textContent, '');
    assert.equal(ui.root.children.length, 0);
});

test('invalid server responses do not inject records and show safe retry controls', async () => {
    const ui = fixture();
    ui.setActor({role:'admin'}, async () => { throw Error('private connection detail'); });
    await tick();
    assert.match(ui.root.textContent, /Audit history unavailable/);
    assert.equal(ui.root.textContent.includes('private connection detail'), false);
});


const actions = ['enrollment_password_denied','enrollment_code_denied','verify_denied','recovery_denied','recovery_rotation_denied','recovery_reset_password_denied'].map(a=>'admin.second_factor.'+a);
const denial = (window='24h', actor_id=null, count=1, truncated=false) => ({
    scope:'admin', window, actor_id, from:new Date(Date.UTC(2026,10,28)-({'1h':1,'24h':24,'7d':168}[window])*3600000).toISOString(),
    as_of:'2026-11-28T00:00:00.000Z', source:'existing_admin_mfa_denial_audit_only',
    observed_denials:count, sample_limit:500, sample_truncated:truncated,
    complete_for_selected_actions:!truncated, suspicious_activity_verified:false, incident_confirmed:false,
    automated_action_taken:false, per_action:Object.fromEntries(actions.map((a,i)=>[a,i===2?count:0])),
    top_actors:count?[{actor_id:actor_id??7,observed_denials:count}]:[],
    unattributed_denials:0, other_attributed_denials:0,
});
test('Admin may request bounded MFA-denial evidence without default extra requests', async () => {
    const ui = fixture(), paths = [];
    ui.setActor({role:'admin'}, async p => {
        paths.push(p);
        if (p.startsWith('admin/security-denials?')) {
            return denial('7d',null,500,true);
        }
        return page([]);
    });
    await tick();
    assert.equal(paths.length, 1, 'Security evidence must be user-requested, not polled');
    const select = nodes(ui.root, 'select')[0];
    assert.ok(select);
    select.value = '7d';
    const button = nodes(ui.root, 'button')
        .find(x => x.textContent.includes('Review MFA denial evidence'));
    assert.ok(button);
    await button.onclick();
    await tick();
    assert.match(paths[1], /admin\/security-denials\?window=7d/);
    assert.match(ui.root.textContent, /Observed: 500/);
    assert.match(ui.root.textContent, /Counts are partial/);
    assert.match(ui.root.textContent, /#7 · 500/);
    assert.equal(nodes(ui.root, 'img').length, 0);
    ui.setActor(null, async () => { throw Error('unexpected request'); });
    assert.equal(ui.root.textContent, '');
});

test('MFA denial categories follow the live locale and retain literal source codes and counts', async () => {
    const ui = fixture(), requests = [];
    const accountAction = 'account.second_factor.signin_denied';
    const account = {
        ...denial(), scope:'account', source:'account_mfa_signin_denial_audit_only',
        per_action:{[accountAction]:1},
    };
    ui.setActor({role:'admin'}, async (request, method) => {
        requests.push({request, method});
        if (!request.startsWith('admin/security-denials?')) return page([]);
        return request.includes('&scope=account') ? account : denial();
    });
    await tick();
    const scope = nodes(ui.root, 'select').find(node => node.getAttribute('aria-label') === 'MFA denial evidence scope');
    const review = nodes(ui.root, 'button').find(node => node.textContent === 'Review MFA denial evidence');
    await review.onclick();
    const output = nodes(ui.root, 'section')[0];
    const sourceCodes = nodes(output, 'code');
    assert.match(output.textContent, /Admin verification denied/);
    assert.doesNotMatch(output.textContent, /\p{Script=Arabic}/u);
    assert.deepEqual(sourceCodes.map(node => node.textContent), actions);
    assert.ok(sourceCodes.every(node => node.parent.tag === 'bdi' && node.parent.getAttribute('dir') === 'ltr'));
    assert.ok(sourceCodes.every(node => Object.keys(node.dataset).length === 0));

    ui.setLanguage('ar');
    assert.match(output.textContent, /رُفض التحقق الثنائي للمشرف/);
    assert.doesNotMatch(output.textContent, /Admin verification denied/);
    assert.deepEqual(nodes(output, 'code'), sourceCodes);
    assert.match(output.textContent, /admin.second_factor.verify_denied: 1/);
    assert.equal(requests.length, 2);

    scope.value = 'account';
    scope.onchange();
    await review.onclick();
    assert.match(output.textContent, /رُفض التحقق الثنائي عند تسجيل دخول الحساب/);
    assert.deepEqual(nodes(output, 'code').map(node => node.textContent), [accountAction]);
    ui.setLanguage('en');
    assert.match(output.textContent, /Account sign-in verification denied/);
    assert.match(output.textContent, /account.second_factor.signin_denied: 1/);
    assert.equal(scope.value, 'account');
    assert.deepEqual(requests.map(({method}) => method), ['GET','GET','GET']);
});

test('late private MFA-denial evidence cannot reappear after account switch', async () => {
    const ui = fixture();
    let resolve;
    ui.setActor({role:'admin'}, path => {
        if (path.startsWith('admin/security-denials?')) {
            return new Promise(done => { resolve = done; });
        }
        return Promise.resolve(page());
    });
    await tick();
    const button = nodes(ui.root, 'button')
        .find(x => x.textContent.includes('Review MFA denial evidence'));
    const read = button.onclick();
    assert.equal(typeof resolve, 'function');
    ui.setActor({role:'customer'}, async () => { throw Error('cannot read'); });
    resolve({
        window:'24h', observed_denials:1, sample_truncated:false,
        per_action:{'admin.second_factor.verify_denied':1},
    });
    await read;
    await tick();
    assert.equal(ui.root.textContent, '');
    assert.equal(ui.root.children.length, 0);
});

test('MFA scope echo and complete counts reject forged or contradictory evidence', async()=>{
    const ui=fixture();
    let response=denial('24h',7);
    const calls=[];
    ui.setActor({role:'admin'},async p=>{calls.push(p);return p.startsWith('admin/security-denials?')?response:page([]);});
    await tick();
    const input=nodes(ui.root,'input').find(x=>x.getAttribute('aria-label')==='MFA denial actor ID');
    input.value='7';
    const button=nodes(ui.root,'button').find(x=>x.textContent.includes('Review MFA denial evidence'));
    await button.onclick();
    assert.match(calls[1], /actor_id=7/);
    assert.match(ui.root.textContent, /#7 · 1/);
    for(const change of [
        {actor_id:8},{window:'7d'},{incident_confirmed:true},{observed_denials:2},
        {per_action:{'PRIVATE-UNTRUSTED-ACTION':1}},{top_actors:[{actor_id:8,observed_denials:1}]},
        {sample_truncated:true},{from:'not a date'},{automated_action_taken:true}
    ]){
        response={...denial('24h',7),...change};
        await button.onclick();
        assert.match(ui.root.textContent,/Security evidence unavailable/);
        assert(!ui.root.textContent.includes('PRIVATE-UNTRUSTED-ACTION'));
        assert(!ui.root.textContent.includes('#7 · 1'));
    }
    input.value='9007199254740992';
    const before=calls.length;
    await button.onclick();
    assert.equal(calls.length,before);
    assert.match(ui.root.textContent,/Invalid observation filters/);
});
test('editing the observation filters cancels old in-flight scoped evidence', async()=>{
    const ui=fixture();let resolve;
    ui.setActor({role:'admin'},p=>p.startsWith('admin/security-denials?')?new Promise(r=>{resolve=r;}):Promise.resolve(page([])));
    await tick();
    const button=nodes(ui.root,'button').find(x=>x.textContent.includes('Review MFA denial evidence'));
    const pending=button.onclick();
    const select=nodes(ui.root,'select')[0];
    select.value='1h';select.onchange();
    resolve(denial('24h'));await pending;
    assert(!ui.root.textContent.includes('Observed: 1'));
});

test('unattributed and omitted actor counts must exactly reconcile before security evidence renders', async()=>{
    const ui=fixture();
    let response={...denial('24h',null,27),top_actors:Array.from({length:25},(_,i)=>({actor_id:i+1,observed_denials:1})),unattributed_denials:1,other_attributed_denials:1};
    ui.setActor({role:'admin'},async p=>p.startsWith('admin/security-denials?')?response:page([]));
    await tick();
    const button=nodes(ui.root,'button').find(x=>x.textContent.includes('Review MFA denial evidence'));
    await button.onclick();
    assert.match(ui.root.textContent,/Unattributed denials: 1 · Other attributed denials: 1/);
    const valid=response;
    for(const patch of [{unattributed_denials:0},{other_attributed_denials:2},{unattributed_denials:-1},{top_actors:valid.top_actors.slice(0,24),other_attributed_denials:2}]){
        response={...valid,...patch};
        await button.onclick();
        assert.match(ui.root.textContent,/Security evidence unavailable/);
        assert(!ui.root.textContent.includes('#1 · 1'));
    }
});

test('account MFA observations are explicitly scoped and cannot render stale Admin evidence', async()=>{
    const ui=fixture(),calls=[];
    const account={...denial(),scope:'account',source:'account_mfa_signin_denial_audit_only',
        per_action:{'account.second_factor.signin_denied':1}};
    let response=account;
    ui.setActor({role:'admin'},async p=>{calls.push(p);return p.startsWith('admin/security-denials?')?response:page([]);});
    await tick();
    const scope=nodes(ui.root,'select').find(n=>n.getAttribute('aria-label')==='MFA denial evidence scope');
    const button=nodes(ui.root,'button').find(x=>x.textContent.includes('Review MFA denial evidence'));
    scope.value='account';scope.onchange();
    await button.onclick();
    assert.match(calls[1],/scope=account/);
    assert.match(ui.root.textContent,/Observed customer\/vendor MFA sign-in denials/);
    assert.match(ui.root.textContent,/account.second_factor.signin_denied: 1/);
    response=denial();await button.onclick();
    assert.match(ui.root.textContent,/Security evidence unavailable/);
    response=account;await button.onclick();
    scope.value='admin';scope.onchange();
    assert(!ui.root.textContent.includes('account.second_factor.signin_denied: 1'));
    await button.onclick();
    assert.match(ui.root.textContent,/Security evidence unavailable/);
    response=denial();await button.onclick();
    assert.match(ui.root.textContent,/Observed Admin MFA denials/);
});

test('controls from a replaced Admin view cannot read or clear the current audit view', async () => {
    const ui = fixture();
    const api = async path => path.startsWith('admin/security-denials?') ? denial() : page([]);
    const review = () => nodes(ui.root, 'button').find(x => x.textContent.includes('Review MFA denial evidence'));
    ui.setActor({role:'admin'}, api);
    await tick();
    const previousReview = review();
    const previousWindow = nodes(ui.root, 'select')[0];
    const previousForm = nodes(ui.root, 'form')[0];

    const paths = [];
    ui.setActor({role:'admin'}, async path => {
        paths.push(path);
        return api(path);
    });
    await tick();
    await review().onclick();
    const requestCount = paths.length;
    previousWindow.onchange();
    await previousReview.onclick();
    await previousForm.onsubmit({preventDefault() {}});
    assert.equal(paths.length, requestCount);
    assert.match(ui.root.textContent, /Observed Admin MFA denials/);
});
