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
    this._text = '';
    this.value = '';
    this.attributes = {};
    this.dataset = {};
    this.disabled = false;
  }
  get textContent() {
    return this._text + this.children.map(c => c.textContent).join('');
  }
  set textContent(value) { this._text = String(value); this.children = []; }
  append(...children) { this.children.push(...children); }
  replaceChildren(...children) { this._text = ''; this.children = children; }
  setAttribute(key, value) { this.attributes[key] = value; }
  contains(element) {
    return this === element || this.children.some(child => child.contains(element));
  }
}
function fixture(language = 'en') {
  const root = new Element('div');
  const window = new EventTarget();
  const document = {
    documentElement: {lang: language},
    getElementById(key) { return key === 'admin-staff-permissions' ? root : null; },
    createElement(tag) {
      const element = new Element(tag);
      element.focus = () => { document.activeElement = element; };
      return element;
    },
    querySelector() { return null; },
    querySelectorAll() { return nodes(root); },
    addEventListener() {},
  };
  const policy = {language, updateSelector() {}};
  const context = vm.createContext({window, document, Element, Event, EvLanguages:policy, AbortController, URLSearchParams});
  for (const name of ['locale-data.js', 'locale.js', 'station-time.js', 'admin-staff-permissions.js']) {
    vm.runInContext(fs.readFileSync(path.join(__dirname, '../services/business-api/public', name), 'utf8'), context);
  }
  function setLanguage(next) {
    policy.language = next;
    window.dispatchEvent(new Event('ev:language-activation'));
  }
  setLanguage(language);
  return {root, document, setLanguage, setActor:window.EvAdminStaffPermissions.setActor};
}
function nodes(root, tag) {
  const found = [];
  function traverse(el) {
    if (!tag || el.tag === tag) found.push(el);
    el.children.forEach(traverse);
  }
  traverse(root);
  return found;
}
const tick = () => new Promise(resolve => setImmediate(resolve));
const grant = {
  id:17, company_id:2, user_id:3, status:'active', invitation_version:4,
  admin_emergency_hold:false,
  permissions_integrity:true,
  permissions:['company.read', 'inventory.write'],
  company:{id:2,name:'<script>Company</script>',country:'AE'},
  user:{id:3,name:'Staff Member',email:'private-staff@example.test',account_status:'active',email_verified:true},
};
function page(data = [grant], url = '') {
  data = data.map(row => ({...row, delegation_review: row.delegation_review ??
    (row.admin_emergency_hold ? 'held' : row.status !== 'active' ? 'inactive_membership' :
      !row.company || !row.user || !row.permissions_integrity ? 'not_evaluable' :
      row.user.account_status !== 'active' ? 'inactive_account' : !row.user.email_verified ?
        'email_unverified' : row.permissions.length ? 'stored_scopes_present' : 'no_recognized_scopes')}));
  const params = new URLSearchParams(url.split('?')[1]);
  return {
    current_page:Number(params.get('page') || 1), last_page:2, total:30, data,
    filters:{company_id:params.has('company_id') ? Number(params.get('company_id')) : null,
      user_id:params.has('user_id') ? Number(params.get('user_id')) : null,
      status:params.get('status'), hold:params.get('hold')},
  };
}
function historyPage(data, currentPage = 1, membershipId = 17) {
  return {membership_id:membershipId, current_page:currentPage, last_page:2, total:26, data};
}

test('guest/vendor never fetch permissions; logout discards records', async () => {
  const ui=fixture(),calls=[];
  ui.setActor(null, async p=>{calls.push(p); return page();});
  ui.setActor({role:'vendor'},async p=>{calls.push(p); return page();});
  await tick();
  assert.equal(calls.length,0);
  ui.setActor({role:'admin'},async p=>{calls.push(p); return page();});
  await tick();
  assert.equal(calls.length,1);
  assert.match(ui.root.textContent,/private-staff@example.test/);
  assert.match(ui.root.textContent,/<script>Company<\/script>/);
  assert.equal(nodes(ui.root,'script').length,0);
  ui.setActor(null, async()=>{throw Error('must not call');});
  assert.equal(ui.root.children.length,0);
  assert.equal(ui.root.textContent,'');
});

test('legacy grant identities without names show localized fallback labels', async () => {
  const ui = fixture();
  ui.setActor({role:'admin'}, async url => page([{
    ...grant,
    company:{...grant.company,name:null},
    user:{...grant.user,name:undefined},
  }], url));
  await tick();
  const [title] = nodes(ui.root, 'h4');
  assert.equal(title.textContent, 'Unknown company · Unknown staff member');
  ui.setLanguage('ar');
  assert.equal(title.textContent, 'شركة غير معروفة · موظف غير معروف');
  assert.match(ui.root.textContent, /private-staff@example.test/);
});

