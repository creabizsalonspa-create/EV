'use strict';
const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');
const path = require('node:path');
const {test} = require('node:test');
class Element {
    constructor(tag) { this.tag=tag; this.children=[]; this.value=''; this.dataset={}; this._text=''; }
    append(...nodes) { this.children.push(...nodes); }
    replaceChildren(...nodes) { this.children=nodes; this._text=''; }
    set textContent(value) { this._text=String(value); this.children=[]; }
    get textContent() { return this._text+this.children.map(n=>n.textContent).join(''); }
    setAttribute() {}
    reset() {
        for (const child of this.children) {
            if (child.tag === 'input' || child.tag === 'textarea') child.value='';
            else child.reset();
        }
    }
    matches() { return Object.hasOwn(this.dataset, 'en'); }
    querySelectorAll() {
        return this.children.flatMap(child => [...(child.matches() ? [child] : []), ...child.querySelectorAll()]);
    }
}
function fixture() {
    const root=new Element('div'), window=new EventTarget();
    const document=new EventTarget();
    document.documentElement={};
    document.getElementById=id=>id==='admin-impersonation-reviews'?root:null;
    document.createElement=tag=>new Element(tag);
    document.querySelector=()=>null;
    document.querySelectorAll=()=>root.querySelectorAll();
    window.EV_MESSAGES={};
    let enabled=false, revision=0;
    const context=vm.createContext({
        window, document, Element, Event, AbortController, AbortSignal,
        fetch:async()=>({ok:true,json:async()=>({
            default_language:'en', enabled_languages:enabled?['en','ar']:['en'], revision,
        })}),
    });
    for(const script of ['language-activation.js','locale.js','station-time.js','admin-impersonation-reviews.js']){
        vm.runInContext(fs.readFileSync(path.join(__dirname, '../services/business-api/public',script),'utf8'),context);
        if(script==='language-activation.js') context.EvLanguages=window.EvLanguages;
    }
    const find=(tag, text='')=>{
        const all=[];function walk(n){if(n.tag===tag&&n.textContent.includes(text))all.push(n);n.children.forEach(walk);}walk(root);return all;
    };
    return {root,find,locale:window.EvLocale,setActor:window.EvAdminImpersonationReviews.setActor,
        visibility(hidden) {
            document.hidden=hidden;
            document.dispatchEvent(new Event('visibilitychange'));
        },
        pageEvent(name) {
            window.dispatchEvent(Object.assign(new Event(name),{persisted:true}));
        },
        async allowArabic(value) { enabled=value; revision++; await window.EvLocale.refreshLanguages(); }};
}
const row={id:9,requester_id:2,target_id:3,target_role:'customer',purpose:'support_diagnosis',
    state:'pending',expires_at:'2027-01-01T00:15:00Z',reviewer_id:null,reason_available:true,
    session_granted:false,target_identity_assumed:false,execution_available:false};
const page=(data=[row])=>({data,current_page:1,last_page:1});
test('backgrounding clears the draft and revealed reason without a private refresh',async()=>{
    const ui=fixture(),calls=[];
    const privateReason='Visible private support evidence';
    ui.setActor({role:'admin',id:1},async(p,m)=>{
        calls.push([p,m]);
        return p.endsWith('/reason')?{id:9,reason:privateReason,session_granted:false,execution_available:false}:page();
    });
    const load=ui.find('button','Load review records')[0];
    await load.onclick();
    await ui.find('button','Read private reason')[0].onclick();
    const decide=ui.find('button','Approve for review only')[0].onclick;
    ui.find('textarea')[0].value='unsaved private support reason';
    ui.find('input')[0].value='9';
    await ui.allowArabic(true);
    ui.locale.set('ar');
    ui.visibility(true);
    assert.equal(ui.find('textarea')[0].value,'');
    assert.equal(ui.find('input')[0].value,'');
    assert.equal(ui.find('article').length,0);
    assert.doesNotMatch(ui.root.textContent,/Visible private support evidence/);
    assert.match(ui.root.textContent,/تم مسح تفاصيل المراجعة الخاصة/);
    await load.onclick();
    ui.visibility(false);
    await decide();
    assert.equal(calls.length,2);
    await ui.allowArabic(false);
    assert.match(ui.root.textContent,/Private review details cleared/);
    await load.onclick();
    assert.equal(calls.length,3);
    assert.equal(ui.find('article').length,1);
    assert.doesNotMatch(ui.root.textContent,/Visible private support evidence/);
});

test('a private read started before BFCache pagehide stays sealed after restoration',async()=>{
    const ui=fixture(),calls=[];
    let completeReason, oldSignal;
    ui.setActor({role:'admin',id:1},async(p,m,b,signal)=>{
        calls.push([p,m]);
        if(p.endsWith('/reason')){
            oldSignal=signal;
            return new Promise(resolve=>{completeReason=resolve;});
        }
        return page();
    });
    const load=ui.find('button','Load review records')[0];
    await load.onclick();
    const reading=ui.find('button','Read private reason')[0].onclick();
    ui.pageEvent('pagehide');
    assert.equal(oldSignal.aborted,true);
    await load.onclick();
    ui.pageEvent('pageshow');
    completeReason({id:9,reason:'LATE PRIVATE REASON',session_granted:false,execution_available:false});
    await reading;
    assert.equal(ui.find('article').length,0);
    assert.doesNotMatch(ui.root.textContent,/LATE PRIVATE REASON/);
    assert.equal(calls.length,2);
    await load.onclick();
    assert.equal(calls.length,3);
});

