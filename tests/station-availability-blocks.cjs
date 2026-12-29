'use strict';
const assert=require('node:assert/strict'),fs=require('node:fs'),vm=require('node:vm'),{test}=require('node:test');
class Element {
 constructor(tag){this.tag=tag;this.children=[];this.dataset={};this.value='';this.checked=false;this._text='';}
 set textContent(value){this._text=String(value);this.children=[];}
 get textContent(){return this._text+this.children.map(n=>n.textContent).join(' ');}
 append(...nodes){this.children.push(...nodes);} prepend(...nodes){this.children.unshift(...nodes);}
 replaceChildren(...nodes){this.children=nodes;this._text='';} setAttribute(name,value){this[name]=value;}
 querySelectorAll(tag){return find(this,n=>n.tag===tag);}
}
function find(root,match){return [...(match(root)?[root]:[]),...root.children.flatMap(n=>find(n,match))];}
function fixture(ar=false){const root=new Element('section'),window={},document={visibilityState:'visible',addEventListener:(name,fn)=>{window[name]=fn},documentElement:{lang:ar?'ar':'en'},getElementById:()=>root,createElement:tag=>new Element(tag)};
 vm.runInNewContext(fs.readFileSync('services/business-api/public/station-time.js','utf8'),{window,document});
 vm.runInNewContext(fs.readFileSync('services/business-api/public/station-availability-blocks.js','utf8'),{window,document,crypto:{randomUUID:()=> 'unique-request-identity'}});
 return {root,document,window,...window.EvStationBlocks};}
const tick=()=>new Promise(resolve=>setImmediate(resolve));
const submit=form=>form.onsubmit({preventDefault(){}});
function input(form,name){return find(form,n=>n.name===name)[0];}
function button(ui,label){return find(ui.root,n=>n.tag==='button'&&n.textContent===label)[0];}
test('public blocks are plain text and preserve unknown live status in both languages', () => {
 const row = {
   scope: 'STATION_WIDE_OPERATOR_POLICY', physical_availability_verified: false,
   starts_at: '2026-11-17T09:00:00Z', ends_at: '2026-11-17T10:00:00Z',
   reason_en: '<script>untrusted</script>', reason_ar: 'صيانة',
 };
 for (const [arabic, text] of [[false, /live charger status unknown.*<script>untrusted/], [true, /حالة الشاحن المباشرة غير معروفة.*صيانة/]]) {
   const ui = fixture(arabic);
   ui.show(ui.root, [row, null, {...row, scope: 'OTHER'}, {...row, reason_en: null}, {...row, physical_availability_verified: true}]);
   assert.match(ui.root.textContent, text);
   assert.equal(ui.root.children.length, 1);
   assert.equal(find(ui.root, node => node.tag === 'script').length, 0);
 }
});
test('block windows render localized UTC and hide malformed timestamps', () => {
 for (const language of ['en', 'ar']) {
  const ui = fixture(language === 'ar');
  const starts = '2026-11-17T13:00:00+04:00';
  const ends = '2026-02-30T10:00:00Z';
  ui.show(ui.root, [{
   scope: 'STATION_WIDE_OPERATOR_POLICY', physical_availability_verified: false,
   starts_at: starts, ends_at: ends, reason_en: 'Maintenance', reason_ar: 'صيانة',
  }]);
  assert.ok(ui.root.textContent.includes(ui.window.EvStationTime.serverEventTime('2026-11-17T09:00:00Z', language)));
  assert.ok(ui.root.textContent.includes(language === 'ar' ? 'وقت الحدث غير متاح' : 'Event time unavailable'));
  assert.ok(!ui.root.textContent.includes(starts));
  assert.ok(!ui.root.textContent.includes(ends));
 }
});

test('initial block read announces loading and unavailable states', async () => {
 const ui = fixture();
 let rejectRead;
 ui.mount(ui.root, {stationId:7, current:()=>true,
   api:()=>new Promise((_, reject)=>rejectRead=reject)});
 assert.equal(ui.root.children[0].role, 'status');
 assert.equal(ui.root.textContent, 'Loading station blocks…');
 rejectRead(Error('unavailable'));
 await tick();
 assert.equal(ui.root.children[0].role, 'status');
 assert.match(ui.root.textContent, /Station blocks are unavailable/);
});

