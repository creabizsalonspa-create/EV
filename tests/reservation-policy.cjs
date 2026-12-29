'use strict';
require('./station-time.cjs');
const assert=require('node:assert/strict'),fs=require('node:fs'),vm=require('node:vm'),{test}=require('node:test');
class Element{constructor(tag){this.tag=tag;this.children=[];this.dataset={};this.textContent='';}append(...children){this.children.push(...children);}}
const terms={version:1,slot_minutes:30,arrival_before_minutes:15,unused_expiry_minutes:30,no_show_fee_minor:0,cancellation_fee_minor:0,cancellation_rule:'BEFORE_ADMITTED_OR_UNCERTAIN_START',occupancy_basis:'CANONICAL_LOGICAL_SESSION_ONLY',occupancy_enforcement:'START_ADMISSION',physical_occupancy_verified:false,unresolved_session_requires_reconciliation:true,automatic_stop:false,evidence:'SIMULATED_BUSINESS_POLICY'};
function fixture(ar=false){const window={},document={documentElement:{lang:ar?'ar':'en'},createElement:tag=>new Element(tag)};vm.runInNewContext(fs.readFileSync('services/business-api/public/reservation-policy.js','utf8'),{window,document});return window.EvReservationPolicy;}
test('unknown terms, fees and physical claims cannot be silently presented as the supported policy',()=>{
 const policy=fixture();assert.equal(policy.valid(terms),true);
 for(const changed of [{version:2},{no_show_fee_minor:500},{cancellation_fee_minor:1},{physical_occupancy_verified:true},{automatic_stop:true},{occupancy_enforcement:'BOOKING'}])assert.equal(policy.valid({...terms,...changed}),false);
 assert.equal(policy.valid(null),false);
});
test('both language summaries disclose zero penalties and unknown physical availability',()=>{
 for(const ar of [false,true]){const root=new Element('section'),policy=fixture(ar);policy.attach(root,terms);assert.equal(root.children.length,1);const [summary,detail]=root.children[0].children;
  assert.match(summary.textContent,ar?/دون رسوم/:/no cancellation\/no-show fee/);assert.match(detail.textContent,ar?/لا يضمن/:/does not guarantee/);assert.match(detail.textContent,ar?/بدء جلسة أخرى/:/starting another session/);
 }
 const root=new Element('section');fixture().attach(root,{...terms,version:99});assert.equal(root.children.length,0);
});

test('web and native terms accept legacy snapshots but reject contradictory price consent',()=>{
 for(const ar of [false,true]){
  const policy=fixture(ar),root=new Element('section');
  assert.equal(policy.valid(terms),true);
  assert.equal(policy.valid({...terms,price_acceptance_required:true}),true);
  policy.attach(root,{...terms,price_acceptance_required:true});
  assert.match(root.children[0].children[1].textContent,ar?/واقبلها صراحة/:/explicitly accept/);
  for(const bad of [false,null,1,'true']){
   const invalid={...terms,price_acceptance_required:bad};
   assert.equal(policy.valid(invalid),false);
   const blank=new Element('section');policy.attach(blank,invalid);
   assert.equal(blank.children.length,0);
  }
 }
});