test('returning after an in-flight decision requires an explicit read of the actual outcome',async()=>{
    const ui=fixture(),calls=[];
    let acknowledge, writeSignal, serverRow=row;
    ui.setActor({role:'admin',id:1},async(p,m,b,signal)=>{
        calls.push([p,m]);
        if(m==='POST'){
            writeSignal=signal;
            return new Promise(resolve=>{acknowledge=resolve;});
        }
        return page([serverRow]);
    });
    const load=ui.find('button','Load review records')[0];
    await load.onclick();
    const approve=ui.find('button','Approve for review only')[0].onclick;
    const saving=approve();
    ui.visibility(true);
    ui.visibility(false);
    serverRow={...row,state:'approved_for_review',reviewer_id:1};
    acknowledge(serverRow);
    await saving;
    await approve();
    assert.equal(writeSignal.aborted,true);
    assert.equal(calls.length,2);
    assert.equal(ui.find('article').length,0);
    assert.match(ui.root.textContent,/check the current state before retrying/);
    await load.onclick();
    assert.deepEqual(calls.map(([,method])=>method),['GET','POST','GET']);
    assert.match(ui.root.textContent,/Support diagnosis · Approved for review only/);
});

test('mounted support review follows confirmed language without replacing private evidence or drafts',async()=>{
    const ui=fixture(),calls=[];
    const reason='<b>Private reason العربية</b>';
    ui.setActor({role:'admin',id:1},async(p,m)=>{
        calls.push([p,m]);
        return p.endsWith('/reason')?{id:9,reason,session_granted:false,execution_available:false}:page();
    });
    const load=ui.find('button','Load review records')[0];
    const draft=ui.find('textarea')[0];
    draft.value='Untouched private draft';
    await load.onclick();
    await ui.find('button','Read private reason')[0].onclick();
    ui.locale.set('ar');
    assert.equal(load.textContent,'Load review records');
    await ui.allowArabic(true);
    ui.locale.set('ar');
    assert.equal(load.textContent,'تحميل سجلات المراجعة');
    assert.match(ui.root.textContent,/تشخيص الدعم · قيد الانتظار/);
    assert.equal(ui.find('p',reason).length,1);
    assert.equal(ui.find('textarea')[0],draft);
    assert.equal(draft.value,'Untouched private draft');
    await ui.allowArabic(false);
    assert.equal(load.textContent,'Load review records');
    assert.match(ui.root.textContent,/Support diagnosis · Pending/);
    assert.equal(ui.find('p',reason).length,1);
    assert.equal(calls.length,2);
});
test('no polling or bulk reason disclosure; explicit read remains text only',async()=>{
    const ui=fixture(),calls=[];
    ui.setActor({role:'admin',id:1},async(p,m)=>{
        calls.push([p,m]);return p.endsWith('/reason')?{id:9,reason:'<img src=x>',session_granted:false,execution_available:false}:page();
    });
    assert.equal(calls.length,0);
    await ui.find('button','Load review records')[0].onclick();
    assert.equal(calls.length,1);
    assert.equal(ui.find('button','Approve for review only').length,1);
    await ui.find('button','Read private reason')[0].onclick();
    assert.equal(calls[1][0],'admin/impersonation-reviews/9/reason');
    assert.match(ui.root.textContent,/<img src=x>/);
    assert.equal(ui.find('img').length,0);
    ui.setActor({role:'customer',id:3},()=>{throw Error('unexpected')});
    assert.equal(ui.root.textContent,'');
});
test('self review has no approval and unsafe response is withheld',async()=>{
    const ui=fixture();let result=page();
    ui.setActor({role:'admin',id:2},async()=>result);
    await ui.find('button','Load review records')[0].onclick();
    assert.equal(ui.find('button','Approve for review only').length,0);
    result=page([{...row,execution_available:true}]);
    await ui.find('button','Load review records')[0].onclick();
    assert.equal(ui.find('article').length,0);
    assert.match(ui.root.textContent,/Review unavailable/);
});
test('late private reason and detached decision callbacks cannot cross actor change',async()=>{
    const ui=fixture();let resolve;let calls=0;
    ui.setActor({role:'admin',id:1},p=>{
        calls++;
        return p.endsWith('/reason')?new Promise(r=>{resolve=r}):Promise.resolve(page());
    });
    await ui.find('button','Load review records')[0].onclick();
    const detached=ui.find('button','Approve for review only')[0].onclick;
    const read=ui.find('button','Read private reason')[0].onclick();
    ui.setActor(null,null);
    resolve({id:9,reason:'PRIVATE',session_granted:false,execution_available:false});
    await read;await detached();
    assert.equal(ui.root.textContent,'');
    assert.equal(calls,2);
});
test('independent decision posts review-only intent and refreshes authoritative list',async()=>{
    const ui=fixture(),calls=[];let result=row;
    ui.setActor({role:'admin',id:1},async(p,m,b)=>{
        calls.push({p,m,b});if(m==='POST'){result={...row,state:'approved_for_review',reviewer_id:1};return result;}return page([result]);
    });
    await ui.find('button','Load review records')[0].onclick();
    await ui.find('button','Approve for review only')[0].onclick();
    assert.equal(calls[1].p,'admin/impersonation-reviews/9/decision');
    assert.equal(calls[1].m,'POST');
    assert.equal(calls[1].b.decision,'approve');
    assert.equal(calls.length,3);
    assert.equal(ui.find('button','Approve for review only').length,0);
    assert.match(ui.root.textContent,/Support diagnosis · Approved for review only/);
});

