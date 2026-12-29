'use strict';
const assert=require('node:assert/strict'),fs=require('node:fs'),vm=require('node:vm'),{test}=require('node:test');
class Element {
 constructor(tag){this.tag=tag;this.children=[];this.dataset={};this.value='';this.checked=false;this._text='';}
 set textContent(value){this._text=String(value);this.children=[];}
 get textContent(){return this._text+this.children.map(n=>n.textContent).join(' ');}
 append(...nodes){this.children.push(...nodes);} prepend(...nodes){this.children.unshift(...nodes);}
 replaceChildren(...nodes){this.children=nodes;this._text='';} setAttribute(){}
 querySelectorAll(tag){return find(this,n=>n.tag===tag);}
}
function find(root,match){return [...(match(root)?[root]:[]),...root.children.flatMap(n=>find(n,match))];}
function fixture(ar=false){const root=new Element('section'),window={addEventListener(name,fn){this[name]=fn}},document={visibilityState:'visible',addEventListener:(name,fn)=>{window[name]=fn},documentElement:{lang:ar?'ar':'en'},getElementById:()=>root,createElement:tag=>new Element(tag)};
 vm.runInNewContext(fs.readFileSync('services/business-api/public/phone-verification.js','utf8'),{window,document,crypto:{randomUUID:()=> 'unique-request-identity'}});
 return {root,document,window,...window.EvPhoneVerification};}
const tick=()=>new Promise(resolve=>setImmediate(resolve));
const submit=form=>form.onsubmit({preventDefault(){}});
function input(form,name){return find(form,n=>n.name===name)[0];}
function button(ui,label){return find(ui.root,n=>n.tag==='button'&&n.textContent===label)[0];}
const status={available:true,verified:false,phone_mask:null,challenge:null};


for(const ar of [false,true]){
 test('first-hidden phone status makes zero private GETs until explicit Refresh ('+(ar?'ar':'en')+')',async()=>{
  const ui=fixture(ar),calls=[];
  ui.document.visibilityState='hidden';
  await ui.setActor({role:'customer'},async path=>{calls.push(path);return status});
  assert.equal(calls.length,0);
  assert.equal(find(ui.root,n=>n.tag==='form').length,0);
  ui.document.visibilityState='visible';
  await tick();
  assert.equal(calls.length,0,'resume cannot silently query phone status');
  await button(ui,ar?'تحديث حالة التحقق':'Refresh verification status').onclick();
  await tick();
  assert.deepEqual(calls,['account/phone']);
  assert.ok(find(ui.root,n=>n.tag==='form').length>0);
 });
 test('browser hide clears private OTP, password, masked phone and consent ('+(ar?'ar':'en')+')',async()=>{
  const ui=fixture(ar),calls=[];
  await ui.setActor({role:'vendor'},async path=>{calls.push(path);return {...status,verified:true,phone_mask:'••••3456',challenge:{id:'owned-challenge',status:'pending'}}});
  assert.match(ui.root.textContent,/3456/);
  const inputs=find(ui.root,n=>n.tag==='input');
  const secret=inputs.find(n=>n.type==='password');
  secret.value='PRIVATE_PASSWORD';
  const consent=inputs.find(n=>n.type==='checkbox');
  consent.checked=true;
  ui.document.visibilityState='hidden';ui.window.visibilitychange();
  assert.doesNotMatch(ui.root.textContent,/3456|PRIVATE_PASSWORD/);
  assert.ok(inputs.every(n=>n.value===''));
  assert.equal(consent.checked,false);
  assert.equal(find(ui.root,n=>n.tag==='form').length,0);
  ui.document.visibilityState='visible';await tick();
  assert.equal(calls.length,1,'resumed tab cannot read without deliberate consent');
  await button(ui,ar?'تحديث حالة التحقق':'Refresh verification status').onclick();
  await tick();
  assert.equal(calls.length,2);
  assert.match(ui.root.textContent,/3456/);
 });
 test('pagehide aborts a pending private phone GET across BFCache restore ('+(ar?'ar':'en')+')',async()=>{
  const ui=fixture(ar);let resolve,reads=0;
  const pending=new Promise(r=>{resolve=r});
  const opening=ui.setActor({role:'customer'},async()=>{reads++;return pending});
  assert.equal(reads,1);
  ui.window.pagehide();
  resolve({...status,verified:true,phone_mask:'PRIVATE_OLD_PHONE'});
  await opening;
  assert.doesNotMatch(ui.root.textContent,/PRIVATE_OLD_PHONE/);
  assert.equal(reads,1);
  assert.equal(find(ui.root,n=>n.tag==='form').length,0);
 });
 test('malformed foreign phone challenge fails closed then recovers ('+(ar?'ar':'en')+')',async()=>{
  const ui=fixture(ar);let invalid=true,reads=0;
  await ui.setActor({role:'customer'},async()=>{
   reads++;
   return {...status,challenge:invalid?{id:'../other-account',status:'pending'}:null};
  });
  assert.equal(find(ui.root,n=>n.tag==='form').length,0);
  assert.doesNotMatch(ui.root.textContent,/other-account/);
  invalid=false;
  await button(ui,ar?'تحديث حالة التحقق':'Refresh verification status').onclick();
  await tick();
  assert.equal(reads,2);
  assert.ok(find(ui.root,n=>n.tag==='form').length>0);
 });
}

