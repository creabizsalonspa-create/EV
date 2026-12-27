const {chromium}=require('playwright'),assert=require('node:assert/strict');
async function verifyRoamingPollingScope() {
 const publicRoot = document.createElement('section');
 const privateRoot = document.createElement('section');
 document.body.append(publicRoot, privateRoot);
 let actor = {id:1,role:'vendor'};
 let finishWrite, finishRead, readSignal;
 const writes = [];
 let reads = 0, holdRead = false;
 const page = data => ({data,current_page:1,last_page:1,total:data.length});
 const plan = {
  configured:true, read_only_polling:true, billing_authority:false, remote_control:false,
  intervals:[60], history:{current_page:1,last_page:1,data:[]},
  plans:[{module:'locations',revision:'9007199254740993',interval_minutes:60,
   enabled:false,consent_current:false,negotiated:true,running:false}],
 };
 const api = async (path, method, body, signal) => {
  if (path.startsWith('ocpi/providers?')) return page([{id:7,name:'Fixture partner',authorized:true}]);
  if (path.startsWith('roaming/locations?')) return page([]);
  if (!path.startsWith('ocpi/providers/7/sync-plans')) throw Error('Unexpected fixture request');
  if (method === 'PUT') {
   writes.push({body,signal});
   return new Promise(resolve => { finishWrite = resolve; });
  }
  reads++;
  if (!holdRead) return plan;
  readSignal = signal;
  return new Promise(resolve => { finishRead = resolve; });
 };
 const workspace = window.createRoamingWorkspace({
  publicRoot, privateRoot, api, actor:() => actor, notice:error => { throw error; },
  ui:(tag, label) => Object.assign(document.createElement(tag), {textContent:label}),
 });
 const button = label => [...privateRoot.querySelectorAll('button')].find(el => el.textContent === label);
 const open = () => button('Scheduled partner synchronization').onclick();
 const refresh = () => button('Refresh').onclick();
 function submit() {
  const detail = privateRoot.querySelector('[data-roaming-detail]');
  detail.querySelector('input[type=checkbox]').click();
  return detail.querySelector('article button').onclick();
 }

 await workspace.setActor();
 await open();
 const write = submit();
 await refresh();
 const survivesRefresh = writes[0].signal?.aborted === false;
 finishWrite();
 await write;

 holdRead = true;
 const read = open();
 await refresh();
 const readRetired = readSignal?.aborted === true;
 finishRead(plan);
 await read;

 holdRead = false;
 await open();
 const nextWrite = submit();
 actor = {id:2,role:'customer'};
 await workspace.setActor();
 const ownerRetired = writes[1].signal?.aborted === true;
 finishWrite();
 await nextWrite;
 const noPrivateRows = privateRoot.hidden && !privateRoot.textContent;
 workspace.clear();
 publicRoot.remove();
 privateRoot.remove();
 return {survivesRefresh, readRetired, ownerRetired, noPrivateRows, reads, writes:writes.map(x => x.body)};
}

