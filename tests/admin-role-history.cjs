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
        this._text = '';
        this.attributes = {};
        this.dataset = {};
        this.value = '';
        this.disabled = false;
    }
    get textContent() {
        return this._text + this.children.map(x => x.textContent).join('');
    }
    set textContent(value) { this._text = String(value); this.children = []; }
    append(...values) {
        for (const value of values) {
            value.parent = this;
            this.children.push(value);
        }
    }
    replaceChildren(...values) {
        this._text = '';
        this.children = [];
        this.append(...values);
    }
    getAttribute(key) { return this.attributes[key] ?? null; }
    setAttribute(key, value) { this.attributes[key] = String(value); }
    remove() {
        if (this.parent)
            this.parent.children = this.parent.children.filter(x => x !== this);
        this.parent = null;
        this.onRemove?.();
    }
}
function fixture(language = 'en') {
    const root = new Element('div');
    const window = new EventTarget();
    const document = Object.assign(new EventTarget(), {
        documentElement: {lang: language},
        hidden: false,
        getElementById(id) { return id === 'admin-role-history' ? root : null; },
        createElement(tag) {
            const element = new Element(tag);
            element.focus = () => { document.activeElement = element; };
            element.onRemove = () => {
                if (document.activeElement === element) document.activeElement = null;
            };
            return element;
        },
        querySelector() { return null; },
        querySelectorAll() {
            return nodes(root, 'span').concat(nodes(root, 'time'), nodes(root, 'p'),
                nodes(root, 'form'), nodes(root, 'input'), nodes(root, 'select'),
                nodes(root, 'option'), nodes(root, 'button'));
        },
    });
    const policy = {language, updateSelector() {}};
    const context = vm.createContext({window, document, Element, Event, EvLanguages:policy, AbortController, URLSearchParams});
    for (const script of ['locale-data.js', 'locale.js', 'station-time.js', 'admin-role-history.js']) {
        vm.runInContext(fs.readFileSync(path.join(__dirname, '../services/business-api/public', script), 'utf8'), context);
    }
    function selectLanguage(next) {
        policy.language = next;
        window.dispatchEvent(new Event('ev:language-activation'));
    }
    selectLanguage(language);
    return {root, document, window, selectLanguage, ...window.EvAdminOperatorRoleHistory};
}
function nodes(root, tag) {
    const result = [];
    function visit(item) {
        if (item.tag === tag) result.push(item);
        item.children.forEach(visit);
    }
    visit(root);
    return result;
}
const tick = () => new Promise(resolve => setImmediate(resolve));
const event = {
    id:17, target_user_id:7, target_name:'Synthetic Account',
    target_email:'synthetic@example.test',
    previous_role:'customer', assigned_role:'vendor',
    source:'platform:role', ticket_reference:'SEC-2026:17',
    created_at:'2026-11-07T08:00:00Z'
};
const page = (events = [event], more = false, before = null) => ({
    events, has_more:more, next_before_id:before,
    limit:25, operator_identity_available:false,
});

test('only Admin loads privileged role history and logout removes all private information', async () => {
    const ui = fixture('ar'), calls = [];
    ui.setActor(null, async p => { calls.push(p); return page(); });
    ui.setActor({role:'vendor'}, async p => { calls.push(p); return page(); });
    await tick();
    assert.equal(calls.length, 0);
    assert.equal(ui.root.children.length, 0);
    ui.setActor({role:'admin'}, async p => { calls.push(p); return page(); });
    await tick();
    assert.equal(calls.length, 1);
    assert.match(ui.root.textContent, /Synthetic Account/);
    assert.match(ui.root.textContent, /SEC-2026:17/);
    const [clock] = nodes(ui.root, 'time');
    assert.equal(clock.dateTime, '2026-11-07T08:00:00.000Z');
    assert.notEqual(clock.dataset.en, clock.dataset.ar);
    assert.equal(clock.textContent, clock.dataset.ar);
    assert.equal(nodes(ui.root, 'select')[0].attributes['aria-label'], 'الدور المعيّن');
    assert.match(ui.root.textContent, /الدور السابق: عميل.*الدور المعيّن: مورّد/);
    ui.selectLanguage('en');
    assert.equal(calls.length, 1);
    assert.equal(nodes(ui.root, 'select')[0].attributes['aria-label'], 'Assigned role');
    assert.equal(clock.textContent, clock.dataset.en);
    assert.match(ui.root.textContent, /Previous role: Customer role.*Assigned role: Vendor role/);
    assert.match(ui.root.textContent, /SEC-2026:17/);
    assert.equal(nodes(ui.root, 'span').some(node => JSON.stringify(node.dataset).includes('SEC-2026:17')), false);
    ui.clear();
    assert.equal(ui.root.children.length, 0);
    assert.equal(ui.root.textContent, '');
});

