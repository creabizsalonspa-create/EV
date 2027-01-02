const{chromium}=require('playwright'),assert=require('node:assert/strict');
(async()=>{const browser=await chromium.launch({headless:true,executablePath:process.env.EV_CHROMIUM_PATH||undefined,args:['--no-sandbox']});try{for(const ar of[false,true]){
 const page=await browser.newPage();await page.setContent(`<html lang="${ar?'ar':'en'}"><body><section id="host"></section></body></html>`);await page.addScriptTag({path:'services/business-api/public/partner-catalog-observations.js'});
 await page.evaluate(()=>{window.reads=[];window.alive=true;window.ages=label=>Object.fromEntries(['within_1_hour','within_24_hours','within_7_days','older_than_7_days','unknown','clock_ahead'].map(k=>[k,k===label?1:0]));window.report=module=>({scope:'stored_partner_catalog_observations',as_of:'2026-11-15T10:00:00.123456Z',record_limit:10000,module_filter:module,provider:{id:7,name:'<img src=x> private operator',authorized:false},modules:{...(module!=='tariffs'?{locations:{total:1,reported_age:ages('clock_ahead'),receipt_age:ages('within_1_hour'),stored_publish_true:1,stored_publish_false:0,stored_publish_unknown:0,coordinates_usable:1,coordinates_unknown_or_invalid:0,connector_list_present:1,connector_list_empty:0,connector_list_unknown:0,published_by_reported_market:{AE:1,US:0,CA:0,other_or_unknown:0},published_with_usable_coordinates_by_reported_market:{AE:1,US:0,CA:0,other_or_unknown:0}}}:{}),...(module!=='locations'?{tariffs:{total:1,reported_age:ages('older_than_7_days'),receipt_age:ages('within_1_hour'),current_version_retired:1}}:{})},market_classification:'PARTNER_REPORTED_LOCATION_COUNTRY_ONLY',coverage_exhaustive:false,receipt_refreshes_source_age:false,live_availability_verified:false,physical_charging_verified:false,remote_control:false,billing_authority:false});window.api=async path=>{reads.push(path);return report(new URL(path,'https://example.test').searchParams.get('module'));};EvPartnerCatalogObservations.open({host:document.querySelector('#host'),providerId:7,api,current:()=>alive});});
 const read=page.getByRole('button',{name:ar?'قراءة ملاحظات الكتالوج المخزنة':'Read stored catalog observations',exact:true});assert.equal(await page.evaluate(()=>reads.length),0);await read.click();await page.locator('article').nth(1).waitFor();assert.equal(await page.locator('img').count(),0);assert((await page.locator('#host').textContent()).includes(ar?'الساعة متقدمة':'Clock ahead'));assert((await page.locator('#host').textContent()).includes(ar?'تصريح الشريك ملغى':'Partner authorization is revoked'));assert((await page.locator('#host').textContent()).includes(ar?'كندا (موقع مبلّغ عنه من الشريك)':'Canada (partner-reported location)'));assert((await page.locator('#host').textContent()).includes(ar?'ليست تغطية الشبكة كاملة':'not full network coverage'));
 await page.evaluate(() => {
  window.publicLanguagePolicy={default_language:'en',enabled_languages:['en'],revision:1};
  window.fetch=async()=>new Response(JSON.stringify(publicLanguagePolicy),{headers:{'content-type':'application/json'}});
 });
 for(const script of ['locale-data.js','language-activation.js','locale.js']){
  await page.addScriptTag({path:'services/business-api/public/'+script});
 }
 await page.evaluate(async()=>{
  document.dispatchEvent(new Event('DOMContentLoaded'));
  await EvLocale.refreshLanguages();
 });
 const moduleSelector=page.getByRole('combobox',{name:'Catalog module',exact:true});
 assert.equal(await moduleSelector.count(),1,'English default retains the associated module selector');
 assert.equal(await moduleSelector.inputValue(),'all');
 assert.equal(await page.getByText('Clock ahead of snapshot: 1',{exact:true}).count(),1);
 assert.equal(await page.getByText('UAE (partner-reported location): 1',{exact:true}).count(),2);
 const clock=page.locator('time');
 assert.equal(await clock.getAttribute('datetime'),'2026-11-15T10:00:00.123456Z');
 assert.equal(await clock.getAttribute('dir'),'ltr');
 assert.equal(await clock.locator('..').textContent(),'Catalog snapshot time (UTC): 2026-11-15T10:00:00.123456Z');
 await page.evaluate(async()=>{
  publicLanguagePolicy={default_language:'en',enabled_languages:['en','ar'],revision:2};
  await EvLocale.refreshLanguages();
  EvLocale.set('ar');
 });
 const arabicSelector=page.getByRole('combobox',{name:'وحدة الكتالوج',exact:true});
 assert.equal(await page.locator('html').getAttribute('dir'),'rtl');
 assert.equal(await arabicSelector.inputValue(),'all');
 assert.equal(await page.getByText('الساعة متقدمة على اللقطة: 1',{exact:true}).count(),1);
 assert.equal(await page.getByText('الإمارات (موقع مبلّغ عنه من الشريك): 1',{exact:true}).count(),2);
 assert.equal(await clock.locator('..').textContent(),'وقت لقطة الكتالوج (UTC): 2026-11-15T10:00:00.123456Z');
 await page.evaluate(async()=>{
  publicLanguagePolicy={default_language:'en',enabled_languages:['en'],revision:3};
  await EvLocale.refreshLanguages();
 });
 assert.equal(await page.locator('html').getAttribute('lang'),'en');
 assert.equal(await page.getByText('Clock ahead of snapshot: 1',{exact:true}).count(),1);
 assert.equal(await moduleSelector.inputValue(),'all');
 assert.equal(await clock.locator('..').textContent(),'Catalog snapshot time (UTC): 2026-11-15T10:00:00.123456Z');
 assert.deepEqual(await page.evaluate(()=>reads),['ocpi/providers/7/catalog-observations?module=all']);
 if(ar){
  await page.evaluate(async()=>{
   publicLanguagePolicy={default_language:'en',enabled_languages:['en','ar'],revision:4};
   await EvLocale.refreshLanguages();
   EvLocale.set('ar');
  });
 }
 await page.locator('select').selectOption('tariffs');assert.equal(await page.locator('article').count(),0);await read.click();assert.equal(await page.locator('article').count(),1);assert.deepEqual(await page.evaluate(()=>reads),['ocpi/providers/7/catalog-observations?module=all','ocpi/providers/7/catalog-observations?module=tariffs']);
 await page.evaluate(()=>{const quality={scope:'stored_partner_catalog_quality_history',provider:{id:7,name:'<img src=x> source quality',authorized:true},period:'hour_utc',sample_limit:30,retention_hours:168,count:1,samples:[{observed_hour:'2026-11-23T10:00:00.000000Z',sampled_at:'2026-11-23T10:30:00.000000Z',state:'attention',max_age_seconds:3600,published_count:3,within_policy_count:1,stale_count:1,unknown_age_count:1,future_clock_count:0}],evidence:'STORED_PARTNER_CATALOG_TIMESTAMPS_ONLY',sample_completeness:'STORED_SYNC_AND_OPTIONAL_PERIODIC_SNAPSHOTS',source_covers_whole_network:false,live_availability_verified:false,physical_charging_verified:false,remote_control:false,billing_authority:false};window.qualityFixture=quality;EvPartnerCatalogObservations.open({host:document.querySelector('#host'),providerId:7,api:async path=>{reads.push(path);return path.includes('catalog-quality-history')?quality:report('all');},current:()=>alive});});
 const qualityButton=page.getByRole('button',{name:ar?'قراءة سجل جودة المصدر':'Read source quality history',exact:true});await qualityButton.click();await page.locator('article').first().waitFor();assert((await page.locator('#host').textContent()).includes(ar?'ليس توفراً حياً':'not live availability'));assert((await page.locator('#host').textContent()).includes(ar?'التقارير المنشورة: 3':'Stored published: 3'));assert.equal(await page.locator('img').count(),0);
 const sampled=ar?'وقت أخذ العينة (UTC): 2026-11-23T10:30:00.000000Z':'Sampled at (UTC): 2026-11-23T10:30:00.000000Z';
 const threshold=ar?'أقصى عمر مسجّل للتقرير: 3600 ثانية':'Recorded maximum report age: 3600 seconds';
 await page.getByText(sampled,{exact:true}).waitFor();
 const sourceClocks=page.locator('article time');
 const readSourceClocks=()=>sourceClocks.evaluateAll(nodes=>nodes.map(node=>[node.dateTime,node.dir,node.textContent]));
 const expectedSourceClocks=['2026-11-23T10:00:00.000000Z','2026-11-23T10:30:00.000000Z'].map(value=>[value,'ltr',value]);
 assert.deepEqual(await readSourceClocks(),expectedSourceClocks,'Quality evidence retains machine-readable, left-to-right source timestamps');
 const readsBeforeLanguageChange=await page.evaluate(()=>reads.length);
 await page.evaluate(async useArabic=>{
  publicLanguagePolicy={default_language:'en',enabled_languages:useArabic?['en','ar']:['en'],revision:5};
  await EvLocale.refreshLanguages();
  if(useArabic)EvLocale.set('ar');
 },!ar);
 assert.equal(await sourceClocks.nth(1).locator('..').textContent(),ar?'Sampled at (UTC): 2026-11-23T10:30:00.000000Z':'وقت أخذ العينة (UTC): 2026-11-23T10:30:00.000000Z');
 assert.deepEqual(await readSourceClocks(),expectedSourceClocks);
 assert.equal(await page.evaluate(()=>reads.length),readsBeforeLanguageChange,'Language changes do not repeat private quality reads');
 await page.evaluate(async useArabic=>{
  publicLanguagePolicy={default_language:'en',enabled_languages:useArabic?['en','ar']:['en'],revision:6};
  await EvLocale.refreshLanguages();
  if(useArabic)EvLocale.set('ar');
 },ar);
 await page.getByText(threshold,{exact:true}).waitFor();
 await page.getByText(ar?'بعض التقارير تحتاج إلى مراجعة العمر':'Some reports need an age review',{exact:true}).waitFor();
 await page.evaluate(()=>{
  window.unavailableQuality={...qualityFixture,samples:[{...qualityFixture.samples[0],state:'policy_unavailable',max_age_seconds:null,
   published_count:null,within_policy_count:null,stale_count:null,unknown_age_count:null,future_clock_count:null}]};
  EvPartnerCatalogObservations.open({host:document.querySelector('#host'),providerId:7,api:async()=>unavailableQuality,current:()=>alive});
 });
 await qualityButton.click();
 await page.getByText(ar?'لم تكن سياسة العمر متاحة':'No age policy was available',{exact:true}).waitFor();
 assert.equal(await page.getByText(threshold,{exact:true}).count(),0);
 await page.evaluate(()=>{
  EvPartnerCatalogObservations.open({host:document.querySelector('#host'),providerId:7,
   api:async()=>({...unavailableQuality,samples:[{...unavailableQuality.samples[0],max_age_seconds:3600}]}),current:()=>alive});
 });
 await qualityButton.click();
 await page.getByText(ar?'سجل جودة المصدر غير متاح. أعد القراءة يدوياً؛ لا تُعرض عينات جزئية.':'Quality history unavailable. Refresh explicitly; no partial samples are shown.',{exact:true}).waitFor();
 assert.equal(await page.locator('article').count(),0);
 await page.evaluate(()=>{EvPartnerCatalogObservations.open({host:document.querySelector('#host'),providerId:7,api:async()=>({...qualityFixture,physical_charging_verified:true}),current:()=>alive});});await qualityButton.click();assert.equal(await page.locator('article').count(),0,'Forged quality authority must not render any partial trends');
 await page.evaluate(()=>{EvPartnerCatalogObservations.open({host:document.querySelector('#host'),providerId:7,api:async()=>({...qualityFixture,samples:[{...qualityFixture.samples[0],unknown_age_count:9}]}),current:()=>alive});});await qualityButton.click();assert.equal(await page.locator('article').count(),0,'Contradictory quality counts must fail closed');
 await page.evaluate(()=>{EvPartnerCatalogObservations.open({host:document.querySelector('#host'),providerId:7,api:async()=>({...qualityFixture,samples:[{...qualityFixture.samples[0],sampled_at:'2026-02-30T10:30:00.000000Z'}]}),current:()=>alive});});await qualityButton.click();assert.equal(await page.locator('article').count(),0,'Rolled-over invalid UTC calendar date must not become source quality evidence');
 await page.evaluate(()=>{EvPartnerCatalogObservations.open({host:document.querySelector('#host'),providerId:7,api:async()=>({...report('all'),physical_charging_verified:true}),current:()=>true});});await read.click();assert.equal(await page.locator('article').count(),0);
 await page.evaluate(()=>{EvPartnerCatalogObservations.open({host:document.querySelector('#host'),providerId:7,api:async()=>{const forged=report('all');forged.modules.locations.published_by_reported_market.US=1;return forged;},current:()=>true});});await read.click();assert.equal(await page.locator('article').count(),0,'Contradictory country totals must fail closed');
 await page.evaluate(()=>{
  window.publishedCoordinatesMissing=false;
  EvPartnerCatalogObservations.open({host:document.querySelector('#host'),providerId:7,api:async()=>{
   const snapshot=report('all');
   const locations=snapshot.modules.locations;
   locations.published_with_usable_coordinates_by_reported_market.AE=0;
   if(publishedCoordinatesMissing){
    locations.coordinates_usable=0;
    locations.coordinates_unknown_or_invalid=1;
   }
   return snapshot;
  },current:()=>true});
 });
 await read.click();
 assert.equal(await page.locator('article, time').count(),0,'Published records cannot omit usable coordinates when all coordinates were usable');
 await page.evaluate(()=>{publishedCoordinatesMissing=true;});
 await read.click();
 assert.equal(await page.locator('article').count(),2,'A published report may legitimately have missing coordinates');
 await page.evaluate(()=>{
  window.snapshotReads=[];
  window.snapshotClock=report('all').as_of;
  EvPartnerCatalogObservations.open({host:document.querySelector('#host'),providerId:7,
   api:async(path,method)=>{snapshotReads.push([path,method]);return {...report('all'),as_of:snapshotClock};},current:()=>true});
 });
 await read.click();await clock.waitFor();assert.equal(await page.locator('article').count(),2);
 for(const malformed of ['2026-02-30T10:00:00.123456Z','2026-11-15T24:00:00.123456Z','2026-11-15T10:00:00.123456','2026-11-15T10:00:00.123456+00:00','2026-11-15T10:00:00.123456Z\n']){
  await page.evaluate(value=>{snapshotClock=value;},malformed);
  await read.click();
  assert.equal(await page.getByText(ar?'الملاحظات غير متاحة. تحقق من الصلاحية أو اختر وحدة واحدة ثم اقرأ مجدداً. لا تُعرض أعداد جزئية.':'Observations unavailable. Check access or select one module, then read again. No partial counts are shown.',{exact:true}).count(),1);
  assert.equal(await page.locator('article, time').count(),0,'Inconsistent snapshot clock cannot support displayed totals');
 }
 await page.evaluate(()=>{snapshotClock=report('all').as_of;});await read.click();await clock.waitFor();
 assert.deepEqual(await page.evaluate(()=>snapshotReads),Array.from({length:7},()=>['ocpi/providers/7/catalog-observations?module=all','GET']));
 await page.evaluate(()=>{const scale=value=>typeof value==='number'?value*6000:value&&typeof value==='object'?Object.fromEntries(Object.entries(value).map(([key,item])=>[key,scale(item)])):value;EvPartnerCatalogObservations.open({host:document.querySelector('#host'),providerId:7,api:async()=>({...report('all'),modules:scale(report('all').modules)}),current:()=>true});});await read.click();assert.equal(await page.locator('article').count(),0,'The report limit applies across both modules, not separately to each');
 const fencedReads=await page.evaluate(async()=>{
  const host=document.querySelector('#host');
  const calls=[], held=[];
  EvPartnerCatalogObservations.open({host,providerId:7,api:(path,method,body,signal)=>{
   calls.push({path,method,body,signal});
   return new Promise(resolve=>held.push(resolve));
  },current:()=>true});
  const [oldRead,oldQuality]=Array.from(host.querySelectorAll('button'),button=>button.onclick);
  const first=oldRead();
  const overlapping=[oldRead(),oldQuality()];
  const initially=calls.length;
  const cancelledDuringOverlap=calls[0].signal.aborted;

  EvPartnerCatalogObservations.open({host,providerId:8,api:async(path,method,body)=>{
   calls.push({path,method,body});
   const snapshot=report('all');
   return {...snapshot,provider:{...snapshot.provider,id:8,name:'Current provider'}};
  },current:()=>true});
  const stale=[oldRead(),oldQuality()];
  const now=host.querySelector('button').onclick();
  for(const resolve of held) resolve(report('all'));
  await Promise.all([first,...overlapping,...stale,now]);
  return {initially,cancelledDuringOverlap,retiredSignalAborted:calls[0].signal.aborted,
   paths:calls.map(({path,method,body})=>[path,method,body]),
   displayed:host.querySelector('h4')?.textContent};
 });
 assert.deepEqual(fencedReads,{initially:1,cancelledDuringOverlap:false,retiredSignalAborted:true,
  paths:[['ocpi/providers/7/catalog-observations?module=all','GET',undefined],
   ['ocpi/providers/8/catalog-observations?module=all','GET',undefined]],
  displayed:'Current provider'});
 await page.evaluate(()=>{EvPartnerCatalogObservations.open({host:document.querySelector('#host'),providerId:7,api:()=>new Promise(r=>window.resolve=r),current:()=>alive});});await read.click();await page.evaluate(()=>{alive=false;resolve(report('all'));});assert.equal(await page.locator('article').count(),0);await page.close();
 }console.log('PASS EN/AR private source market coverage, bounded counts, quality sample provenance, module filtering, safe text, forbidden authority and late-account fencing');}finally{await browser.close();}})().catch(e=>{console.error(e);process.exitCode=1;});