(async()=>{
 const browser=await chromium.launch({headless:true,executablePath:process.env.EV_CHROMIUM_PATH||undefined,args:['--no-sandbox']});
 try {for(const ar of [false,true]){
  const page=await browser.newPage();await page.setContent('<html lang="en"><body><main id="host"></main></body></html>');
  await page.evaluate(savedArabic => {
   window.EV_MESSAGES={};
   window.policy={default_language:'en',enabled_languages:['en','ar'],revision:2};
   Object.defineProperty(window, 'localStorage', {value:{getItem:()=>savedArabic?'ar':'en'}});
   window.fetch=async path=>{
    if(path!=='/api/regions?include=languages')throw Error('Unexpected language request');
    return {ok:true,json:async()=>window.policy};
   };
  }, ar);
  for(const script of ['language-activation.js','locale.js','station-time.js','ocpi-sync-plans.js']){
   await page.addScriptTag({path:'services/business-api/public/'+script});
  }
  await page.evaluate(()=>window.EvLocale.refreshLanguages());
  await page.evaluate(async()=>{
   window.writes=[];window.reads=[];window.failRead=false;window.invalidSnapshot=null;window.enabled=false;window.active=true;
   const api=async(path,method='GET',body)=>{
    if(method==='PUT'){window.writes.push({path,body});window.enabled=body.enabled;throw Error('PRIVATE PARTNER RESPONSE');}
    const pageNumber=Number(path.split('?page=')[1]);window.reads.push(pageNumber);
    if(window.failRead){window.failRead=false;throw Error('PRIVATE POLLING READ ERROR');}
    const snapshot = {catalog_health:{state:'attention',checked_at:'2026-11-15T12:00:00.000000Z',max_age_seconds:86400,published_count:6,within_policy_count:1,stale_count:3,unknown_age_count:2,future_clock_count:2,evidence:'PARTNER_CATALOG_TIMESTAMPS_ONLY',physical_availability_verified:false,remote_control:false,billing_authority:false},configured:true,read_only_polling:true,billing_authority:false,remote_control:false,intervals:[15,60],plans:[{module:'locations',enabled:window.enabled,consent_current:window.enabled,revision:'9007199254740993',interval_minutes:60,negotiated:true,running:false,next_run_at:'2026-11-15 13:00:00'}],history:{data:[{module:'locations',state:'failed',started_at:'<img src=x onerror=alert(1)>',result_code:'poll_requires_review'},{module:'locations',state:'completed',started_at:'2026-11-15T15:45:00+04:00',counts:{created:1,updated:2,duplicate:3,stale:4}}],current_page:pageNumber,last_page:2}};
    snapshot.plans[0].stopped_reason='toString';
    Object.assign(snapshot.history.data[0], {module:'toString',state:'toString'});
    if(window.invalidSnapshot==='duplicate')snapshot.plans.push({...snapshot.plans[0]});
    if(window.invalidSnapshot==='interval')snapshot.plans[0].interval_minutes=999;
    if(window.invalidSnapshot==='page')snapshot.history.current_page=pageNumber+1;
    return snapshot;
   };
   await window.EvOcpiSyncPlans.open({host:document.querySelector('#host'),providerId:7,api,current:()=>window.active});
  });
  assert.match(await page.locator('[data-catalog-health]').textContent(),ar?/ساعات مستقبلية 2/:/future clocks 2/);
  for(const [source, iso] of [
   ['2026-11-15 13:00:00','2026-11-15T13:00:00.000Z'],
   ['2026-11-15T15:45:00+04:00','2026-11-15T11:45:00.000Z'],
   ['2026-11-15T12:00:00.000000Z','2026-11-15T12:00:00.000Z'],
  ]){
   const clock=page.locator(`time[datetime="${iso}"]`);
   assert.equal(await clock.textContent(),await page.evaluate(value=>window.EvStationTime.serverEventTime(value,document.documentElement.lang),source));
  }
  assert.equal(await page.locator('time:not([datetime])').textContent(),ar?'وقت الحدث غير متاح':'Event time unavailable');
  assert.equal(await page.getByText(ar?'تلزم المراجعة':'Review required',{exact:true}).count(),2);
  assert.equal(await page.getByText('toString',{exact:true}).count(),0);
  assert.equal(await page.getByRole('combobox',{name:ar?'فاصل القراءة بالدقائق':'Polling interval in minutes',exact:true}).count(),1);
  assert.equal(await page.getByText('<img src=x onerror=alert(1)>',{exact:false}).count(),0);
  if(ar){
   const consent=page.getByRole('checkbox');
   await consent.check();
   await page.evaluate(async()=>{
    window.policy={default_language:'en',enabled_languages:['en'],revision:3};
    await window.EvLocale.refreshLanguages();
   });
   assert.equal(await page.locator('html').getAttribute('lang'),'en');
   assert.equal(await page.getByRole('heading',{name:'Scheduled partner synchronization',exact:true}).count(),1);
   assert.equal(await page.getByRole('combobox',{name:'Polling interval in minutes',exact:true}).count(),1);
   assert.equal(await page.getByText('Review required',{exact:true}).count(),2);
   assert.equal(await page.locator('select option[value="60"]').textContent(),'60 minutes');
   assert.match(await page.locator('time[datetime="2026-11-15T11:45:00.000Z"]').textContent(),/Nov/);
   assert.deepEqual(await page.evaluate(()=>({reads:window.reads,writes:window.writes})),{reads:[1],writes:[]});
   assert.equal(await consent.isChecked(),true);
   await page.evaluate(async()=>{
    window.policy={default_language:'en',enabled_languages:['en','ar'],revision:4};
    await window.EvLocale.refreshLanguages();
   });
   assert.equal(await page.locator('html').getAttribute('lang'),'ar');
   assert.equal(await page.getByRole('heading',{name:'مزامنة الشريك المجدولة',exact:true}).count(),1);
   await consent.uncheck();
  }
  const save=page.getByRole('button',{name:ar?'تفعيل القراءة المراجعة':'Enable reviewed polling',exact:true});assert.equal(await save.isDisabled(),true);assert.equal(await page.locator('img').count(),0);
  await page.getByRole('checkbox').check();await page.getByRole('combobox').selectOption('15');assert.equal(await save.isDisabled(),true);
  // Browser form restoration can change a selection without dispatching change.
  await page.getByRole('checkbox').check();
  await page.getByRole('combobox').evaluate(select=>select.value='60');
  await save.click();
  assert.equal(await page.evaluate(()=>window.writes.length),0);
  assert.equal(await save.isDisabled(),true);
  assert.equal(await page.getByRole('checkbox').isChecked(),false);
  await page.getByRole('combobox').selectOption('15');
  await page.getByRole('checkbox').check();await save.click();
  const refresh=page.getByRole('button',{name:ar?'تحديث':'Refresh',exact:true});await refresh.waitFor();
  assert.deepEqual(await page.evaluate(()=>window.writes),[{path:'ocpi/providers/7/sync-plans/locations',body:{enabled:true,confirmed:true,interval_minutes:15,expected_revision:'9007199254740993'}}]);
  assert.equal(await page.getByText('PRIVATE PARTNER RESPONSE').count(),0);await refresh.click();
  const disable=page.getByRole('button',{name:ar?'تعطيل قراءة الوحدة':'Disable module polling',exact:true});await disable.waitFor();assert.equal(await page.evaluate(()=>window.writes.length),1);
  await disable.evaluate(button=>{window.detachedDisable=button.onclick;});
  await page.evaluate(()=>window.failRead=true);
  await page.getByRole('button',{name:ar?'التالي':'Next',exact:true}).click();
  await page.getByText(ar?'خطط القراءة غير متاحة. حدّث للمحاولة مرة أخرى.':'Polling plans unavailable. Refresh to try again.',{exact:true}).waitFor();
  assert.equal(await disable.count(),0);
  await page.evaluate(()=>window.detachedDisable());
  assert.equal(await page.evaluate(()=>window.writes.length),1);
  assert.equal(await page.getByText('PRIVATE POLLING READ ERROR').count(),0);
  await refresh.click();
  await page.getByRole('button',{name:ar?'السابق':'Previous',exact:true}).waitFor();
  assert.deepEqual(await page.evaluate(()=>window.reads),[1,1,2,2]);
  await page.getByRole('checkbox').check();
  await page.evaluate(() => {
    Object.defineProperty(document, 'hidden', {configurable:true, value:true});
    document.dispatchEvent(new Event('visibilitychange'));
  });
  assert.equal(await page.locator('#host').textContent(), '');
  await page.evaluate(() => {
    delete document.hidden;
    document.dispatchEvent(new Event('visibilitychange'));
  });
  await refresh.waitFor({timeout:2000});
  assert.equal(await disable.count(), 0);
  assert.equal(await page.locator('[data-catalog-health]').count(), 0);
  assert.deepEqual(await page.evaluate(() => window.reads), [1,1,2,2]);
  await refresh.click();
  await disable.waitFor();
  assert.equal(await page.getByRole('checkbox').isChecked(), false);
  assert.deepEqual(await page.evaluate(() => window.reads), [1,1,2,2,1]);
  for (const invalid of ['duplicate', 'interval', 'page']) {
   await page.evaluate(value=>window.invalidSnapshot=value,invalid);
   await refresh.click();
   await page.getByText(ar?'خطط القراءة غير متاحة. حدّث للمحاولة مرة أخرى.':'Polling plans unavailable. Refresh to try again.',{exact:true}).waitFor();
   assert.equal(await disable.count(),0);
   assert.equal(await save.count(),0);
   assert.equal(await page.locator('[data-catalog-health]').count(),0);
   assert.equal(await page.evaluate(()=>window.writes.length),1);
   await page.evaluate(()=>window.invalidSnapshot=null);
   await refresh.click();
   await disable.waitFor();
  }
  await page.evaluate(()=>window.active=false);await disable.click();assert.equal(await page.evaluate(()=>window.writes.length),1);
  const retirement = await page.evaluate(async () => {
   const host = document.createElement('div');
   document.body.append(host);
   const owner = new AbortController();
   let firstSignal, secondSignal, finish;
   const first = window.EvOcpiSyncPlans.open({
    host, providerId: 7, current: () => true, signal: owner.signal,
    api: (path, method, data, signal) => {
     firstSignal = signal;
     return new Promise(resolve => { finish = resolve; });
    },
   });
   await window.EvOcpiSyncPlans.open({
    host, providerId: 7, current: () => true, signal: owner.signal,
    api: async (path, method, data, signal) => {
     secondSignal = signal;
     throw Error('Fixture only');
    },
   });
   finish(null);
   await first;
   const afterReplacement = firstSignal?.aborted === true && secondSignal?.aborted === false;
   const currentRoot = host.firstChild;
   owner.abort();
   return {afterReplacement, afterOwnerAbort: secondSignal?.aborted === true, retiredText: currentRoot.textContent};
  });
  assert.deepEqual(retirement, {afterReplacement:true,afterOwnerAbort:true,retiredText:''});
  const submitted = await page.evaluate(async () => {
   const host = document.createElement('div');
   document.body.append(host);
   const owner = new AbortController();
   let finishWrite, writeSignal, reads = 0;
   const writes = [];
   const snapshot = {
    configured:true, read_only_polling:true, billing_authority:false, remote_control:false,
    intervals:[60], history:{current_page:1,last_page:1,data:[]},
    plans:[{module:'locations', revision:'9007199254740993', interval_minutes:60,
     enabled:false, consent_current:false, negotiated:true, running:false}],
   };
   const api = async (_path, method, body, signal) => {
    if (method !== 'PUT') { reads++; return snapshot; }
    writes.push(body);
    writeSignal = signal;
    return new Promise(resolve => { finishWrite = resolve; });
   };
   const open = () => window.EvOcpiSyncPlans.open({
    host, providerId:7, api, current:() => true, signal:owner.signal,
   });
   await open();
   host.querySelector('input[type=checkbox]').click();
   const submitting = host.querySelector('article button').onclick();
   await open();
   const stillAcknowledged = writeSignal === owner.signal && !writeSignal.aborted;
   finishWrite();
   await submitting;
   owner.abort();
   return {stillAcknowledged, reads, writes};
  });
  assert.deepEqual(submitted, {
   stillAcknowledged:true, reads:2,
   writes:[{enabled:true,confirmed:true,interval_minutes:60,expected_revision:'9007199254740993'}],
  });
  await page.addScriptTag({path:'services/business-api/public/roaming.js'});
  const roaming = await page.evaluate(verifyRoamingPollingScope);
  const expectedWrite = {enabled:true,confirmed:true,interval_minutes:60,expected_revision:'9007199254740993'};
  assert.deepEqual(roaming, {
   survivesRefresh:true,readRetired:true,ownerRetired:true,noPrivateRows:true,
   reads:3,writes:[expectedWrite,expectedWrite],
  });
  await page.close();
 }
 console.log('PASS scheduled OCPI live language policy, localized UTC receipts, EN/AR consent, interval reset, exact revision, safe rendering, unknown response, page recovery, snapshot integrity, detached controls and account fence');
 }finally{await browser.close();}
})().catch(error=>{console.error(error);process.exitCode=1;});
