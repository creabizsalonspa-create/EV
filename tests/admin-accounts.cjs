'use strict';
const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');
const { test } = require('node:test');

class Element {
  constructor(tag) {
    this.tag = tag;
    this.children = [];
    this.value = '';
    this.attributes = {};
    this.dataset = {};
    this._text = '';
    this.disabled = false;
  }
  get textContent() {
    return this._text + this.children.map(child => child.textContent).join('');
  }
  set textContent(value) {
    this.children = [];
    this._text = String(value);
  }
  append(...nodes) { this.children.push(...nodes); }
  replaceChildren(...nodes) { this._text = ''; this.children = nodes; }
  setAttribute(name, value) { this.attributes[name] = value; }
}
function fixture() {
  const root = new Element('div');
  const listeners = new Map();
  const window = {
    addEventListener: (event, listener) => listeners.set(event, listener),
    dispatchEvent: () => {},
  };
  const document = {
    documentElement: {},
    getElementById(id) {
      return id === 'admin-accounts' ? root : null;
    },
    createElement(tag) { return new Element(tag); },
    querySelector: () => null,
    querySelectorAll(selector) {
      assert.equal(selector, '[data-i18n],[data-en],[data-i18n-aria],[data-i18n-placeholder]');
      const bound = [];
      const scan = node => {
        if (['i18n', 'en', 'i18nAria', 'i18nPlaceholder'].some(key => Object.hasOwn(node.dataset, key))) bound.push(node);
        node.children.forEach(scan);
      };
      scan(root);
      return bound;
    },
    addEventListener: () => {},
  };
  const languagePolicy = {language: 'en', updateSelector: () => {}};
  const context = vm.createContext({window, document, AbortController, URLSearchParams, Element, Event, EvLanguages: languagePolicy});
  for (const script of ['locale-data.js', 'locale.js', 'station-time.js', 'admin-accounts.js']) {
    const source = fs.readFileSync(require('node:path').join(__dirname, '../services/business-api/public', script), 'utf8');
    vm.runInContext(source, context, {filename: script});
  }
  return {
    root,
    setActor: window.EvAdminAccounts.setActor,
    setLanguage: language => {
      languagePolicy.language = language;
      listeners.get('ev:language-activation')();
    },
    pageHide: () => listeners.get('pagehide')?.(),
  };
}
function nodes(parent, tag) {
  const all = [];
  function scan(node) {
    if (node.tag === tag) all.push(node);
    node.children.forEach(scan);
  }
  scan(parent);
  return all;
}
const data = {
  current_page: 1, last_page: 2, total: 30,
  data: [{ id: 42, name: '<script>alert(1)</script>', email: 'private@example.test', role: 'vendor', email_verified: false, account_status:'active', moderation_revision:'0',
    companies: [{ legal_name: '<b>Not markup</b>', country: 'AE', status: 'submitted' }] }],
};
const tick = () => new Promise(resolve => setImmediate(resolve));

test('guest context never fetches and clears private records', async () => {
  const ui = fixture();
  const paths = [];
  ui.setActor({role: 'customer'}, async path => { paths.push(path); return data; });
  await tick();
  assert.equal(paths.length, 0);
  assert.equal(ui.root.children.length, 0);
  ui.setActor({role: 'admin'}, async path => { paths.push(path); return data; });
  await tick();
  assert.equal(paths.length, 1);
  assert.match(ui.root.textContent, /private@example.test/);
  ui.setActor(null, async () => { throw Error('fetch must be disabled'); });
  assert.equal(ui.root.textContent, '');
  assert.equal(ui.root.children.length, 0);
});

test('stale pending Admin reply cannot render after logout', async () => {
  const ui = fixture();
  let release;
  ui.setActor({role: 'admin'}, () => new Promise(resolve => { release = resolve; }));
  ui.setActor({role: 'customer'}, () => { throw Error('not permitted'); });
  release(data);
  await tick();
  assert.equal(ui.root.textContent, '');
  assert.equal(ui.root.children.length, 0);
});