test('stale detached SMS form cannot reuse old consent after a malformed status refresh',async()=>{
 const ui=fixture();let malformed=false;const writes=[];
 await ui.setActor({role:'customer'},async (path,method,body)=>{
  if(method){writes.push(body);return {id:'owned',status:'pending'};}
  return malformed?{...status,challenge:{id:'../malicious',status:'pending'}}:status;
 });
 const oldForm=find(ui.root,n=>n.tag==='form')[0];
 const consent=find(oldForm,n=>n.type==='checkbox')[0];
 consent.checked=true;
 input(oldForm,'phone').value='+971501234567';
 input(oldForm,'password').value='PRIVATE_REAUTH_CREDENTIAL';
 malformed=true;
 await button(ui,'Refresh verification status').onclick();await tick();
 assert.equal(find(ui.root,n=>n.tag==='form').length,0);
 assert.equal(input(oldForm,'password').value,'');
 assert.equal(input(oldForm,'phone').value,'');
 assert.equal(consent.checked,false);
 consent.checked=true;
 input(oldForm,'phone').value='+971501234567';
 input(oldForm,'password').value='EXPLICIT_STALE_REENTRY';
 submit(oldForm);await tick();
 assert.equal(writes.length,0,'detached prior-generation action cannot request SMS');
 assert.doesNotMatch(ui.root.textContent,/PRIVATE_REAUTH_CREDENTIAL|malicious/);
});
test('disabled delivery and unsupported actors never expose a fake verification form',async()=>{
 const ui=fixture(true),calls=[];
 await ui.setActor({role:'admin'},async path=>calls.push(path));assert.equal(calls.length,0);
 await ui.setActor({role:'customer'},async path=>{calls.push(path);return {...status,available:false}});
 assert.match(ui.root.textContent,/إرسال رسائل التحقق غير متاح/);assert.equal(find(ui.root,n=>n.tag==='form').length,0);
 assert.deepEqual(calls,['account/phone']);ui.clear();assert.equal(ui.root.hidden,true);
});
test('explicit consent is required and uncertain transport retries retain original request identity',async()=>{
 const ui=fixture(),calls=[];
 await ui.setActor({role:'customer'},async (path,method,body)=>{calls.push({path,method,body});if(!method)return status;throw Error('private provider diagnostic')});
 const form=find(ui.root,n=>n.tag==='form')[0],password=input(form,'password');input(form,'phone').value='+971501234567';password.value='current-password';
 submit(form);await tick();assert.equal(calls.length,1);
 find(form,n=>n.type==='checkbox')[0].checked=true;submit(form);assert.equal(password.value,'');await tick();
 password.value='current-password';submit(form);await tick();
 assert.equal(calls.length,3);assert.equal(calls[1].body.idempotency_key,calls[2].body.idempotency_key);
 assert.equal(calls[1].body.consent,true);assert.doesNotMatch(ui.root.textContent,/private provider diagnostic|current-password/);
});
test('refresh never checks codes or resends SMS; explicit confirm clears code before network',async()=>{
 const ui=fixture(),calls=[],pending={id:'owned-challenge',status:'pending'};
 await ui.setActor({role:'vendor'},async (path,method,body)=>{calls.push({path,method,body});return method?{verified:false,status:'pending'}:{...status,challenge:pending}});
 button(ui,'Refresh verification status').onclick();await tick();assert.equal(calls.length,2);assert.ok(calls.every(c=>!c.method));
 const form=find(ui.root,n=>n.tag==='form').find(f=>input(f,'code'));
 input(form,'code').value='123456';submit(form);assert.equal(input(form,'code').value,'');await tick();
 assert.equal(calls.at(-1).path,'account/phone/challenges/owned-challenge/confirm');assert.equal(calls.at(-1).body.code,'123456');
 assert.match(ui.root.textContent,/Phone has not been verified/);
});
test('late old-account status cannot overwrite a new identity',async()=>{
 const ui=fixture();let finish,gets=0;
 await ui.setActor({role:'customer'},async (path,method)=>{if(method)return {verified:true};if(++gets===1)return {...status,challenge:{id:'old',status:'pending'}};return new Promise(resolve=>finish=resolve)});
 const form=find(ui.root,n=>n.tag==='form').find(f=>input(f,'code'));input(form,'code').value='123456';submit(form);await tick();
 await ui.setActor({role:'vendor'},async()=>({...status,available:false}));
 finish({...status,verified:true,phone_mask:'OLD-PRIVATE-PHONE'});await tick();
 assert.doesNotMatch(ui.root.textContent,/OLD-PRIVATE-PHONE/);assert.match(ui.root.textContent,/unavailable/);
});