test('rendered reservation mutation authority survives neither account replacement nor refresh',async()=>{
 const source=fs.readFileSync('services/business-api/public/platform.js','utf8');
 const begin=source.indexOf('async function bookings('),end=source.indexOf('async function simulations(',begin);
 assert.ok(begin>=0 && end>begin);
 class Row extends Element{
  constructor(tag){super(tag);this.isConnected=true;this.disabled=false;}
  setAttribute(){} removeAttribute(){}
  replaceChildren(...children){for(const child of this.children)child.detach();this.children=children;}
  detach(){this.isConnected=false;for(const child of this.children)child.detach();}
  addEventListener(name,fn){this['on'+name]=fn;}
 }
 function setup(overrides={}){
  const list=new Row('section'),status=new Row('p'),heading=new Row('h2'),calls=[],errors=[];
  const elements={'reservation-list':list,'reservation-status':status,'reservation-heading':heading};
  let finish,failRead=false,confirmHook=()=>true,priceHook=async()=>true;
  const context={reservationPage:1,reservationGeneration:0,reservationRequest:null,reservationOwner:null,reservationMutationOwners:new Map(),
   user:{id:1,role:'customer'},client:{sessionEpoch:1},AbortController,
   document:{visibilityState:'visible',documentElement:{lang:'en'},createElement:tag=>new Row(tag)},
   window:{EvStationTime:{displayStationTime:()=>null},EvReservationPolicy:{attach:()=>{}},
    EvPrechargePricing:{review:args=>priceHook(args)}},
   EvLocale:{text:x=>x},confirm:()=>confirmHook(),el:id=>elements[id],
   ui:(tag,label,values)=>{const n=new Row(tag);n.textContent=label;n.statusKey=values?.status?.translate;return n;},
   batteryNode:(tag,label)=>{const n=new Row(tag);n.textContent=label;return n;},
   node:(tag,label)=>{const n=new Row(tag);n.textContent=label;return n;},
   notice:e=>errors.push(e),simulations:async()=>{calls.push('simulations');},
   api:async(path,method)=>{
    calls.push(path);
    if(method==='GET'){
      if(failRead)throw Error('history unavailable');
      return {data:[{id:7,station_id:3,status:'confirmed',can_check_in:true,
        reservation_terms_snapshot:{price_acceptance_required:true},...overrides}],current_page:1,last_page:1,total:1};
    }
    if(finish)return new Promise((resolve,reject)=>finish(resolve,reject));
    return {};
   }};
  vm.runInNewContext(source.slice(begin,end)+'\nthis.loadBookings=bookings;',context);
  return {context,list,calls,errors,load:()=>context.loadBookings(),
   control:label=>list.children[0].children.find(n=>n.textContent===label),
   setPrice:fn=>{priceHook=fn;},setConfirm:fn=>{confirmHook=fn;},setWrite:fn=>{finish=fn;},
   failRead:()=>{failRead=true;},allowRead:()=>{failRead=false;}};
 }
 const recorded='2026-11-29T04:37:00.000000Z';
 for(const [status,stamp,expected] of [
   ['expired_unused',recorded,true],
   ['expired_unused','invalid',false],
   ['expired_unused',null,false],
   ['confirmed',recorded,false],
 ]){
  const expiry=setup({status,expired_unused_at:stamp,station_timezone:'Asia/Dubai'});
  expiry.context.window.EvStationTime.displayStationTime=(raw,zone)=>raw===recorded?
    (zone==='Asia/Dubai'?'08:37 Arabia Standard Time':'04:37 UTC'):null;
  let policyOptions;
  expiry.context.window.EvReservationPolicy.attach=(_row,_terms,_status,options)=>{policyOptions=options;};
  await expiry.load();
  const receipt=expiry.control('Expiry recorded · 08:37 Arabia Standard Time');
  assert.equal(Boolean(receipt),expected);
  assert.equal(policyOptions.hasRecordedExpiry,expected);
  assert.equal(expiry.list.children[0].statusKey,
   status==='expired_unused'&&!expected?'reservation_expiry_without_receipt':status);
 }
 const a=setup();await a.load();
 const old=a.control('Start simulator'),oldCancel=a.control('Cancel'),oldCheck=a.control('Check in'),oldPrice=a.control('Review charging price');
 a.context.client.sessionEpoch++;a.context.user={id:2,role:'customer'};
 for(const control of [old,oldCancel,oldCheck,oldPrice])await control.onclick();
 assert.deepEqual(a.calls,['reservations?page=1']);
 const b=setup();await b.load();const prior=b.control('Cancel');await b.load();
 await prior.onclick();assert.deepEqual(b.calls,['reservations?page=1','reservations?page=1']);
 const c=setup();await c.load();
 c.setPrice(async({current})=>{assert.equal(current(),true);c.context.client.sessionEpoch++;assert.equal(current(),false);return true;});
 await c.control('Start simulator').onclick();assert.deepEqual(c.calls,['reservations?page=1']);
 const d=setup();await d.load();
 d.setConfirm(()=>{d.context.document.visibilityState='hidden';return true;});
 await d.control('Check in').onclick();assert.deepEqual(d.calls,['reservations?page=1']);
 const e=setup();await e.load();let release;
 e.setPrice(()=>new Promise(resolve=>release=resolve));
 const starting=e.control('Start simulator').onclick();
 assert.equal(e.control('Cancel').disabled,true);
 await e.control('Cancel').onclick();
 release(true);await starting;
 assert.deepEqual(e.calls,['reservations?page=1','reservations/7/simulate-start','simulations','reservations?page=1']);
 const g=setup();await g.load();let rejectWrite;
 g.setWrite((resolve,reject)=>{rejectWrite=reject;});
 const cancelling=g.control('Cancel').onclick();g.context.client.sessionEpoch++;
 rejectWrite(Error('retired'));await cancelling;
 assert.deepEqual(g.calls,['reservations?page=1','reservations/7']);assert.equal(g.errors.length,0);
 for(const change of [{},{reservation:{id:8,user_id:1,checked_in_at:'2026-11-29T04:00:00.000000Z'}},{physical_presence_verified:true},{replayed:'false'},{reservation:{id:7,user_id:2,checked_in_at:'2026-11-29T04:00:00.000000Z'}},{reservation:{id:7,user_id:1,checked_in_at:'invalid'}}]){
  const h=setup();await h.load();
  h.context.window.EvStationTime.displayStationTime=raw=>raw==='2026-11-29T04:00:00.000000Z'?'04:00 UTC':null;
  h.setWrite(resolve=>resolve(Object.keys(change).length?{evidence:'SELF_REPORTED',physical_presence_verified:false,replayed:false,reservation:{id:7,user_id:1,checked_in_at:'2026-11-29T04:00:00.000000Z'},...change}:{}));
  await h.control('Check in').onclick();
  assert.equal(h.errors.length,1);
  assert.deepEqual(h.calls,['reservations?page=1','reservations/7/check-in','reservations?page=1']);
 }
 const h=setup();await h.load();
 h.context.window.EvStationTime.displayStationTime=raw=>raw==='2026-11-29T04:00:00.000000Z'?'04:00 UTC':null;
 h.setWrite(resolve=>resolve({evidence:'SELF_REPORTED',physical_presence_verified:false,replayed:true,reservation:{id:7,user_id:1,checked_in_at:'2026-11-29T04:00:00.000000Z'}}));
 await h.control('Check in').onclick();
 assert.equal(h.errors.length,0);
 assert.deepEqual(h.calls,['reservations?page=1','reservations/7/check-in','reservations?page=1']);
 // A lost write response followed by a failed read cannot re-enable the old row.
 const lost=setup();await lost.load();
 const retained=lost.control('Cancel');
 const refresh=lost.list.children.at(-1).children.find(n=>n.dataset.reservationPageAction==='refresh');
 let rejectLost;
 lost.setWrite((resolve,reject)=>{rejectLost=reject;});
 const pending=retained.onclick();
 assert.equal(refresh.disabled,true);
 // An independent workspace refresh must not replace the in-flight row.
 await lost.load();
 assert.equal(lost.control('Cancel'),retained);
 assert.equal(lost.context.reservationMutationOwners.size,1);
 refresh.onclick();
 assert.deepEqual(lost.calls,['reservations?page=1','reservations/7']);
 lost.failRead();
 rejectLost(Error('lost acknowledgement'));await pending;
 await retained.onclick();
 assert.equal(lost.context.reservationMutationOwners.size,0);
 assert.equal(retained.disabled,true);
 assert.deepEqual(lost.calls,['reservations?page=1','reservations/7','reservations?page=1']);
 const retry=lost.list.children.find(n=>n.dataset.reservationRetry==='true');
 assert.ok(retry);
 lost.allowRead();await lost.load();
 assert.equal(lost.control('Cancel').disabled,false);
 // A write that finishes in a hidden tab leaves only explicit history recovery.
 const hidden=setup();await hidden.load();
 const oldStart=hidden.control('Start simulator');
 hidden.setWrite(resolve=>{
   hidden.context.document.visibilityState='hidden';
   resolve({});
 });
 await oldStart.onclick();
 hidden.context.document.visibilityState='visible';
 await oldStart.onclick();
 assert.equal(oldStart.disabled,true);
 assert.deepEqual(hidden.calls,['reservations?page=1','reservations/7/simulate-start']);
 const recover=hidden.list.children.at(-1).children.find(n=>n.dataset.reservationPageAction==='refresh');
 assert.equal(recover.disabled,false);
 await hidden.load();
 assert.equal(hidden.control('Start simulator').disabled,false);
 // A new account is not blocked by a retired account's outstanding request.
 const next=setup();await next.load();let finishOld;
 next.setWrite(resolve=>{finishOld=resolve;});
 const oldRequest=next.control('Cancel').onclick();
 next.context.client.sessionEpoch++;next.context.user={id:2,role:'customer'};
 await next.load();
 assert.equal(next.control('Cancel').disabled,false);
 finishOld({});await oldRequest;
 assert.equal(next.context.reservationMutationOwners.size,0);
 assert.deepEqual(next.calls,['reservations?page=1','reservations/7','reservations?page=1']);


});

