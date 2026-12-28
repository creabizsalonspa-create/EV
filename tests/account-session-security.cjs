'use strict';
const assert=require('node:assert/strict');
const fs=require('node:fs');
const vm=require('node:vm');
const path=require('node:path');
const {test}=require('node:test');
class Element{
    constructor(tag){
        this.tag=tag;this.children=[];this._text='';this.attributes={};
        this.value='';this.disabled=false;this.dataset={};
    }
    get textContent(){return this._text+this.children.map(x=>x.textContent).join('');}
    set textContent(value){this._text=String(value);this.children=[];}
    append(...nodes){this.children.push(...nodes);}
    replaceChildren(...nodes){this._text='';this.children=nodes;}
    setAttribute(key,value){this.attributes[key]=String(value);}
    matches(){return ['i18n','en','i18nAria'].some(key=>Object.hasOwn(this.dataset,key));}
    querySelectorAll(){return this.children.flatMap(child=>[
        ...(child.matches()?[child]:[]),...child.querySelectorAll()
    ]);}
}
function fixture(){
    const root=new Element('div'),window=new EventTarget();
    const document=Object.assign(new EventTarget(),{
        documentElement:{},
        getElementById(key){return key==='account-session-security'?root:null;},
        createElement(tag){return new Element(tag);},
        querySelector(){return null;},
        querySelectorAll(){return root.querySelectorAll();}
    });
    let arabic=false,revision=1;
    const context=vm.createContext({window,document,Element,Event,AbortSignal,
        fetch:async()=>({ok:true,json:async()=>({
            default_language:'en',enabled_languages:arabic?['en','ar']:['en'],revision,
        })}),
    });
    for(const file of ['locale-data.js','language-activation.js','locale.js','account-session-security.js']){
        vm.runInContext(fs.readFileSync(path.join(__dirname,'../services/business-api/public',file),'utf8'),context);
        if(file==='language-activation.js')context.EvLanguages=window.EvLanguages;
    }
    return{root,window,...window.EvAccountSessions,
        async allowArabic(enabled){arabic=enabled;revision++;await window.EvLocale.refreshLanguages();}};
}
function find(root,tag){
    let result=[];
    function walk(node){
        if(node.tag===tag)result.push(node);
        node.children.forEach(walk);
    }
    walk(root);return result;
}
const tick=()=>new Promise(resolve=>setImmediate(resolve));

