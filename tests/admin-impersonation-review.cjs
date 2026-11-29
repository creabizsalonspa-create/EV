"use strict";
const assert = require("node:assert/strict"), fs=require("node:fs"), vm=require("node:vm"), {test}=require("node:test");
class Element {
 constructor(tag){this.tag=tag;this.children=[];this.dataset={};this.value="";this.disabled=false;this._text="";this.isConnected=true;}
 set textContent(value){this._text=String(value);this.children=[];}
 get textContent(){return this._text+this.children.map(x=>x.textContent).join("");}
 append(...items){this.children.push(...items);}
 replaceChildren(...items){this.children=[];this._text="";this.append(...items);}
 setAttribute(){}
}
const nodes=(root,tag)=>[...(root.tag===tag?[root]:[]),...root.children.flatMap(x=>nodes(x,tag))];
const row=(overrides={})=>({id:9,requester_id:2,target_id:3,target_role:"customer",purpose:"support_diagnosis",reason:"Synthetic support review reference",state:"pending",expires_at:"2026-11-29T02:15:00Z",reviewer_id:null,decided_at:null,session_granted:false,target_identity_assumed:false,execution_available:false,...overrides});
const page=(r=row())=>({data:[r],current_page:1,per_page:25,last_page:1,total:1});
function harness(){const root=new Element("div"), events={}, calls=[];let responder=()=>Promise.resolve(page());
 const document={hidden:false,documentElement:{lang:"en"},getElementById:()=>root,createElement:t=>new Element(t),addEventListener:(n,f)=>events[n]=f};
 const window={addEventListener(){}};
 vm.runInNewContext(fs.readFileSync("services/business-api/public/admin-impersonation-review.js","utf8"),{window,document,AbortController});
 const setActor=(id=1,role="admin")=>window.EvAdminImpersonationReview.setActor({id,role},(...args)=>{calls.push(args);return responder(...args);});
 return {root,document,events,calls,setActor,clear:()=>window.EvAdminImpersonationReview.setActor(null,null),respond:fn=>responder=fn,click:label=>{const b=nodes(root,"button").find(x=>x.textContent===label);assert(b,label);return b.onclick();}};
}
test("explicit private review list rejects forged session authority",async()=>{const h=harness();h.setActor();assert.equal(h.calls.length,0);
 h.respond(()=>Promise.resolve(page(row({session_granted:true}))));await h.click("Refresh support reviews");
 assert.match(h.root.textContent,/Reviews unavailable/);assert.equal(nodes(h.root,"article").length,0);
 h.respond(()=>Promise.resolve(page()));await h.click("Refresh support reviews");assert.equal(nodes(h.root,"article").length,1);
});
test("requester cannot approve own review and nonadmin has no UI",async()=>{const h=harness();h.setActor(2);await h.click("Refresh support reviews");
 assert(!nodes(h.root,"button").some(b=>b.textContent==="Approve review only"));h.setActor(3,"customer");assert.equal(h.root.children.length,0);
});
test("mismatched decision receipt clears prior private controls",async()=>{const h=harness();h.setActor();await h.click("Refresh support reviews");
 h.respond(()=>Promise.resolve(row({state:"approved_for_review",reviewer_id:1,target_id:4,decided_at:"2026-11-29T02:10:00Z"})));
 await h.click("Approve review only");assert.match(h.root.textContent,/Decision unconfirmed/);assert.equal(nodes(h.root,"article").length,0);assert.equal(h.calls.length,2);
});
test("late response after logout cannot recreate private reviews",async()=>{const h=harness();h.setActor();let release;h.respond(()=>new Promise(r=>release=r));
 const reading=h.click("Refresh support reviews");h.clear();release(page());await reading;assert.equal(h.root.children.length,0);assert(h.calls[0][3].aborted);
});
