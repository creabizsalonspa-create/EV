const {chromium}=require('playwright'),assert=require('node:assert/strict');
(async()=>{
 const browser=await chromium.launch({headless:true,executablePath:process.env.EV_CHROMIUM_PATH||undefined,args:['--no-sandbox']});
 try {for(const ar of [false,true]){
  const page=await browser.newPage();await page.setContent('<html><body><main id="host"></main></body></html>');
  await page.evaluate(language => { window.EvLanguages = {language, updateSelector() {}}; }, ar ? 'ar' : 'en');
  await page.addScriptTag({path:'services/business-api/public/locale-data.js'});
  await page.addScriptTag({path:'services/business-api/public/locale.js'});
  await page.addScriptTag({path:'services/business-api/public/ocpi-sync-plans.js'});
  await page.evaluate(async()=>{
   window.dispatchEvent(new Event('ev:language-activation'));
   window.writes=[];window.reads=[];window.failRead=false;window.invalidSnapshot=null;window.enabled=false;window.active=true;
   const api=async(path,method='GET',body)=>{
    if(method==='PUT'){window.writes.push({path,body});window.enabled=body.enabled;throw Error('PRIVATE PARTNER RESPONSE');}
    const pageNumber=Number(path.split('?page=')[1]);window.reads.push(pageNumber);
    if(window.failRead){window.failRead=false;throw Error('PRIVATE POLLING READ ERROR');}
    const snapshot = {catalog_health:{state:'attention',checked_at:'2026-11-15T12:00:00.000000Z',max_age_seconds:86400,published_count:6,within_policy_count:1,stale_count:3,unknown_age_count:2,future_clock_count:2,evidence:'PARTNER_CATALOG_TIMESTAMPS_ONLY',physical_availability_verified:false,remote_control:false,billing_authority:false},configured:true,read_only_polling:true,billing_authority:false,remote_control:false,intervals:[15,60],plans:[{module:'locations',enabled:window.enabled,consent_current:window.enabled,revision:'9007199254740993',interval_minutes:60,negotiated:true,running:false}],history:{data:[{module:'locations',state:'failed',started_at:'<img src=x onerror=alert(1)>',result_code:'poll_requires_review'}],current_page:pageNumber,last_page:2}};
    if(window.invalidSnapshot==='duplicate')snapshot.plans.push({...snapshot.plans[0]});
    if(window.invalidSnapshot==='interval')snapshot.plans[0].interval_minutes=999;
    if(window.invalidSnapshot==='page')snapshot.history.current_page=pageNumber+1;
    return snapshot;
   };
   await window.EvOcpiSyncPlans.open({host:document.querySelector('#host'),providerId:7,api,current:()=>window.active});
  });
  assert.match(await page.locator('[data-catalog-health]').textContent(),ar?/ساعات مستقبلية 2/:/future clocks 2/);
  const save=page.getByRole('button',{name:ar?'تفعيل القراءة المراجعة':'Enable reviewed polling',exact:true});assert.equal(await save.isDisabled(),true);assert.equal(await page.locator('img').count(),0);
  await page.getByRole('checkbox').check();await page.getByRole('combobox').selectOption('15');assert.equal(await save.isDisabled(),true);
  await page.getByRole('checkbox').check();
  const intervalControl = page.getByRole('combobox', {name: ar ? 'فاصل القراءة بالدقائق' : 'Polling interval in minutes',exact:true});
  const intervalIdentity = await intervalControl.elementHandle();
  const switchLanguage = language => page.evaluate(value => {
   window.EvLanguages.language = value;
   window.dispatchEvent(new Event('ev:language-activation'));
  }, language);
  await switchLanguage(ar ? 'en' : 'ar');
  assert.equal(await intervalIdentity.evaluate(select=>select.value),'15');
  assert.equal(await page.getByRole('combobox',{name: ar ? 'Polling interval in minutes' : 'فاصل القراءة بالدقائق',exact:true}).count(),1);
  assert.equal(await page.getByRole('option',{name:ar?'15 minutes':'15 دقيقة',exact:true}).count(),1);
  assert.equal(await page.getByRole('checkbox',{name:ar?'I approve this module and polling interval.':'أوافق على هذه الوحدة وفاصل القراءة.',exact:true}).isChecked(),true);
  assert.equal(await page.getByRole('button',{name:ar?'Enable reviewed polling':'تفعيل القراءة المراجعة',exact:true}).isDisabled(),false);
  assert.deepEqual(await page.evaluate(()=>[window.reads,window.writes]),[[1],[]]);
  await switchLanguage(ar ? 'ar' : 'en');
  await page.getByRole('checkbox').uncheck();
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
  await page.evaluate(()=>window.active=false);await disable.click();assert.equal(await page.evaluate(()=>window.writes.length),1);await page.close();
 }
 console.log('PASS scheduled OCPI EN/AR consent, interval reset, exact revision, safe rendering, unknown response, page recovery, snapshot integrity, detached controls and account fence');
 }finally{await browser.close();}
})().catch(error=>{console.error(error);process.exitCode=1;});