test('pagehide clears private moderation and requires an explicit fresh directory read', async () => {
  const ui = fixture();
  let resolveHistory;
  let historySignal;
  const calls = [];
  ui.setActor({role: 'admin'}, async (path, method, body, signal) => {
    calls.push([path, method]);
    if (path.endsWith('/moderations')) {
      historySignal = signal;
      return new Promise(resolve => { resolveHistory = resolve; });
    }
    return data;
  });
  await tick();
  const readHistory = nodes(ui.root, 'button').find(button => button.textContent === 'Review history');
  const pending = readHistory.onclick();
  assert.equal(calls.length, 2);
  ui.pageHide();
  assert.equal(historySignal.aborted, true);
  resolveHistory({target_user_id: 42, current_page: 1, last_page: 1, data: [
    {id: 1, actor_user_id: 7, from_status: 'active', to_status: 'suspended',
      reason: 'Private history from a retired page', created_at: '2026-11-07 12:00:00'},
  ]});
  await pending;
  await readHistory.onclick();
  assert.doesNotMatch(ui.root.textContent, /private@example\.test|Private history from a retired page/);
  assert.equal(nodes(ui.root, 'table').length, 0);
  assert.equal(calls.length, 2);

  ui.setLanguage('ar');
  assert.match(ui.root.textContent, /ابحث|البحث/);
  nodes(ui.root, 'form')[0].onsubmit({preventDefault() {}});
  await tick();
  assert.match(ui.root.textContent, /private@example\.test/);
  assert.deepEqual(calls, [
    ['admin/accounts?page=1', 'GET'],
    ['admin/accounts/42/moderations', 'GET'],
    ['admin/accounts?page=1', 'GET'],
  ]);
});

test('pagehide retires an in-flight moderation decision without retrying the write', async () => {
  const ui = fixture();
  let completeDecision;
  let decisionSignal;
  let status = 'active';
  const methods = [];
  ui.setActor({role: 'admin'}, async (path, method, body, signal) => {
    methods.push(method);
    if (method === 'PATCH') {
      decisionSignal = signal;
      return new Promise(resolve => { completeDecision = resolve; });
    }
    return {...data, data: [{...data.data[0], account_status: status,
      moderation_revision: status === 'active' ? '0' : '1'}]};
  });
  await tick();
  nodes(ui.root, 'button').find(button => button.textContent === 'Suspend').onclick();
  const decision = nodes(ui.root, 'form')[1];
  nodes(decision, 'textarea')[0].value = 'Documented account policy breach';
  const pending = decision.onsubmit({preventDefault() {}});
  assert.equal(nodes(ui.root, 'button').find(button => button.textContent === 'Search').disabled, true);
  ui.pageHide();
  assert.equal(decisionSignal.aborted, true);
  assert.equal(nodes(ui.root, 'table').length, 0);
  assert.equal(nodes(ui.root, 'button').find(button => button.textContent === 'Search').disabled, false);
  status = 'suspended';
  completeDecision({id: 42, account_status: status, moderation_revision: '1'});
  await pending;
  assert.equal(nodes(ui.root, 'table').length, 0);
  assert.deepEqual(methods, ['GET', 'PATCH']);

  nodes(ui.root, 'form')[0].onsubmit({preventDefault() {}});
  await tick();
  assert.ok(nodes(ui.root, 'button').some(button => button.textContent === 'Restore'));
  assert.deepEqual(methods, ['GET', 'PATCH', 'GET']);
});

test('search and pagination are scoped to current admin identity and text-only', async () => {
  const ui = fixture();
  const paths = [];
  ui.setActor({role: 'admin'}, async path => {
    paths.push(path);
    const params = new URLSearchParams(path.split('?')[1]);
    const status = params.get('account_status') || 'active';
    return {...data, current_page:Number(params.get('page')), data:[{...data.data[0], account_status:status}]};
  });
  await tick();
  assert.match(ui.root.textContent, /<script>alert\(1\)<\/script>/);
  assert.match(ui.root.textContent, /<b>Not markup<\/b>/);
  assert.equal(nodes(ui.root, 'script').length, 0);
  assert.equal(nodes(ui.root, 'b').length, 0);
  assert.equal(nodes(ui.root, 'tr').length, 2);
  const search = nodes(ui.root, 'input')[0];
  search.value = 'only my search';
  const selects = nodes(ui.root, 'select');
  selects[0].value = 'vendor';
  selects[1].value = 'no';
  selects[2].value = 'suspended';
  const form = nodes(ui.root, 'form')[0];
  form.onsubmit({preventDefault() {}});
  await tick();
  assert.match(paths[1], /q=only\+my\+search/);
  assert.match(paths[1], /role=vendor/);
  assert.match(paths[1], /verified=no/);
  assert.match(paths[1], /account_status=suspended/);
  const next = nodes(ui.root, 'button').find(button => button.textContent.includes('Next'));
  assert.equal(next.disabled, false);
  next.onclick();
  await tick();
  assert.match(paths[2], /page=2/);
  assert.equal(paths.length, 3);
});


test('a replaced Admin filter form cannot clear or reload the next directory', async () => {
  const ui = fixture();
  ui.setActor({ role: 'admin', id: 1 }, async () => data);
  await tick();
  const oldForm = nodes(ui.root, 'form')[0];
  let reads = 0;
  ui.setActor({ role: 'admin', id: 2 }, async () => {
    reads++;
    return data;
  });
  await tick();
  oldForm.oninput();
  const retained = ui.root.textContent.includes('private@example.test');
  oldForm.onsubmit({ preventDefault() {} });
  await tick();
  assert.equal(reads, 1);
  assert.equal(retained, true);
});