test('role filter, account ID filter, and stable cursor do not write roles', async () => {
    const ui = fixture(), requests = [];
    ui.setActor({role:'admin'}, async (p, method) => {
        requests.push({p, method});
        if (p.includes('before_id=17'))
            return page([{...event,id:13,previous_role:'admin',assigned_role:'vendor'}]);
        return page([event], true, 17);
    });
    await tick();
    const f = nodes(ui.root, 'form')[0];
    nodes(f, 'input')[0].value = '7';
    nodes(f, 'select')[0].value = 'vendor';
    f.onsubmit({preventDefault(){}});
    await tick();
    assert.match(requests[1].p, /target_user_id=7/);
    assert.match(requests[1].p, /assigned_role=vendor/);
    const more = nodes(ui.root, 'button').find(x => x.textContent.includes('Load older role changes'));
    assert.ok(more);
    await more.onclick();
    await tick();
    assert.match(requests[2].p, /before_id=17/);
    assert.equal(requests.every(x => x.method === 'GET'), true);
    assert.equal(nodes(ui.root,'article').length,2);
    assert.equal(nodes(ui.root,'button').filter(x => x.textContent.includes('Load older role changes')).length,0);
});

test('paging stays on submitted filters and rejects another account or repeated cursor', async () => {
    const ui = fixture(), requests = [];
    let reply = page([event], true, 17);
    ui.setActor({role:'admin'}, async (url,method) => {
        requests.push([new URLSearchParams(url.split('?')[1]),method]);
        return reply;
    });
    await tick();
    const form = nodes(ui.root,'form')[0], input = nodes(form,'input')[0], role = nodes(form,'select')[0];
    input.value='7'; role.value='vendor';
    form.onsubmit({preventDefault(){}});
    await tick();
    input.value='8'; role.value='admin';
    reply = page([{...event,id:13,target_user_id:8,assigned_role:'admin',target_name:'Out of scope'}]);
    const action = () => nodes(ui.root,'button').find(b=>b.getAttribute('data-role-more')==='true');
    await action().onclick();
    assert.deepEqual([...requests.at(-1)[0]], [['limit','25'],['target_user_id','7'],['assigned_role','vendor'],['before_id','17']]);
    assert.doesNotMatch(ui.root.textContent,/Out of scope/);
    assert.equal(nodes(ui.root,'article').length,1);
    reply = page([event],true,17);
    ui.selectLanguage('ar');
    await action().onclick();
    assert.equal(nodes(ui.root,'article').length,1);
    reply = page([{...event,id:13}]);
    await action().onclick();
    assert.equal(nodes(ui.root,'article').length,2);
    assert.equal(action(),undefined);
    assert.equal(input.value,'8');
    assert.equal(role.value,'admin');
    assert.ok(requests.every(([,method])=>method==='GET'));
});

