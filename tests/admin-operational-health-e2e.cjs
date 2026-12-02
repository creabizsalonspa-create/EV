'use strict';
const{execFileSync}=require('node:child_process'),{randomBytes}=require('node:crypto'),assert=require('node:assert/strict'),{chromium}=require('playwright');
const{BusinessClient}=require('./helpers/business-client.cjs');let stage='fixture';
(async()=>{
 const run=randomBytes(4).toString('hex'),password=randomBytes(24).toString('hex')+'Aa9!';
 const f=JSON.parse(execFileSync(process.env.EV_TEST_PHP_RUNNER||'./scripts/php',['tests/Fixtures/operational-health.php',run,password],{encoding:'utf8'}));assert.equal(f.fixture_only,true);
 async function login(email){const c=new BusinessClient({base:process.env.EV_TEST_URL||"http://127.0.0.1:8000"});c.csrf=(await c.request('csrf')).token;await c.request('login','POST',{email,password});c.csrf=(await c.request('csrf')).token;return c;}
 stage='private-api';const c=await login(f.admin_email),snapshot=await c.request('admin/operational-health');assert.equal(snapshot.scope,'default_queue_and_scheduler_observations');assert.equal(snapshot.components.length,2);assert.equal(snapshot.job_success_verified,false);assert.equal(snapshot.charger_connectivity_verified,false);
 const browser=await chromium.launch({headless:true,executablePath:process.env.EV_CHROMIUM_PATH||undefined,args:['--no-sandbox']});
 try{
  const context=await browser.newContext({viewport:{width:390,height:844}});await context.addCookies([...c.cookies].map(([name,value])=>({name,value,url:c.base})));
  const page=await context.newPage(),errors=[];page.on('pageerror',e=>errors.push(e.name));stage='english-web';await page.goto(c.base);
  const root=page.locator('#admin-operational-health');await root.getByRole('button',{name:'Refresh process observations',exact:true}).click();await root.getByRole('heading',{name:'Scheduler process',exact:true}).waitFor();assert.equal(await root.locator('article').count(),2);
  assert((await root.textContent()).includes('does not prove successful jobs'));
  stage='stale-alert-preference';
  const preferencePath='admin/operational-health/alert-preference';
  const enabled=await c.request(preferencePath,'PUT',{enabled:true,expected_revision:snapshot.alert_preferences.revision});
  const disabled=await c.request(preferencePath,'PUT',{enabled:false,expected_revision:enabled.revision});
  const rejected=page.waitForResponse(response=>new URL(response.url()).pathname==='/api/'+preferencePath && response.request().method()==='PUT');
  await root.getByRole('button',{name:'Enable incident alerts',exact:true}).click();
  assert.equal((await rejected).status(),409);
  await root.getByRole('status').getByText(/Alert preference not confirmed/).waitFor();
  const current=await c.request('admin/operational-health');
  assert.equal(current.alert_preferences.enabled,false);
  assert.equal(current.alert_preferences.revision,disabled.revision);
  stage='historical-rollout-review';
  const regions=await c.request('regions');
  const country=['QO','QP','QQ','QR','QS','QT','QU','QV','QW','QX','QY','QZ']
    .find(code=>!regions.some(region=>region.country===code));
  assert(country,'A synthetic country code is required');
  const settings={currency:'AED',minor_units:2,timezone:'Asia/Dubai',tax_bps:0};
  const created=await c.request('regions/'+country,'PUT',{...settings,expected_revision:0});
  const reference='ROLLOUT-'+run;
  const review=await c.request('admin/regions/'+country+'/rollout','POST',{
    configuration_revision:created.configuration_revision,domain:'legal',decision:'reviewed',
    evidence_reference:reference,expected_review_id:null,
  });
  assert.equal(review.rollout_authorized,false);
  const revised=await c.request('regions/'+country,'PUT',{
    ...settings,tax_bps:1,expected_revision:created.configuration_revision,
  });
  assert.equal(revised.configuration_revision,created.configuration_revision+1);
  assert.equal(Number(revised.commerce_enabled),0);
  await page.reload();
  const reviewButton=page.getByRole('button',{name:'Review country rollout · '+country,exact:true});
  await reviewButton.click();
  const reviewPanel=reviewButton.locator('..');
  const legalHistory=reviewPanel.getByRole('button',{name:'Review history',exact:true}).first();
  await legalHistory.click();
  await reviewPanel.getByText('No review history',{exact:true}).waitFor();
  await reviewPanel.getByLabel('Configuration revision',{exact:true}).first().fill(String(created.configuration_revision));
  await legalHistory.click();
  await reviewPanel.getByRole('listitem').filter({hasText:reference}).waitFor();
  stage='arabic-web';await page.locator('#language').click();await root.getByRole('button',{name:'تحديث ملاحظات العمليات',exact:true}).click();await root.getByRole('heading',{name:'عملية الجدولة',exact:true}).waitFor();assert.equal(await root.locator('article').count(),2);assert.equal(await page.locator('html').getAttribute('dir'),'rtl');assert.deepEqual(errors,[]);
  stage='customer-isolation';const customer=await login(f.customer_email);await assert.rejects(customer.request('admin/operational-health'),/403/);
  await assert.rejects(customer.request('admin/regions/'+country+'/rollout/history?configuration_revision=1&domain=legal'),/403/);
  console.log('Actual Laravel/Admin EN/AR snapshots, stale preference rejection, historical regional review and customer denial passed.');
 }finally{await browser.close();}
})().catch(error=>{console.error(JSON.stringify({suite:'admin_operational_health',stage,error:error?.name==='TimeoutError'?'TimeoutError':'Error'}));process.exitCode=1;});
