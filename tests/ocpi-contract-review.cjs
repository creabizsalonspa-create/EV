const { chromium } = require('playwright');
const assert = require('node:assert/strict');

// Browser-only, source-safe fixture: no contract upload, provider request,
// charging command, payment or remote authorization takes place here.
(async () => {
    const browser = await chromium.launch({
        headless: true,
        executablePath: process.env.EV_CHROMIUM_PATH || undefined,
        args: ['--no-sandbox'],
    });
    try {
        for (const arabic of [false, true]) {
            const page = await browser.newPage();
            const language = arabic ? 'ar' : 'en';
            await page.setContent('<html lang="' + language +
                '"><body><section id="public"></section><section id="private"></section></body></html>');
            await page.evaluate(language => { window.EvLanguages = { language, updateSelector() {} }; }, language);
            await page.addScriptTag({ path: 'services/business-api/public/locale-data.js' });
            await page.addScriptTag({ path: 'services/business-api/public/locale.js' });
            await page.addScriptTag({ path: 'services/business-api/public/station-time.js' });
            await page.addScriptTag({ path: 'services/business-api/public/roaming.js' });
            await page.evaluate(async () => {
                window.dispatchEvent(new Event('ev:language-activation'));
                window.writeCount = 0;
                window.contractReadCount = 0;
                window.syntheticRecordedAt = '2026-11-23T09:00:00Z';
                window.syntheticHistoryRevision = null;
                window.viewer = { id: 45, role: 'admin' };
                window.syntheticReview = {
                    state: 'missing', revision: 0, review_valid_for_current_owner: false,
                    valid_until: null, source: 'INTERNAL_MANUAL_DOCUMENT_DIGEST_ONLY',
                    external_partner_acceptance_verified: false,
                    contract_legally_executed_verified: false,
                    live_roaming_enabled: false, payment_authority: false,
                    automatic_partner_requests: 0,
                    operational_enforcement_available: false,
                    administrative_authorization_review_required: true,
                };
                const paged = data => ({
                    data, current_page: 1, last_page: 1, total: data.length,
                });
                window.workspace = window.createRoamingWorkspace({
                    publicRoot: document.querySelector('#public'),
                    privateRoot: document.querySelector('#private'),
                    actor: () => window.viewer,
                    notice: error => { throw error; },
                    ui: (tag, key, values) => window.EvLocale.bind(document.createElement(tag), key, values),
                    api: async (path, method = 'GET', body) => {
                        if (path === 'ocpi/connection-options')
                            return { data: [], external_requests_made: false };
                        if (path === 'ocpi/owner-options?page=1')
                            return paged([]);
                        if (path.includes('/contract-review')) {
                            if (method === 'GET') window.contractReadCount++;
                            if (/\/history(?:\?|$)/.test(path)) {
                                const requestedPage = Number(new URL(path, 'https://fixture.invalid').searchParams.get('page') || 1);
                                const auditTotal = window.syntheticReview.revision;
                                const auditRows = Array.from({ length: Math.min(25, auditTotal - (requestedPage - 1) * 25) },
                                    (_, index) => auditTotal - (requestedPage - 1) * 25 - index);
                                return {
                                    scope: 'private_ocpi_contract_review_history',
                                    current_revision: window.syntheticReview.revision,
                                    operational_enforcement_available: false,
                                    administrative_authorization_review_required: true,
                                    history: {
                                        current_page: window.syntheticHistoryPage ?? requestedPage,
                                        last_page: Math.max(1, Math.ceil(auditTotal / 25)),
                                        total: auditTotal,
                                        data: auditRows.map(revision => ({
                                            revision: window.syntheticHistoryRevision ?? revision,
                                            decision: window.syntheticReview.state === 'revoked' ? 'revoke' : 'review',
                                            recorded_at: window.syntheticRecordedAt,
                                            ...(window.viewer?.role === 'admin' ? {
                                                reason: 'Synthetic internal document check, not external partner approval.',
                                                reference_id: 'LEGAL-SYNTHETIC-CASE-001',
                                                evidence_sha256: 'a'.repeat(64),
                                            } : {}),
                                        })),
                                    },
                                    external_partner_acceptance_verified: false,
                                    contract_legally_executed_verified: false,
                                    live_roaming_enabled: false,
                                    payment_authority: false,
                                };
                            }
                            if (method === 'POST') {
                                if (window.viewer?.role !== 'admin' ||
                                    !body.idempotency_key ||
                                    body.expected_revision !== window.syntheticReview.revision)
                                    throw Error('Invalid synthetic contract decision');
                                window.writeCount++;
                                const reviewed = body.decision === 'review';
                                window.syntheticReview = {
                                    ...window.syntheticReview,
                                    state: reviewed ? 'internally_reviewed' : 'revoked',
                                    revision: window.syntheticReview.revision + 1,
                                    review_valid_for_current_owner: reviewed,
                                    valid_until: reviewed ? body.valid_until : null,
                                };
                            }
                            return { ...window.syntheticReview };
                        }
                        if (method !== 'GET') throw Error('Unexpected network mutation');
                        if (path.startsWith('ocpi/providers'))
                            return paged([{
                                id: 7, owner_id: 27, name: 'Private synthetic OCPI partner',
                                authorized: false, version: null,
                            }]);
                        return paged([]);
                    },
                });
                await window.workspace.setActor();
            });
            const openReview = page.getByRole('button', { name: arabic ? 'مراجعة عقد الشريك' : 'Partner contract review', exact: true });
            await openReview.click();
            await page.getByText(arabic ? 'مفقودة' : 'Missing', { exact: false }).waitFor();
            assert.equal(await page.getByText(arabic
                ? 'هذه مراجعة داخلية لبصمة المستند، وليست عقداً موقعاً أو قبولاً من الشريك أو تفويضاً للشحن المباشر أو الدفع.'
                : 'This is an internal document digest review, NOT a signed contract, partner acceptance or authorization for live charging or payment.',
            { exact: true }).count(), 1);

            await page.getByLabel(arabic ? 'مرجع القضية الداخلية' : 'Internal case reference')
                .fill('LEGAL-SYNTHETIC-CASE-001');
            await page.getByLabel(arabic ? 'بصمة SHA-256 للمستند المراجع' : 'Reviewed document SHA-256 digest')
                .fill('a'.repeat(64));
            await page.getByLabel(arabic ? 'تاريخ صلاحية المراجعة (UTC)' : 'Review validity date (UTC)')
                .fill('2027-11-20');
            const form = page.locator('form[data-contract-review-action="review"]');
            const reason = 'Synthetic internal document check, not external partner approval.';
            await form.locator('textarea').fill(reason);
            const readsBeforeSwitch = await page.evaluate(() => window.contractReadCount);
            const switchLanguage = next => page.evaluate(next => {
                window.EvLanguages.language = next;
                window.dispatchEvent(new Event('ev:language-activation'));
            }, next);
            await switchLanguage(arabic ? 'en' : 'ar');
            assert.equal(await form.locator('textarea').inputValue(), reason);
            assert.equal(await form.locator('textarea:focus').count(), 1);
            assert.equal(await form.getByRole('button', { name: arabic
                ? 'Record internal review' : 'تسجيل المراجعة الداخلية' }).count(), 1);
            assert.equal(await page.getByText(arabic ? 'Missing' : 'مفقودة', { exact: true }).count(), 1);
            await switchLanguage(language);
            assert.deepEqual(await page.evaluate(() => [window.contractReadCount, window.writeCount]), [readsBeforeSwitch, 0]);
            page.once('dialog', dialog => dialog.accept());
            await form.locator('button[type=submit]').click();
            await page.getByText(arabic ? 'تمت مراجعته داخلياً فقط' : 'Internally reviewed only',
                { exact: false }).waitFor();
            assert.equal(await page.evaluate(() => window.writeCount), 1);
            assert.equal(await page.locator('form[data-contract-review-action="revoke"]').count(), 1);
            await page.getByRole('button', { name: arabic
                ? 'قراءة سجل مراجعة العقد' : 'Read contract review history' }).click();
            await page.getByText('Synthetic internal document check, not external partner approval.',
                { exact: true }).waitFor();
            assert.equal(await page.getByText('LEGAL-SYNTHETIC-CASE-001', { exact: true }).count(), 1);
            const history = page.locator('[data-contract-review-history]');
            const clock = history.locator('time');
            assert.equal(await clock.getAttribute('datetime'), '2026-11-23T09:00:00.000Z');
            assert.equal(await clock.textContent(), await clock.getAttribute('data-' + language));
            await switchLanguage(arabic ? 'en' : 'ar');
            assert.equal(await page.getByRole('heading', { name: arabic
                ? 'Stored internal review decisions' : 'قرارات المراجعة الداخلية المخزنة' }).count(), 1);
            assert.equal(await page.getByText('LEGAL-SYNTHETIC-CASE-001', { exact: true }).count(), 1);
            assert.equal(await page.getByText(reason, { exact: true }).count(), 1);
            assert.equal(await history.getByText(arabic ? 'Internal review recorded' : 'سُجّلت المراجعة الداخلية', { exact: true }).count(), 1);
            assert.equal(await clock.textContent(), await clock.getAttribute(arabic ? 'data-en' : 'data-ar'));
            await switchLanguage(language);

            const readHistory = page.getByRole('button', { name: arabic
                ? 'قراءة سجل مراجعة العقد' : 'Read contract review history' });
            const priorReads = await page.evaluate(() => window.contractReadCount);
            await page.evaluate(() => { window.syntheticHistoryRevision = window.syntheticReview.revision + 1; });
            await readHistory.click();
            const feedback = page.getByRole('status').filter({ hasText: arabic
                ? 'تتطلب بيانات تدقيق العقد المطابقة؛ لن يُعرض سجل جزئي.'
                : 'Contract audit data require reconciliation; no partial history shown.' });
            await feedback.waitFor();
            assert.equal(await history.count(), 0);
            assert.equal(await page.getByText('LEGAL-SYNTHETIC-CASE-001', { exact: true }).count(), 0);
            await switchLanguage(arabic ? 'en' : 'ar');
            assert.equal(await page.getByRole('status').filter({ hasText: arabic
                ? 'Contract audit data require reconciliation; no partial history shown.'
                : 'تتطلب بيانات تدقيق العقد المطابقة؛ لن يُعرض سجل جزئي.' }).count(), 1);
            await switchLanguage(language);
            await page.evaluate(() => { window.syntheticHistoryRevision = null; });
            await readHistory.click();
            await history.waitFor();
            assert.equal(await feedback.count(), 0);
            await page.evaluate(() => { window.syntheticHistoryPage = 2; });
            await readHistory.click();
            await feedback.waitFor();
            assert.equal(await history.count(), 0);
            await page.evaluate(() => { window.syntheticHistoryPage = 1; });
            await readHistory.click();
            await history.waitFor();
            assert.equal(await feedback.count(), 0);
            assert.deepEqual(await page.evaluate(() => [window.contractReadCount, window.writeCount]), [priorReads + 4, 1]);

            await page.evaluate(() => {
                window.syntheticReview.revision = 26;
                window.syntheticHistoryPage = null;
            });
            await page.getByRole('button', { name: arabic ? 'تحديث مراجعة العقد' : 'Refresh contract review' }).click();
            await page.getByText('26', { exact: true }).waitFor();
            const beforePaging = await page.evaluate(() => window.contractReadCount);
            await readHistory.click();
            await history.locator('article').first().waitFor();
            assert.equal(await history.locator('article').count(), 25);
            const previous = history.getByRole('button', { name: arabic ? 'السابق' : 'Previous', exact: true });
            const next = history.getByRole('button', { name: arabic ? 'التالي' : 'Next', exact: true });
            assert.equal(await previous.isDisabled(), true);
            await next.click();
            await history.getByText('#1 ·', { exact: true }).waitFor();
            assert.equal(await history.locator('article').count(), 1);
            assert.equal(await next.isDisabled(), true);
            await switchLanguage(arabic ? 'en' : 'ar');
            assert.equal(await history.getByRole('button', { name: arabic ? 'Previous' : 'السابق', exact: true }).count(), 1);
            assert.equal(await page.evaluate(() => window.contractReadCount), beforePaging + 2);
            await switchLanguage(language);
            await previous.click();
            await history.getByText('#26 ·', { exact: true }).waitFor();
            assert.deepEqual(await page.evaluate(() => [window.contractReadCount, window.writeCount]), [beforePaging + 3, 1]);

            // BFCache/pagehide retires both displayed evidence and any detached action.
            await page.evaluate(() => {
                window.detachedReview = document.querySelector('form[data-contract-review-action="review"]').onsubmit;
                window.dispatchEvent(new Event('pagehide'));
            });
            assert.equal(await page.locator('form[data-contract-review-action]').count(), 0);
            await page.evaluate(() => window.detachedReview({preventDefault(){}}));
            assert.equal(await page.evaluate(() => window.writeCount), 1);
            await page.evaluate(async () => {
                window.viewer = { id: 27, role: 'vendor' };
                window.syntheticReview.revision = 1;
                window.syntheticRecordedAt = null;
                await window.workspace.setActor();
            });
            await openReview.click();
            await page.getByText(arabic ? 'تمت مراجعته داخلياً فقط' : 'Internally reviewed only',
                { exact: false }).waitFor();
            assert.equal(await page.locator('form[data-contract-review-action]').count(), 0);
            await page.getByRole('button', { name: arabic
                ? 'قراءة سجل مراجعة العقد' : 'Read contract review history' }).click();
            await history.getByText(arabic ? 'وقت الحدث غير متاح' : 'Event time unavailable', { exact: true }).waitFor();
            assert.equal(await clock.getAttribute('datetime'), null);
            assert.equal(await page.getByText('Synthetic internal document check, not external partner approval.',
                { exact: true }).count(), 0);
            assert.equal(await page.getByText('LEGAL-SYNTHETIC-CASE-001', { exact: true }).count(), 0);
            assert.equal(await page.evaluate(() => window.writeCount), 1);

            await page.evaluate(async () => {
                window.viewer = { id: 45, role: 'admin' };
                window.syntheticReview.live_roaming_enabled = true;
                await window.workspace.setActor();
            });
            await openReview.click();
            await page.getByText(arabic
                ? 'دليل مراجعة العقد غير متسق؛ حدّث للمراجعة.'
                : 'Inconsistent contract review evidence; refresh for review.', { exact: true }).waitFor();
            assert.equal(await page.locator('form[data-contract-review-action]').count(), 0);

            await page.evaluate(async () => {
                window.viewer = null;
                await window.workspace.setActor();
            });
            assert.equal(await page.getByText('LEGAL-SYNTHETIC-CASE-001').count(), 0);
            assert.equal(await page.evaluate(() => window.writeCount), 1);
            await page.close();
        }
        console.log('OCPI internal contract review browser: EN/AR safe rendering, explicit decision, tenant and forged-authorization fences PASS.');
    } finally {
        await browser.close();
    }
})().catch(error => { console.error(error); process.exitCode = 1; });