test('revocation requires confirmation and sends exact expected version and private reason', async () => {
  const ui=fixture(),calls=[];
  let currentStatus='active';
  ui.setActor({role:'admin'}, async (p,method='GET',body) => {
    calls.push({p,method,body});
    if(p.endsWith('/revoke')) {
      assert.equal(method,'POST');
      assert.equal(body.expected_version,4);
      assert.equal(body.reason,'Documented security investigation for company staff');
      currentStatus='revoked';
      return {id:17,status:'revoked',invitation_version:5,admin_emergency_hold:true};
    }
    return page([{...grant,status:currentStatus,admin_emergency_hold:currentStatus==='revoked'}]);
  });
  await tick();
  const revoke=nodes(ui.root,'button').find(n=>n.textContent.includes('Emergency revoke'));
  assert.ok(revoke);
  revoke.onclick();
  assert.equal(calls.filter(c=>c.p.endsWith('/revoke')).length,0);
  const form=nodes(ui.root,'form').find(f=>nodes(f,'textarea').length);
  assert.ok(form);
  const reason=nodes(form,'textarea')[0];
  reason.value='short';
  await form.onsubmit({preventDefault(){}});
  assert.equal(calls.filter(c=>c.p.endsWith('/revoke')).length,0);
  reason.value='Documented security investigation for company staff';
  await form.onsubmit({preventDefault(){}});
  await tick();
  assert.equal(calls.filter(c=>c.p.endsWith('/revoke')).length,1);
  assert.equal(calls.find(c=>c.p.endsWith('/revoke')).p,'admin/permission-grants/17/revoke');
  assert.match(ui.root.textContent,/revoked/);
  assert.equal(nodes(ui.root,'button').filter(n=>n.textContent.includes('Emergency revoke')).length,0);
});

test('cancel reverts confirmation without revoking access', async () => {
  const ui=fixture(),calls=[];
  ui.setActor({role:'admin'}, async p=>{calls.push(p); return page();});
  await tick();
  nodes(ui.root,'button').find(n=>n.textContent.includes('Emergency revoke')).onclick();
  const cancel=nodes(ui.root,'button').find(n=>n.textContent.includes('Cancel'));
  assert.ok(cancel);
  cancel.onclick();
  assert.equal(nodes(ui.root,'form').filter(form => form.attributes['aria-label'] === 'Revoke permission grant 17').length,0);
  assert.ok(nodes(ui.root,'button').some(n=>n.textContent.includes('Emergency revoke')));
  assert.equal(calls.length,1);
});

test('private revocation history is text-only and stale responses cannot survive logout', async () => {
  const ui=fixture();
  let release;
  ui.setActor({role:'admin'},p=>{
    if (p.includes('/revocations?')) return new Promise(resolve=>{release=resolve;});
    return Promise.resolve(page());
  });
  await tick();
  const button=nodes(ui.root,'button').find(n=>n.textContent.includes('Private revocation history'));
  const pending=button.onclick();
  assert.equal(typeof release,'function');
  ui.setActor({role:'vendor'}, async()=>{throw Error('not permitted');});
  release(historyPage([{id:1,reason:'<img src=x onerror=alert(1)>',created_at:'2026-11-07',
    action:'revoked',replaced_version:4}]));
  await pending;
  await tick();
  assert.equal(ui.root.textContent,'');
  assert.equal(nodes(ui.root,'img').length,0);
});

