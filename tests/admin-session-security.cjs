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
    matches(){
        return ['i18n','en','i18nAria','i18nPlaceholder'].some(key=>Object.hasOwn(this.dataset,key));
    }
    querySelectorAll(){
        return this.children.flatMap(child=>[
            ...(child.matches()?[child]:[]),...child.querySelectorAll()
        ]);
    }
}
function fixture(){
    const root=new Element('div'),assigned=[],confirmations=[];
    const window=Object.assign(new EventTarget(),{
        confirming:false,
        confirm(message){confirmations.push(message);return this.confirming;},
        location:{assign(value){assigned.push(value);}}
    });
    const document=Object.assign(new EventTarget(),{
        documentElement:{},
        getElementById(key){return key==='admin-session-security'?root:null;},
        createElement(tag){return new Element(tag);},
        querySelector(){return null;},
        querySelectorAll(){return root.querySelectorAll();}
    });
    let arabicEnabled=false, revision=1;
    const context=vm.createContext({
        window,document,Event,Element,AbortSignal,
        fetch:async()=>({ok:true,json:async()=>({
            default_language:'en',enabled_languages:arabicEnabled?['en','ar']:['en'],revision,
        })}),
    });
    for(const file of ['locale-data.js','language-activation.js','locale.js','admin-session-security.js']){
        vm.runInContext(fs.readFileSync(path.join(__dirname,'../services/business-api/public',file),'utf8'),context);
        if(file==='language-activation.js')context.EvLanguages=window.EvLanguages;
    }
    return{root,assigned,window,confirmations,...window.EvAdminSessions,
        async allowArabic(enabled){
            arabicEnabled=enabled;
            revision++;
            await window.EvLocale.refreshLanguages();
        }
    };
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

test('only Admin sees sign-out-everywhere action, logout scrubs private form',()=>{
    const ui=fixture(),calls=[];
    ui.setActor(null,async x=>{calls.push(x);});
    ui.setActor({role:'customer'},async x=>{calls.push(x);});
    assert.equal(ui.root.children.length,0);
    ui.setActor({role:'admin'},async x=>{calls.push(x);});
    assert.ok(find(ui.root,'form').length);
    assert.equal(find(ui.root,'input')[0].type,'password');
    ui.clear();
    assert.equal(ui.root.children.length,0);
    assert.equal(calls.length,0);
});

test('no password or cancelled confirmation never sends revocation',async()=>{
    const ui=fixture(),calls=[];
    ui.setActor({role:'admin'},async (...args)=>{calls.push(args);});
    const form=find(ui.root,'form')[0],input=find(form,'input')[0];
    await form.onsubmit({preventDefault(){}});
    assert.equal(calls.length,0);
    input.value='correct-admin-password';
    await form.onsubmit({preventDefault(){}});
    assert.equal(calls.length,0);
    assert.equal(input.value,'correct-admin-password');
});

test('valid confirmation revokes through a single POST, scrubs and navigates anonymously',async()=>{
    const ui=fixture(),calls=[];
    ui.window.confirming=true;
    ui.setActor({role:'admin'},async (...args)=>{calls.push(args);return null;});
    const form=find(ui.root,'form')[0],input=find(form,'input')[0];
    input.value='newly confirmed password';
    await form.onsubmit({preventDefault(){}});
    assert.equal(calls.length,1);
    assert.equal(calls[0][0],'admin/sessions/revoke-all');
    assert.equal(calls[0][1],'POST');
    assert.equal(calls[0][2].password,'newly confirmed password');
    assert.equal(input.value,'');
    assert.equal(ui.root.children.length,0);
    assert.deepEqual(ui.assigned,['/?sessions=revoked']);
});

test('failure does not expose server exception or pretend devices were revoked',async()=>{
    const ui=fixture();
    ui.window.confirming=true;
    ui.setActor({role:'admin'},async()=>{throw Error('private session key');});
    const form=find(ui.root,'form')[0],input=find(form,'input')[0];
    input.value='wrong-password';
    await form.onsubmit({preventDefault(){}});
    assert.equal(input.value,'');
    assert.match(ui.root.textContent,/Unable to revoke sessions/);
    assert.equal(ui.root.textContent.includes('private session key'),false);
    assert.deepEqual(ui.assigned,[]);
});

test('stale revocation response cannot navigate after the Admin signs out',async()=>{
    const ui=fixture();
    ui.window.confirming=true;
    let release;
    ui.setActor({role:'admin'},()=>new Promise(resolve=>{release=resolve;}));
    const form=find(ui.root,'form')[0],input=find(form,'input')[0];
    input.value='correct-password';
    const promise=form.onsubmit({preventDefault(){}});
    assert.equal(typeof release,'function');
    ui.setActor({role:'vendor'},async()=>{throw Error('no request');});
    release(null);
    await promise;await tick();
    assert.deepEqual(ui.assigned,[]);
    assert.equal(ui.root.children.length,0);
});

test('sign-out controls, confirmation and failed response follow the confirmed language',async()=>{
    const ui=fixture(),calls=[];
    ui.setActor({role:'admin'},async (...args)=>{
        calls.push(args);
        throw Error('private backend detail');
    });
    const form=find(ui.root,'form')[0],input=find(form,'input')[0],button=find(form,'button')[0];
    assert.equal(button.textContent,'Sign out everywhere');
    assert.equal(form.attributes['aria-label'],'Revoke all Administrator sessions');
    assert.equal(input.attributes['aria-label'],'Current Admin password');
    input.value='unchanged synthetic password';
    ui.window.EvLocale.set('ar');
    assert.equal(button.textContent,'Sign out everywhere');

    await ui.allowArabic(true);
    ui.window.EvLocale.set('ar');
    assert.equal(button.textContent,'تسجيل الخروج من جميع الأجهزة');
    assert.equal(input.attributes['aria-label'],'كلمة مرور المسؤول الحالية');
    assert.equal(form.attributes['aria-label'],'إلغاء جميع جلسات المسؤول');
    assert.equal(find(form,'input')[0],input);
    assert.equal(input.value,'unchanged synthetic password');
    assert.equal(calls.length,0);
    await form.onsubmit({preventDefault(){}});
    assert.match(ui.confirmations.at(-1),/جميع أجهزتك/);
    assert.equal(calls.length,0);

    ui.window.confirming=true;
    await form.onsubmit({preventDefault(){}});
    assert.equal(calls.length,1);
    assert.equal(input.value,'');
    assert.match(ui.root.textContent,/تعذّر إلغاء الجلسات/);
    assert.doesNotMatch(ui.root.textContent,/private backend detail/);
    await ui.allowArabic(false);
    assert.equal(button.textContent,'Sign out everywhere');
    assert.match(ui.root.textContent,/Unable to revoke sessions/);
    assert.equal(calls.length,1);
    assert.deepEqual(ui.assigned,[]);
});

test('a language switch and repeated submit cannot start a second in-flight revocation',async()=>{
    const ui=fixture(),calls=[];
    let finish;
    ui.window.confirming=true;
    ui.setActor({role:'admin'},(...args)=>{
        calls.push(args);
        return new Promise(resolve=>{finish=resolve;});
    });
    const form=find(ui.root,'form')[0],input=find(form,'input')[0];
    input.value='first synthetic password';
    const first=form.onsubmit({preventDefault(){}});
    await ui.allowArabic(true);
    ui.window.EvLocale.set('ar');
    input.value='another synthetic password';
    void form.onsubmit({preventDefault(){}});
    assert.equal(calls.length,1);
    assert.equal(ui.confirmations.length,1);
    finish(null);
    await first;
    assert.deepEqual(ui.assigned,['/?sessions=revoked']);
});