test('uncertain publication retries the same frozen station request; refresh only reads',async()=>{
 const ui=fixture(),calls=[];let writes=0;
 ui.mount(ui.root,{stationId:7,current:()=>true,api:async(path,method,body)=>{calls.push({path,method,body});if(method){if(++writes===1)throw Error('uncertain');return {...body,station_id:7,id:'11111111-1111-4111-8111-111111111111',revision:1,scope:'STATION_WIDE_OPERATOR_POLICY',cancelled:false,physical_availability_verified:false}}return {station_id:7,data:[]}}});await tick();
 let form=find(ui.root,n=>n.tag==='form')[0];for(const name of ['starts_at','ends_at','reason_en','reason_ar'])input(form,name).value=({starts_at:'2026-11-24T09:00:00Z',ends_at:'2026-11-24T10:00:00Z'})[name]||name;
 submit(form);await tick();input(form,'reason_en').value='changed-after-send';const detached=form;form=find(ui.root,n=>n.tag==='form')[0];submit(form);await tick();
 const requests=calls.filter(c=>c.method);assert.equal(requests.length,2);assert.equal(requests[0].body.idempotency_key,requests[1].body.idempotency_key);assert.equal(requests[1].body.reason_en,'reason_en');assert.ok(requests.every(c=>c.path==='stations/7/availability-blocks'));
 submit(detached);await tick();assert.equal(calls.filter(c=>c.method).length,2);const before=requests.length;button(ui,'Refresh station blocks').onclick();await tick();assert.equal(calls.filter(c=>c.method).length,before);
});
test('stale selection cannot render or publish from detached closures',async()=>{
 const ui=fixture();let finish,current=true,writes=0;
 ui.mount(ui.root,{stationId:7,current:()=>current,api:()=>new Promise(resolve=>finish=resolve)});current=false;finish({station_id:7,data:[]});await tick();assert.equal(ui.root.textContent,"Loading station blocks…");
 current=true;ui.mount(ui.root,{stationId:8,current:()=>current,api:async(path,method)=>{if(method)writes++;return {station_id:8,data:[]}}});await tick();const form=find(ui.root,n=>n.tag==='form')[0];current=false;submit(form);await tick();assert.equal(writes,0);
});

test('invalid station policy rows never create an operator cancellation target',async()=>{
 const ui=fixture(),calls=[];
 ui.mount(ui.root,{stationId:7,current:()=>true,api:async(path,method)=>{
  calls.push([path,method]);
  return {station_id:7,data:[{
   station_id:7,id:'wrong-source',scope:'PHYSICAL_AVAILABLE',
   cancelled:false,physical_availability_verified:true,revision:1,
   starts_at:'2026-11-24T09:00:00Z',ends_at:'2026-11-24T10:00:00Z',
   reason_en:'UNTRUSTED',reason_ar:'UNTRUSTED'
  }]};
 }});
 await tick();
 assert.equal(button(ui,'Cancel this block'),undefined);
 assert.match(ui.root.textContent,/Station blocks are unavailable/);
 assert.doesNotMatch(ui.root.textContent,/UNTRUSTED/);
 assert.equal(calls.filter(row=>row[1]==='POST').length,0);
});

test('failed authoritative refresh revokes previous cancellation actions',async()=>{
 const ui=fixture();let reads=0,writes=0;
 const block={station_id:7,id:'11111111-1111-4111-8111-111111111111',
  scope:'STATION_WIDE_OPERATOR_POLICY',physical_availability_verified:false,
  cancelled:false,revision:1,starts_at:'2026-11-24T09:00:00Z',
  ends_at:'2026-11-24T10:00:00Z',
  reason_en:'Scheduled',reason_ar:'مجدولة'};
 ui.mount(ui.root,{stationId:7,current:()=>true,api:async(path,method)=>{
  if(method==='POST'){writes++;return {station_id:7,id:'unsafe'};}
  if(++reads===1)return {station_id:7,data:[block]};
  throw Error('PRIVATE_SOURCE_SECRET');
 }});
 await tick();
 assert.ok(button(ui,'Cancel this block'));
 button(ui,'Refresh station blocks').onclick();
 await tick();
 assert.equal(button(ui,'Cancel this block'),undefined);
 assert.doesNotMatch(ui.root.textContent,/PRIVATE_SOURCE_SECRET/);
 assert.match(ui.root.textContent,/Action not confirmed/);
 assert.equal(writes,0);
});