test('staff grant filters and recorded access follow the live language without changing private evidence', async () => {
  const ui = fixture(), paths = [];
  ui.setActor({role:'admin'}, async p => { paths.push(p); return page([grant], p); });
  await tick();
  const filters = nodes(ui.root, 'form')[0];
  const [status, hold] = nodes(filters, 'select');
  const [company, staff] = nodes(filters, 'input');
  const search = nodes(filters, 'button')[0];
  const active = nodes(status, 'option').find(option => option.value === 'active');
  const card = nodes(ui.root, 'article')[0];
  assert.doesNotMatch(filters.textContent + card.textContent, /[\u0600-\u06ff]/);
  assert.equal(filters.attributes['aria-label'], 'Permission grants filters');
  assert.equal(search.textContent, 'Search');
  assert.equal(active.textContent, 'Active');
  assert.match(card.textContent, /Permission status: Active/);
  const [staffName, email, scopes] = [grant.user.name, grant.user.email, grant.permissions.join(', ')];
  const literalEvidence = nodes(card).filter(n => [staffName, email + ' · ', scopes].includes(n.textContent));
  assert.equal(literalEvidence.length, 3);
  for (const element of literalEvidence) assert.deepEqual(element.dataset, {});

  status.value = 'active';
  hold.value = 'unheld';
  company.value = '2';
  staff.value = '3';
  staff.focus();
  ui.setLanguage('ar');
  assert.equal(nodes(ui.root, 'form')[0], filters);
  assert.equal(nodes(ui.root, 'article')[0], card);
  assert.equal(ui.document.activeElement, staff);
  assert.deepEqual([status.value, hold.value, company.value, staff.value], ['active', 'unheld', '2', '3']);
  assert.equal(active.value, 'active');
  assert.notEqual(active.textContent, 'Active');
  for (const input of [filters, status, hold, company, staff]) {
    assert.match(input.attributes['aria-label'], /[\u0600-\u06ff]/);
  }
  assert.match(search.textContent, /[\u0600-\u06ff]/);
  assert.match(card.textContent, /حالة الصلاحية/);
  assert.match(card.textContent, /مراجعة الصلاحيات المفوّضة/);
  for (const value of [staffName, email, scopes]) assert.ok(card.textContent.includes(value));
  assert.equal(paths.length, 1);

  filters.oninput();
  assert.doesNotMatch(ui.root.textContent, /Search to apply the filters/);
  ui.setLanguage('en');
  assert.match(ui.root.textContent, /Search to apply the filters/);
  filters.onsubmit({preventDefault() {}});
  await tick();
  assert.equal(paths.length, 2);
  assert.deepEqual(Object.fromEntries(new URLSearchParams(paths[1].split('?')[1])), {
    page:'1', status:'active', hold:'unheld', company_id:'2', user_id:'3',
  });
});

test('filter scoping and pagination preserve bounded review arguments', async () => {
  const ui=fixture(),paths=[];
  ui.setActor({role:'admin'},async p=>{paths.push(p); return page([grant], p);});
  await tick();
  const filters=nodes(ui.root,'form')[0];
  nodes(filters,'select')[0].value='active';
  nodes(filters,'select')[1].value='unheld';
  nodes(filters,'input')[0].value='2';
  nodes(filters,'input')[1].value='3';
  filters.oninput();
  assert.equal(nodes(ui.root,'article').length,0);
  filters.onsubmit({preventDefault(){}});
  await tick();
  assert.match(paths[1],/status=active/);
  assert.match(paths[1],/company_id=2/);
  assert.match(paths[1],/user_id=3/);
  assert.match(paths[1],/hold=unheld/);
  const next=nodes(ui.root,'button').find(n=>n.textContent.includes('Next'));
  next.onclick();
  await tick();
  assert.match(paths[2],/page=2/);
  assert.match(paths[2],/user_id=3/);
});

test('stale revoke reply cannot repopulate private controls after identity changes', async () => {
  const ui=fixture();
  let release;
  ui.setActor({role:'admin'},p=>{
    if (p.endsWith('/revoke')) return new Promise(resolve=>{release=resolve;});
    return Promise.resolve(page());
  });
  await tick();
  nodes(ui.root,'button').find(n=>n.textContent.includes('Emergency revoke')).onclick();
  const form=nodes(ui.root,'form').find(x=>nodes(x,'textarea').length);
  nodes(form,'textarea')[0].value='Verified emergency security review of access';
  const pending=form.onsubmit({preventDefault(){}});
  assert.equal(typeof release,'function');
  ui.setActor(null, async()=>{throw Error('must not fetch');});
  release({id:17,status:'revoked'});
  await pending;
  await tick();
  assert.equal(ui.root.children.length,0);
  assert.equal(ui.root.textContent,'');
});


test('Admin security hold cannot be lifted with one click and does not silently restore grant', async () => {
  const ui=fixture();
  const calls=[];
  let held=true;
  ui.setActor({role:'admin'},async (p,method='GET',body)=>{
    calls.push({p,method,body});
    if(p.endsWith('/release')){
      assert.equal(method,'POST');
      assert.equal(body.expected_version,5);
      assert.equal(body.reason,'Independent compliance review cleared security hold');
      held=false;
      return {id:17,status:'revoked',invitation_version:6,admin_emergency_hold:false,
        requires_fresh_invitation:true};
    }
    return page([{...grant,status:'revoked',invitation_version:held?5:6,admin_emergency_hold:held}]);
  });
  await tick();
  const release=nodes(ui.root,'button').find(n=>n.textContent.includes('Release Admin hold'));
  assert.ok(release);
  assert.match(ui.root.textContent,/owner cannot re-invite/);
  release.onclick();
  assert.equal(calls.filter(x=>x.p.endsWith('/release')).length,0);
  const form=nodes(ui.root,'form').find(f=>nodes(f,'textarea').length);
  nodes(form,'textarea')[0].value='short';
  await form.onsubmit({preventDefault(){}});
  assert.equal(calls.filter(x=>x.p.endsWith('/release')).length,0);
  nodes(form,'textarea')[0].value='Independent compliance review cleared security hold';
  await form.onsubmit({preventDefault(){}});
  await tick();
  assert.equal(calls.filter(x=>x.p.endsWith('/release')).length,1);
  assert.match(ui.root.textContent,/Permission status: Revoked/);
  assert.equal(nodes(ui.root,'button').filter(x=>x.textContent.includes('Release Admin hold')).length,0);
  assert.equal(nodes(ui.root,'button').filter(x=>x.textContent.includes('Place Admin hold')).length,1);
});