test('session controls share reservation authority and cannot dispatch or publish after retirement',async()=>{
 const source=fs.readFileSync('services/business-api/public/platform.js','utf8');
 const begin=source.indexOf('async function simulations('),end=source.indexOf('\nfunction regionalRolloutReview(',begin+1);
 assert.ok(begin>=0 && end>begin);
 class Row extends Element{
  constructor(tag){super(tag);this.isConnected=true;this.disabled=false;}
  setAttribute(){} removeAttribute(){}
  replaceChildren(...children){for(const child of this.children)child.detach();this.children=children;}
  detach(){this.isConnected=false;for(const child of this.children)child.detach();}
 }
 function setup(row={},role='customer'){
  const list=new Row('section'),calls=[],errors=[];
  let write=async()=>({}),confirmHook=()=>true,failRead=false;
  const context={simulationPage:1,simulationGeneration:0,simulationRequest:null,simulationOwner:null,
   reservationMutationOwners:new Map(),user:{id:1,role},client:{sessionEpoch:1},AbortController,
   document:{visibilityState:'visible',documentElement:{lang:'en'},createElement:tag=>new Row(tag)},
   window:{EvSessionCost:{attach:()=>{}}},
   EvLocale:{text:x=>x,attribute:()=>{}},confirm:()=>confirmHook(),el:()=>list,
   ui:(tag,label)=>{const n=new Row(tag);n.textContent=label;return n;},
   batteryNode:(tag,label)=>{const n=new Row(tag);n.textContent=label;return n;},
   node:(tag,label)=>{const n=new Row(tag);n.textContent=label;return n;},
   notice:e=>errors.push(e),bookings:async()=>{calls.push('bookings');},
   api:async(path,method,body)=>{
    calls.push(path);
    if(method==='GET'){
      if(failRead)throw Error('history unavailable');
      return {data:[{id:9,reservation_id:7,status:'charging',energy_wh:100,csms_linked:false,...row}],
        current_page:1,last_page:1,total:1};
    }
    return write(path,body);
   }};
  vm.runInNewContext(source.slice(begin,end)+'\nthis.loadSessions=simulations;',context);
  return {context,list,calls,errors,load:()=>context.loadSessions(),
   control:label=>list.children[0].children.find(n=>n.textContent===label),
   setWrite:fn=>{write=fn;},setConfirm:fn=>{confirmHook=fn;},failRead:()=>{failRead=true;}};
 }
 const a=setup();await a.load();const old=a.control('Stop simulation');
 a.context.client.sessionEpoch++;a.context.user={id:2,role:'customer'};
 await old.onclick();assert.deepEqual(a.calls,['simulations?page=1']);
 const b=setup();await b.load();const stop=b.control('Stop simulation');
 b.context.reservationMutationOwners.set('1:1:customer',{});
 await stop.onclick();assert.deepEqual(b.calls,['simulations?page=1']);
 b.context.reservationMutationOwners.clear();
 let finish;b.setWrite(()=>new Promise(resolve=>finish=resolve));
 const pending=stop.onclick();await stop.onclick();await b.load();
 assert.equal(stop.disabled,true);
 assert.equal(b.context.reservationMutationOwners.size,1);
 assert.deepEqual(b.calls,['simulations?page=1','simulations/9/stop']);
 finish({});await pending;
 assert.equal(b.context.reservationMutationOwners.size,0);
 assert.deepEqual(b.calls,['simulations?page=1','simulations/9/stop','simulations?page=1']);
 const c=setup({can_cancel_before_dispatch:true});await c.load();
 c.setConfirm(()=>{c.context.document.visibilityState='hidden';return true;});
 await c.control('Cancel undispatched start').onclick();
 assert.deepEqual(c.calls,['simulations?page=1']);
 c.context.document.visibilityState='visible';c.setConfirm(()=>true);
 await c.control('Cancel undispatched start').onclick();
 assert.deepEqual(c.calls,['simulations?page=1','reservations/7','bookings','simulations?page=1']);
 const d=setup({csms_linked:true,start_command_status:'outcome_unknown'});await d.load();
 d.setWrite(async()=>({reconciled:'yes'}));
 await d.control('Reconcile received evidence').onclick();
 assert.equal(d.errors.length,1);
 assert.deepEqual(d.calls,['simulations?page=1','charging-sessions/9/reconcile','simulations?page=1']);
 for(const count of [0,2]){
  const good=setup({csms_linked:true,start_command_status:'outcome_unknown'});await good.load();
  good.setWrite(async()=>({reconciled:count,source:'authenticated_applied_inbox_only',network_requests:0,command_acceptance_verified:false}));
  await good.control('Reconcile received evidence').onclick();
  assert.deepEqual(good.errors,[count?'Source evidence reconciled':'No new applied source evidence']);
 }
 for(const bad of [{reconciled:true},{reconciled:-1},{network_requests:1},{command_acceptance_verified:true},{source:'external'}]){
  const invalid=setup({csms_linked:true,start_command_status:'outcome_unknown'});await invalid.load();
  invalid.setWrite(async()=>({reconciled:1,source:'authenticated_applied_inbox_only',network_requests:0,command_acceptance_verified:false,...bad}));
  await invalid.control('Reconcile received evidence').onclick();
  assert.equal(invalid.errors.length,1);
  assert.equal(invalid.errors[0].message,'Unrecognized reconciliation receipt.');
 }

 const e=setup({},'vendor');await e.load();
 const form=e.list.children[0].children.find(n=>n.tag==='form');
 const input=form.children[0];input.value='99';
 await form.onsubmit({preventDefault(){}});
 assert.deepEqual(e.calls,['simulations?page=1']);
 input.value='101';
 e.setWrite(async(path,body)=>{assert.deepEqual(body,{energy_wh:101});return {};});
 await form.onsubmit({preventDefault(){}});
 assert.deepEqual(e.calls,['simulations?page=1','simulations/9/meter','simulations?page=1']);
 const g=setup({status:'stopped'});await g.load();let complete;
 g.setWrite(()=>new Promise(resolve=>complete=resolve));
 const invoice=g.control('View simulated invoice');
 const opening=invoice.onclick();
 g.context.client.sessionEpoch++;
 complete({payment_provider:'SIMULATOR_ONLY',real_payment_processed:false,invoice:{number:'PRIVATE'}});
 await opening;
 assert.equal(g.list.children[0].children.find(n=>n.tag==='div').children.length,0);
 assert.equal(g.errors.length,0);
 const validInvoice={payment_provider:'SIMULATOR_ONLY',real_payment_processed:false,paid_minor:0,refunded_minor:0,amount_due_minor:125,ledger_balanced:true,
  invoice:{number:'SIM-01ARZ3NDEKTSV4RRFFQ69G5FAV',charging_session_id:9,user_id:1,vendor_id:2,evidence:'SIMULATED',currency:'AED',subtotal_minor:100,tax_minor:25,total_minor:125}};
 const good=setup({status:'stopped'});await good.load();
 good.setWrite(async()=>validInvoice);
 await good.control('View simulated invoice').onclick();
 const details=good.list.children[0].children.find(n=>n.tag==='div');
 assert.equal(details.children[1].textContent,validInvoice.invoice.number);
 assert.equal(good.errors.length,0);
 for(const bad of [{charging_session_id:10},{user_id:2},{currency:'AED\n'},{subtotal_minor:'100'},{tax_minor:26},{number:'other'},{evidence:'LIVE'}]){
  good.setWrite(async()=>({...validInvoice,invoice:{...validInvoice.invoice,...bad}}));
  await good.control('View simulated invoice').onclick();
  assert.equal(details.children.length,0);
  assert.equal(good.errors.at(-1).message,'Unsupported finance evidence.');
 }
 const h=setup();await h.load();const retired=h.control('Stop simulation');
 h.setWrite(async()=>{h.failRead();throw Error('lost receipt');});
 await retired.onclick();await retired.onclick();
 assert.deepEqual(h.calls,['simulations?page=1','simulations/9/stop','simulations?page=1']);
 assert.ok(h.list.children.find(n=>n.dataset.simulationRetry==='true'));
});