test('operator identity is not invented and ticket remains text-only', async () => {
    const ui = fixture();
    ui.setActor({role:'admin'}, async () => page([{
        ...event,
        target_name:'<script>alert(1)</script>',
        ticket_reference:'<img src=x onerror=alert(2)>',
    }]));
    await tick();
    assert.match(ui.root.textContent, /shell operator identity must be verified from privileged host logs/);
    assert.match(ui.root.textContent, /<img src=x onerror=alert\(2\)>/);
    assert.equal(nodes(ui.root,'img').length,0);
    assert.equal(nodes(ui.root,'script').length,0);
});

test('older-page retries replace the cursor control and retain keyboard focus in both languages', async () => {
    const ui = fixture(), requests = [];
    ui.setActor({role:'admin'}, async (url, method) => {
        requests.push({url, method});
        if (requests.length === 1) return page([event], true, 17);
        if (requests.length < 4) throw Error('Private response detail');
        return page([{...event, id:13}]);
    });
    await tick();
    const controls = () => nodes(ui.root,'button').filter(button => button.getAttribute('data-role-more') === 'true');
    const [older] = controls();
    older.focus();
    await older.onclick();
    const [englishRetry] = controls();
    assert.equal(controls().length, 1);
    assert.equal(englishRetry.textContent, 'Retry');
    assert.equal(ui.document.activeElement, englishRetry);
    ui.selectLanguage('ar');
    assert.ok(/[ء-ي]/.test(englishRetry.textContent));
    assert.equal(ui.document.activeElement, englishRetry);
    await englishRetry.onclick();
    const [arabicRetry] = controls();
    assert.equal(controls().length, 1);
    assert.equal(ui.document.activeElement, arabicRetry);
    await arabicRetry.onclick();
    assert.equal(controls().length, 0);
    assert.equal(ui.document.activeElement.getAttribute('role'), 'status');
    assert.equal(ui.document.activeElement.tabIndex, -1);
    assert.equal(nodes(ui.root, 'article').length, 2);
    assert.equal(requests.length, 4);
    assert.ok(requests.slice(1).every(({url, method}) => method === 'GET' && url.includes('before_id=17')));
});

test('stale API reply cannot reinstate private history after identity changes', async () => {
    const ui = fixture();
    let release;
    ui.setActor({role:'admin'}, () => new Promise(resolve => { release = resolve; }));
    assert.equal(typeof release,'function');
    ui.setActor({role:'customer'}, async () => { throw Error('must not fetch'); });
    release(page([{...event,target_email:'private+stale@example.test'}]));
    await tick();
    await tick();
    assert.equal(ui.root.children.length,0);
    assert.equal(ui.root.textContent,'');
});

test('private API errors produce bounded retry UI without exposing exception details', async () => {
    const ui = fixture();
    ui.setActor({role:'admin'}, async () => { throw Error('private-auth-key'); });
    await tick();
    assert.match(ui.root.textContent,/Role change history unavailable/);
    assert.equal(ui.root.textContent.includes('private-auth-key'),false);
    assert.ok(nodes(ui.root,'button').some(x => x.textContent.includes('Retry')));
});

test('retired Admin controls and repeated activation cannot initiate private reads', async () => {
    const ui = fixture(), oldCalls = [], currentCalls = [];
    let finish;
    ui.setActor({role:'admin'}, async (url, method) => {
        oldCalls.push({url, method});
        if (oldCalls.length === 1) return page([event], true, 17);
        return new Promise(resolve => { finish = resolve; });
    });
    await tick();
    const oldForm = nodes(ui.root, 'form')[0];
    const action = () => nodes(ui.root, 'button').find(b => b.getAttribute('data-role-more') === 'true');
    const older = action();
    const first = older.onclick();
    assert.equal(older.getAttribute('aria-disabled'), 'true');
    older.onclick();
    assert.equal(oldCalls.length, 2);
    finish(null);
    await first;
    const oldRetry = action();
    assert.equal(oldRetry.textContent, 'Retry');
    ui.setActor({role:'admin'}, async (url, method) => {
        currentCalls.push({url, method});
        return page([{...event, id:27, target_user_id:9, target_name:'Current Account'}], true, 27);
    });
    await tick();
    const liveAction = action();
    ui.selectLanguage('ar');
    await older.onclick();
    await oldRetry.onclick();
    oldForm.onsubmit({preventDefault(){}});
    await tick();
    assert.equal(currentCalls.length, 1);
    assert.equal(action(), liveAction);
    assert.match(ui.root.textContent, /Current Account/);
    assert.doesNotMatch(ui.root.textContent, /Synthetic Account/);
});