test('Admin hold history distinguishes release from revoke without HTML rendering', async () => {
  const ui=fixture('ar');
  ui.setActor({role:'admin'},async p=>{
    if(p.includes('/revocations?'))return historyPage([
      {id:2,action:'released',created_at:'2026-11-07T12:00:00+04:00',reason:'<img onerror=alert(1)>',replaced_version:5},
      {id:1,action:'revoked',created_at:'2026-11-06',reason:'Incident review',replaced_version:4},
    ]);
    return page([{...grant,status:'revoked',admin_emergency_hold:false}]);
  });
  await tick();
  const history=nodes(ui.root,'button').find(x=>x.textContent === 'سجل إلغاء الصلاحيات الخاص');
  assert.ok(history);
  await history.onclick();
  assert.match(ui.root.textContent,/رفع المشرف التعليق/);
  const [validClock, missingClock] = nodes(ui.root, 'time');
  assert.equal(validClock.dateTime, '2026-11-07T08:00:00.000Z');
  assert.equal(validClock.textContent, validClock.dataset.ar);
  assert.equal(missingClock.dateTime, undefined);
  assert.equal(missingClock.textContent, 'وقت الحدث غير متاح');
  assert.match(ui.root.textContent,/ألغى المشرف إمكانية الوصول/);
  assert.match(ui.root.textContent,/<img onerror=alert\(1\)>/);
  assert.equal(nodes(ui.root,'img').length,0);
});

test('legacy active held records only offer release and an unknown receipt refreshes the grant once', async () => {
  const ui=fixture(), calls=[];
  let complete;
  ui.setActor({role:'admin'},async (url, method='GET')=>{
    calls.push({url,method});
    if (method==='POST') return new Promise(resolve=>{complete=resolve;});
    return page([{...grant,admin_emergency_hold:true}], url);
  });
  await tick();
  assert.equal(nodes(ui.root,'button').filter(x=>x.textContent.includes('Emergency revoke')).length,0);
  nodes(ui.root,'button').find(x=>x.textContent.includes('Release Admin hold')).onclick();
  const form=nodes(ui.root,'form').find(x=>nodes(x,'textarea').length);
  nodes(form,'textarea')[0].value='Documented security review of legacy grant status';
  const pending=form.onsubmit({preventDefault(){}});
  await form.onsubmit({preventDefault(){}});
  assert.equal(calls.filter(x=>x.method==='POST').length,1);
  complete({id:18,status:'revoked',invitation_version:5,admin_emergency_hold:false,requires_fresh_invitation:true});
  await pending;
  assert.equal(calls.filter(x=>x.method==='GET').length,2);
  assert.match(ui.root.textContent,/change could not be confirmed/);
  assert.ok(nodes(ui.root,'button').some(x=>x.textContent.includes('Release Admin hold')));
});

test('history pagination is membership-bound and clears the previous private page on mismatch', async () => {
  const ui=fixture(), paths=[];
  ui.setActor({role:'admin'},async url=>{
    paths.push(url);
    if (url.endsWith('/revocations?page=1')) {
      return historyPage([{id:3,action:'revoked',created_at:'2026-11-07',reason:'Original private reason',replaced_version:4}]);
    }
    if (url.endsWith('/revocations?page=2')) {
      return historyPage([{id:2,action:'revoked',created_at:'2026-11-06',reason:'Foreign private reason',replaced_version:3}], 2, 18);
    }
    return page([grant], url);
  });
  await tick();
  const card=nodes(ui.root,'article')[0];
  await nodes(card,'button').find(x=>x.textContent.includes('Private revocation history')).onclick();
  assert.match(card.textContent,/Original private reason/);
  await nodes(card,'button').find(x=>x.textContent.includes('Next')).onclick();
  assert.match(paths.at(-1),/permission-grants\/17\/revocations\?page=2$/);
  assert.match(card.textContent,/Private history unavailable/);
  assert.doesNotMatch(card.textContent,/Original private reason|Foreign private reason/);
});