test('retry only belongs to the failed search and cannot repeat or apply draft filters', async () => {
  const ui = fixture();
  const paths = [];
  ui.setActor({ role: 'admin' }, async path => {
    paths.push(path);
    if (paths.length <= 2) throw Error('Temporary failure');
    return data;
  });
  await tick();
  const retry = () => nodes(ui.root, 'button').find(b => b.textContent.startsWith('Retry'));
  const first = retry();
  await first.onclick();
  const second = retry();
  assert.ok(second);
  await first.onclick();
  assert.equal(paths.length, 2);
  const form = nodes(ui.root, 'form')[0];
  nodes(form, 'input')[0].value = 'draft';
  form.oninput();
  await second.onclick();
  assert.equal(paths.length, 2);
  assert.match(ui.root.textContent, /Search to apply/);
  form.onsubmit({ preventDefault() {} });
  await tick();
  assert.deepEqual(paths, ['admin/accounts?page=1', 'admin/accounts?page=1', 'admin/accounts?page=1&q=draft']);
  assert.match(ui.root.textContent, /private@example.test/);
});

test('Admin moderation requires confirmation, sends expected status and refreshes result', async () => {
  const ui = fixture();
  let state = 'active';
  const calls = [];
  const api = async (path, method = 'GET', payload) => {
    calls.push({path, method, payload});
    if (path.endsWith('/moderate')) {
      assert.equal(method, 'PATCH');
      assert.equal(payload.expected_status, 'active');
      assert.equal(payload.expected_revision, '0');
      assert.equal(payload.account_status, 'suspended');
      assert.equal(payload.reason, 'Verified security incident on vendor account');
      state = payload.account_status;
      return {id:42, account_status:state, moderation_revision:'1'};
    }
    return {current_page:1, last_page:1, total:1,
      data:[{...data.data[0], account_status:state, moderation_revision:state==='active'?'0':'1'}]};
  };
  ui.setActor({role:'admin'}, api);
  await tick();
  const suspend = nodes(ui.root, 'button').find(button => button.textContent.includes('Suspend'));
  assert.ok(suspend, 'Suspend action should be available only for non-Admin accounts');
  suspend.onclick();
  const form = nodes(ui.root, 'form').find(x => nodes(x,'textarea').length);
  assert.ok(form, 'Suspension must not occur from a single click');
  assert.equal(calls.filter(x=>x.path.endsWith('/moderate')).length, 0);
  nodes(form,'textarea')[0].value = 'Verified security incident on vendor account';
  await form.onsubmit({preventDefault(){}});
  await tick();
  assert.equal(calls.filter(x=>x.path.endsWith('/moderate')).length, 1);
  assert.match(ui.root.textContent, /Suspended/);
  assert.ok(nodes(ui.root, 'button').some(button => button.textContent.includes('Restore')));
});