test('backgrounding clears private role history and reopening requires an explicit read', async () => {
    const ui = fixture(), requests = [];
    let release;
    ui.setActor({role:'admin'}, async (url, method, body, signal) => {
        requests.push({url, method, signal});
        if (requests.length === 2) return new Promise(resolve => { release = resolve; });
        return page([event], true, 17);
    });
    await tick();
    const form = nodes(ui.root, 'form')[0];
    const input = nodes(form, 'input')[0];
    const action = () => nodes(ui.root, 'button').find(b => b.getAttribute('data-role-more') === 'true');
    input.value = '7';
    const oldPage = action();
    const pending = oldPage.onclick();
    ui.document.hidden = true;
    ui.document.dispatchEvent(new Event('visibilitychange'));
    assert.equal(requests[1].signal.aborted, true);
    assert.equal(action(), undefined);
    assert.equal(input.value, '');
    assert.doesNotMatch(ui.root.textContent, /Synthetic Account/);
    release(page([{...event, id:13, target_name:'Delayed private account'}]));
    await pending;
    form.onsubmit({preventDefault(){}});
    assert.equal(requests.length, 2);
    ui.document.hidden = false;
    ui.document.dispatchEvent(new Event('visibilitychange'));
    ui.selectLanguage('ar');
    await oldPage.onclick();
    assert.equal(requests.length, 2);
    assert.equal(nodes(ui.root, 'article').length, 0);
    form.onsubmit({preventDefault(){}});
    await tick();
    assert.equal(requests.length, 3);
    assert.match(ui.root.textContent, /Synthetic Account/);
    ui.window.dispatchEvent(new Event('pagehide'));
    assert.equal(nodes(ui.root, 'article').length, 0);
    assert.equal(action(), undefined);
    assert.ok(requests.every(x => x.method === 'GET'));
});

test('definitive access denial clears mounted private history and requires a new search', async () => {
    for (const code of [401, 403, 404, 419]) {
        const ui = fixture(), requests = [];
        const deny = Object.assign(Error('Undisclosed details'), {status:code});
        ui.setActor({role:'admin'}, async (url, method) => {
            requests.push({url, method});
            if (requests.length === 2) throw Object.assign(Error('Temporary error'), {status:503});
            if (requests.length === 3) throw deny;
            return page([event], true, 17);
        });
        await tick();
        const form = nodes(ui.root, 'form')[0];
        const action = () => nodes(ui.root, 'button').find(b => b.getAttribute('data-role-more') === 'true');
        await action().onclick();
        assert.match(ui.root.textContent, /Synthetic Account/);
        assert.equal(action().textContent, 'Retry');
        ui.selectLanguage('ar');
        const retry = action();
        retry.focus();
        await retry.onclick();
        assert.equal(nodes(ui.root, 'article').length, 0);
        assert.equal(action(), undefined);
        assert.doesNotMatch(ui.root.textContent, /Synthetic Account|Undisclosed details/);
        assert.equal(ui.document.activeElement.getAttribute('role'), 'status');
        await retry.onclick();
        assert.equal(requests.length, 3);
        form.onsubmit({preventDefault(){}});
        await tick();
        assert.deepEqual(requests.map(x => new URLSearchParams(x.url.split('?')[1]).get('before_id')), [null,'17','17',null]);
        assert.ok(requests.every(x => x.method === 'GET'));
        assert.equal(nodes(ui.root, 'article').length, 1);
    }
});