test('mismatched hold scope cannot expose rows or offer a grant mutation', async () => {
  const ui=fixture();
  ui.setActor({role:'admin'},async url=>page([grant], url));
  await tick();
  const filters=nodes(ui.root,'form')[0];
  nodes(filters,'select')[1].value='held';
  filters.onsubmit({preventDefault(){}});
  await tick();
  assert.match(ui.root.textContent,/Staff permission records unavailable/);
  assert.doesNotMatch(ui.root.textContent,/private-staff@example.test|Emergency revoke/);
});

test('staff account scope rejects foreign rows and unsafe identifiers before private controls appear', async () => {
  const ui=fixture(), paths=[];
  ui.setActor({role:'admin'},async url=>{paths.push(url);return page([grant],url);});
  await tick();
  const form=nodes(ui.root,'form')[0], input=nodes(form,'input')[1];
  input.value='4';form.oninput();form.onsubmit({preventDefault(){}});await tick();
  assert.match(paths.at(-1),/user_id=4/);
  assert.doesNotMatch(ui.root.textContent,/private-staff@example.test|Emergency revoke/);
  input.value='9007199254740992';form.oninput();form.onsubmit({preventDefault(){}});await tick();
  assert.equal(paths.length,2);
  assert.match(ui.root.textContent,/valid staff account ID/);
});
test('owner-revoked grant uses explicit hold action and preserves exact review version', async () => {
  const ui=fixture(), calls=[];
  let held=false;
  ui.setActor({role:'admin'},async (url,method='GET',body)=>{
    calls.push({url,method,body});
    if (method==='POST') {held=true;return {id:17,status:'revoked',invitation_version:5,admin_emergency_hold:true};}
    return page([{...grant,status:'revoked',admin_emergency_hold:held,invitation_version:held?5:4}],url);
  });
  await tick();
  const trigger=nodes(ui.root,'button').find(n=>n.textContent.includes('Place Admin hold'));
  assert.ok(trigger);trigger.onclick();
  const form=nodes(ui.root,'form').find(x=>nodes(x,'textarea').length);
  const reason=nodes(form,'textarea')[0];
  const caption=nodes(form,'span').find(node=>node.id===form.attributes['aria-labelledby']);
  const confirm=nodes(form,'button').find(node=>node.type==='submit');
  assert.equal(caption.textContent,'Place permission hold 17');
  assert.equal(confirm.textContent,'Confirm Admin hold');
  reason.value='Prevent re-invitation pending independent investigation';
  ui.setLanguage('ar');
  assert.equal(caption.textContent,'فرض تعليق الصلاحية 17');
  assert.equal(confirm.textContent,'تأكيد فرض التعليق الإداري');
  assert.equal(reason.attributes['aria-label'],'السبب الخاص لفرض التعليق الإداري');
  assert.equal(ui.document.activeElement,reason);
  assert.equal(calls.length,1);
  ui.setLanguage('en');
  await form.onsubmit({preventDefault(){}});await tick();
  assert.equal(calls[1].url,'admin/permission-grants/17/revoke');
  assert.equal(calls[1].body.expected_version,4);
  assert.equal(calls[1].body.reason,'Prevent re-invitation pending independent investigation');
  assert.match(ui.root.textContent,/Admin hold placed/);
  assert.ok(nodes(ui.root,'button').some(n=>n.textContent.includes('Release Admin hold')));
});

test('delegation review distinguishes blocked or uncertain evidence without removing emergency controls', async () => {
  const ui=fixture();
  ui.setActor({role:'admin'},async url=>page([
    {...grant,user:{...grant.user,email_verified:false}},
    {...grant,id:18,user:{...grant.user,account_status:'suspended'}},
    {...grant,id:19,permissions_integrity:false,permissions:[]},
  ],url));
  await tick();
  assert.match(ui.root.textContent,/Email not verified/);
  assert.match(ui.root.textContent,/Account not active/);
  assert.match(ui.root.textContent,/Evidence requires review/);
  assert.equal(nodes(ui.root,'button').filter(n=>n.textContent.includes('Emergency revoke')).length,3);
});

test('contradictory delegated review cannot expose private controls', async () => {
  const ui=fixture();
  ui.setActor({role:'admin'},async url=>page([
    {...grant,admin_emergency_hold:true,delegation_review:'stored_scopes_present'},
  ],url));
  await tick();
  assert.match(ui.root.textContent,/Staff permission records unavailable/);
  assert.doesNotMatch(ui.root.textContent,/private-staff@example.test|Release Admin hold/);
});