test('only supported unused-expiry records with a receipt display the zero-fee outcome in both languages', () => {
  for (const arabic of [false, true]) {
    const policy = fixture(arabic);
    const expected = arabic ? /رسوم عدم الحضور صفر/ : /The no-show fee is zero/;
    for (const status of ['confirmed', 'expired_unstarted', 'expired_unused']) {
      const root = new Element('section');
      policy.attach(root, terms, status, { hasRecordedExpiry: true });
      const recordedOutcome = root.children.find(child => child.tag === 'p');
      if (status === 'expired_unused') assert.match(recordedOutcome.textContent, expected);
      else assert.equal(recordedOutcome, undefined);
    }
    const reported = new Element('section');
    policy.attach(reported, terms, 'expired_unused', { hasReportedArrival: true, hasRecordedExpiry: true });
    assert.match(reported.children[0].textContent, arabic ? /بعد الإبلاغ الذاتي عن الوصول/ : /after a self-reported arrival/);
    assert.match(reported.children[0].textContent, arabic ? /لم تُفرض رسوم/ : /No fee was charged/);
    assert.doesNotMatch(reported.children[0].textContent, expected);
    const unverified = new Element('section');
    policy.attach(unverified, terms, 'expired_unused', { hasReportedArrival: true });
    assert.match(unverified.children[0].textContent, arabic ? /لا يتوفر سجل لانتهاء الحجز غير المستخدم/ : /An unused expiry receipt is unavailable/);
    assert.doesNotMatch(unverified.children[0].textContent, expected);
    assert.equal(unverified.children[1].tag, 'details');
    for (const snapshot of [null, {...terms, no_show_fee_minor: 500}]) {
      const missing = new Element('section');
      policy.attach(missing, snapshot, 'expired_unused');
      assert.equal(missing.children.length, 1);
      assert.match(missing.children[0].textContent, arabic ? /لا يتوفر سجل لانتهاء الحجز غير المستخدم/ : /An unused expiry receipt is unavailable/);
      assert.doesNotMatch(missing.children[0].textContent, expected);
      const unsupported = new Element('section');
      policy.attach(unsupported, snapshot, 'expired_unused', { hasRecordedExpiry: true });
      assert.equal(unsupported.children.length, 0);
    }
  }
});