test('only customer/vendor sees action; logout removes private fields',()=>{
 const ui=fixture();
 for(const role of ['customer','vendor']){
  ui.setActor({role},async()=>{},()=>{});
  assert.equal(ui.root.hidden,false);
  assert.equal(find(ui.root,'input')[0].type,'password');
  ui.clear();assert.equal(ui.root.hidden,true);
 }
 ui.setActor({role:'admin'},async()=>{},()=>{});
 assert.equal(find(ui.root,'form').length,0);
});
test('password is cleared before network; duplicate submit cannot repeat revoke',async()=>{
 const ui=fixture(),calls=[];let finish,revoked=0;
 ui.setActor({role:'customer'},(...args)=>{calls.push(args);return new Promise(r=>finish=r)},()=>revoked++);
 const form=find(ui.root,'form')[0],input=find(form,'input')[0];
 await form.onsubmit({preventDefault(){}});assert.equal(calls.length,0);
 input.value='confirmed-password';
 const pending=form.onsubmit({preventDefault(){}});
 assert.equal(input.value,'');
 input.value='another-password';await form.onsubmit({preventDefault(){}});
 assert.equal(calls.length,1);assert.equal(calls[0][0],'account/sessions/revoke-all');
 assert.equal(calls[0][2].password,'confirmed-password');
 finish();await pending;assert.equal(revoked,1);assert.equal(ui.root.hidden,true);
});
test('old completion cannot revoke a newly selected identity in the UI',async()=>{
 const ui=fixture();let finish,revoked=0;
 ui.setActor({role:'vendor'},()=>new Promise(r=>finish=r),()=>revoked++);
 const form=find(ui.root,'form')[0];find(form,'input')[0].value='confirmed-password';
 const pending=form.onsubmit({preventDefault(){}});
 ui.setActor({role:'customer'},async()=>{},()=>revoked++);
 finish();await pending;assert.equal(revoked,0);assert.equal(ui.root.hidden,false);
});
test('customer and vendor session controls follow the confirmed language without replacing credentials',async()=>{
 for(const role of ['customer','vendor']){
  const ui=fixture(),calls=[];
  ui.setActor({role},async (...args)=>{calls.push(args);throw Error('private error');},()=>assert.fail('Unexpected revocation'));
  const form=find(ui.root,'form')[0],input=find(form,'input')[0],button=find(form,'button')[0];
  assert.equal(form.attributes['aria-label'],'Revoke all account sessions');
  assert.equal(input.attributes['aria-label'],'Current account password');
  assert.equal(button.textContent,'Sign out everywhere');
  input.value='fixture-password';
  ui.window.EvLocale.set('ar');
  assert.equal(button.textContent,'Sign out everywhere');
  await ui.allowArabic(true);
  ui.window.EvLocale.set('ar');
  assert.equal(form.attributes['aria-label'],'إلغاء جميع جلسات الحساب');
  assert.equal(input.attributes['aria-label'],'كلمة مرور الحساب الحالية');
  assert.equal(button.textContent,'تسجيل الخروج من جميع الأجهزة');
  assert.equal(find(form,'input')[0],input);
  assert.equal(input.value,'fixture-password');
  assert.equal(calls.length,0);
  await form.onsubmit({preventDefault(){}});
  assert.equal(calls.length,1);
  assert.equal(input.value,'');
  assert.match(ui.root.textContent,/تعذّر إلغاء الجلسات/);
  assert.doesNotMatch(ui.root.textContent,/private error/);
  await ui.allowArabic(false);
  assert.equal(button.textContent,'Sign out everywhere');
  assert.match(ui.root.textContent,/Unable to revoke sessions/);
  assert.equal(calls.length,1);
 }
});
test('cross-tab signals carry no identity; receiver clears cached account before reload',()=>{
 const events={},stored=[],assigned=[];let cleared=0;
 const context={user:{id:99},crypto:{randomUUID:()=> 'disposable-signal'},
  localStorage:{setItem:(k,v)=>stored.push([k,v]),removeItem:k=>stored.push([k])},
  clearIdentity:()=>{cleared++;context.user=null},
  window:{addEventListener:(event,handler)=>events[event]=handler,location:{assign:v=>assigned.push(v)}}};
 const source=fs.readFileSync(path.join(__dirname,'../services/business-api/public/platform.js'),'utf8');
 vm.createContext(context);vm.runInContext(source.slice(source.indexOf('// Same-origin tabs share')),context);
 vm.runInContext('signalSessionRevocation()',context);
 assert.deepEqual(stored,[['ev.session.revoked','disposable-signal'],['ev.session.revoked']]);
 events.storage({key:'unrelated',newValue:'anything'});assert.equal(cleared,0);
 events.storage({key:'ev.session.revoked',newValue:null});assert.equal(cleared,0);
 events.storage({key:'ev.session.revoked',newValue:'signal'});assert.equal(cleared,1);
 assert.deepEqual(assigned,['/?sessions=revoked']);
 events.storage({key:'ev.session.revoked',newValue:'another'});assert.equal(cleared,1);
});
test('unavailable browser storage cannot defeat server revocation completion',()=>{
 const source=fs.readFileSync(path.join(__dirname,'../services/business-api/public/platform.js'),'utf8');
 const context={user:null,crypto:{randomUUID:()=> 'signal'},localStorage:{setItem(){throw Error('Storage blocked')}},window:{addEventListener(){}}};
 vm.createContext(context);vm.runInContext(source.slice(source.indexOf('// Same-origin tabs share')),context);
 assert.doesNotThrow(()=>vm.runInContext('signalSessionRevocation()',context));
});