test('malformed publish receipt preserves frozen retry and does not read success state',async()=>{
 const ui=fixture(),calls=[];let writes=0;
 ui.mount(ui.root,{stationId:7,current:()=>true,api:async(path,method,body)=>{
  calls.push({path,method,body});
  if(!method)return {station_id:7,data:[]};
  writes++;
  return {...body,station_id:7,id:'11111111-1111-4111-8111-111111111111',
    revision:1,scope:'STATION_WIDE_OPERATOR_POLICY',cancelled:false,
    physical_availability_verified:writes===1};
 }});
 await tick();
 let form=find(ui.root,n=>n.tag==='form')[0];
 for(const name of ['starts_at','ends_at','reason_en','reason_ar'])input(form,name).value=({starts_at:'2026-11-24T09:00:00Z',ends_at:'2026-11-24T10:00:00Z'})[name]||name;
 submit(form);await tick();
 assert.ok(button(ui,'Retry same block request'));
 assert.equal(calls.filter(c=>!c.method).length,1);
 form=find(ui.root,n=>n.tag==='form')[0];submit(form);await tick();
 const sent=calls.filter(c=>c.method);
 assert.equal(sent.length,2);assert.deepEqual(sent[0].body,sent[1].body);
 assert.equal(calls.filter(c=>!c.method).length,2);
 assert.ok(button(ui,'Publish station block'));
});
test('mismatched cancellation receipt clears stale cancel grant without accepting success',async()=>{
 const ui=fixture();let reads=0,writes=0;
 const block={station_id:7,id:'11111111-1111-4111-8111-111111111111',
  scope:'STATION_WIDE_OPERATOR_POLICY',physical_availability_verified:false,
  cancelled:false,revision:1,starts_at:'2026-11-24T09:00:00Z',
  ends_at:'2026-11-24T10:00:00Z',reason_en:'Scheduled',reason_ar:'مجدولة'};
 ui.mount(ui.root,{stationId:7,current:()=>true,api:async(path,method)=>{
  if(method){writes++;return {...block,id:'22222222-2222-4222-8222-222222222222',cancelled:true,revision:2};}
  reads++;return {station_id:7,data:[block]};
 }});
 await tick();button(ui,'Cancel this block').onclick();await tick();
 assert.equal(writes,1);assert.equal(reads,1);
 assert.equal(button(ui,'Cancel this block'),undefined);
 assert.match(ui.root.textContent,/Action not confirmed/);
});

for (const action of ['publish', 'cancel']) {
 test(`confirmed ${action} is retained if the subsequent authoritative list read fails`, async () => {
  const ui = fixture();
  const block = {station_id:7,id:'11111111-1111-4111-8111-111111111111',
   scope:'STATION_WIDE_OPERATOR_POLICY',physical_availability_verified:false,
   cancelled:false,revision:1,starts_at:'2026-11-24T09:00:00Z',
   ends_at:'2026-11-24T10:00:00Z',reason_en:'Scheduled',reason_ar:'مجدولة'};
  let reads = 0, writes = 0;
  ui.mount(ui.root, {stationId:7,current:()=>true,api:async(path,method)=>{
   if(method === 'POST'){
    writes++;
    return action === 'publish' ? block : {...block,cancelled:true,revision:2};
   }
   if(++reads === 2) throw Error('PRIVATE_SOURCE_ERROR');
   return {station_id:7,data:reads === 1 && action === 'cancel' ? [block] : []};
  }});
  await tick();
  if (action === 'publish') {
   const form = find(ui.root,n=>n.tag==='form')[0];
   for (const name of ['starts_at','ends_at','reason_en','reason_ar']) input(form,name).value=block[name];
   submit(form);
  } else {
   button(ui,'Cancel this block').onclick();
  }
  await tick();
  assert.match(ui.root.textContent, action === 'publish' ? /Station block published/ : /Station block cancelled/);
  assert.match(ui.root.textContent, /block list is unavailable/);
  assert.doesNotMatch(ui.root.textContent, /Action not confirmed|PRIVATE_SOURCE_ERROR/);
  assert.equal(button(ui,'Retry same block request'),undefined);
  assert.equal(button(ui,'Cancel this block'),undefined);
  button(ui,'Refresh station blocks').onclick();
  await tick();
  assert.equal(reads,3);
  assert.equal(writes,1);
 });
}

