// Source-backed browser regression; Admin-only catalog curation and customer linking.
const assert = require('node:assert/strict');
// The customer catalog must be mounted in the actual Blade page, not only
// supplied by mocks. Otherwise clearing identity before sign-in throws and
// prevents the browser from posting credentials.
const pageSource = require('node:fs').readFileSync('services/business-api/resources/views/platform.blade.php', 'utf8');
assert.equal((pageSource.match(/id="vehicle-model-customer"/g) || []).length, 1,
  'customer model root must exist exactly once in the rendered page template');
assert.match(pageSource, /id="garage"[\s\S]*id="vehicle-list"[\s\S]*id="vehicle-model-customer"/,
  'customer model root must belong to the customer vehicle workspace');
const fs = require('node:fs');
const vm = require('node:vm');
class Element {
  constructor(tag) {
    this.tag=tag;this.children=[];this.dataset={};this.textContent='';
    this.attributes={};this.name='';this.value='';this.checked=false;this.disabled=false;
  }
  append(...children) {
    for(const child of children){
      if(this.tag==='select'&&child.tag==='option'&&!this.value)this.value=child.value;
      child.parent=this;this.children.push(child);
    }
  }
  prepend(...children) {children.forEach(c=>c.parent=this);this.children.unshift(...children);}
  replaceChildren(...children){this.children=[];this.append(...children);}
  setAttribute(k,v){this.attributes[k]=v;}
  removeAttribute(k){delete this.attributes[k];}
  remove(){if(this.parent)this.parent.children=this.parent.children.filter(x=>x!==this);}
  querySelector(selector){
    const match=node=>
      selector==='[data-vehicle-model-message]'&&node.dataset.vehicleModelMessage==='yes'||
      selector==='[data-vehicle-model-picker]'&&node.dataset.vehicleModelPicker==='yes';
    const visit=node=>{
      if(match(node))return node;
      for(const child of node.children){const found=visit(child);if(found)return found;}
      return null;
    };
    return visit(this);
  }
}
const document={documentElement:{lang:'en'},createElement:tag=>new Element(tag)};
const window={};
const path='services/business-api/public/vehicle-model-catalog.js';
vm.runInNewContext(fs.readFileSync(path,'utf8'),{window,document,URLSearchParams,Number,Object},{filename:path});
assert.equal(typeof window.VehicleModelCatalog.create,'function');
function visit(node,predicate){
  if(predicate(node))return node;
  for(const child of node.children){const result=visit(child,predicate);if(result)return result;}
  return null;
}
function label(node){return [node.textContent,...node.children.map(label)].join(' ');}
const model={
  id:7,make:'Curation test',model:'EV-A',variant:null,model_year:2026,
  connector_type:'CCS2',source_url:'https://example.com/ev-a',
  revision:1,published:true,provenance:'ADMIN_CURATED_UNVERIFIED',
};
const secondModel={...model,id:8,model:'EV-B',source_url:'https://example.com/ev-b'};
const adminRoot=document.createElement('section'),customerRoot=document.createElement('section');
let actor={id:3,role:'customer'},epoch=1;
const sent=[];
let activeModelId=null, delayNextLink=false, releasePendingLink=null;
let delayNextCreate=false, releasePendingCreate=null;
let delayNextUnlink=false, releasePendingUnlink=null;
let delayNextArchive=false, releasePendingArchive=null;
let poisonNextVehicleGet=false, poisonNextCatalogGet=false, poisonNextLink=false;
let duplicateNextCatalog=false, poisonNextAdminWrite=false;
let holdNextCatalogGet=false,releaseCatalogGet=null;
const api=async(path,method='GET',body)=>{
  sent.push({path,method,body});
  if(path==='vehicles/12/model'&&method==='GET'){
    const bad=poisonNextVehicleGet;poisonNextVehicleGet=false;
    return {vehicle_id:bad?999:12,vehicle_connector_type:'CCS2',
      does_not_override_connector:true,
      model_id:activeModelId,model:activeModelId===8?secondModel:activeModelId===7?model:null};
  }
  if(path.startsWith('vehicle-models?')){
    if(holdNextCatalogGet){
      holdNextCatalogGet=false;
      await new Promise(resolve=>{releaseCatalogGet=resolve;});
    }
    const bad=poisonNextCatalogGet;poisonNextCatalogGet=false;
    const duplicate=duplicateNextCatalog;duplicateNextCatalog=false;
    return {data:bad?[{...model,provenance:'MANUFACTURER_CERTIFIED'}]:duplicate?[model,model]:[model,secondModel],
      last_page:1,current_page:1,total:2};
  }
  if(path==='vehicles/13/model'&&method==='GET')
    return {vehicle_id:13,vehicle_connector_type:'CCS2',does_not_override_connector:true,
      model_id:null,model:null};
  if(path==='vehicles/12/model'&&method==='PUT'){
    if(delayNextLink){
      delayNextLink=false;
      await new Promise(resolve=>{releasePendingLink=resolve;});
    }
    if(body.model_id===null && delayNextUnlink){
      delayNextUnlink=false;
      await new Promise(resolve=>{releasePendingUnlink=resolve;});
    }
    // Mirror backend optimistic revision ownership for delayed writes.
    if(body.expected_model_id!==activeModelId){
      const conflict=new Error('Model link changed');
      conflict.status=409;throw conflict;
    }
    activeModelId=body.model_id;
    const bad=poisonNextLink;poisonNextLink=false;
    return {vehicle_id:bad?999:12,vehicle_connector_type:'CCS2',
      does_not_override_connector:true,model_id:body.model_id,
      model:activeModelId===8?secondModel:activeModelId===7?model:null};
  }
  if(path==='vehicle-models/7'&&method==='PUT'){
    if(delayNextArchive){
      delayNextArchive=false;
      await new Promise(resolve=>{releasePendingArchive=resolve;});
    }
    return {...body,id:7,revision:2,provenance:'ADMIN_CURATED_UNVERIFIED'};
  }
  if(path==='vehicle-models'&&method==='POST'){
    if(delayNextCreate){
      delayNextCreate=false;
      await new Promise(resolve=>{releasePendingCreate=resolve;});
    }
    const bad=poisonNextAdminWrite;poisonNextAdminWrite=false;
    return {...body,id:9,revision:bad?2:1,provenance:'ADMIN_CURATED_UNVERIFIED'};
  }
  throw Error('unexpected API path '+path);
};
const view=window.VehicleModelCatalog.create({adminRoot,customerRoot,api,actor:()=>actor,epoch:()=>epoch});
(async()=>{
  await view.setActor(actor);
  view.renderGarage([{id:12,name:'Family EV',connector_type:'CCS2'}]);
  const selectButton=visit(customerRoot,n=>n.tag==='button'&&label(n).includes('Select catalog model'));
  assert.ok(selectButton);
  const loading = selectButton.onclick();
  view.renderGarage([{id:12,name:'Family EV refreshed',connector_type:'CCS2'}]);
  await loading;
  assert.match(label(customerRoot),/Curation test EV-A/);
  assert.ok(customerRoot.querySelector('[data-vehicle-model-picker]'));
  assert.ok(sent.some(c=>c.path.includes('connector_type=CCS2')));
  const save=visit(customerRoot,n=>n.tag==='button'&&label(n).includes('Link selected model'));
  assert.ok(save);
  await save.onclick();
  const putAfterFirst=sent.filter(c=>c.method==='PUT').length;
  await save.onclick();
  assert.equal(sent.filter(c=>c.method==='PUT').length,putAfterFirst,
    'Detached model-link control cannot issue a second mutation');
  assert.deepEqual(JSON.parse(JSON.stringify(sent.find(c=>c.method==='PUT').body)),{
    model_id:7,expected_model_id:null,
  });
  assert.match(label(customerRoot),/Model linked/);
  // Link the second option, then ensure the picker stays on it after the PUT
  // and after a same-owner garage refresh (not the first catalog entry).
  const secondSelect=visit(customerRoot,n=>n.tag==='select');
  secondSelect.value='8';
  const secondSave=visit(customerRoot,n=>n.tag==='button'&&label(n).includes('Link selected model'));
  await secondSave.onclick();
  assert.equal(activeModelId,8);
  const afterSave=visit(customerRoot,n=>n.tag==='select');
  assert.equal(afterSave.value,'8');
  assert.match(label(customerRoot),/EV-B/);
  view.renderGarage([{id:12,name:'Family EV latest',connector_type:'CCS2'}]);
  assert.match(label(customerRoot),/Model linked/);
  assert.ok(customerRoot.querySelector('[data-vehicle-model-picker]'));
  assert.equal(visit(customerRoot,n=>n.tag==='select').value,'8');
  // A pending link response from vehicle 12 must not populate vehicle 13's
  // picker after switching, even if the GET for 13 finished first.
  delayNextLink=true;
  const pendingSave=visit(customerRoot,n=>n.tag==='button'&&label(n).includes('Link selected model')).onclick();
  view.renderGarage([
    {id:12,name:'Family EV latest',connector_type:'CCS2'},
    {id:13,name:'Other EV',connector_type:'CCS2'},
  ]);
  const other=visit(customerRoot,n=>n.tag==='li'&&label(n).includes('Other EV'));
  assert.ok(other);
  await visit(other,n=>n.tag==='button'&&label(n).includes('Select catalog model')).onclick();
  assert.match(label(customerRoot),/No catalog model associated/);
  assert.equal(typeof releasePendingLink,'function');
  releasePendingLink();
  await pendingSave;
  const searchAgain=visit(customerRoot,n=>n.tag==='button'&&label(n).includes('Search catalog'));
  assert.ok(searchAgain);
  searchAgain.onclick();
  await new Promise(resolve=>setImmediate(resolve));
  assert.match(label(customerRoot),/No catalog model associated/);
  assert.doesNotMatch(label(customerRoot),/Current: Curation test EV-B/);
  // When the vehicle disappears, discard panel and linked model immediately.
  view.renderGarage([]);
  assert.equal(customerRoot.querySelector('[data-vehicle-model-picker]'), null);
  assert.doesNotMatch(fs.readFileSync(path,'utf8'),/\.innerHTML\s*=/);
  // A reused actor object is not sufficient proof of the same logged-in
  // session. Clear all catalog UI and old vehicle selections on epoch change.
  view.renderGarage([{id:12,name:'Same object prior session',connector_type:'CCS2'}]);
  assert.ok(customerRoot.children.length>0);
  epoch++;
  await view.setActor(actor);
  assert.equal(customerRoot.children.length,0,
    'Reauthentication with identical actor must clear previous catalog DOM');
  view.renderGarage([{id:12,name:'New session',connector_type:'CCS2'}]);
  assert.match(label(customerRoot),/New session/);
  epoch++;
  view.renderGarage([{id:12,name:'Delayed stale garage',connector_type:'CCS2'}]);
  assert.equal(customerRoot.children.length,0,
    'Garage callback from old auth epoch must not preserve a stale vehicle list');
  await view.setActor(actor);
  view.renderGarage([{id:12,name:'Stale link vehicle',connector_type:'CCS2'}]);
  const oldPicker=visit(customerRoot,n=>n.tag==='button'&&
    label(n).includes('Select catalog model'));
  await oldPicker.onclick();
  const staleLink=visit(customerRoot,n=>n.tag==='button'&&
    label(n).includes('Link selected model'));
  assert.ok(staleLink);
  const beforeLink=sent.filter(c=>c.method==='PUT').length;
  epoch++;
  await staleLink.onclick();
  assert.equal(sent.filter(c=>c.method==='PUT').length,beforeLink,
    'Former customer session may not write a model association');
  await view.setActor(actor);
  // A delayed customer link conflict must not override a newer unlink UI.
  view.renderGarage([{id:12,name:'Concurrency car',connector_type:'CCS2'}]);
  const openConcurrency=visit(customerRoot,n=>n.tag==='button'&&
    label(n).includes('Select catalog model'));
  await openConcurrency.onclick();
  const heldLink=visit(customerRoot,n=>n.tag==='button'&&
    label(n).includes('Link selected model'));
  delayNextLink=true;
  const heldPromise=heldLink.onclick();
  assert.equal(typeof releasePendingLink,'function');
  const unlink=visit(customerRoot,n=>n.tag==='button'&&
    label(n).includes('Remove model association'));
  delayNextUnlink=true;
  const pendingUnlink=unlink.onclick();
  assert.equal(typeof releasePendingUnlink,'function');
  const firstUnlinkCalls=sent.filter(c=>c.method==='PUT'&&
    c.path==='vehicles/12/model'&&c.body.model_id===null).length;
  await unlink.onclick();
  assert.equal(sent.filter(c=>c.method==='PUT'&&
    c.path==='vehicles/12/model'&&c.body.model_id===null).length,firstUnlinkCalls,
    'Double-clicking unlink must not send two competing requests');
  releasePendingUnlink();
  await pendingUnlink;
  assert.match(label(customerRoot),/Model link removed/);
  releasePendingLink();
  await heldPromise;
  assert.match(label(customerRoot),/Model link removed/,
    'Stale link error must not hide latest unlink');
  assert.doesNotMatch(label(customerRoot),/Link changed; refresh before saving/,
    'Stale error must not overwrite latest model panel');
  const closedLink=visit(customerRoot,n=>n.tag==='button'&&
    label(n).includes('Link selected model'));
  const closePicker=visit(customerRoot,n=>n.tag==='button'&&
    label(n).includes('Close model picker'));
  assert.ok(closedLink&&closePicker);
  const beforeClosePut=sent.filter(c=>c.method==='PUT').length;
  closePicker.onclick();
  await closedLink.onclick();
  assert.equal(sent.filter(c=>c.method==='PUT').length,beforeClosePut,
    'Closed picker must revoke detached model-link actions');
  // Mismatched vehicle links and invalid catalog provenance must never
  // appear as a successful association or certified connector claim.
  view.renderGarage([{id:12,name:'Source validation EV',connector_type:'CCS2'}]);
  const validationOpen=visit(customerRoot,n=>n.tag==='button'&&
    label(n).includes('Select catalog model'));
  assert.ok(validationOpen);
  poisonNextVehicleGet=true;
  await validationOpen.onclick();
  assert.match(label(customerRoot),/Unexpected vehicle model response/,
    'Mismatched vehicle GET must be rejected');
  assert.equal(customerRoot.querySelector('[data-vehicle-model-picker]'),null);
  poisonNextCatalogGet=true;
  await validationOpen.onclick();
  assert.match(label(customerRoot),/Unexpected curated model catalog/,
    'Unverified model provenance cannot masquerade as curated');
  assert.equal(customerRoot.querySelector('[data-vehicle-model-picker]'),null);
  duplicateNextCatalog=true;
  await validationOpen.onclick();
  assert.match(label(customerRoot),/Unexpected curated model catalog/);
  assert.equal(customerRoot.querySelector('[data-vehicle-model-picker]'),null);
  await validationOpen.onclick();
  assert.ok(customerRoot.querySelector('[data-vehicle-model-picker]'));
  const refreshedSearch=visit(customerRoot,n=>n.tag==='button'&&
    label(n).includes('Search catalog'));
  holdNextCatalogGet=true;
  refreshedSearch.onclick();
  assert.equal(customerRoot.querySelector('[data-vehicle-model-picker]'),null,
    'Previous model choices must hide synchronously while filtering');
  assert.equal(typeof releaseCatalogGet,'function');
  releaseCatalogGet();
  await new Promise(resolve=>setImmediate(resolve));
  assert.ok(customerRoot.querySelector('[data-vehicle-model-picker]'),
    'Latest valid catalog results should render after their response');
  const poisonLink=visit(customerRoot,n=>n.tag==='button'&&
    label(n).includes('Link selected model'));
  poisonNextLink=true;
  await poisonLink.onclick();
  assert.match(label(customerRoot),/Unexpected vehicle model response/,
    'Wrong-vehicle PUT response must not display successful link');
  assert.equal(customerRoot.querySelector('[data-vehicle-model-picker]'),null);
  const priorWrites=sent.filter(c=>c.method==='PUT').length;
  await poisonLink.onclick();
  assert.equal(sent.filter(c=>c.method==='PUT').length,priorWrites);
  actor={id:10,role:'admin'};epoch++;
  await view.setActor(actor);
  assert.equal(customerRoot.children.length,0);
  assert.match(label(adminRoot),/Curated vehicle model catalog/);
  const form=visit(adminRoot,n=>n.tag==='form'&&n.className==='vehicle-model-admin-form');
  assert.ok(form);
  visit(form,n=>n.name==='make').value='New brand';
  visit(form,n=>n.name==='model').value='Model Z';
  visit(form,n=>n.name==='source_url').value='https://example.com/model-z';
  await form.onsubmit({preventDefault(){}});
  assert.ok(sent.find(c=>c.path==='vehicle-models'&&c.method==='POST'));
  assert.match(label(adminRoot),/Catalog entry saved/);
  const malformedForm=visit(adminRoot,n=>n.tag==='form'&&n.className==='vehicle-model-admin-form');
  visit(malformedForm,n=>n.name==='make').value='Malformed brand';
  visit(malformedForm,n=>n.name==='model').value='Malformed record';
  visit(malformedForm,n=>n.name==='source_url').value='https://example.com/malformed';
  poisonNextAdminWrite=true;
  await malformedForm.onsubmit({preventDefault(){}});
  assert.match(label(adminRoot),/Catalog write not confirmed/);
  assert.equal(visit(adminRoot,n=>n.className==='vehicle-model-admin-form'),null);
  const malformedCount=sent.filter(c=>c.method==='POST').length;
  await malformedForm.onsubmit({preventDefault(){}});
  assert.equal(sent.filter(c=>c.method==='POST').length,malformedCount);
  await visit(adminRoot,n=>n.tag==='button'&&label(n).includes('Refresh catalog')).onclick();
  assert.ok(visit(adminRoot,n=>n.className==='vehicle-model-admin-form'));
  // Deferred Admin create must not dismiss a more recent edit form.
  const pendingForm=visit(adminRoot,n=>n.tag==='form'&&
    n.className==='vehicle-model-admin-form');
  visit(pendingForm,n=>n.name==='make').value='Deferred brand';
  visit(pendingForm,n=>n.name==='model').value='Pending record';
  visit(pendingForm,n=>n.name==='source_url').value='https://example.com/pending';
  delayNextCreate=true;
  const pendingCreate=pendingForm.onsubmit({preventDefault(){}});
  assert.equal(typeof releasePendingCreate,'function');
  const editOther=visit(adminRoot,n=>n.tag==='button'&&label(n).trim()==='Edit');
  assert.ok(editOther);
  editOther.onclick();
  assert.match(label(adminRoot),/Edit catalog record/);
  releasePendingCreate();
  await pendingCreate;
  assert.match(label(adminRoot),/Edit catalog record/,
    'Earlier create response must not discard newly selected Admin edit');
  const archiveButton=visit(adminRoot,n=>n.tag==='button'&&label(n).trim()==='Archive');
  assert.ok(archiveButton);
  delayNextArchive=true;
  const pendingArchive=archiveButton.onclick();
  assert.equal(typeof releasePendingArchive,'function');
  const archiveCount=sent.filter(c=>c.method==='PUT'&&c.path==='vehicle-models/7').length;
  await archiveButton.onclick();
  assert.equal(sent.filter(c=>c.method==='PUT'&&c.path==='vehicle-models/7').length,archiveCount,
    'Repeated archive clicks must not issue a second versioned update');
  releasePendingArchive();
  await pendingArchive;
  const postAfterCreate=sent.filter(c=>c.path==='vehicle-models'&&c.method==='POST').length;
  await form.onsubmit({preventDefault(){}});
  assert.equal(sent.filter(c=>c.path==='vehicle-models'&&c.method==='POST').length,postAfterCreate,
    'Detached Admin create form cannot submit again after rerender');
  const staleAdminForm=visit(adminRoot,n=>n.tag==='form'&&
    n.className==='vehicle-model-admin-form');
  assert.ok(staleAdminForm);
  const beforeStale=sent.filter(c=>['POST','PUT'].includes(c.method)).length;
  epoch++;
  await staleAdminForm.onsubmit({preventDefault(){}});
  assert.equal(sent.filter(c=>['POST','PUT'].includes(c.method)).length,beforeStale,
    'Old Admin form cannot submit under a new authenticated session');
  await view.setActor(actor);
  assert.match(label(adminRoot),/Curated vehicle model catalog/,
    'Reused Admin object must reload after a new auth epoch');
  view.clear();
  assert.equal(adminRoot.children.length,0);
  console.log('PASS: customer model association, connector-filtered options, Admin curation and cross-account clearing.');
})().catch(e=>{console.error(e);process.exitCode=1;});
