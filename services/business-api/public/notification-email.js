/* Separate consent; no recipient editing, background sends or automatic write retries. */
window.EvNotificationEmail = {
    async open({host, api, current}) {
        host.querySelector('[data-email-notices]')?.remove();
        const root = document.createElement('section'); root.dataset.emailNotices = ''; host.append(root);
        let generation = 0, busy = false;
        const t = (en, ar) => document.documentElement.lang === 'ar' ? ar : en;
        const node = (tag, text) => { const el = document.createElement(tag); if (text !== undefined) el.textContent = text; return el; };
        const valid = n => current() && root.isConnected && !document.hidden && n === generation;
        const base = 'notifications/email';
        const failed = (n, retryPage = 1) => {
            if (!valid(n)) return;
            const message = node('p', t('Request outcome unavailable. Refresh before making another change.', 'نتيجة الطلب غير متاحة. حدّث قبل إجراء تغيير آخر.'));
            message.setAttribute('role', 'alert');
            root.replaceChildren(message);
            button(t('Refresh', 'تحديث'), () => load(retryPage));
        };
        function button(text, action) {
            const b = node('button', text); b.type = 'button'; root.append(b);
            const n = generation;
            b.onclick = async () => { if (busy || !b.isConnected || !valid(n)) return; busy = true; b.disabled = true;
                try { await action(); } catch { failed(n); } finally { busy = false; if (b.isConnected) b.disabled = false; }
            }; return b;
        }
        function showClosed() {
            if (!root.isConnected) return;
            root.replaceChildren(node('p', t(
                'Private email notice history is closed. Return to this tab and refresh to verify the current state.',
                'أُغلق سجل إشعارات البريد الخاص. ارجع إلى هذه الصفحة وحدّث للتحقق من الحالة.'
            )));
            button(t('Refresh', 'تحديث'), () => load());
        }
        async function load(page = 1) {
            // A first mount may already be backgrounded before visibility
            // events are subscribed. Do not send either private request.
            if (!root.isConnected) return;
            if (document.hidden || !current()) { showClosed(); return; }
            if (!Number.isSafeInteger(page) || page < 1 || page > 100000) return failed(generation);
            const n = ++generation;
            const loading = node('p', t('Loading email notice preferences and handoff history…', 'جارٍ تحميل إعدادات إشعارات البريد وسجل النقل…'));
            loading.setAttribute('role', 'status');
            root.replaceChildren(loading);
            try {
            const [data, history] = await Promise.all([api(base), api(`${base}/history?page=${page}`)]);
            if (!valid(n)) return;
            const receipts = history?.receipts;
            if (typeof data?.revision !== 'string' ||
                !/^(0|[1-9][0-9]{0,18})$/.test(data.revision) ||
                typeof data.enabled !== 'boolean' ||
                typeof data.consent_current !== 'boolean' ||
                typeof data.configured !== 'boolean' ||
                typeof data.verified_email_required !== 'boolean' ||
                (['incident_enabled','incident_available','incident_consent_current'].some(key => data[key] !== undefined) &&
                    (!['incident_enabled','incident_available','incident_consent_current'].every(key => typeof data[key] === 'boolean') ||
                        (data.incident_consent_current && (!data.incident_enabled || !data.incident_available || !data.consent_current)))) ||
                history?.delivery_confirmed !== false ||
                history?.automatic_retry !== false ||
                !receipts || !Array.isArray(receipts.data) || receipts.data.length > 25 ||
                !Number.isSafeInteger(receipts.current_page) ||
                !Number.isSafeInteger(receipts.last_page) ||
                receipts.current_page !== page || receipts.last_page < page ||
                receipts.last_page > 100000 ||
                !receipts.data.every(row => row && typeof row === 'object' && !Array.isArray(row) &&
                    typeof row.state === 'string' && row.state.length <= 64 &&
                    typeof row.created_at === 'string' && row.created_at.length <= 80 &&
                    (row.evidence == null || (typeof row.evidence === 'string' && row.evidence.length <= 2000))))
                throw Error('Invalid response');
            root.replaceChildren();
            root.append(node('h3', t('Email activity notices', 'إشعارات النشاط بالبريد')), node('p', t('Optional generic notices to your verified account email. New unread activity only, at most once every 15 minutes. Message details stay in your account. Transport acceptance does not confirm delivery.', 'إشعارات عامة اختيارية إلى بريد حسابك الموثق للنشاط الجديد غير المقروء فقط، بحد أقصى مرة كل 15 دقيقة. تبقى التفاصيل في الحساب. قبول النقل لا يؤكد التسليم.')));
            root.append(node('p', data.consent_current ? t('Enabled with current consent', 'مفعّل بالموافقة الحالية') : t('No current delivery consent', 'لا توجد موافقة إرسال حالية')));
            if (!data.configured) root.append(node('p', t('Delivery is paused: server transport is not configured.', 'الإرسال متوقف: النقل غير مهيأ على الخادم.')));
            if (data.verified_email_required) root.append(node('p', t('Verify your account email before enabling.', 'وثّق بريد حسابك قبل التفعيل.')));
            button(t('Refresh', 'تحديث'), () => load(page));
            if (data.enabled) button(t('Disable email notices', 'تعطيل إشعارات البريد'), async () => {
                await api(base, 'PUT', {enabled: false, expected_revision: data.revision}); if (valid(n)) await load();
            });
            if (!data.consent_current && data.configured && !data.verified_email_required) {
                const label = node('label'), consent = node('input'); consent.type = 'checkbox';
                label.append(consent, document.createTextNode(t('I consent to generic email activity notices.', 'أوافق على إشعارات النشاط العامة بالبريد.'))); root.append(label);
                const enable = button(t('Enable with consent', 'تفعيل بالموافقة'), async () => {
                    if (!consent.checked || !valid(n)) return;
                    await api(base, 'PUT', {enabled: true, confirmed: true, expected_revision: data.revision}); if (valid(n)) await load();
                }); enable.disabled = true; consent.onchange = () => enable.disabled = !consent.checked || busy;
            }
            if (data.consent_current && (data.incident_available === true || data.incident_enabled === true)) {
                root.append(node('h4', t('Operational incident activity', 'نشاط الحوادث التشغيلية')));
                root.append(node('p', t('Optional separate permission for generic email activity notices about local incident inbox entries. No incident details are emailed. Renew this consent after a local alert preference change. A scope change applies to new activity only.', 'موافقة اختيارية مستقلة لإشعارات عامة عن تنبيهات الحوادث المحلية في صندوق الوارد. لا تُرسل تفاصيل الحوادث. جدّد الموافقة بعد تغيير إعداد التنبيهات المحلية. ينطبق تغيير النطاق على النشاط الجديد فقط.')));
                root.append(node('p', data.incident_consent_current === true ? t('Incident email scope is current.', 'موافقة بريد الحوادث سارية.') : t('No current incident email consent.', 'لا توجد موافقة سارية لبريد الحوادث.')));
                if (data.incident_enabled === true) button(t('Disable incident email scope', 'تعطيل نطاق بريد الحوادث'), async () => {
                    await api(base, 'PUT', {enabled:true, confirmed:true, incident_enabled:false, expected_revision:data.revision});
                    if (valid(n)) await load();
                });
                if (data.incident_available === true && data.incident_consent_current !== true) {
                    const label = node('label'), consent = node('input'); consent.type = 'checkbox';
                    label.append(consent, document.createTextNode(t('I separately consent to generic incident activity emails.', 'أوافق بشكل مستقل على رسائل نشاط الحوادث العامة.'))); root.append(label);
                    const enable = button(t('Enable incident email scope', 'تفعيل نطاق بريد الحوادث'), async () => {
                        if (!consent.checked || !valid(n)) return;
                        await api(base, 'PUT', {enabled:true, confirmed:true, incident_enabled:true, expected_revision:data.revision});
                        if (valid(n)) await load();
                    });
                    enable.disabled = true; consent.onchange = () => enable.disabled = !consent.checked || busy;
                }
            }
            root.append(node('h4', t('Handoff history — delivery unconfirmed', 'سجل النقل — التسليم غير مؤكد')));
            if (history.receipts.data.length === 0) root.append(node('p', t('No email notice handoffs on this page.', 'لا توجد عمليات نقل إشعارات بالبريد في هذه الصفحة.')));
            const labels = {queued: ['Queued', 'في الانتظار'], claimed: ['Claimed; review if interrupted', 'تم الحجز؛ راجع عند الانقطاع'], handed_off: ['Transport accepted; delivery unconfirmed', 'قبله النقل؛ التسليم غير مؤكد'], outcome_unknown: ['Outcome unknown; no automatic retry', 'نتيجة غير معروفة؛ لا إعادة تلقائية'], cancelled: ['Cancelled', 'ملغى']};
            for (const row of history.receipts.data) {
                const receipt = node('p');
                const label = Object.hasOwn(labels, row.state) ? labels[row.state] : ['Review required', 'تلزم المراجعة'];
                receipt.dataset.en = `${window.EvStationTime.serverEventTime(row.created_at, 'en')} · ${label[0]} · ${row.evidence || ''}`;
                receipt.dataset.ar = `${window.EvStationTime.serverEventTime(row.created_at, 'ar')} · ${label[1]} · ${row.evidence || ''}`;
                receipt.textContent = document.documentElement.lang === 'ar' ? receipt.dataset.ar : receipt.dataset.en;
                root.append(receipt);
            }
            if (page > 1) button(t('Previous', 'السابق'), () => load(page - 1));
            if (history.receipts.current_page < history.receipts.last_page) button(t('Next', 'التالي'), () => load(page + 1));
            } catch {
                // A refresh increments generation; only this request can render its retry.
                // Never disclose backend errors or leave a blank private page.
                failed(n, page);
            }
        }
        function obscure() {
            // BFCache can navigate away without a visibilitychange event.
            generation++;
            busy = false;
            showClosed();
        }
        const hide = () => {
            if (document.hidden || !current()) obscure();
            if (!root.isConnected) {
                document.removeEventListener('visibilitychange', hide);
                window.removeEventListener('pagehide', obscure);
            }
        };
        document.addEventListener('visibilitychange', hide);
        window.addEventListener('pagehide', obscure);
        try { await load(); } catch { failed(generation); }
    },
};
