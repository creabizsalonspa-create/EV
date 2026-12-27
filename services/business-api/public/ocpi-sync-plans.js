/* Explicit owner polling consent; never a charging or financial command. */
function ocpiPollingText(tag, labels) {
    const node = document.createElement(tag);
    if (labels) {
        [node.dataset.en, node.dataset.ar] = labels;
        node.textContent = document.documentElement.lang === 'ar' ? labels[1] : labels[0];
    }
    return node;
}

function ocpiPollingClock(value) {
    const time = document.createElement('time');
    const dateTime = window.EvStationTime.serverEventDateTime(value);
    if (dateTime) time.dateTime = dateTime;
    return window.EvStationTime.bindServerEventTime(time, value);
}

window.EvOcpiSyncPlans = {
    catalogHealth(parent, value) {
        const section=document.createElement('section');section.dataset.catalogHealth='';parent.append(section);
        const text=(tag,en,ar)=>section.append(ocpiPollingText(tag, [en, ar]));
        text('h4','Catalog report age at this read','عمر تقارير الكتالوج عند هذه القراءة');
        text('p','Catalog timestamps only. Physical availability, charging and billing authority remain unverified. Refresh to recheck.','أوقات الكتالوج فقط. التوفر الفعلي وصلاحيات الشحن والفوترة غير مؤكدة. حدّث لإعادة التحقق.');
        const fields=['published_count','within_policy_count','stale_count','unknown_age_count','future_clock_count'];
        const shape=value&&value.evidence==='PARTNER_CATALOG_TIMESTAMPS_ONLY'&&value.physical_availability_verified===false&&value.remote_control===false&&value.billing_authority===false&&fields.every(k=>Number.isSafeInteger(value[k])&&value[k]>=0)&&Number.isSafeInteger(value.max_age_seconds)&&value.max_age_seconds>=60&&value.max_age_seconds<=604800&&typeof value.checked_at==='string'&&/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d{1,6})?Z$/.test(value.checked_at)&&window.EvStationTime.serverEventDateTime(value.checked_at)!==null;
        const valid=shape&&value.within_policy_count+value.stale_count+value.unknown_age_count===value.published_count&&value.future_clock_count<=value.unknown_age_count&&((value.state==='empty'&&value.published_count===0)||(value.state==='within_policy'&&value.published_count>0&&value.stale_count+value.unknown_age_count===0)||(value.state==='attention'&&value.published_count>0&&value.stale_count+value.unknown_age_count>0));
        if(!valid){text('p','Catalog age unavailable; review the partner and age policy.','عمر الكتالوج غير متاح؛ راجع الشريك وسياسة العمر.');return;}
        text('p',`Published ${value.published_count} · within age policy ${value.within_policy_count} · old ${value.stale_count} · unknown ${value.unknown_age_count} · future clocks ${value.future_clock_count}`,`منشور ${value.published_count} · ضمن سياسة العمر ${value.within_policy_count} · قديم ${value.stale_count} · غير معروف ${value.unknown_age_count} · ساعات مستقبلية ${value.future_clock_count}`);
        const age = document.createElement('p');
        age.append(
            ocpiPollingText('span', [
                `Maximum age: ${value.max_age_seconds} seconds · checked: `,
                `الحد الأقصى للعمر: ${value.max_age_seconds} ثانية · وقت التحقق: `,
            ]),
            ocpiPollingClock(value.checked_at),
        );
        section.append(age);
    },

    async open({host, providerId, api, current, signal, viewSignal}) {
        const root = document.createElement('section'); host.replaceChildren(root);
        const workspace = new AbortController();
        let sequence = 0, busy = false, needsRefresh = false;
        const t = (en, ar) => [en, ar];
        const node = ocpiPollingText;
        const ownsWorkspace = () => root.isConnected && root.parentNode === host && current();
        const valid = n => !workspace.signal.aborted && ownsWorkspace() && !document.hidden && n === sequence;
        const read = path => api(path, 'GET', undefined, workspace.signal);
        // A confirmed edit belongs to the authenticated session, not this detail view.
        const write = (path, body) => api(path, 'PUT', body, signal);
        const base = `ocpi/providers/${providerId}/sync-plans`;
        const modules = {
            locations: t('Stations', 'المحطات'),
            tariffs: t('Tariffs', 'التعرفات'),
            sessions: t('Partner sessions', 'جلسات الشريك'),
            cdrs: t('Charge detail records', 'سجلات تفاصيل الشحن'),
        };
        const states = {
            claimed: t('Reading partner', 'قراءة الشريك'),
            completed: t('Reports synchronized', 'تمت مزامنة التقارير'),
            failed: t('Read failed; review partner', 'فشلت القراءة؛ راجع الشريك'),
            cancelled: t('Cancelled after consent or authority changed', 'ألغي بعد تغيير الموافقة أو الصلاحية'),
            interrupted: t('Interrupted; review before enabling', 'انقطع؛ راجع قبل التفعيل'),
        };
        const stopReasons = {
            operator_disabled: t('Disabled by an operator', 'عطله المشغّل'),
            consent_or_partner_changed: t('Approval or partner configuration changed. Review and renew consent.', 'تغيرت الموافقة أو إعدادات الشريك. راجع وجدد الموافقة.'),
            interrupted_poll: t('Interrupted poll. Review the earlier run before enabling.', 'انقطعت القراءة. راجع العملية السابقة قبل التفعيل.'),
        };
        const labelFor = (labels, key) => (typeof key === 'string' && Object.hasOwn(labels, key) ? labels[key] : null);
        const reviewRequired = t('Review required', 'تلزم المراجعة');
        const counts = value => {
            if (value == null) return null;
            try {
                const c = typeof value === 'string' ? JSON.parse(value) : value;
                const keys = ['created','updated','duplicate','stale'];
                if (!keys.every(k => Number.isSafeInteger(c[k]) && c[k] >= 0)) return t('Counts unavailable','الأعداد غير متاحة');
                return t(`Created ${c.created} · updated ${c.updated} · unchanged ${c.duplicate} · stale skipped ${c.stale}`, `جديد ${c.created} · محدث ${c.updated} · دون تغيير ${c.duplicate} · قديم متجاوز ${c.stale}`);
            } catch { return t('Counts unavailable','الأعداد غير متاحة'); }
        };
        function button(parent, label, action, canSubmit = () => true) {
            const b = node('button', label); b.type = 'button'; parent.append(b);
            const rendered = sequence;
            b.onclick = async () => {
                if (busy || !b.isConnected || !valid(rendered)) return;
                busy = true; b.disabled = true;
                try { await action(); } catch { fail(rendered); }
                finally {
                    busy = false;
                    if (b.isConnected) b.disabled = !canSubmit();
                    offerRefresh();
                }
            }; return b;
        }
        function fail(n, page = null) {
            if (!valid(n)) return;
            const message = page === null
                ? t('Outcome unavailable. Refresh recorded plans before another change.', 'النتيجة غير متاحة. حدّث الخطط المسجلة قبل أي تغيير آخر.')
                : t('Polling plans unavailable. Refresh to try again.', 'خطط القراءة غير متاحة. حدّث للمحاولة مرة أخرى.');
            root.replaceChildren(node('p', message));
            button(root, t('Refresh', 'تحديث'), () => load(page ?? 1));
        }
        async function load(page = 1) {
            const n = ++sequence; root.replaceChildren();
            try { await renderPage(page, n); } catch { fail(n, page); }
        }
        function validateSnapshot(data, page) {
            if (data?.read_only_polling !== true || data.remote_control !== false || data.billing_authority !== false ||
                typeof data.configured !== 'boolean' || !Array.isArray(data.intervals) || !data.intervals.length ||
                data.intervals.some(minutes => !Number.isSafeInteger(minutes) || minutes < 1) ||
                new Set(data.intervals).size !== data.intervals.length || !Array.isArray(data.plans) ||
                data.history?.current_page !== page || !Number.isSafeInteger(data.history.last_page) ||
                data.history.last_page < 1 || !Array.isArray(data.history.data)) {
                throw Error('Invalid polling scope');
            }
            const supportedModules = Object.keys(modules);
            const seen = new Set();
            for (const plan of data.plans) {
                if (!plan || !supportedModules.includes(plan.module) || seen.has(plan.module) ||
                    typeof plan.revision !== 'string' || !/^(0|[1-9][0-9]{0,18})$/.test(plan.revision) ||
                    !data.intervals.includes(plan.interval_minutes) ||
                    ['enabled', 'consent_current', 'negotiated', 'running'].some(key => typeof plan[key] !== 'boolean')) {
                    throw Error('Invalid plan');
                }
                seen.add(plan.module);
            }
        }
        async function renderPage(page, n) {
            const data = await read(`${base}?page=${page}`);
            if (!valid(n)) return;
            validateSnapshot(data, page);
            root.append(node('h3', t('Scheduled partner synchronization', 'مزامنة الشريك المجدولة')),
                node('p', t('Optional bounded read-only polling of negotiated partner modules. Reports stay unverified. No charging commands, reservation, payment or invoice posting. Changed partner credentials or account authority require renewed consent.', 'قراءة دورية اختيارية ومحدودة لوحدات الشريك المتفاوض عليها. تبقى التقارير غير موثقة. لا أوامر شحن أو حجوزات أو مدفوعات أو ترحيل فواتير. تغيير بيانات الشريك أو صلاحية الحساب يتطلب موافقة جديدة.')));
            button(root, t('Refresh', 'تحديث'), () => load(page));
            if (!data.configured) root.append(node('p', t('Background polling is disabled on this server.', 'القراءة الدورية معطلة على هذا الخادم.')));
            for (const plan of data.plans) {
                const card = node('article'); root.append(card); card.append(node('h4', modules[plan.module]), node('p', plan.consent_current ? t('Current consent', 'موافقة حالية') : t('No current consent', 'لا توجد موافقة حالية')));
                if (plan.next_run_at !== null && plan.next_run_at !== undefined) {
                    const next = node('p');
                    next.append(node('span', t('Next eligible poll: ', 'موعد القراءة المتاحة التالي: ')), ocpiPollingClock(plan.next_run_at));
                    card.append(next);
                }
                if (plan.running) card.append(node('p', t('Poll in progress; an interrupted run requires review.', 'قراءة قيد التنفيذ؛ الانقطاع يتطلب المراجعة.')));
                if (plan.stopped_reason) {
                    const reason = node('p');
                    reason.append(node('span', t('Paused: ', 'متوقف: ')), node('span', labelFor(stopReasons, plan.stopped_reason) || reviewRequired));
                    card.append(reason);
                }
                if (plan.enabled) button(card, t('Disable module polling', 'تعطيل قراءة الوحدة'), async () => {
                    await write(`${base}/${plan.module}`, {enabled:false,interval_minutes:plan.interval_minutes,expected_revision:plan.revision});
                    if (valid(n)) await load(page);
                });
                if (data.configured && plan.negotiated && !plan.running) {
                    const interval = node('select');
                    for (const minutes of data.intervals) { const option = node('option', t(`${minutes} minutes`, `${minutes} دقيقة`)); option.value = minutes; interval.append(option); }
                    interval.value = String(plan.interval_minutes);
                    const intervalLabel = node('label');
                    intervalLabel.append(node('span', t('Polling interval in minutes', 'فاصل القراءة بالدقائق')), interval);
                    card.append(intervalLabel);
                    const consent = node('input'); consent.type = 'checkbox'; const label = node('label'); label.append(consent, node('span', t('I approve this module and polling interval.', 'أوافق على هذه الوحدة وفاصل القراءة.'))); card.append(label);
                    let reviewedMinutes = null;
                    const approved = () => consent.checked && reviewedMinutes !== null && reviewedMinutes === Number(interval.value);
                    const resetConsent = () => { reviewedMinutes = null; consent.checked = false; save.disabled = true; };
                    const save = button(card, t('Enable reviewed polling', 'تفعيل القراءة المراجعة'), async () => {
                        if (!approved() || !valid(n)) return resetConsent();
                        await write(`${base}/${plan.module}`, {enabled:true,confirmed:true,interval_minutes:reviewedMinutes,expected_revision:plan.revision});
                        if (valid(n)) await load(page);
                    }, approved);
                    save.disabled = true;
                    consent.onchange = () => {
                        const minutes = Number(interval.value);
                        if (!consent.checked || busy || !data.intervals.includes(minutes)) return resetConsent();
                        reviewedMinutes = minutes;
                        save.disabled = false;
                    };
                    interval.onchange = resetConsent;
                }
            }
            root.append(node('h4', t('Private polling history', 'سجل القراءة الخاص')));
            for (const run of data.history.data) {
                const row = node('p');
                const details = [
                    labelFor(modules, run.module),
                    labelFor(states, run.state) || reviewRequired,
                    counts(run.counts),
                ].filter(Boolean);
                row.append(ocpiPollingClock(run.started_at));
                for (const labels of details) row.append(' · ', node('span', labels));
                root.append(row);
            }
            window.EvOcpiSyncPlans.catalogHealth(root, data.catalog_health);
            if (page > 1) button(root, t('Previous', 'السابق'), () => load(page - 1));
            if (data.history.current_page < data.history.last_page) button(root, t('Next', 'التالي'), () => load(page + 1));
        }
        function offerRefresh() {
            if (!needsRefresh || busy || !valid(sequence)) return;
            needsRefresh = false;
            root.replaceChildren(node('p', t('Refresh to review current polling plans.', 'حدّث لمراجعة خطط القراءة الحالية.')));
            button(root, t('Refresh', 'تحديث'), () => load());
        }
        const observer = new MutationObserver(() => {
            if (!ownsWorkspace()) close();
        });
        function close() {
            observer.disconnect();
            document.removeEventListener('visibilitychange', visibilityChanged);
            signal?.removeEventListener('abort', close);
            viewSignal?.removeEventListener('abort', close);
            workspace.abort();
            root.replaceChildren();
        }
        function visibilityChanged() {
            if (!ownsWorkspace()) {
                close();
                return;
            }
            if (document.hidden) {
                sequence++;
                needsRefresh = true;
                root.replaceChildren();
                return;
            }
            offerRefresh();
        }
        if (signal?.aborted || viewSignal?.aborted || !ownsWorkspace()) {
            close();
            return;
        }
        signal?.addEventListener('abort', close, {once: true});
        viewSignal?.addEventListener('abort', close, {once: true});
        observer.observe(host, {childList: true});
        document.addEventListener('visibilitychange', visibilityChanged);
        if (document.hidden) visibilityChanged();
        else await load();
    },
};
