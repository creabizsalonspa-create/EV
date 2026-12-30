/* Separate consent; no recipient editing, background sends or automatic write retries. */
window.EvNotificationEmail = {
    async open({host, api, current}) {
        host.querySelector('[data-email-notices]')?.remove();
        const root = document.createElement('section'); root.dataset.emailNotices = ''; host.append(root);
        let generation = 0, busy = false;
        function localizedNode(tag, [en, ar]) {
            const element = document.createElement(tag);
            element.dataset.en = en;
            element.dataset.ar = ar;
            element.textContent = document.documentElement.lang === 'ar' ? ar : en;
            return element;
        }
        const valid = n => current() && root.isConnected && !document.hidden && n === generation;
        const base = 'notifications/email';
        const failed = (n, retryPage = 1) => {
            if (!valid(n)) return;
            const message = localizedNode('p', [
                'Request outcome unavailable. Refresh before making another change.',
                'نتيجة الطلب غير متاحة. حدّث قبل إجراء تغيير آخر.',
            ]);
            message.setAttribute('role', 'alert');
            root.replaceChildren(message);
            button(['Refresh', 'تحديث'], () => load(retryPage));
        };
        function button(labels, action) {
            const b = localizedNode('button', labels); b.type = 'button'; root.append(b);
            const n = generation;
            b.onclick = async () => { if (busy || !b.isConnected || !valid(n)) return; busy = true; b.disabled = true;
                try { await action(); } catch { failed(n); } finally { busy = false; if (b.isConnected) b.disabled = false; }
            }; return b;
        }
        function showClosed() {
            if (!root.isConnected) return;
            root.replaceChildren(localizedNode('p', [
                'Private email notice history is closed. Return to this tab and refresh to verify the current state.',
                'أُغلق سجل إشعارات البريد الخاص. ارجع إلى هذه الصفحة وحدّث للتحقق من الحالة.',
            ]));
            button(['Refresh', 'تحديث'], () => load());
        }
        async function load(page = 1) {
            // A first mount may already be backgrounded before visibility
            // events are subscribed. Do not send either private request.
            if (!root.isConnected) return;
            if (document.hidden || !current()) { showClosed(); return; }
            if (!Number.isSafeInteger(page) || page < 1 || page > 100000) return failed(generation);
            const n = ++generation;
            const loading = localizedNode('p', ['Loading email notice preferences and handoff history…', 'جارٍ تحميل إعدادات إشعارات البريد وسجل النقل…']);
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
            root.append(
                localizedNode('h3', ['Email activity notices', 'إشعارات النشاط بالبريد']),
                localizedNode('p', [
                    'Optional generic notices to your verified account email. New unread activity only, at most once every 15 minutes. Message details stay in your account. Transport acceptance does not confirm delivery.',
                    'إشعارات عامة اختيارية إلى بريد حسابك الموثق للنشاط الجديد غير المقروء فقط، بحد أقصى مرة كل 15 دقيقة. تبقى التفاصيل في الحساب. قبول النقل لا يؤكد التسليم.',
                ]),
                localizedNode('p', data.consent_current
                    ? ['Enabled with current consent', 'مفعّل بالموافقة الحالية']
                    : ['No current delivery consent', 'لا توجد موافقة إرسال حالية']),
            );
            if (!data.configured) root.append(localizedNode('p', ['Delivery is paused: server transport is not configured.', 'الإرسال متوقف: النقل غير مهيأ على الخادم.']));
            if (data.verified_email_required) root.append(localizedNode('p', ['Verify your account email before enabling.', 'وثّق بريد حسابك قبل التفعيل.']));
            button(['Refresh', 'تحديث'], () => load(page));
            if (data.enabled) button(['Disable email notices', 'تعطيل إشعارات البريد'], async () => {
                await api(base, 'PUT', {enabled: false, expected_revision: data.revision}); if (valid(n)) await load();
            });
            if (!data.consent_current && data.configured && !data.verified_email_required) {
                const label = document.createElement('label');
                const consent = document.createElement('input');
                consent.type = 'checkbox';
                label.append(consent, localizedNode('span', ['I consent to generic email activity notices.', 'أوافق على إشعارات النشاط العامة بالبريد.']));
                root.append(label);
                const enable = button(['Enable with consent', 'تفعيل بالموافقة'], async () => {
                    if (!consent.checked || !valid(n)) return;
                    await api(base, 'PUT', {enabled: true, confirmed: true, expected_revision: data.revision}); if (valid(n)) await load();
                }); enable.disabled = true; consent.onchange = () => enable.disabled = !consent.checked || busy;
            }
            root.append(localizedNode('h4', ['Handoff history — delivery unconfirmed', 'سجل النقل — التسليم غير مؤكد']));
            if (history.receipts.data.length === 0) root.append(localizedNode('p', ['No email notice handoffs on this page.', 'لا توجد عمليات نقل إشعارات بالبريد في هذه الصفحة.']));
            const labels = {queued: ['Queued', 'في الانتظار'], claimed: ['Claimed; review if interrupted', 'تم الحجز؛ راجع عند الانقطاع'], handed_off: ['Transport accepted; delivery unconfirmed', 'قبله النقل؛ التسليم غير مؤكد'], outcome_unknown: ['Outcome unknown; no automatic retry', 'نتيجة غير معروفة؛ لا إعادة تلقائية'], cancelled: ['Cancelled', 'ملغى']};
            for (const row of history.receipts.data) {
                const [en, ar] = Object.hasOwn(labels, row.state) ? labels[row.state] : ['Review required', 'تلزم المراجعة'];
                root.append(localizedNode('p', [
                    `${window.EvStationTime.serverEventTime(row.created_at, 'en')} · ${en} · ${row.evidence || ''}`,
                    `${window.EvStationTime.serverEventTime(row.created_at, 'ar')} · ${ar} · ${row.evidence || ''}`,
                ]));
            }
            if (page > 1) button(['Previous', 'السابق'], () => load(page - 1));
            if (history.receipts.current_page < history.receipts.last_page) button(['Next', 'التالي'], () => load(page + 1));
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