test('unavailable or malformed optional status cannot break account initialization',async()=>{
 const ui=fixture();
 await assert.doesNotReject(()=>ui.setActor({role:'customer'},async()=>({data:[]})));
 assert.match(ui.root.textContent,/status is unavailable/);assert.equal(find(ui.root,n=>n.tag==='form').length,0);
});

test('live policy switches preserve private phone controls and feedback', async () => {
 const root=new Element('section'), events=new EventTarget(), documentEvents=new EventTarget();
 let policy={default_language:'en',enabled_languages:['en'],revision:1};
 const storage=new Map([['creabiz.locale','ar']]);
 const document={
  visibilityState:'visible',documentElement:{lang:'en'},
  getElementById:id=>id==='phone-verification'?root:null,
  createElement:tag=>new Element(tag),querySelector:()=>null,
  querySelectorAll:()=>find(root,n=>Object.hasOwn(n.dataset,'en')),
  addEventListener:documentEvents.addEventListener.bind(documentEvents),
 };
 const context={
  document,Element,Event,AbortSignal,
  addEventListener:events.addEventListener.bind(events),
  dispatchEvent:events.dispatchEvent.bind(events),
  fetch:async()=>({ok:true,json:async()=>policy}),
  localStorage:{getItem:key=>storage.get(key),setItem:(key,value)=>storage.set(key,value)},
 };
 context.window=context;
 vm.createContext(context);
 for(const path of ['locale-data','language-activation','locale','phone-verification']){
  vm.runInContext(fs.readFileSync('services/business-api/public/'+path+'.js','utf8'),context);
 }
 const calls=[];
 await context.EvLocale.refreshLanguages();
 assert.equal(document.documentElement.lang,'en');
 assert.equal(document.documentElement.dir,'ltr');
 await context.EvPhoneVerification.setActor({role:'customer'},async (path,method,body)=>{
  calls.push({path,method,body});
  return method?{verified:false,status:'pending'}:{
   ...status,verified:true,phone_mask:'••••3456',challenge:{id:'owned',status:'pending'},
  };
 });
 const code=input(root,'code');
 const form=find(root,n=>n.tag==='form').find(n=>input(n,'code'));
 code.value='123456';submit(form);await tick();
 assert.match(root.textContent,/Phone has not been verified/);
 const values=[
  ['phone','+971501234567'],['password','FAKE_PASSWORD'],
  ['code','234567'],['remove-password','FAKE_REMOVE_PASSWORD'],
 ];
 const controls=values.map(([name,value])=>{
  const node=input(root,name);node.value=value;return node;
 });
 const consent=find(root,n=>n.type==='checkbox')[0];
 consent.checked=true;
 for(const [revision,arabic] of [[2,true],[3,false],[4,true]]){
  policy={default_language:'en',enabled_languages:arabic?['en','ar']:['en'],revision};
  await context.EvLocale.refreshLanguages();
  assert.equal(document.documentElement.lang,arabic?'ar':'en');
  assert.equal(document.documentElement.dir,arabic?'rtl':'ltr');
  assert.equal(storage.get('creabiz.locale'),'ar');
  assert.match(root.textContent,arabic?/رقم الهاتف بالصيغة الدولية/:/Phone in international format/);
  assert.match(root.textContent,arabic?/أطلب إرسال رسالة تحقق/:/I request a verification SMS/);
  assert.match(root.textContent,arabic?/لم يتم تأكيد الرقم/:/Phone has not been verified/);
  for(const [index,[name,value]] of values.entries()){
   assert.equal(input(root,name),controls[index],name+' must stay mounted');
   assert.equal(input(root,name).value,value);
  }
  assert.equal(find(root,n=>n.type==='checkbox')[0],consent);
  assert.equal(consent.checked,true);
  assert.equal(calls.length,2,'language changes cannot issue phone requests');
 }
 assert.equal(calls[1].path,'account/phone/challenges/owned/confirm');
});
