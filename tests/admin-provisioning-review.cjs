'use strict';
const assert=require('node:assert/strict');
const fs=require('node:fs'), vm=require('node:vm'), path=require('node:path');
const {test}=require('node:test');
class Element {
    constructor(tag){this.tag=tag;this.children=[];this.dataset={};this.value='';this._text='';}
    append(...items){this.children.push(...items);}
    replaceChildren(...items){this.children=items;this._text='';}
    setAttribute(){}
    set textContent(v){this._text=String(v);this.children=[];}
    get textContent(){return this._text+this.children.map(n=>n.textContent).join('');}
}
function fixture(lang='en'){
    const root=new Element('div'), events={}, window={addEventListener:(e,fn)=>{events[e]=fn;}};
    const document={documentElement:{lang},hidden:false,getElementById:()=>root,createElement:t=>new Element(t),
        addEventListener:(e,fn)=>{events[e]=fn;}};
    vm.runInNewContext(fs.readFileSync(path.join(__dirname,'../services/business-api/public/admin-provisioning-review.js'),'utf8'),{window,document,AbortController});
    function find(tag){const matches=[];function walk(n){if(n.tag===tag)matches.push(n);n.children.forEach(walk);}walk(root);return matches;}
    const submit=id=>{find('input')[0].value=id;return find('form')[0].onsubmit({preventDefault(){}});};
    return {root,document,events,find,submit,setActor:window.EvAdminProvisioningReview.setActor};
}
const data={station_id:9,source:'simulator',state:'inventory_mapped',owned_site_count:1,inconsistent_site_count:0,
    charger_count:1,inconsistent_charger_count:0,connector_count:2,consistent_mapping_count:2,unmapped_connector_count:0,
    inconsistent_station_mapping_count:0,foreign_station_mapping_count:0,as_of:'2026-11-29T03:00:00.000000Z',evidence:'LOCAL_INVENTORY_ASSOCIATIONS_ONLY',
    physical_connectivity_verified:false,production_provisioning_verified:false,commands_sent:false,external_requests_sent:false};
test('only current Admin may explicitly inspect exact station, with no automatic network activity',async()=>{
    const ui=fixture(),calls=[];
    ui.setActor({role:'vendor'},async()=>{throw Error('unexpected');});
    assert.equal(ui.root.children.length,0);
    ui.setActor({role:'admin'},async(p,m)=>{calls.push([p,m]);return data;});
    assert.equal(calls.length,0);
    for(const value of ['09','0','9007199254740992','1e2'])await ui.submit(value);
    assert.equal(calls.length,0);
    await ui.submit('9');
    assert.deepEqual(calls,[['admin/operations/provisioning/9','GET']]);
    assert.match(ui.root.textContent,/Inventory mapped locally/);
    assert.match(ui.root.textContent,/Physical connectivity and production provisioning are not verified/);
});
test('wrong identity, unsafe flags, inconsistent counts and impossible clocks are withheld',async()=>{
    const ui=fixture();let result;
    ui.setActor({role:'admin'},async()=>result);
    for(const patch of [{station_id:10},{commands_sent:true},{inconsistent_site_count:1},{unmapped_connector_count:1},{as_of:'2026-02-30T00:00:00Z'}]){
        result={...data,...patch};await ui.submit('9');
        assert.match(ui.root.textContent,/Inventory review unavailable/);
        assert.equal(ui.find('dl').length,0);
    }
});
test('station change and logout fence delayed private observations',async()=>{
    const ui=fixture();let release;
    ui.setActor({role:'admin'},()=>new Promise(resolve=>{release=resolve;}));
    const first=ui.submit('9');
    ui.find('input')[0].value='10';ui.find('input')[0].oninput();
    release(data);await first;assert.equal(ui.find('dl').length,0);
    const second=ui.submit('9');
    ui.setActor(null,null);release(data);await second;
    assert.equal(ui.root.textContent,'');
});
test('visibility clears observations and Arabic discrepancy labels remain explicit',async()=>{
    const ui=fixture('ar');
    ui.setActor({role:'admin'},async()=>({...data,state:'association_review_required',inconsistent_charger_count:1}));
    await ui.submit('9');
    assert.match(ui.root.textContent,/تتطلب الارتباطات مراجعة/);
    assert.match(ui.root.textContent,/أجهزة الشحن غير المتطابقة/);
    ui.document.hidden=true;ui.events.visibilitychange();
    assert.equal(ui.find('dl').length,0);
    ui.events.pagehide();assert.equal(ui.root.textContent,'');
});

test('outbound station mapping discrepancies require explicit association review',async()=>{
    const ui=fixture();let result={...data,foreign_station_mapping_count:1,
        consistent_mapping_count:1,unmapped_connector_count:1,state:'incomplete'};
    ui.setActor({role:'admin'},async()=>result);
    await ui.submit('9');
    assert.match(ui.root.textContent,/Inventory review unavailable/);
    assert.equal(ui.find('dl').length,0);
    result={...result,state:'association_review_required'};
    await ui.submit('9');
    assert.match(ui.root.textContent,/Association review required/);
    assert.match(ui.root.textContent,/Owned connectors mapped to other stations/);
    result={...data};delete result.foreign_station_mapping_count;
    await ui.submit('9');
    assert.equal(ui.find('dl').length,0);
});
