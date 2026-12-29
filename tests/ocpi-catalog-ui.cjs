const { chromium } = require('playwright');
const assert = require('node:assert/strict');
(async () => {
    const browser = await chromium.launch({headless:true,executablePath:process.env.EV_CHROMIUM_PATH || undefined,args:['--no-sandbox']});
    try {
        for (const ar of [false,true]) {
            const page = await browser.newPage();
            await page.setContent(`<html lang="${ar?'ar':'en'}"><body><section id="public"></section><section id="private"></section></body></html>`);
            await page.addScriptTag({path:'services/business-api/public/roaming.js'});
            await page.evaluate(async () => {
                window.writes = 0;
                window.unsafeCredentials = false;
                window.extendedCredentials = false;
                window.forgedReviewReadiness = false;
                window.forgedReceiverNegotiation = false;
                window.currentActor = {id:1,role:'vendor'};
                window.EvLocale = {text:value=>value,attribute:(n,k,v)=>n.setAttribute(k,v)};
                const paged = data => ({data,current_page:1,last_page:1,total:data.length});
                window.workspace = window.createRoamingWorkspace({
                    publicRoot:document.querySelector('#public'),privateRoot:document.querySelector('#private'),
                    actor:()=>window.currentActor,notice:error=>{throw error;},
                    ui:(tag,text)=>{const n=document.createElement(tag);n.textContent=text;return n;},
                    api:async (path,method='GET')=>{
                        if (method!=='GET') { window.writes++; throw Error('Unexpected write'); }
                        if (path.includes('/credentials')) return {
                            configured:true,state:'active',charging_commands_enabled:window.unsafeCredentials,billing_eligible:false,
                            configured_receiver_modules:['locations','tariffs'],active_receiver_modules:[],available_actions:[],operations:paged([]),
                            ...(window.extendedCredentials ? {capability_matrix:{
                                evidence:'NEGOTIATED_AND_CONFIGURED_SOFTWARE_ONLY',peer_role:'CPO',local_role:'EMSP',credentials_current:true,
                                live_roaming_verified:false,physical_availability_verified:false,partner_conformance_verified:false,payment_authority:false,
                                contract_review_required:true,contract_review_permits_new_work:false,local_token_sender_configured:true,
                                local_token_sender_credential_ready:true,partner_token_receiver_negotiated:true,partner_command_receiver_negotiated:true,
                                sandbox_command_policy_ready:false,sandbox_reservation_policy_ready:false,
                                modules:['locations','tariffs','sessions','cdrs'].map(module=>({
                                    module,partner_sender_negotiated:true,partner_read_request_ready:window.forgedReviewReadiness||['sessions','cdrs'].includes(module),
                                    local_receiver_configured:true,local_receiver_active:true,local_sender_configured:false,
                                    local_sender_active:false,sandbox_delivery_software_enabled:false,
                                    partner_receiver_negotiated:module==='locations' ? (window.forgedReceiverNegotiation ? 'true' : true) : false
                                }))
                            }} : {})
                        };
                        if (path.includes('/records/tariffs')) return paged([{id:4,external_id:'retired-1',catalog_retired:true,normalized:{currency:'EUR',elements:[]},payload:{token:'PRIVATE-PARTNER-TOKEN'}}]);
                        if (path.startsWith('ocpi/providers')) return paged([{id:7,name:'Approved partner',authorized:true,version:'2.2.1'}]);
                        return paged([]);
                    }
                });
                await window.workspace.setActor();
            });
            await page.getByRole('button',{name:'Roaming credentials',exact:true}).click();
            assert.equal(await page.getByText(ar?'استقبال الشريك المهيأ: locations, tariffs':'Configured partner reception: locations, tariffs',{exact:true}).count(),1);
            assert.equal(await page.getByText(ar?'استقبال التفويض النشط: —':'Active credential reception: —',{exact:true}).count(),1);
            // Provider responses cannot promote credentials to charging or billing
            // authority, even when a buggy peer/backend labels them active.
            await page.evaluate(() => { window.unsafeCredentials = true; });
            await page.getByRole('button',{name:'Roaming credentials',exact:true}).click();
            assert.equal(await page.getByText('Roaming credentials unavailable',{exact:true}).count(),1);
            assert.equal(await page.getByText(ar?'استقبال الشريك المهيأ: locations, tariffs':'Configured partner reception: locations, tariffs',{exact:true}).count(),0);
            await page.evaluate(() => { window.unsafeCredentials = false; window.extendedCredentials = true; });
            await page.getByRole('button',{name:'Roaming credentials',exact:true}).click();
            await page.getByText(ar?'مراجعة العقد للعمل الجديد: لا':'Contract review permits new work: no',{exact:false}).waitFor();
            assert.equal(await page.getByText(ar?'locations: قراءة الشريك نعم · جاهزية طلب القراءة لا':'locations: Partner read yes · Read request ready no',{exact:false}).count(),1);
            assert.equal(await page.getByText(ar?'sessions: قراءة الشريك نعم · جاهزية طلب القراءة نعم':'sessions: Partner read yes · Read request ready yes',{exact:false}).count(),1);
            assert.equal(await page.getByText(ar?'مستقبل الشريك المتفاوض عليه نعم':'Peer receiver negotiated yes',{exact:false}).count(),1);
            await page.evaluate(() => { window.forgedReceiverNegotiation = true; });
            await page.getByRole('button',{name:'Roaming credentials',exact:true}).click();
            await page.getByText('Roaming credentials unavailable',{exact:true}).waitFor();
            await page.evaluate(() => { window.forgedReceiverNegotiation = false; window.forgedReviewReadiness = true; });
            await page.getByRole('button',{name:'Roaming credentials',exact:true}).click();
            await page.getByText('Roaming credentials unavailable',{exact:true}).waitFor();
            assert.equal(await page.getByText(ar?'مراجعة العقد للعمل الجديد: لا':'Contract review permits new work: no',{exact:false}).count(),0);
            await page.evaluate(() => { window.extendedCredentials = false; window.forgedReviewReadiness = false; });
            await page.getByRole('button',{name:'Roaming tariffs',exact:true}).click();
            assert.equal(await page.getByText(ar?'تعرفة مسحوبة من الشريك. محفوظة للسجل فقط وليست عرضاً حالياً.':'Withdrawn partner tariff. Historical source only; not a current offer.',{exact:true}).count(),1);
            assert.equal(await page.getByText('PRIVATE-PARTNER-TOKEN').count(),0);
            assert.equal(await page.evaluate(()=>window.writes),0);
            await page.evaluate(async ()=>{window.currentActor=null;await window.workspace.setActor();});
            assert.equal(await page.getByText('retired-1',{exact:true}).count(),0);
            await page.close();
        }
        const admin = await browser.newPage();
        let policy = {default_language:'en',enabled_languages:['en'],revision:1};
        await admin.route('https://language-policy.example.test/**',route=>{
            const path=new URL(route.request().url()).pathname;
            if(path==='/api/regions')return route.fulfill({json:policy});
            return route.fulfill({contentType:'text/html',body:'<section id="public"></section><section id="private"></section>'});
        });
        await admin.goto('https://language-policy.example.test/');
        await admin.evaluate(() => { localStorage.setItem('creabiz.locale','ar'); });
        for(const file of ['locale-data','language-activation','locale','roaming']) await admin.addScriptTag({path:`services/business-api/public/${file}.js`});
        await admin.evaluate(async () => {
            await window.EvLanguages.refresh();
            window.enrollmentReads = 0;
            window.credentialReads = 0;
            window.credentialWrites = 0;
            const paged = data => ({data,current_page:1,last_page:1,total:data.length});
            window.workspace = window.createRoamingWorkspace({
                publicRoot:document.querySelector('#public'),privateRoot:document.querySelector('#private'),
                actor:()=>({id:3,role:'admin'}),notice:error=>{throw error;},
                ui:(tag,key,values)=>window.EvLocale.bind(document.createElement(tag),key,values),
                api:async(path,method='GET')=>{
                    if(method!=='GET') { window.credentialWrites++; throw Error('Unexpected credential action'); }
                    if(path.endsWith('/credentials?page=1')) {
                        window.credentialReads++;
                        return {configured:true,state:'active',charging_commands_enabled:false,billing_eligible:false,
                            configured_receiver_modules:['locations'],active_receiver_modules:[],available_actions:['rotate'],
                            bootstrap_expires_at:'2026-12-29T09:00:00Z',operations:paged([])};
                    }
                    if(path==='ocpi/providers?page=1') return paged([{id:7,name:'Approved fixture partner',authorized:true,version:'2.2.1'}]);
                    if(path==='ocpi/connection-options') { window.enrollmentReads++; return paged([{key:'approved-fixture',configuration_valid:true,assigned:false}]); }
                    if(path==='ocpi/owner-options?page=1') { window.enrollmentReads++; return paged([{id:4,name:'Fixture vendor'}]); }
                    return paged([]);
                }
            });
            await window.workspace.setActor();
        });
        assert.equal(await admin.locator('html').getAttribute('lang'),'en');
        const enrollment=admin.locator('[data-ocpi-registration]');
        await enrollment.locator('[name=name]').fill('Synthetic provider enrollment draft');
        await enrollment.locator('[name=owner_search]').fill('Fixture vendor');
        const assertEnrollment=async()=>{
            assert.equal(await enrollment.locator('[name=name]').inputValue(),'Synthetic provider enrollment draft');
            assert.equal(await enrollment.locator('[name=owner_search]').inputValue(),'Fixture vendor');
            assert.equal(await enrollment.locator('[name=connection_key]').inputValue(),'approved-fixture');
            assert.equal(await enrollment.locator('[name=owner_id]').inputValue(),'4');
            assert.equal(await admin.evaluate(()=>window.enrollmentReads),2);
        };
        await admin.getByRole('button',{name:'Partner credentials',exact:true}).click();
        const note=admin.getByRole('textbox',{name:'Operator approval note',exact:true});
        await note.fill('Synthetic approval note retained');
        const originalNote=await note.elementHandle();
        const setArabicAvailable=async enabled=>{
            policy={...policy,enabled_languages:enabled?['en','ar']:['en'],revision:policy.revision+1};
            await admin.evaluate(()=>window.EvLanguages.refresh({force:true}));
        };
        await setArabicAvailable(true);
        assert.equal(await admin.locator('html').getAttribute('lang'),'ar');
        await assertEnrollment();
        await admin.getByText('استقبال الشريك المهيأ: locations',{exact:true}).waitFor();
        await admin.getByText('تنتهي مهلة التسجيل (UTC) 2026-12-29T09:00:00Z',{exact:true}).waitFor();
        assert.equal(await admin.getByRole('textbox',{name:'ملاحظة اعتماد المشغّل',exact:true}).inputValue(),'Synthetic approval note retained');
        assert.equal(await originalNote.evaluate(node=>node.isConnected),true);
        await setArabicAvailable(false);
        assert.equal(await admin.locator('html').getAttribute('lang'),'en');
        assert.equal(await admin.evaluate(()=>localStorage.getItem('creabiz.locale')),'ar');
        await assertEnrollment();
        assert.equal(await note.inputValue(),'Synthetic approval note retained');
        assert.deepEqual(await admin.evaluate(()=>[window.credentialReads,window.credentialWrites]),[1,0]);
        await admin.evaluate(async()=>{
            const staleForm=document.querySelector('[data-roaming-detail] textarea').form;
            const staleEnrollment=document.querySelector('[data-ocpi-registration] form');
            window.credentialConfirmations=0;
            window.confirm=()=>{window.credentialConfirmations++;return false;};
            window.dispatchEvent(new Event('pagehide'));
            await staleForm.onsubmit({preventDefault(){}});
            await staleEnrollment.onsubmit({preventDefault(){}});
        });
        assert.equal(await note.count(),0);
        assert.equal(await enrollment.locator('form').count(),0);
        assert.deepEqual(await admin.evaluate(()=>[window.credentialReads,window.credentialWrites,window.credentialConfirmations]),[1,0,0]);
        await admin.getByRole('button',{name:'Partner credentials',exact:true}).click();
        assert.equal(await note.inputValue(),'');
        assert.deepEqual(await admin.evaluate(()=>[window.credentialReads,window.credentialWrites]),[2,0]);
        await admin.close();

        const offerPage = await browser.newPage();
        let offerPolicy={default_language:'en',enabled_languages:['en','ar'],revision:1};
        await offerPage.route('https://offer-language.example.test/**',route=>{
            if(new URL(route.request().url()).pathname==='/api/regions')return route.fulfill({json:offerPolicy});
            return route.fulfill({contentType:'text/html',body:'<section id="public"></section><section id="private"></section>'});
        });
        await offerPage.goto('https://offer-language.example.test/');
        await offerPage.evaluate(()=>localStorage.setItem('creabiz.locale','ar'));
        for(const file of ['locale-data','language-activation','locale','roaming'])
            await offerPage.addScriptTag({path:`services/business-api/public/${file}.js`});
        await offerPage.evaluate(async()=>{
            await window.EvLanguages.refresh();
            window.offerReads=0;
            window.reservationRequests=[];
            window.reservationHistoryReads=0;
            const paged=data=>({data,current_page:1,last_page:1,total:data.length});
            const ui=(tag,key,values)=>{
                const el=document.createElement(tag);
                if(tag==='p'||tag==='label')el.append(window.EvLocale.bind(document.createElement('span'),key,values));
                else window.EvLocale.bind(el,key,values);
                return el;
            };
            await window.createRoamingWorkspace({
                publicRoot:document.querySelector('#public'),privateRoot:document.querySelector('#private'),
                ui,actor:()=>({id:3,role:'customer'}),notice:error=>{throw error;},
                api:async(path,method='GET',body)=>{
                    if(path==='roaming/favorites/status')return {favorite_record_ids:[]};
                    if(path==='roaming/locations/7/sandbox-reservations'&&method==='POST'){
                        window.reservationRequests.push(body);
                        if(window.reservationRequests.length===1)
                            return new Promise((_,reject)=>{window.finishReservation=()=>reject(new Error('Synthetic response lost'));});
                        if(window.reservationRequests.length===3)
                            return new Promise(resolve=>{
                                window.finishReservation=()=>{
                                    window.confirmedReservation={id:27,intent_kind:'reservation',evse_uid:'E1',connector_id:'1',
                                        location_name:'Synthetic settled reservation',reservation_billing_supported:false,
                                        real_payment_processed:false,evidence:'SANDBOX_PARTNER_UNVERIFIED',
                                        billing_eligible:false,live_commands_enabled:false,local_invoice_created:false,
                                        physical_charging_verified:false};
                                    resolve(window.confirmedReservation);
                                };
                            });
                        return {evidence:'SANDBOX_PARTNER_UNVERIFIED',billing_eligible:false,
                            live_commands_enabled:false,local_invoice_created:false,physical_charging_verified:false};
                    }
                    if(method!=='GET')throw Error('Unexpected offer action');
                    if(path==='roaming/sandbox-orders?page=1'){
                        window.reservationHistoryReads++;
                        return paged(window.confirmedReservation ? [window.confirmedReservation] : []);
                    }
                    if(path==='roaming/locations?page=1')return paged([{id:7,evidence:'PARTNER_REPORTED_UNVERIFIED',
                        availability:'unknown',remote_control:false,reservable:false,reported_source_age_minutes:120,
                        received_age_minutes:0,location:{name:'Synthetic OCPI tariff',id:'7'}}]);
                    if(path==='roaming/locations/7/sandbox-offers'){
                        window.offerReads++;
                        return {evidence:'SANDBOX_PARTNER_UNVERIFIED',live_commands_enabled:false,billing_eligible:false,provider_name:'Synthetic provider',
                            reservation_supported:true,reservation_terms_version:'sandbox-reservation-preauthorization-v1',
                            offers:[{evse_uid:'E1',connector_id:'1',tariff_id:'T1',reservation_supported:true,offer_hash:'synthetic-offer',tariff:{currency:'AED',elements:[{price_components:[
                                {type:'TIME',price:'1.25',step_size:60,vat:null},{type:'FLAT',price:'2.00',step_size:1,vat:'5.0'}
                            ]}]}}]};
                    }
                    throw Error('Unexpected offer route');
                }
            }).setActor();
        });
        const catalogCard=offerPage.locator('[data-partner-location-id="7"]');
        await catalogCard.getByText('120 دقيقة · ليس توافراً مباشراً',{exact:true}).waitFor();
        assert.equal(await catalogCard.getByText('0 دقيقة · ليس توافراً مباشراً',{exact:true}).count(),1);
        const catalogIdentity=await catalogCard.elementHandle();
        await offerPage.getByRole('button',{name:'عرض عروض التجوال التجريبي',exact:true}).click();
        const tariff=offerPage.locator('[data-sandbox-offer]');
        await tariff.getByText('لكل ساعة شحن',{exact:true}).waitFor();
        const offerIdentity=await tariff.elementHandle();
        offerPolicy={...offerPolicy,enabled_languages:['en'],revision:2};
        await offerPage.evaluate(()=>window.EvLanguages.refresh({force:true}));
        assert.equal(await offerPage.locator('html').getAttribute('lang'),'en');
        assert.equal(await catalogIdentity.evaluate(node=>node.isConnected),true);
        assert.equal(await catalogCard.getByText('120 min · not live availability',{exact:true}).count(),1);
        assert.equal(await catalogCard.getByText('0 min · not live availability',{exact:true}).count(),1);
        for(const unit of ['per charging hour','seconds','session','Not reported'])
            assert.equal(await tariff.getByText(unit,{exact:true}).count(),1);
        assert.match(await tariff.textContent(),/1\.25 AED/);
        assert.equal(await offerIdentity.evaluate(node=>node.isConnected),true);
        assert.equal(await offerPage.evaluate(()=>window.offerReads),1);
        await offerPage.evaluate(()=>window.dispatchEvent(new Event('pagehide')));
        assert.equal(await tariff.count(),0);
        assert.equal(await offerIdentity.evaluate(node=>node.isConnected),false);
        await offerPage.getByRole('button',{name:'View sandbox offers',exact:true}).click();
        await tariff.getByText('per charging hour',{exact:true}).waitFor();
        assert.equal(await offerPage.evaluate(()=>window.offerReads),2);
        const reservation=offerPage.locator('[data-sandbox-reservation]');
        await reservation.locator('select').selectOption('10');
        await reservation.getByRole('checkbox').check();
        await reservation.getByRole('button',{name:'Reserve sandbox EVSE',exact:true}).click();
        await offerPage.waitForFunction(()=>window.reservationRequests.length===1);
        await offerPage.evaluate(()=>window.dispatchEvent(new Event('pagehide')));
        await offerPage.getByRole('button',{name:'Review sandbox history',exact:true}).click();
        const retry=offerPage.getByRole('button',{name:'Retry same sandbox request',exact:true});
        await retry.waitFor();
        assert.equal(await retry.isDisabled(),true);
        await retry.evaluate(node=>node.click());
        assert.equal(await offerPage.evaluate(()=>window.reservationRequests.length),1);
        await offerPage.evaluate(()=>window.finishReservation());
        await offerPage.waitForFunction(()=>[...document.querySelectorAll('button')].some(node=>
            node.textContent==='Retry same sandbox request'&&!node.disabled));
        assert.equal(await offerPage.evaluate(()=>window.reservationRequests.length),1);
        await retry.click();
        await offerPage.getByText('No sandbox activity',{exact:true}).waitFor();
        const requests=await offerPage.evaluate(()=>window.reservationRequests);
        assert.equal(requests.length,2);
        assert.deepEqual(requests[0],requests[1]);
        assert.match(requests[0].request_key,/^[a-f0-9-]{36}$/);
        assert.equal(requests[0].duration_minutes,10);
        assert.equal(requests[0].offer_hash,'synthetic-offer');
        assert.equal(requests[0].consent,true);
        await offerPage.getByRole('button',{name:'View sandbox offers',exact:true}).click();
        await reservation.locator('select').selectOption('5');
        await reservation.getByRole('checkbox').check();
        await reservation.getByRole('button',{name:'Reserve sandbox EVSE',exact:true}).click();
        await offerPage.waitForFunction(()=>window.reservationRequests.length===3);
        await offerPage.evaluate(()=>window.dispatchEvent(new Event('pagehide')));
        await offerPage.getByRole('button',{name:'Review sandbox history',exact:true}).click();
        await retry.waitFor();
        assert.equal(await retry.isDisabled(),true);
        const readsBeforeAcknowledgement=await offerPage.evaluate(()=>window.reservationHistoryReads);
        await offerPage.evaluate(()=>window.finishReservation());
        await retry.waitFor({state:'detached'});
        assert.equal(await offerPage.evaluate(()=>window.reservationHistoryReads),readsBeforeAcknowledgement);
        const settledOrder=offerPage.locator('[data-sandbox-order="27"]');
        assert.equal(await settledOrder.count(),0);
        await offerPage.locator('[data-roaming-sandbox]').getByRole('button',{name:'Refresh',exact:true}).click();
        await settledOrder.getByText('Synthetic settled reservation · E1 / 1',{exact:true}).waitFor();
        assert.deepEqual(await offerPage.evaluate(()=>[window.reservationRequests.length,window.reservationHistoryReads]),
            [3,readsBeforeAcknowledgement+1]);
        await offerPage.close();

        const customer = await browser.newPage();
        await customer.setContent('<section id="public"></section><section id="private"></section>');
        await customer.addScriptTag({path:'services/business-api/public/roaming.js'});
        await customer.evaluate(async () => {
            window.writes = 0;
            window.currentActor = {id:3,role:'customer'};
            window.EvLocale = {text:value=>value,attribute:(n,k,v)=>n.setAttribute(k,v)};
            const page = data => ({data,current_page:1,last_page:1,total:data.length});
            window.order = {id:1,location_name:'Synthetic private source',commands:[],can_revoke:false,can_complete_source_revocation:true,can_stop:false,start_consent_current:false,evidence:'SANDBOX_PARTNER_UNVERIFIED',billing_eligible:false,live_commands_enabled:false,local_invoice_created:false,physical_charging_verified:false};
            window.workspace = window.createRoamingWorkspace({
                publicRoot:document.querySelector('#public'),privateRoot:document.querySelector('#private'),
                actor:()=>window.currentActor,notice:error=>{throw error;},
                ui:(tag,text)=>{const n=document.createElement(tag);n.textContent=text;return n;},
                api:async(path,method='GET')=>{
                    if(method==='DELETE') {
                        if(path!=='roaming/sandbox-orders/1/authority') throw Error('Wrong private target');
                        window.writes++;
                        window.order.can_complete_source_revocation=false;
                        return window.order;
                    }
                    if(method!=='GET') throw Error('Unexpected mutation');
                    if(path.startsWith('roaming/sandbox-orders')) return page([window.order]);
                    return page([]);
                }
            });
            await window.workspace.setActor();
        });
        await customer.getByRole('button',{name:'Review sandbox history',exact:true}).click();
        const complete = customer.getByRole('button',{name:'Complete sandbox source deactivation',exact:true});
        await complete.waitFor();
        assert.equal(await customer.getByRole('button',{name:'Request sandbox stop',exact:true}).count(),0);
        customer.once('dialog',dialog=>dialog.dismiss());
        await complete.click();
        assert.equal(await customer.evaluate(()=>window.writes),0);
        customer.once('dialog',dialog=>dialog.accept());
        await complete.click();
        await complete.waitFor({state:'detached'});
        assert.equal(await customer.evaluate(()=>window.writes),1);
        assert.equal(await customer.getByRole('button',{name:'Complete sandbox source deactivation',exact:true}).count(),0);
        await customer.evaluate(async()=>{window.currentActor=null;await window.workspace.setActor();});
        assert.equal(await customer.getByText('Synthetic private source',{exact:true}).count(),0);
        await customer.close();
        console.log('OCPI configured/active reception and withdrawn historical tariff web workflows passed in English/Arabic.');
    } finally { await browser.close(); }
})().catch(error=>{console.error(error);process.exitCode=1;});