test('station block fields and draft survive live Admin language policy changes', async () => {
 const {chromium} = require('playwright');
 const browser = await chromium.launch({
  executablePath: process.env.EV_CHROMIUM_PATH || undefined,
  args: ['--no-sandbox'],
 });
 try {
  const page = await browser.newPage();
  const scripts = ['locale-data.js', 'language-activation.js', 'locale.js', 'station-time.js', 'station-availability-blocks.js'];
  let languagePolicy = {default_language:'en', enabled_languages:['en'], revision:1};
  await page.route('https://station-policy.example.test/**', route => {
   const path = new URL(route.request().url()).pathname;
   if (path === '/api/regions') return route.fulfill({json:languagePolicy});
   if (scripts.includes(path.slice(1))) {
    return route.fulfill({contentType:'text/javascript', body:fs.readFileSync('services/business-api/public' + path, 'utf8')});
   }
   return route.fulfill({
    contentType:'text/html',
    body:'<!doctype html><html lang="en"><head><meta charset="utf-8">' +
      scripts.map(script => '<script defer src="/' + script + '"></script>').join('') +
      '</head><body><section id="blocks"></section></body></html>',
   });
  });
  await page.addInitScript(() => localStorage.setItem('creabiz.locale', 'ar'));
  await page.goto('https://station-policy.example.test/');
  await page.evaluate(async () => {
   await EvLocale.refreshLanguages();
   window.blockCalls = [];
   EvStationBlocks.mount(document.querySelector('#blocks'), {
    stationId:7, current:() => true, initialRows:[],
    api:async (path, method, body) => {
     window.blockCalls.push({path, method, body});
     if (!method) return {station_id:7, data:[]};
     return {
      ...body, station_id:7, id:'11111111-1111-4111-8111-111111111111',
      revision:1, scope:'STATION_WIDE_OPERATOR_POLICY', cancelled:false,
      physical_availability_verified:false,
     };
    },
   });
  });
  const fields = [
   ['Start (UTC, YYYY-MM-DDTHH:mm:ssZ)', 'البداية (UTC، YYYY-MM-DDTHH:mm:ssZ)', 'starts_at', '2026-11-24T09:00:00Z'],
   ['End (UTC, YYYY-MM-DDTHH:mm:ssZ)', 'النهاية (UTC، YYYY-MM-DDTHH:mm:ssZ)', 'ends_at', '2026-11-24T10:00:00Z'],
   ['Public reason (English)', 'السبب المنشور (بالإنجليزية)', 'reason_en', 'Scheduled maintenance'],
   ['Public reason (Arabic)', 'السبب المنشور (بالعربية)', 'reason_ar', 'صيانة مجدولة'],
  ];
  assert.equal(await page.locator('html').getAttribute('lang'), 'en');
  for (const [en,,, value] of fields) await page.getByLabel(en, {exact:true}).fill(value);

  languagePolicy = {default_language:'en', enabled_languages:['en','ar'], revision:2};
  await page.evaluate(() => EvLocale.refreshLanguages());
  assert.equal(await page.locator('html').getAttribute('dir'), 'rtl');
  for (const [,ar,, value] of fields) {
   const field = page.getByLabel(ar, {exact:true});
   assert.equal(await field.count(), 1, 'Arabic activation keeps the associated input');
   assert.equal(await field.inputValue(), value);
  }

  languagePolicy = {default_language:'en', enabled_languages:['en'], revision:3};
  await page.evaluate(() => EvLocale.refreshLanguages());
  assert.equal(await page.locator('html').getAttribute('dir'), 'ltr');
  for (const [en,,, value] of fields) assert.equal(await page.getByLabel(en, {exact:true}).inputValue(), value);
  assert.deepEqual(await page.evaluate(() => window.blockCalls), []);

  await page.getByRole('button', {name:'Publish station block', exact:true}).click();
  await page.getByRole('status').filter({hasText:'Station block published.'}).waitFor();
  const [write, read] = await page.evaluate(() => window.blockCalls);
  assert.equal(write.path, 'stations/7/availability-blocks');
  assert.equal(write.method, 'POST');
  assert.match(write.body.idempotency_key, /^[0-9a-f-]{36}$/);
  for (const [,, key, value] of fields) assert.equal(write.body[key], value);
  assert.deepEqual(read, {path:write.path, method:undefined, body:undefined});
  assert.equal(await page.evaluate(() => window.blockCalls.length), 2);
 } finally {
  await browser.close();
 }
});
