const { chromium } = require('playwright');
const assert = require('node:assert/strict');
(async () => {
    const browser = await chromium.launch({headless:true, executablePath:process.env.EV_CHROMIUM_PATH || undefined, args:['--no-sandbox']});
    try {
        for (const ar of [false, true]) {
            const page = await browser.newPage();
            await page.setContent(`<html lang="${ar ? 'ar' : 'en'}"><body><main id="host"></main></body></html>`);
            await page.addScriptTag({path:'services/business-api/public/station-time.js'});
            await page.addScriptTag({path:'services/business-api/public/vendor-agreements.js'});
            await page.evaluate(async () => {
                window.posts = []; window.accepted = false; window.authorized = true;
                const version = {id:'v1', country:'AE', revision:1, sha256:'reviewed-sha', title_en:'Reviewed agreement', title_ar:'الاتفاقية المراجعة', body_en:'<img src=x onerror="window.injected=true">', body_ar:'<img src=x onerror="window.injected=true">'};
                window.agreementApi = async (path, method='GET', body) => {
                    if (method === 'POST') {
                        window.posts.push(body); window.accepted = true;
                        // A committed write whose response is lost must be recovered by a read.
                        throw Object.assign(new Error('PRIVATE LOST RESPONSE'), {status:503});
                    }
                    const acceptance = {id:'receipt-1', created_at:'2026-11-14T08:00:00+04:00', version_sha256:'reviewed-sha'};
                    if (path.endsWith('/receipts/receipt-1')) return {receipt:acceptance, version};
                    const records = window.accepted
                        ? [{id:'receipt-1', country:'AE', revision:1, created_at:'2026-02-30T00:00:00Z'}]
                        : [];
                    return {version, can_accept:!window.accepted, can_publish:false, acceptance:window.accepted ? acceptance : null, history:{data:records,current_page:1,last_page:1}};
                };
                await window.EvVendorAgreements.open({host:document.querySelector('#host'), api:window.agreementApi, company:{id:1}, current:()=>window.authorized, notice:()=>{}});
            });
            const label = ar ? 'الموافقة على الاتفاقية المراجعة' : 'Accept reviewed agreement';
            assert.equal(await page.getByRole('button',{name:label,exact:true}).isDisabled(),true);
            assert.equal(await page.locator('img').count(),0);
            await page.getByRole('checkbox').check();
            await page.getByRole('button',{name:label,exact:true}).evaluate(button => { window.oldAccept = button.onclick; });
            await page.getByRole('button',{name:label,exact:true}).click();
            assert.deepEqual(await page.evaluate(()=>window.posts),[{version_id:'v1',sha256:'reviewed-sha',accepted:true}]);
            assert.equal(await page.getByText('PRIVATE LOST RESPONSE').count(),0);
            assert.equal(await page.getByRole('button',{name:label,exact:true}).count(),0);
            await page.evaluate(()=>window.oldAccept());
            assert.equal(await page.evaluate(()=>window.posts.length),1);
            await page.getByRole('button',{name:ar?'تحديث':'Refresh',exact:true}).click();
            const expectedClock = ar ? /(?:٠٤:٠٠|04:00).*UTC/ : /04:00.*UTC/;
            const unavailable = ar ? 'وقت الحدث غير متاح' : 'Event time unavailable';
            const acceptance = page.locator('p').filter({hasText:'receipt-1'});
            assert.match(await acceptance.innerText(), expectedClock);
            assert.equal(await page.getByText(unavailable,{exact:true}).count(),1);
            assert.equal(await page.getByText(/2026-02-30|2026-11-14T08:00/).count(),0);
            await page.getByRole('button',{name:ar?'تحديث':'Refresh',exact:true}).evaluate(button => { window.oldRefresh = button.onclick; });
            await page.getByRole('button',{name:ar?'قراءة الإيصال الثابت':'Read immutable receipt',exact:true}).click();
            await page.evaluate(()=>window.oldRefresh());
            const receipt = page.locator('p').filter({hasText:'receipt-1'});
            assert.match(await receipt.innerText(), expectedClock);
            assert.match(await receipt.innerText(), /reviewed-sha/);
            assert.equal(await page.evaluate(()=>window.posts.length),1);
            await page.close();
        }
        const admin = await browser.newPage();
        await admin.setContent('<html lang="en"><body><main id="host"></main></body></html>');
        await admin.evaluate(() => {
            window.languagePolicy = {default_language:'en', enabled_languages:['en'], revision:1};
            window.fetch = async () => new Response(JSON.stringify(window.languagePolicy));
        });
        for (const script of ['locale-data.js', 'language-activation.js', 'locale.js', 'vendor-agreements.js']) {
            await admin.addScriptTag({path:'services/business-api/public/' + script});
        }
        await admin.evaluate(() => EvLocale.refreshLanguages());
        await admin.evaluate(async () => {
            window.decisions = []; window.reads = 0; window.revision = 1;
            window.version = {id:'v1',country:'AE',revision:1,sha256:'sha1',title_en:'Terms',title_ar:'الشروط',body_en:'Synthetic terms',body_ar:'<img src=x> نص معتمد تجريبي'};
            await window.EvVendorAgreements.open({host:document.querySelector('#host'),company:{id:1},current:()=>true,notice:()=>{},api:async (path,method='GET',body) => {
                if (method === 'POST') {
                    window.decisions.push({path,body}); window.revision++;
                    window.version = path.endsWith('/withdraw') ? null : {id:'v2',country:'AE',revision:2,sha256:'sha2',...body};
                    return {};
                }
                window.reads++;
                return {version:window.version,revision:window.revision,can_accept:false,can_publish:true,history:{data:[],current_page:1,last_page:1}};
            }});
        });
        for (const [name,value] of Object.entries({title_en:'New reviewed terms',title_ar:'شروط جديدة',body_en:'Synthetic reviewed agreement text for UI test only.',body_ar:'شروط تجريبية تمت مراجعتها لاختبار الواجهة فقط.',publication_reference:'SYNTHETIC-APPROVAL',password:'synthetic-password'})) await admin.locator(`[name="${name}"]`).fill(value);
        await admin.locator('[name=body_ar]').focus();
        await admin.evaluate(async () => {
            window.languagePolicy = {default_language:'en', enabled_languages:['en','ar'], revision:2};
            await EvLocale.refreshLanguages();
            EvLocale.set('ar');
        });
        assert.equal(await admin.locator('html').getAttribute('dir'),'rtl');
        assert.equal(await admin.getByRole('heading',{name:'الشروط',exact:true}).count(),1);
        assert.equal(await admin.locator('pre').textContent(),'<img src=x> نص معتمد تجريبي');
        assert.equal(await admin.locator('img').count(),0);
        const arabicBody = admin.getByRole('textbox',{name:'الاتفاقية العربية',exact:true});
        assert.equal(await arabicBody.count(),1);
        assert.equal(await arabicBody.inputValue(),'شروط تجريبية تمت مراجعتها لاختبار الواجهة فقط.');
        assert.equal(await arabicBody.evaluate(el => document.activeElement === el),true);
        assert.equal(await admin.getByLabel('كلمة مرور المسؤول الحالية',{exact:true}).inputValue(),'synthetic-password');
        const arabicApproval = admin.getByRole('checkbox',{name:'أؤكد أن هذا النص معتمد للنشر لهذا البلد.',exact:true});
        assert.equal(await arabicApproval.isChecked(),false);
        assert.equal(await admin.getByRole('button',{name:'نشر نسخة جديدة',exact:true}).count(),1);
        assert.equal(await admin.getByRole('button',{name:'سحب الاتفاقية الحالية',exact:true}).count(),1);
        await admin.evaluate(async () => {
            window.languagePolicy = {default_language:'en', enabled_languages:['en'], revision:3};
            await EvLocale.refreshLanguages();
        });
        assert.equal(await admin.locator('html').getAttribute('lang'),'en');
        assert.equal(await admin.locator('pre').textContent(),'Synthetic terms');
        assert.equal(await admin.getByRole('textbox',{name:'English title',exact:true}).inputValue(),'New reviewed terms');
        assert.deepEqual(await admin.evaluate(() => [window.reads,window.decisions.length]),[1,0]);
        await admin.getByRole('button',{name:'Publish new version',exact:true}).click();
        assert.equal(await admin.evaluate(()=>window.decisions.length),0);
        await admin.locator('form input[type=checkbox]').check();
        await admin.getByRole('button',{name:'Publish new version',exact:true}).click();
        assert.equal(await admin.evaluate(()=>window.decisions[0].body.expected_revision),1);
        assert.equal(await admin.locator('[name=password]').inputValue(),'');
        await admin.locator('[name=password]').fill('synthetic-password');
        await admin.locator('[data-vendor-agreements] > label input[type=checkbox]').check();
        await admin.getByRole('button',{name:'Withdraw current agreement',exact:true}).click();
        assert.equal(await admin.evaluate(()=>window.decisions[1].body.expected_revision),2);
        assert.equal(await admin.getByText('No agreement is published for this country. Contact the administrator.').count(),1);
        await admin.close();
        const page = await browser.newPage();
        await page.setContent('<main id="host"></main>');
        await page.addScriptTag({path:'services/business-api/public/vendor-agreements.js'});
        await page.evaluate(() => {
            window.active = true; window.resolver = null;
            window.opening = window.EvVendorAgreements.open({host:document.querySelector('#host'),company:{id:1},current:()=>window.active,notice:()=>{},api:()=>new Promise(r=>window.resolver=r)});
        });
        await page.evaluate(async () => {
            window.active = false;
            window.resolver({version:{title_en:'PRIVATE LATE AGREEMENT'},history:{data:[]}});
            await window.opening;
        });
        assert.equal(await page.getByText('PRIVATE LATE AGREEMENT').count(),0);
        await page.close();
        console.log('Vendor agreement English/Arabic consent, receipt recovery, safe text and stale-account reads passed.');
    } finally { await browser.close(); }
})().catch(error => { console.error(error); process.exitCode=1; });