test('scope reduction posts a strict subset and exposes its private history', async () => {
  const ui=fixture(), calls=[];
  let restricted=false;
  ui.setActor({role:'admin'}, async (url, method='GET', body) => {
    if (url.endsWith('/restrict')) {
      calls.push({url,method,body});
      restricted=true;
      return {id:17,status:'active',invitation_version:5,permissions:['company.read']};
    }
    if (url.includes('/revocations?')) return historyPage([
      {id:2,action:'restricted',created_at:'2026-12-02',reason:'Confirmed limited access',replaced_version:4},
    ]);
    return page([restricted ? {...grant,invitation_version:5,permissions:['company.read']} : grant], url);
  });
  await tick();
  const form=nodes(ui.root,'form').find(element=>element.attributes['aria-label'] === 'Restrict permission grant 17');
  const inputs=nodes(form,'input');
  nodes(form,'textarea')[0].value='Confirmed limited access';
  await form.onsubmit({preventDefault(){}});
  assert.equal(calls.length,0);
  inputs[1].checked=false;
  await form.onsubmit({preventDefault(){}});
  assert.equal(calls.length,1);
  assert.equal(calls[0].method,'POST');
  assert.equal(calls[0].body.expected_version,4);
  assert.deepEqual(Array.from(calls[0].body.permissions),['company.read']);
  assert.equal(calls[0].body.reason,'Confirmed limited access');
  assert.match(ui.root.textContent,/Staff permission scopes restricted/);
  ui.setLanguage('ar');
  assert.match(ui.root.textContent,/قُيّدت نطاقات صلاحيات الموظف/);
  assert.equal(calls.length,1);
  ui.setLanguage('en');
  assert.equal(nodes(ui.root,'form').some(element=>element.attributes['aria-label'] === 'Restrict permission grant 17'),false);

  await nodes(ui.root,'button').find(x=>x.textContent.includes('Private revocation history')).onclick();
  assert.match(ui.root.textContent,/Admin restricted scopes/);
  assert.match(ui.root.textContent,/Confirmed limited access/);
});


test('cancelled and replaced permission forms cannot submit detached actions',async()=>{
  const ui=fixture(),calls=[];
  ui.setActor({role:'admin'},async(p,method='GET')=>{calls.push({p,method});return page();});
  await tick();
  const trigger=nodes(ui.root,'button').find(n=>n.textContent.includes('Emergency revoke'));
  trigger.onclick();
  const old=nodes(ui.root,'form').find(f=>nodes(f,'textarea').length);
  nodes(old,'textarea')[0].value='Detached confirmed security investigation';
  nodes(old,'button').find(b=>b.textContent.includes('Cancel')).onclick();
  await old.onsubmit({preventDefault(){}});
  trigger.onclick();
  const current=nodes(ui.root,'form').find(f=>nodes(f,'textarea').length);
  await old.onsubmit({preventDefault(){}});
  assert.equal(calls.filter(c=>c.method==='POST').length,0);
  assert.equal(nodes(ui.root,'form').includes(current),true);
});
test('private history rejects duplicate events and detached page controls',async()=>{
  const ui=fixture(),calls=[];
  const row={id:3,action:'revoked',created_at:'2026-11-07',reason:'SYNTHETIC-HISTORY-ONLY-REASON',replaced_version:4};
  let duplicate=false;
  ui.setActor({role:'admin'},async url=>{
    calls.push(url);
    if(url.endsWith('/revocations?page=1'))return historyPage(duplicate?[row,row]:[row]);
    if(url.endsWith('/revocations?page=2'))return historyPage([{...row,id:2}],2);
    return page();
  });
  await tick();
  const card=nodes(ui.root,'article')[0];
  const open=nodes(card,'button').find(b=>b.textContent.includes('Private revocation history'));
  await open.onclick();
  const old=nodes(card,'button').find(b=>b.textContent.includes('Next'));
  await old.onclick();
  const before=calls.length;
  await old.onclick();
  assert.equal(calls.length,before);
  duplicate=true;await open.onclick();
  assert.match(card.textContent,/Private history unavailable/);
  assert.doesNotMatch(card.textContent,/SYNTHETIC-HISTORY-ONLY-REASON/);
});

test('one grant cannot submit concurrent restriction and emergency hold decisions', async () => {
  const ui=fixture(), calls=[];
  let finish;
  ui.setActor({role:'admin'},async (url,method='GET')=>{
    if(method==='POST') {calls.push(url);return new Promise(resolve=>{finish=resolve;});}
    return page([grant],url);
  });
  await tick();
  nodes(ui.root,'button').find(n=>n.textContent.includes('Emergency revoke')).onclick();
  const revoke=nodes(ui.root,'form').find(f=>f.attributes['aria-label']==='Revoke permission grant 17');
  const restrict=nodes(ui.root,'form').find(f=>f.attributes['aria-label']==='Restrict permission grant 17');
  nodes(revoke,'textarea')[0].value='Documented emergency access review';
  nodes(restrict,'textarea')[0].value='Documented scope restriction review';
  nodes(restrict,'input')[1].checked=false;
  const pending=revoke.onsubmit({preventDefault(){}});
  await restrict.onsubmit({preventDefault(){}});
  assert.equal(calls.length,1);
  finish({id:17,status:'revoked',invitation_version:5,admin_emergency_hold:true});
  await pending;
  assert.equal(calls.length,1);
});