test('a moderation that empties the last filtered page returns to the current last page', async () => {
  const ui = fixture();
  const calls = [];
  let suspended = false;
  ui.setActor({role:'admin'}, async (path, method, payload) => {
    if (method === 'PATCH') {
      assert.equal(payload.account_status, 'suspended');
      suspended = true;
      return {id:42, account_status:'suspended', moderation_revision:'1'};
    }
    const params = new URLSearchParams(path.split('?')[1]);
    const page = Number(params.get('page'));
    calls.push([page, params.get('account_status')]);
    return {current_page:page, last_page:suspended ? 1 : 2, total:suspended ? 25 : 26,
      data:page === 1 ? [{...data.data[0], id:41}] : suspended ? [] : data.data};
  });
  await tick();
  nodes(ui.root, 'select')[2].value = 'active';
  nodes(ui.root, 'form')[0].onsubmit({preventDefault() {}});
  await tick();
  const next = nodes(ui.root, 'button').find(button => button.textContent.includes('Next'));
  await next.onclick();
  await tick();
  nodes(ui.root, 'button').find(button => button.textContent.includes('Suspend')).onclick();
  const moderation = nodes(ui.root, 'form').find(form => nodes(form, 'textarea').length);
  nodes(moderation, 'textarea')[0].value = 'Verified account suspension reason';
  await moderation.onsubmit({preventDefault() {}});
  await tick();

  assert.deepEqual(calls, [[1,null], [1,'active'], [2,'active'], [2,'active'], [1,'active']]);
  assert.match(ui.root.textContent, /Page 1 \/ 1/);
  assert.match(ui.root.textContent, /#41/);
  assert.doesNotMatch(ui.root.textContent, /#42/);
  await next.onclick();
  assert.equal(calls.length, 5, 'Old pagination controls cannot issue a request');
});

test('Admin moderation history stays text-only and is cleared on signout', async () => {
  const ui = fixture();
  const marker = '<img src=x onerror=alert(1)>';
  const reads = [];
  ui.setActor({role:'admin'}, async path => {
    reads.push(path);
    if (path.endsWith('/moderations')) {
      return {target_user_id:42,current_page:1,last_page:1,data:[
        {id:2, actor_user_id:7, from_status:'active', to_status:'suspended',
          reason:marker, created_at:'2026-11-07 12:00:00'},
        {id:1, actor_user_id:8, from_status:'suspended', to_status:'active',
          reason:'Earlier review', created_at:'2026-02-30T12:00:00Z'},
      ]};
    }
    return {current_page:1, last_page:1, total:1,
      data:[{...data.data[0], account_status:'suspended'}]};
  });
  await tick();
  const history = nodes(ui.root, 'button').find(button => button.textContent.includes('Review history'));
  assert.ok(history);
  await history.onclick();
  assert.match(ui.root.textContent, /From Active to Suspended/);
  const [latest, earlier] = nodes(ui.root, 'li');
  assert.match(latest.textContent, /Reviewed by Admin account #7.*12:00.*UTC/);
  const [latestClock] = nodes(latest, 'time');
  const [earlierClock] = nodes(earlier, 'time');
  assert.equal(latestClock.dateTime, '2026-11-07T12:00:00.000Z');
  assert.equal(earlierClock.dateTime, undefined);
  assert.equal(earlierClock.textContent, 'Event time unavailable');
  assert.doesNotMatch(earlier.textContent, /2026-02-30/);
  assert.match(earlier.textContent, /Reviewed by Admin account #8.*Earlier review/);
  ui.setLanguage('ar');
  assert.match(ui.root.textContent, /من نشط إلى موقوف/);
  assert.match(latest.textContent, /راجعه حساب المسؤول رقم 7/);
  assert.match(earlier.textContent, /راجعه حساب المسؤول رقم 8/);
  assert.equal(latestClock.textContent, latestClock.dataset.ar);
  assert.equal(earlierClock.textContent, 'وقت الحدث غير متاح');
  assert.equal(latestClock.dateTime, '2026-11-07T12:00:00.000Z');
  assert.deepEqual(reads, ['admin/accounts?page=1', 'admin/accounts/42/moderations']);
  assert.doesNotMatch(ui.root.textContent, /Reviewed by Admin account/);
  assert.match(ui.root.textContent, /<img src=x onerror=alert\(1\)>/);
  assert.equal(nodes(ui.root, 'img').length, 0);
  ui.setActor(null, async () => { throw Error('must not fetch'); });
  assert.equal(ui.root.children.length, 0);
  assert.equal(ui.root.textContent, '');
});

test('an invalid moderator identity suppresses the whole private history page', async () => {
  for (const actorId of [undefined, null, '7', 0, -1, Number.MAX_SAFE_INTEGER + 1]) {
    const ui = fixture();
    const first = {id:2, actor_user_id:7, from_status:'active', to_status:'suspended',
      reason:'Synthetic valid reason', created_at:'2026-11-07T12:00:00Z'};
    const second = {...first, id:1, actor_user_id:actorId, reason:'Synthetic invalid reason'};
    ui.setActor({role:'admin'}, async path => path.endsWith('/moderations')
      ? {target_user_id:42, current_page:1, last_page:1, data:[first, second]}
      : data);
    await tick();

    await nodes(ui.root, 'button').find(button => button.textContent === 'Review history').onclick();

    assert.match(ui.root.textContent, /Private moderation history unavailable/);
    assert.doesNotMatch(ui.root.textContent, /Synthetic valid reason|Synthetic invalid reason|Admin account #/);
  }
});

test('Pending moderation response cannot restore private UI after Admin logout', async () => {
  const ui = fixture();
  let release;
  ui.setActor({role:'admin'}, async path => {
    if (path.endsWith('/moderate')) {
      return new Promise(resolve => { release = resolve; });
    }
    return {current_page:1, last_page:1, total:1,
      data:[{...data.data[0], account_status:'active'}]};
  });
  await tick();
  nodes(ui.root, 'button').find(button => button.textContent.includes('Suspend')).onclick();
  const form = nodes(ui.root, 'form').find(x => nodes(x,'textarea').length);
  nodes(form,'textarea')[0].value = 'Documented verified security review';
  const pending = form.onsubmit({preventDefault(){}});
  assert.equal(typeof release, 'function');
  ui.setActor(null, async () => { throw Error('must not fetch'); });
  release({id:42, account_status:'suspended'});
  await pending;
  await tick();
  assert.equal(ui.root.textContent, '');
  assert.equal(ui.root.children.length, 0);
});


test('business directory combines owner lookup with one-company country and KYC state filters', async () => {
  const ui = fixture();
  const requests = [];
  ui.setActor({role:'admin'}, async path => {
    requests.push(path);
    const params = new URLSearchParams(path.split('?')[1]);
    return params.has('company_country') ? {...data, data:[{
      ...data.data[0], companies:[{legal_name:'Retail East', country:'CA', status:'changes_requested'}],
    }]} : data;
  });
  await tick();
  const inputs = nodes(ui.root, 'input');
  assert.equal(inputs.length, 3);
  inputs[1].value = 'Retail East';
  inputs[2].value = 'ca';
  const selects = nodes(ui.root, 'select');
  selects[3].value = 'changes_requested';
  const form = nodes(ui.root, 'form')[0];
  form.onsubmit({preventDefault() {}});
  await tick();
  assert.match(requests[1], /company_q=Retail\+East/);
  assert.match(requests[1], /company_country=CA/);
  assert.match(requests[1], /company_status=changes_requested/);
  assert.match(ui.root.textContent, /Retail East/);
  assert.equal(nodes(ui.root, 'script').length, 0);
  ui.setActor({role:'vendor'}, () => { throw Error('vendor must not query Admin accounts'); });
  assert.equal(ui.root.children.length, 0);
});

test('structured directory filters reject mismatched private rows and recover through a scoped read', async () => {
  const ui = fixture();
  const valid = {
    ...data.data[0],
    email_verified: true,
    account_status: 'suspended',
    companies: [{legal_name: 'Correct Company', country: 'CA', status: 'approved'}],
  };
  const replies = [
    {...valid, role: 'customer'},
    {...valid, email_verified: false},
    {...valid, account_status: 'active'},
    {...valid, companies: [
      {legal_name: 'Wrong-country company', country: 'AE', status: 'approved'},
      {legal_name: 'Wrong-status company', country: 'CA', status: 'submitted'},
    ]},
    valid,
  ];
  const calls = [];
  ui.setActor({role: 'admin'}, async (path, method) => {
    const params = new URLSearchParams(path.split('?')[1]);
    calls.push({params, method});
    return params.has('role') ? {...data, data: [replies.shift()]} : data;
  });
  await tick();
  const [role, verified, status, companyStatus] = nodes(ui.root, 'select');
  role.value = 'vendor';
  verified.value = 'yes';
  status.value = 'suspended';
  companyStatus.value = 'approved';
  nodes(ui.root, 'input')[2].value = 'ca';
  nodes(ui.root, 'form')[0].onsubmit({preventDefault() {}});
  await tick();

  for (let attempt = 0; attempt < 4; attempt++) {
    assert.doesNotMatch(ui.root.textContent, /private@example\.test|Wrong-country company|Wrong-status company/);
    assert.equal(nodes(ui.root, 'table').length, 0);
    assert.match(ui.root.textContent, /Account directory unavailable/);
    const retry = nodes(ui.root, 'button').find(button => button.textContent === 'Retry');
    assert.ok(retry);
    retry.onclick();
    await tick();
  }

  assert.match(ui.root.textContent, /private@example\.test/);
  assert.match(ui.root.textContent, /Correct Company/);
  assert.equal(nodes(ui.root, 'table').length, 1);
  assert.equal(calls.length, 6);
  for (const {params, method} of calls.slice(1)) {
    assert.equal(method, 'GET');
    assert.deepEqual(Object.fromEntries(params), {
      page: '1', role: 'vendor', verified: 'yes', account_status: 'suspended',
      company_country: 'CA', company_status: 'approved',
    });
  }
});

test('history pagination is bound to account, page and current directory controls',async()=>{
  const ui=fixture(),calls=[];
  let release;
  ui.setActor({role:'admin'},async path=>{
    calls.push(path);
    if(path.endsWith('/moderations'))return {target_user_id:42,current_page:1,last_page:2,data:[{id:1,actor_user_id:7,from_status:'active',to_status:'suspended',reason:'first page',created_at:'2026-11-07'}]};
    if(path.endsWith('/moderations?page=2'))return new Promise(resolve=>{release=resolve;});
    return {current_page:1,last_page:1,total:1,data:[{...data.data[0],account_status:'active'}]};
  });
  await tick();
  await nodes(ui.root,'button').find(b=>b.textContent.includes('Review history')).onclick();
  const oldAction=nodes(ui.root,'button').find(b=>b.textContent.includes('Suspend'));
  const oldNext=nodes(ui.root,'button').find(b=>b.textContent.includes('Next history'));
  oldNext.onclick();
  nodes(ui.root,'form')[0].onsubmit({preventDefault(){}});
  await tick();
  oldAction.onclick();
  assert.equal(nodes(ui.root,'textarea').length,0);
  release({target_user_id:42,current_page:2,last_page:2,data:[{id:2,actor_user_id:8,from_status:'suspended',to_status:'active',reason:'STALE PRIVATE REASON',created_at:'2026-11-08'}]});
  await tick();
  assert(!ui.root.textContent.includes('STALE PRIVATE REASON'));
  oldNext.onclick();
  assert.equal(calls.filter(p=>p.endsWith('/moderations?page=2')).length,1);
});
test('wrong history page fails closed without rendering private reason',async()=>{
  const ui=fixture();
  ui.setActor({role:'admin'},async path=>path.endsWith('/moderations')?
    {target_user_id:42,current_page:2,last_page:2,data:[{id:1,actor_user_id:7,from_status:'active',to_status:'suspended',reason:'WRONG PAGE PRIVATE',created_at:'2026-11-07'}]}:
    {current_page:1,last_page:1,total:1,data:[{...data.data[0],account_status:'active'}]});
  await tick();
  await nodes(ui.root,'button').find(b=>b.textContent.includes('Review history')).onclick();
  assert(!ui.root.textContent.includes('WRONG PAGE PRIVATE'));
  assert(ui.root.textContent.includes('Private moderation history unavailable'));
});

test('uncertain moderation stays blocked after history success or error until fresh directory read', async()=>{
  const ui=fixture(),calls=[];
  let failHistory=false;
  ui.setActor({role:'admin'},async(path,method='GET')=>{
    calls.push({path,method});
    if(method==='PATCH')return {id:999,account_status:'suspended'};
    if(path.endsWith('/moderations')){
      if(failHistory)throw Error('unavailable');
      return {target_user_id:42,current_page:1,last_page:1,data:[]};
    }
    return {...data,last_page:1,total:1};
  });
  await tick();
  const old=nodes(ui.root,'button').find(b=>b.textContent.includes('Suspend'));
  old.onclick();
  const form=nodes(ui.root,'form').find(f=>nodes(f,'textarea').length);
  nodes(form,'textarea')[0].value='Verified security review of account';
  await form.onsubmit({preventDefault(){}});
  assert.match(ui.root.textContent,/outcome unconfirmed/);
  const history=()=>nodes(ui.root,'button').find(b=>b.textContent.includes('Review history'));
  await history().onclick();
  assert(!nodes(ui.root,'button').some(b=>b.textContent.includes('Suspend')));
  failHistory=true;await history().onclick();old.onclick();
  assert.equal(nodes(ui.root,'textarea').length,0);
  assert.equal(calls.filter(c=>c.method==='PATCH').length,1);
  nodes(ui.root,'form')[0].onsubmit({preventDefault(){}});await tick();
  assert(nodes(ui.root,'button').some(b=>b.textContent.includes('Suspend')));
});
test('foreign account history and duplicate event identities fail closed', async()=>{
  const ui=fixture();let target=999;
  ui.setActor({role:'admin'},async path=>path.endsWith('/moderations')?
    {target_user_id:target,current_page:1,last_page:1,data:[{id:1,actor_user_id:7,from_status:'active',to_status:'suspended',created_at:'2026-11-07',reason:'PRIVATE FOREIGN'},{id:1,actor_user_id:7,from_status:'active',to_status:'suspended',created_at:'2026-11-07',reason:'PRIVATE DUPLICATE'}]}:data);
  await tick();
  for(const id of [999,42]){
    target=id;await nodes(ui.root,'button').find(b=>b.textContent.includes('Review history')).onclick();
    assert(!ui.root.textContent.includes('PRIVATE FOREIGN'));
    assert(!ui.root.textContent.includes('PRIVATE DUPLICATE'));
    assert.match(ui.root.textContent,/history unavailable/);
  }
});

test('same-status stale generation cannot be accepted as a successful moderation receipt',async()=>{
  const ui=fixture();let writes=0;
  ui.setActor({role:'admin'},async(path,method,payload)=>{
    if(method==='PATCH'){
      writes++;
      assert.equal(payload.expected_revision,'0');
      return {id:42,account_status:'suspended',moderation_revision:'3'};
    }
    return {...data,last_page:1,total:1};
  });
  await tick();
  nodes(ui.root,'button').find(b=>b.textContent.includes('Suspend')).onclick();
  const form=nodes(ui.root,'form').find(f=>nodes(f,'textarea').length);
  nodes(form,'textarea')[0].value='Synthetic account generation review';
  await form.onsubmit({preventDefault(){}});
  assert.equal(writes,1);
  assert.match(ui.root.textContent,/outcome unconfirmed/);
  assert(!nodes(ui.root,'button').some(b=>b.textContent.includes('Suspend')));
});
test('missing or noncanonical account revision blocks private action rendering',async()=>{
  for(const bad of [undefined,'00','9223372036854775808',1]){
    const ui=fixture();
    ui.setActor({role:'admin'},async()=>({...data,data:[{...data.data[0],moderation_revision:bad}]}));
    await tick();
    assert.match(ui.root.textContent,/directory unavailable/);
    assert(!nodes(ui.root,'button').some(b=>b.textContent.includes('Suspend')));
  }
});

test('a confirmed decision survives directory refresh failure and read-only retry', async () => {
  const ui = fixture();
  let writes = 0, reads = 0;
  ui.setActor({role:'admin'}, async (path, method) => {
    if (method === 'PATCH') {
      writes++;
      return {id:42, account_status:'suspended', moderation_revision:'1'};
    }
    if (++reads === 2) throw Error('directory unavailable');
    return data;
  });
  await tick();
  nodes(ui.root, 'button').find(b => b.textContent.includes('Suspend')).onclick();
  const form = nodes(ui.root, 'form').find(f => nodes(f, 'textarea').length);
  nodes(form, 'textarea')[0].value = 'Verified moderation incident';
  await form.onsubmit({preventDefault() {}});
  assert.match(ui.root.textContent, /Moderation saved/);
  assert.match(ui.root.textContent, /Account directory unavailable/);
  await nodes(ui.root, 'button').find(b => b.textContent.startsWith('Retry')).onclick();
  assert.match(ui.root.textContent, /Moderation saved/);
  assert.equal(writes, 1);
  assert.equal(reads, 3);
});

test('a pending decision cannot be interrupted by a second account, paging or search', async () => {
  const ui = fixture(), calls = [];
  let finish;
  ui.setActor({role:'admin'}, async (path, method) => {
    calls.push(method);
    if (method === 'PATCH') {
      if (finish) throw Error('competing moderation');
      return new Promise(resolve => { finish = resolve; });
    }
    return {...data, data:[...data.data, {...data.data[0], id:43}]};
  });
  await tick();
  nodes(ui.root, 'button').filter(b => b.textContent.includes('Suspend')).forEach(b => b.onclick());
  const [search, first, second] = nodes(ui.root, 'form');
  for (const form of [first, second]) nodes(form, 'textarea')[0].value = 'Verified account incident';
  const pending = first.onsubmit({preventDefault() {}});
  await second.onsubmit({preventDefault() {}});
  await nodes(ui.root, 'button').find(b => b.textContent.startsWith('Next')).onclick();
  search.oninput();
  search.onsubmit({preventDefault() {}});
  finish({id:42, account_status:'suspended', moderation_revision:'1'});
  await pending;
  assert.deepEqual(calls, ['GET','PATCH','GET']);
  assert.match(ui.root.textContent, /Moderation saved/);
  assert.equal(nodes(search, 'input')[0].disabled, false);
});

test('uncertain moderation releases filters so a fresh directory read can reconcile status', async () => {
  const ui = fixture();
  let reads = 0;
  ui.setActor({role:'admin'}, async (path, method) => {
    if (method === 'PATCH') throw Error('unknown outcome');
    reads++;
    return data;
  });
  await tick();
  const search = nodes(ui.root, 'form')[0];
  nodes(ui.root, 'button').find(b => b.textContent.includes('Suspend')).onclick();
  const form = nodes(ui.root, 'form')[1];
  nodes(form, 'textarea')[0].value = 'Verified account incident';
  await form.onsubmit({preventDefault() {}});
  assert.match(ui.root.textContent, /outcome unconfirmed/);
  assert.equal(nodes(search, 'button')[0].disabled, false);
  search.onsubmit({preventDefault() {}});
  await tick();
  assert.equal(reads, 2);
  assert.doesNotMatch(ui.root.textContent, /Moderation saved/);
});

test('detached history and action controls cannot supersede a pending moderation decision', async()=>{
  const ui=fixture(),calls=[];
  let finish;
  ui.setActor({role:'admin'},async(path,method='GET')=>{
    calls.push({path,method});
    if(method==='PATCH')return new Promise(resolve=>{finish=resolve;});
    if(path.endsWith('/moderations'))return {target_user_id:42,current_page:1,last_page:1,data:[]};
    return {...data,last_page:1,total:1};
  });
  await tick();
  const action=nodes(ui.root,'button').find(b=>b.textContent.includes('Suspend'));
  const history=nodes(ui.root,'button').find(b=>b.textContent.includes('Review history'));
  action.onclick();
  const form=nodes(ui.root,'form').find(f=>nodes(f,'textarea').length);
  nodes(form,'textarea')[0].value='Synthetic security incident moderation';
  const pending=form.onsubmit({preventDefault(){}});
  action.onclick();
  await history.onclick();
  await form.onsubmit({preventDefault(){}});
  assert.equal(calls.filter(c=>c.method==='PATCH').length,1);
  assert.equal(calls.filter(c=>c.path.endsWith('/moderations')).length,0);
  finish({id:999,account_status:'suspended',moderation_revision:'1'});
  await pending;
  assert.match(ui.root.textContent,/outcome unconfirmed/);
  assert(!nodes(ui.root,'button').some(b=>b.textContent.includes('Suspend')));
});
test('detached directory pagination and filters cannot query a replaced actor or page',async()=>{
  const ui=fixture(),calls=[];
  const api=async path=>{calls.push(path);return {...data,current_page:Number(new URLSearchParams(path.split('?')[1]).get('page'))};};
  ui.setActor({role:'admin'},api);await tick();
  const oldForm=nodes(ui.root,'form')[0];
  const oldNext=nodes(ui.root,'button').find(b=>b.textContent.includes('Next'));
  await oldNext.onclick();await tick();
  await oldNext.onclick();assert.equal(calls.length,2);
  ui.setActor({role:'admin'},api);await tick();
  oldForm.oninput();oldForm.onsubmit({preventDefault(){}});
  await oldNext.onclick();await tick();
  assert.equal(calls.length,3);
  assert.match(ui.root.textContent,/private@example.test/);
});
test('ascending private history identities fail closed',async()=>{
  const ui=fixture();
  const event={actor_user_id:7,from_status:'active',to_status:'suspended',reason:'SYNTHETIC PRIVATE HISTORY',created_at:'2026-11-07'};
  ui.setActor({role:'admin'},async path=>path.endsWith('/moderations')?
    {target_user_id:42,current_page:1,last_page:1,data:[{...event,id:1},{...event,id:2}]}:data);
  await tick();
  await nodes(ui.root,'button').find(b=>b.textContent.includes('Review history')).onclick();
  assert(!ui.root.textContent.includes('SYNTHETIC PRIVATE HISTORY'));
  assert.match(ui.root.textContent,/history unavailable/);
});

test('malformed identity and business records suppress all private rows and decisions', async () => {
  for (const patch of [{name: null}, {email: {}}, {companies: [{}]},
      {companies: [{legal_name:'Example', country:'AE', status:[]}] }]) {
    const ui = fixture();
    ui.setActor({role:'admin'}, async () => ({...data, data:[data.data[0], {...data.data[0], id:43, ...patch}]}));
    await tick();
    assert.match(ui.root.textContent, /directory unavailable/);
    assert.doesNotMatch(ui.root.textContent, /private@example|Review history/);
  }
});

test('moderation language changes preserve private rows and forms without another API read', async () => {
  const ui = fixture();
  const requests = [];
  ui.setActor({role:'admin'}, async (path, method, payload) => {
    requests.push({path, method, payload});
    if (method === 'PATCH') return {id:42, account_status:'suspended', moderation_revision:'1'};
    return requests.length > 1
      ? {...data, data:[{...data.data[0], account_status:'suspended', moderation_revision:'1'}]}
      : data;
  });
  await tick();
  assert.doesNotMatch(ui.root.textContent, /\p{Script=Arabic}/u);
  const filter = nodes(ui.root, 'form')[0];
  assert.equal(filter.attributes['aria-label'], 'Account filters');
  nodes(ui.root, 'button').find(button => button.textContent === 'Suspend').onclick();
  const form = nodes(ui.root, 'form')[1];
  const reason = nodes(form, 'textarea')[0];
  reason.value = 'Verified account policy breach';
  ui.setLanguage('ar');
  assert.equal(nodes(ui.root, 'form')[1], form);
  assert.equal(requests.length, 1);
  assert.match(ui.root.textContent, /تأكيد/);
  assert.match(ui.root.textContent, /private@example.test/);
  assert.match(reason.attributes['aria-label'], /سبب قرار الإشراف/);
  assert.equal(reason.value, 'Verified account policy breach');
  ui.setLanguage('en');
  assert.doesNotMatch(ui.root.textContent, /\p{Script=Arabic}/u);
  await form.onsubmit({preventDefault() {}});
  assert.deepEqual(JSON.parse(JSON.stringify(requests[1].payload)), {
    expected_status:'active', expected_revision:'0', account_status:'suspended', reason:'Verified account policy breach',
  });
  assert.match(ui.root.textContent, /Moderation saved/);
  assert.match(ui.root.textContent, /Restore/);
  assert.match(ui.root.textContent, /Moderation saved[.] 30 matching accounts/);
  ui.setLanguage('ar');
  assert.match(ui.root.textContent, /تم حفظ القرار[.] عدد الحسابات المطابقة 30/);
  assert.equal(requests.length, 3);
});
