'use strict';
const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');
const path = require('node:path');
const {test} = require('node:test');
class Element {
    constructor(tag) { this.tag=tag; this.children=[]; this.value=''; this._text=''; }
    append(...nodes) { this.children.push(...nodes); }
    replaceChildren(...nodes) { this.children=nodes; this._text=''; }
    set textContent(value) { this._text=String(value); this.children=[]; }
    get textContent() { return this._text+this.children.map(n=>n.textContent).join(''); }
    setAttribute() {}
    reset() {}
}
function fixture() {
    const root=new Element('div'), window={};
    vm.runInNewContext(fs.readFileSync(path.join(__dirname,
        '../services/business-api/public/admin-impersonation-reviews.js'),'utf8'),{
        window, document:{getElementById:()=>root, createElement:tag=>new Element(tag)}, AbortController,
    });
    const find=(tag, text='')=>{
        const all=[];function walk(n){if(n.tag===tag&&n.textContent.includes(text))all.push(n);n.children.forEach(walk);}walk(root);return all;
    };
    return {root,find,setActor:window.EvAdminImpersonationReviews.setActor};
}
const row={id:9,requester_id:2,target_id:3,target_role:'customer',purpose:'support_diagnosis',
    state:'pending',expires_at:'2027-01-01T00:15:00Z',reviewer_id:null,decided_at:null,reason_available:true,
    session_granted:false,target_identity_assumed:false,execution_available:false};
const page=(data=[row])=>({data,current_page:1,last_page:1});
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
        calls.push({p,m,b});if(m==='POST'){result={...row,state:'approved_for_review',reviewer_id:1,decided_at:'2027-01-01T00:10:00Z'};return result;}return page([result]);
    });
    await ui.find('button','Load review records')[0].onclick();
    await ui.find('button','Approve for review only')[0].onclick();
    assert.equal(calls[1].p,'admin/impersonation-reviews/9/decision');
    assert.equal(calls[1].m,'POST');
    assert.equal(calls[1].b.decision,'approve');
    assert.equal(calls.length,3);
    assert.equal(ui.find('button','Approve for review only').length,0);
    assert.match(ui.root.textContent,/approved_for_review/);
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

test('contradictory review records and wrong reviewer receipts fail closed',async()=>{
    const ui=fixture();let response=page();let writes=0;
    ui.setActor({role:'admin',id:1},async(p,m)=>{
        if(m==='POST'){writes++;return {...row,state:'approved_for_review',reviewer_id:4,decided_at:'2027-01-01T00:10:00Z'};}
        return response;
    });
    const load=()=>ui.find('button','Load review records')[0].onclick();
    for(const invalid of [{...row,reviewer_id:4},{...row,requester_id:3},{...row,expires_at:'bad-clock'},
        {...row,state:'approved_for_review',reviewer_id:2,decided_at:'2027-01-01T00:10:00Z'},
        {...row,state:'denied',reviewer_id:4,decided_at:'2027-01-01T00:15:00Z'}]){
        response=page([invalid]);await load();
        assert.equal(ui.find('article').length,0);
        assert.match(ui.root.textContent,/Review unavailable/);
    }
    response=page();await load();
    await ui.find('button','Approve for review only')[0].onclick();
    assert.equal(writes,1);
    assert.equal(ui.find('article').length,0);
    assert.match(ui.root.textContent,/Review unavailable/);
});