test('a removed final grant returns to the first page with the mutation receipt', async () => {
  const ui = fixture();
  const viewedPages = [];
  let revoked = false;
  ui.setActor({role:'admin'}, async (url, method) => {
    if (method === 'POST') {
      revoked = true;
      return {id:17, status:'revoked', invitation_version:5, admin_emergency_hold:true};
    }
    const current = Number(new URLSearchParams(url.split('?')[1]).get('page'));
    viewedPages.push(current);
    if (revoked) return {...page([], url), last_page:1, total:0};
    return page([grant], url);
  });
  await tick();
  const initialNext = nodes(ui.root, 'button').find(item => item.textContent.startsWith('Next'));
  await initialNext.onclick();
  nodes(ui.root, 'button').find(item => item.textContent.includes('Emergency revoke')).onclick();
  const form = nodes(ui.root, 'form').find(item => nodes(item, 'textarea').length);
  nodes(form, 'textarea')[0].value = 'Documented staff review reason';
  await form.onsubmit({preventDefault() {}});

  assert.deepEqual(viewedPages, [1, 2, 2, 1]);
  assert.match(ui.root.textContent, /Staff access revoked\./);
  assert.match(ui.root.textContent, /Page 1 \/ 1/);
  await initialNext.onclick();
  assert.deepEqual(viewedPages, [1, 2, 2, 1]);
});

test('obsolete search events cannot clear or reload a replacement admin session', async () => {
  const ui = fixture();
  ui.setActor({role:'admin'}, async () => page());
  await tick();
  const old = nodes(ui.root, 'form')[0];
  let reads = 0;
  ui.setActor({role:'admin'}, async () => { reads++; return page(); });
  await tick();
  const card = nodes(ui.root, 'article')[0];
  old.oninput();
  old.onsubmit({preventDefault() {}});
  await tick();
  assert.equal(reads, 1);
  assert.equal(nodes(ui.root, 'article')[0], card);
});

test('a page refresh cannot interrupt another grant decision on the same page', async () => {
  const ui = fixture(), writes = [];
  let finish;
  ui.setActor({role:'admin'}, async (url, method) => {
    if (method !== 'POST') return page([grant, {...grant, id:18}], url);
    writes.push(url);
    if (writes.length === 1) return new Promise(resolve => { finish = resolve; });
    throw Error('unexpected competing mutation');
  });
  await tick();
  const forms = nodes(ui.root, 'article').map(card => {
    nodes(card, 'button').find(b => b.textContent.includes('Emergency revoke')).onclick();
    const form = nodes(card, 'form').find(f => f.attributes['aria-label'].startsWith('Revoke'));
    nodes(form, 'textarea')[0].value = 'Documented staff security review';
    return form;
  });
  const pending = forms[0].onsubmit({preventDefault() {}});
  await forms[1].onsubmit({preventDefault() {}});
  finish({id:17, status:'revoked', invitation_version:5, admin_emergency_hold:true});
  await pending;
  assert.deepEqual(writes, ['admin/permission-grants/17/revoke']);
  assert.match(ui.root.textContent, /Staff access revoked/);
});

test('paging and filter edits cannot cancel a pending permission decision', async () => {
  const ui = fixture(), calls = [];
  let finish;
  ui.setActor({role:'admin'}, async (url, method) => {
    calls.push(method);
    if (method === 'POST') return new Promise(resolve => { finish = resolve; });
    return page([grant], url);
  });
  await tick();
  const filters = nodes(ui.root, 'form')[0];
  nodes(ui.root, 'button').find(b => b.textContent.includes('Emergency revoke')).onclick();
  const form = nodes(ui.root, 'form').find(f => nodes(f, 'textarea').length);
  nodes(form, 'textarea')[0].value = 'Documented staff security review';
  const pending = form.onsubmit({preventDefault() {}});
  const next = nodes(ui.root, 'button').find(b => b.textContent.startsWith('Next'));
  await next.onclick();
  filters.oninput();
  await filters.onsubmit({preventDefault() {}});
  finish({id:17, status:'revoked', invitation_version:5, admin_emergency_hold:true});
  await pending;
  assert.deepEqual(calls, ['GET','POST','GET']);
  assert.match(ui.root.textContent, /Staff access revoked/);
  assert.equal(nodes(filters, 'button')[0].disabled, false);
});