test('detached controls from a replaced review page are inert',async()=>{
    const ui=fixture();let calls=0;
    ui.setActor({role:'admin',id:1},async()=>{calls++;return page();});
    await ui.find('button','Load review records')[0].onclick();
    const old=ui.find('button','Approve for review only')[0].onclick;
    await ui.find('button','Load review records')[0].onclick();
    await old();
    assert.equal(calls,2);
});

test('requester withdraws only pending own review without granting a session',async()=>{
    const ui=fixture(),calls=[];let result=row;
    ui.setActor({role:'admin',id:2},async(p,m,b)=>{
        calls.push({p,m,b});
        if(m==='POST'){result={...row,state:'withdrawn'};return result;}
        return page([result]);
    });
    await ui.find('button','Load review records')[0].onclick();
    assert.equal(ui.find('button','Approve for review only').length,0);
    await ui.find('button','Withdraw my review request')[0].onclick();
    assert.equal(calls[1].p,'admin/impersonation-reviews/9/decision');
    assert.equal(calls[1].b.decision,'withdraw');
    assert.equal(calls.length,3);
    assert.equal(ui.find('button','Withdraw my review request').length,0);
    assert.match(ui.root.textContent,/Support diagnosis · Withdrawn/);
});
test('independent reviewer cannot withdraw another requester review',async()=>{
    const ui=fixture();
    ui.setActor({role:'admin',id:1},async()=>page());
    await ui.find('button','Load review records')[0].onclick();
    assert.equal(ui.find('button','Withdraw my review request').length,0);
});

test('review expiry keeps the server instant and second precision across live locale changes',async()=>{
    const ui=fixture();let calls=0;
    ui.setActor({role:'admin',id:1},async()=>{
        calls++;
        return page([{...row,expires_at:'2027-01-01T04:15:23.001000+04:00'}]);
    });
    await ui.find('button','Load review records')[0].onclick();
    const clock=ui.find('time')[0];
    assert.equal(clock.dateTime,'2027-01-01T00:15:23.001Z');
    assert.match(clock.textContent,/00:15:23 \(UTC\)$/);
    const englishExpiry=clock.textContent;
    await ui.allowArabic(true);
    ui.locale.set('ar');
    assert.equal(ui.find('time')[0],clock);
    assert.notEqual(clock.textContent,englishExpiry);
    assert.equal(clock.textContent,new Intl.DateTimeFormat('ar',{
        timeZone:'UTC',dateStyle:'medium',timeStyle:'medium',hourCycle:'h23',
    }).format(new Date(clock.dateTime))+' (UTC)');
    assert.match(ui.root.textContent,/ينتهي:/);
    await ui.allowArabic(false);
    assert.equal(clock.textContent,englishExpiry);
    assert.equal(calls,1);
});

test('an impossible expiry cannot display an actionable review record',async()=>{
    const ui=fixture();
    ui.setActor({role:'admin',id:1},async()=>page([
        {...row,expires_at:'2027-02-30T00:15:23Z'},
    ]));
    await ui.find('button','Load review records')[0].onclick();
    assert.equal(ui.find('time').length,0);
    assert.equal(ui.find('button','Approve for review only').length,0);
    assert.match(ui.root.textContent,/Review unavailable/);
});

test('database timestamp encodings describe the same UTC review deadline',async()=>{
    const ui=fixture();
    const timestamps=[
        '2027-01-01 04:15:23.001000+04',
        '2027-01-01 05:45:23.001000+05:30',
        '2027-01-01 00:15:23.001000',
    ];
    ui.setActor({role:'admin',id:1},async()=>page(timestamps.map((expires_at,index)=>({
        ...row,id:row.id-index,expires_at,
    }))));
    await ui.find('button','Load review records')[0].onclick();
    assert.deepEqual(ui.find('time').map(clock=>clock.dateTime),[
        '2027-01-01T00:15:23.001Z','2027-01-01T00:15:23.001Z','2027-01-01T00:15:23.001Z',
    ]);
    assert.equal(ui.find('button','Approve for review only').length,3);
});
