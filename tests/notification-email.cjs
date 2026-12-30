const {chromium} = require('playwright');
const assert = require('node:assert/strict');
(async () => {
    const browser = await chromium.launch({headless:true, executablePath:process.env.EV_CHROMIUM_PATH || undefined,args:['--no-sandbox']});
    try {
        for (const ar of [false,true]) {
            const page = await browser.newPage();
            await page.setContent(`<html lang="${ar?'ar':'en'}"><body><main id="host"></main></body></html>`);
            await page.addScriptTag({path:'services/business-api/public/station-time.js'});
            await page.addScriptTag({path:'services/business-api/public/notification-email.js'});
            await page.evaluate(async () => {
                window.writes=[]; window.enabled=false; window.active=true;
                window.api = async (path,method='GET',body) => {
                    if (method==='PUT') { window.writes.push(body); window.enabled=body.enabled; throw Error('PRIVATE LOST SMTP RESPONSE'); }
                    if (path.includes('/history')) return {delivery_confirmed:false,automatic_retry:false,receipts:{data:[{state:'outcome_unknown',created_at:'<img src=x onerror=alert(1)>',evidence:'SIMULATED_EMAIL_HANDOFF'}],current_page:1,last_page:1}};
                    return {enabled:window.enabled,consent_current:window.enabled,configured:true,verified_email_required:false,revision:'9007199254740993'};
                };
                await window.EvNotificationEmail.open({host:document.querySelector('#host'),api:window.api,current:()=>window.active});
            });
            const enable=page.getByRole('button',{name:ar?'تفعيل بالموافقة':'Enable with consent',exact:true});
            assert.equal(await enable.isDisabled(),true); assert.equal(await page.locator('img').count(),0);
            await page.getByText(ar?'وقت الحدث غير متاح':'Event time unavailable',{exact:false}).waitFor();
            assert.equal(await page.getByText('<img src=x onerror=alert(1)>',{exact:false}).count(),0);
            await page.getByRole('checkbox').check(); await enable.click();
            await page.getByRole('button',{name:ar?'تحديث':'Refresh',exact:true}).waitFor();
            assert.deepEqual(await page.evaluate(()=>window.writes),[{enabled:true,confirmed:true,expected_revision:'9007199254740993'}]);
            assert.equal(await page.getByText('PRIVATE LOST SMTP RESPONSE').count(),0);
            await page.getByRole('button',{name:ar?'تحديث':'Refresh',exact:true}).click();
            const disable=page.getByRole('button',{name:ar?'تعطيل إشعارات البريد':'Disable email notices',exact:true}); await disable.waitFor();
            assert.equal(await page.evaluate(()=>window.writes.length),1);
            await page.evaluate(() => { window.retained=document.querySelector('[data-email-notices] button:nth-of-type(2)').onclick; window.active=false; });
            await page.evaluate(()=>window.retained()); assert.equal(await page.evaluate(()=>window.writes.length),1);
            await page.close();
        }
        for (const ar of [false, true]) {
            const page = await browser.newPage();
            await page.setContent(`<html lang="${ar ? 'ar' : 'en'}"><body><main id="host"></main></body></html>`);
            await page.addScriptTag({path:'services/business-api/public/station-time.js'});
            await page.addScriptTag({path:'services/business-api/public/notification-email.js'});
            await page.evaluate(async () => {
                window.writes = [];
                window.requestedPages = [];
                window.active = true;
                window.failNextHistory = false;
                window.malformedHistory = false;
                window.oversizedReceipt = false;
                window.api = async (path, method = 'GET', body) => {
                    if (method === 'PUT') { window.writes.push(body); return {enabled:body.enabled}; }
                    if (path.includes('/history')) {
                        const requested = Number(new URLSearchParams(path.split('?')[1] || '').get('page') || '1');
                        window.requestedPages.push(requested);
                        if (window.failNextHistory) { window.failNextHistory = false; throw Error('PRIVATE HISTORY DIAGNOSTIC'); }
                        if (window.malformedHistory) return {delivery_confirmed:false,automatic_retry:false,receipts:{data:'not-an-array',current_page:requested,last_page:2}};
                        if (window.oversizedReceipt) return {delivery_confirmed:false,automatic_retry:false,receipts:{data:[{state:'queued',created_at:'2026-11-23',evidence:'X'.repeat(2001)}],current_page:requested,last_page:2}};
                        return {delivery_confirmed:false,automatic_retry:false,receipts:{data:[],current_page:requested,last_page:2}};
                    }
                    return {enabled:true,consent_current:true,configured:true,verified_email_required:false,revision:'4'};
                };
                await window.EvNotificationEmail.open({host:document.querySelector('#host'),api:window.api,current:()=>window.active});
                window.staleDisable = [...document.querySelectorAll('[data-email-notices] button')].find(button => button.textContent.includes('Disable') || button.textContent.includes('تعطيل')).onclick;
            });
            const refresh = page.getByRole('button',{name:ar?'تحديث':'Refresh',exact:true});
            const disable = page.getByRole('button',{name:ar?'تعطيل إشعارات البريد':'Disable email notices',exact:true});
            assert.equal(await disable.count(),1);
            assert.equal(await page.getByText(ar?'لا توجد عمليات نقل إشعارات بالبريد في هذه الصفحة.':'No email notice handoffs on this page.').count(),1);
            await page.evaluate(()=>window.failNextHistory=true);
            await refresh.click();
            await page.getByRole('alert').waitFor();
            assert.equal(await page.getByText('PRIVATE HISTORY DIAGNOSTIC').count(),0);
            assert.equal(await disable.count(),0);
            assert.equal(await refresh.count(),1);
            await refresh.click();
            await disable.waitFor();
            await page.evaluate(()=>window.staleDisable());
            assert.equal(await page.evaluate(()=>window.writes.length),0,'stale detached action must not submit');
            await page.evaluate(()=>window.malformedHistory=true);
            await refresh.click();
            await page.getByRole('alert').waitFor();
            assert.equal(await disable.count(),0);
            assert.equal(await refresh.count(),1,'malformed history must remain explicitly retryable');
            await page.evaluate(()=>window.malformedHistory=false);
            await refresh.click();
            await disable.waitFor();
            await page.evaluate(()=>window.oversizedReceipt=true);
            await refresh.click();
            await page.getByRole('alert').waitFor();
            assert.equal(await disable.count(),0,
                'oversized receipt must not preserve an old private consent action');
            assert.equal(await page.getByText('X'.repeat(2001)).count(),0);
            await page.evaluate(()=>window.oversizedReceipt=false);
            await refresh.click();
            await disable.waitFor();
            assert.equal(await page.getByRole('alert').count(),0);
            await page.getByRole('button',{name:ar?'التالي':'Next',exact:true}).click();
            await page.getByRole('button',{name:ar?'السابق':'Previous',exact:true}).waitFor();
            await page.evaluate(()=>window.failNextHistory=true);
            await refresh.click();
            await page.getByRole('alert').waitFor();
            await refresh.click();
            await disable.waitFor();
            assert.deepEqual(await page.evaluate(()=>window.requestedPages.slice(-2)),[2,2], 'retry must retain the failed page');
            await page.close();
        }

        for (const ar of [false, true]) {
            const page = await browser.newPage();
            await page.setContent(`<html lang="${ar ? 'ar' : 'en'}"><body><main id="host"></main></body></html>`);
            await page.addScriptTag({path:'services/business-api/public/station-time.js'});
            await page.addScriptTag({path:'services/business-api/public/notification-email.js'});
            await page.evaluate(async () => {
                window.syntheticHidden = true;
                Object.defineProperty(document, 'hidden', {
                    configurable: true,
                    get: () => window.syntheticHidden,
                });
                window.privateReads = 0;
                window.noticeApi = async (path) => {
                    window.privateReads++;
                    if (path.includes('/history')) return {
                        delivery_confirmed: false, automatic_retry: false,
                        receipts: { data: [
                            {state:'queued', created_at:'2026-11-23',
                             evidence:'PRIVATE_SYNTHETIC_HANDOFF'}
                        ], current_page: 1, last_page: 1 }
                    };
                    return {enabled:true, consent_current:true, configured:true,
                        verified_email_required:false, revision:'2'};
                };
                await window.EvNotificationEmail.open({
                    host:document.querySelector('#host'),
                    api:window.noticeApi,
                    current:()=>true,
                });
            });
            assert.equal(await page.evaluate(()=>window.privateReads),0,
                'first-hidden mount must not fetch email history or consent');
            assert.equal(await page.getByText('PRIVATE_SYNTHETIC_HANDOFF').count(),0);
            await page.evaluate(() => {
                window.syntheticHidden = false;
                document.dispatchEvent(new Event('visibilitychange'));
            });
            assert.equal(await page.evaluate(()=>window.privateReads),0,
                'foreground resume requires deliberate refresh');
            const refresh = page.getByRole('button',{name:ar?'تحديث':'Refresh',exact:true});
            await refresh.click();
            await page.getByText(/PRIVATE_SYNTHETIC_HANDOFF/).waitFor();
            assert.equal(await page.evaluate(()=>window.privateReads),2);
            await page.evaluate(() => {
                window.syntheticHidden = true;
                document.dispatchEvent(new Event('visibilitychange'));
            });
            assert.equal(await page.getByText('PRIVATE_SYNTHETIC_HANDOFF').count(),0,
                'backgrounding must remove all private handoff rows');
            await page.evaluate(() => {
                window.syntheticHidden = false;
                document.dispatchEvent(new Event('visibilitychange'));
            });
            assert.equal(await page.evaluate(()=>window.privateReads),2);
            await refresh.click();
            await page.getByText(/PRIVATE_SYNTHETIC_HANDOFF/).waitFor();
            assert.equal(await page.evaluate(()=>window.privateReads),4);
            await page.close();
        }

        for(const ar of [false,true]){
            const page=await browser.newPage();
            await page.setContent(`<html lang="${ar?'ar':'en'}"><body><main id="host"></main></body></html>`);
            await page.addScriptTag({path:'services/business-api/public/station-time.js'});
            await page.addScriptTag({path:'services/business-api/public/notification-email.js'});
            await page.evaluate(()=>{
                window.reads=0; window.writes=0;
                window.pendingEmail=window.EvNotificationEmail.open({
                    host:document.querySelector('#host'), current:()=>true,
                    api:async(path,method='GET')=>{
                        if(method==='PUT'){window.writes++;return {};}
                        window.reads++;
                        if(path.includes('/history'))return new Promise(resolve=>{window.completeHistory=resolve;});
                        return {enabled:true,consent_current:true,configured:true,verified_email_required:false,revision:'1'};
                    }
                });
            });
            assert.equal(await page.evaluate(()=>window.reads),2);
            await page.evaluate(()=>window.dispatchEvent(new Event('pagehide')));
            await page.evaluate(()=>window.completeHistory({
                delivery_confirmed:false,automatic_retry:false,
                receipts:{data:[{state:'queued',created_at:'2026-11-23',
                    evidence:'PRIVATE_STALE_BFCACHE_RECEIPT'}],current_page:1,last_page:1}
            }));
            await page.evaluate(()=>window.pendingEmail);
            assert.equal(await page.getByText('PRIVATE_STALE_BFCACHE_RECEIPT').count(),0);
            assert.equal(await page.evaluate(()=>window.reads),2);
            await page.getByRole('button',{name:ar?'تحديث':'Refresh',exact:true}).waitFor();
            assert.equal(await page.evaluate(()=>window.writes),0);
            await page.close();
        }
        const page = await browser.newPage();
        await page.route('https://ev-notices.test/', route => route.fulfill({
            contentType: 'text/html',
            body: '<!doctype html><html lang="en"><body><main id="host"></main></body></html>',
        }));
        await page.addInitScript(() => localStorage.setItem('creabiz.locale', 'ar'));
        await page.goto('https://ev-notices.test/');
        let policy = {default_language: 'en', enabled_languages: ['en'], revision: 1};
        await page.route('https://ev-notices.test/api/regions?include=languages', route => route.fulfill({json: policy}));
        for (const script of ['language-activation', 'locale', 'station-time', 'notification-email']) {
            await page.addScriptTag({path: `services/business-api/public/${script}.js`});
        }
        await page.evaluate(async () => {
            await window.EvLanguages.refresh();
            window.privateRequests = [];
            await window.EvNotificationEmail.open({
                host: document.querySelector('#host'),
                current: () => true,
                api: async (path, method = 'GET') => {
                    window.privateRequests.push([method, path]);
                    if (path.includes('/history')) return {
                        delivery_confirmed: false, automatic_retry: false,
                        receipts: {
                            data: [{state: 'queued', created_at: '2026-12-04T12:00:00Z', evidence: 'SYNTHETIC_HANDOFF'}],
                            current_page: 1, last_page: 2,
                        },
                    };
                    return {enabled: false, consent_current: false, configured: true, verified_email_required: false, revision: '2'};
                },
            });
        });
        const consentNameEN = 'I consent to generic email activity notices.';
        const consentNameAR = 'أوافق على إشعارات النشاط العامة بالبريد.';
        const consentEN = page.getByRole('checkbox', {name: consentNameEN});
        const consentAR = page.getByRole('checkbox', {name: consentNameAR});
        const refreshPolicy = async (revision, enabled) => {
            policy = {default_language: 'en', enabled_languages: enabled ? ['en', 'ar'] : ['en'], revision};
            await page.evaluate(receipt => window.EvLocale.refreshLanguages(receipt), policy);
        };
        assert.equal(await page.locator('html').getAttribute('lang'), 'en');
        await page.getByRole('heading', {name: 'Email activity notices'}).waitFor();
        await consentEN.check();
        await refreshPolicy(2, true);
        assert.equal(await page.locator('html').getAttribute('dir'), 'rtl');
        assert.equal(await page.getByRole('heading', {name: 'إشعارات النشاط بالبريد'}).count(), 1, 'an already-open email notice heading switches to Arabic');
        assert.equal(await consentAR.isChecked(), true);
        assert.equal(await page.getByRole('button', {name: 'تفعيل بالموافقة'}).isEnabled(), true);
        assert.equal(await page.getByRole('button', {name: 'التالي'}).count(), 1);
        assert.equal(await page.getByText(/في الانتظار · SYNTHETIC_HANDOFF/).count(), 1);

        await refreshPolicy(3, false);
        assert.equal(await page.locator('html').getAttribute('dir'), 'ltr');
        assert.equal(await consentEN.isChecked(), true);
        assert.equal(await page.getByRole('button', {name: 'Enable with consent'}).isEnabled(), true);
        assert.equal(await page.getByRole('heading', {name: 'Handoff history — delivery unconfirmed'}).count(), 1);
        assert.equal(await page.getByText(/Queued · SYNTHETIC_HANDOFF/).count(), 1);

        await refreshPolicy(4, true);
        assert.equal(await consentAR.isChecked(), true);
        assert.deepEqual(await page.evaluate(() => window.privateRequests), [
            ['GET', 'notifications/email'],
            ['GET', 'notifications/email/history?page=1'],
        ], 'changing locale preserves consent and does not re-read or write private state');
        await page.close();
        console.log('PASS an open email notice workflow tracks English default and confirmed Arabic changes in place');
        console.log('PASS email notice refresh failure and malformed-history recovery with EN/AR retry and stale-action fence');
        console.log('PASS email notice EN/AR consent, exact revision, unknown response recovery, safe rendering and account fence');
    } finally { await browser.close(); }
})().catch(error=>{console.error(error);process.exitCode=1;});