test('keyboard focus follows revoke confirmation, cancellation and the decision receipt', async () => {
  const ui = fixture();
  ui.setActor({role:'admin'}, async (url, method) => method === 'POST'
    ? {id:17, status:'revoked', invitation_version:5, admin_emergency_hold:true}
    : page([grant], url));
  await tick();
  const trigger = nodes(ui.root, 'button').find(b => b.textContent.includes('Emergency revoke'));
  trigger.focus();
  trigger.onclick();
  const form = () => nodes(ui.root, 'form').find(f => nodes(f, 'textarea').length);
  assert.equal(ui.document.activeElement, nodes(form(), 'textarea')[0]);
  const cancel = nodes(form(), 'button').find(b => b.textContent.includes('Cancel'));
  cancel.focus();
  cancel.onclick();
  assert.equal(ui.document.activeElement, trigger);
  trigger.onclick();
  const openForm = form();
  const reason = nodes(openForm, 'textarea')[0];
  const privateText = 'Documented staff security review';
  reason.value = privateText;
  const caption = nodes(openForm, 'span').find(node => node.id === openForm.attributes['aria-labelledby']);
  const confirm = nodes(openForm, 'button').find(b => b.type === 'submit');
  assert.equal(confirm.textContent, 'Confirm access revocation');
  assert.equal(caption.textContent, 'Revoke permission grant 17');
  assert.equal(ui.document.activeElement, reason);
  ui.setLanguage('ar');
  assert.equal(form(), openForm);
  assert.equal(ui.document.activeElement, reason);
  assert.equal(reason.value, privateText);
  assert.equal(reason.attributes['aria-label'], 'السبب الخاص لإلغاء الوصول');
  assert.equal(confirm.textContent, 'تأكيد إلغاء الوصول');
  assert.equal(caption.textContent, 'إلغاء منح الصلاحية 17');
  assert.equal(nodes(openForm).some(node => JSON.stringify(node.dataset).includes(privateText)), false);
  confirm.focus();
  await form().onsubmit({preventDefault() {}});
  const status = nodes(ui.root, 'p').find(p => p.attributes.role === 'status');
  assert.equal(ui.document.activeElement, status);
  assert.match(status.textContent, /أُلغي وصول الموظف/);
  assert.doesNotMatch(status.textContent, /Staff access revoked/);
  ui.setLanguage('en');
  assert.equal(ui.document.activeElement, status);
  assert.match(status.textContent, /Staff access revoked/);
});

test('keyboard focus stays on private history through pagination', async () => {
  const ui = fixture();
  const record = {id:1, replaced_version:3, action:'revoked', created_at:'2026-12-01T10:11:12Z', reason:'Documented permission review'};
  const requests = [];
  ui.setActor({role:'admin'}, async url => {
    requests.push(url);
    if (url.includes('/revocations?')) {
      const current = Number(new URLSearchParams(url.split('?')[1]).get('page'));
      return historyPage([{...record, id:3-current}], current);
    }
    return page([grant], url);
  });
  await tick();
  const open = nodes(ui.root, 'button').find(b => b.textContent.includes('Private revocation history'));
  open.focus();
  await open.onclick();
  const history = nodes(ui.root, 'div').find(node => node.attributes['aria-live'] === 'polite');
  assert.equal(ui.document.activeElement, history);
  const next = nodes(history, 'button').find(b => b.textContent.startsWith('Next'));
  next.focus();
  await next.onclick();
  assert.equal(ui.document.activeElement, history);
  assert.match(history.textContent, /Page 2 \/ 2/);
  assert.doesNotMatch(history.textContent, /\p{Script=Arabic}/u);
  const receipt = nodes(history, 'li')[0];
  const requestCount = requests.length;
  ui.setLanguage('ar');
  assert.equal(ui.document.activeElement, history);
  assert.equal(nodes(history, 'li')[0], receipt);
  assert.match(history.textContent, /الصفحة 2 من 2/);
  assert.match(history.textContent, /ألغى المشرف إمكانية الوصول/);
  assert.match(history.textContent, /النسخة السابقة 3/);
  assert.match(history.textContent, /Documented permission review/);
  assert.equal(nodes(history).some(node => JSON.stringify(node.dataset).includes(record.reason)), false);
  assert.equal(requests.length, requestCount);
  ui.setLanguage('en');
  assert.equal(ui.document.activeElement, history);
  assert.match(history.textContent, /Page 2 \/ 2/);
  assert.equal(requests.length, requestCount);
});
