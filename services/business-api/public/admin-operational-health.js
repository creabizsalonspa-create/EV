/* Read-only private process observations; no payload inspection or retry controls. */
window.EvAdminOperationalHealth = (() => {
    const root = document.getElementById('admin-operational-health');
    if (!root) return {setActor() {}};
    let revision = 0, sequence = 0, api = null, request = null, output = null, status = null, refresh = null;
    const n = (tag, en, ar = en) => {const e=document.createElement(tag);e.dataset.en=en;e.dataset.ar=ar;e.textContent=document.documentElement.lang==='ar'?ar:en;return e;};
    const plain = (tag, value) => {const e=document.createElement(tag);e.textContent=String(value);return e;};
    const states = {recent:['Recent observation at snapshot','ملاحظة حديثة عند القراءة'],stale:['Observation expired','انتهت صلاحية الملاحظة'],unknown:['Unknown','غير معروف'],disabled:['Monitoring disabled','المراقبة متوقفة']};
    const exact = x => Number.isSafeInteger(x) && x >= 0;
    const consentRevision = x => typeof x==='string' && /^(0|[1-9][0-9]{0,9})$/.test(x) && Number(x)<=2147483647;
    const incidentNames = {queue_worker_stale:['Queue worker observation expired','انتهت صلاحية ملاحظة عامل قائمة الانتظار'],scheduler_stale:['Scheduler observation expired','انتهت صلاحية ملاحظة المجدول'],queue_backlog:['Ready queue is backed up','تراكم المهام الجاهزة'],queue_failed_jobs:['Recorded queue failures','إخفاقات مسجلة في قائمة الانتظار'],email_handoff_uncertain:['Uncertain email handoff needs operator review','تسليم البريد الإلكتروني غير المؤكد يحتاج إلى مراجعة المشغل'],email_queue_backlog:['Email notices still queued past review threshold','تنبيهات البريد ما زالت قيد الانتظار بعد مهلة المراجعة']};
    function erase() {sequence++;request?.abort();request=null;output?.replaceChildren();if(refresh)refresh.disabled=false;}
    function clear() {revision++;erase();api=null;root.replaceChildren();}
    function valid(d) {
        if (d?.scope!=='default_queue_and_scheduler_observations' || typeof d.enabled!=='boolean' || typeof d.heartbeat_store_readable!=='boolean' || typeof d.as_of!=='string' || d.max_age_seconds!==150 ||
            d.all_workers_verified!==false || d.job_success_verified!==false || d.charger_connectivity_verified!==false || d.production_readiness_verified!==false || !Array.isArray(d.components) || d.components.length!==2) return false;
        if(new Set(d.components.map(c=>c.component)).size!==2 || !d.components.every(c=>['queue_worker','scheduler'].includes(c.component)&&Object.hasOwn(states,c.state)&&(c.observed_at===null||typeof c.observed_at==='string')))return false;
        const q=d.queue;if(!q||!['available','unavailable','unsupported','disabled'].includes(q.state))return false;
        const keys=['ready','reserved','delayed','failed','oldest_ready_age_seconds'];
        if(!d.enabled&&(q.state!=='disabled'||!d.components.every(c=>c.state==='disabled')))return false;
        const validQueue=q.state==='available' ? keys.every(k=>q[k]===null||exact(q[k]))&&['ready','reserved','delayed'].every(k=>exact(q[k])) : keys.every(k=>q[k]===null);
        const pref=d.alert_preferences;
        if(pref!==undefined&&(!pref||typeof pref.enabled!=='boolean'||typeof pref.consent_current!=='boolean'||
            (pref.consent_current&&!pref.enabled)||!consentRevision(pref.revision)||pref.scope!=='current_admin_local_inbox'||pref.external_delivery_confirmed!==false||(pref.delivery_mode!==undefined&&pref.delivery_mode!==null&&!['all_open','overdue_only'].includes(pref.delivery_mode))||(pref.consent_current&&pref.delivery_mode===null)))return false;
        const i=d.incidents;
        if(i!==undefined) {
            if(!i || typeof i.store_readable!=='boolean' || typeof i.monitoring_enabled!=='boolean' || i.automatic_retry!==false || i.external_alert_delivery!==false || i.production_recovery_verified!==false || !Array.isArray(i.open) || !Array.isArray(i.recent_events) || i.open.length>6 || i.recent_events.length>20) return false;
            if(!i.open.every(v=>v&&Object.hasOwn(incidentNames,v.condition_key)&&v.state==='open'&&typeof v.opened_at==='string'))return false;
            // Older read-only fixture envelopes remain renderable, but only
            // an exact bounded occurrence revision can authorize a review.
            if(!i.open.every(v=>v.transition_revision===undefined ? v.acknowledged_at===undefined :
                Number.isInteger(v.transition_revision)&&v.transition_revision>0&&v.transition_revision<=2147483647&&
                (v.acknowledged_at===null||typeof v.acknowledged_at==='string')))return false;
            const policy=i.review_policy;
            if(policy!==undefined){
                if(!policy||policy.scope!=='local_operator_review_only'||policy.external_actions!==false||
                    (policy.target_minutes!==null&&(!Number.isInteger(policy.target_minutes)||policy.target_minutes<5||policy.target_minutes>120))||
                    (policy.observed_at!==null&&typeof policy.observed_at!=='string')||
                    (i.store_readable&&policy.observed_at===null))return false;
                if(!i.open.every(v=>{
                    const e=v.review_escalation;
                    if(!e||!['unknown','pending','overdue','acknowledged'].includes(e.state))return false;
                    if(e.state==='unknown')return e.age_seconds===null;
                    if(!i.monitoring_enabled||policy.target_minutes===null||!exact(e.age_seconds)||v.transition_revision===undefined)return false;
                    if(e.state==='acknowledged')return typeof v.acknowledged_at==='string';
                    return v.acknowledged_at===null&&
                        (e.state==='overdue')===(e.age_seconds>=policy.target_minutes*60);
                }))return false;
            } else if(i.open.some(v=>v.review_escalation!==undefined))return false;
            const resolved = i.resolved === undefined ? [] : i.resolved;
            if (!Array.isArray(resolved) || i.open.length + resolved.length > 6 ||
                !resolved.every(v => v && Object.hasOwn(incidentNames, v.condition_key) && v.state === 'resolved' && typeof v.opened_at === 'string' && typeof v.resolved_at === 'string') ||
                new Set([...i.open, ...resolved].map(v => v.condition_key)).size !== i.open.length + resolved.length) return false;
            if(!i.open.every(v=>v.condition_observation===undefined ||
                (['observed_open','not_currently_observed'].includes(v.condition_observation)&&
                    (v.condition_observation!=='observed_open'||(i.monitoring_enabled&&i.scanner?.state==='recent'&&v.transition_revision!==undefined)))))return false;
            if(!i.recent_events.every(v=>exact(v.id)&&Object.hasOwn(incidentNames,v.condition_key)&&['opened','resolved'].includes(v.transition)&&typeof v.observed_at==='string'))return false;
            if(i.scanner!==undefined && (!i.scanner || !['recent','stale','unknown'].includes(i.scanner.state) || i.scanner.max_age_seconds!==150 ||
                (i.scanner.state==='unknown')!==(i.scanner.last_completed_at===null) ||
                (i.scanner.last_completed_at!==null&&typeof i.scanner.last_completed_at!=='string')))return false;
        }
        const e=d.email_handoff;
        if(e!==undefined && (!e || !['available','unavailable'].includes(e.state) || e.age_threshold_seconds!==900 ||
            e.delivery_confirmed!==false || e.automatic_retry!==false || (e.state==='available' ?
            !exact(e.outcome_unknown)||!exact(e.stale_claimed) : e.outcome_unknown!==null||e.stale_claimed!==null)))return false;
        if(e!==undefined && e.overdue_queued!==undefined && (e.state==='available'?!exact(e.overdue_queued):e.overdue_queued!==null))return false;
        return validQueue;
    }
    async function setAlertPreference(enabled, expectedRevision, own, run, mode) {
        if(!api||document.hidden||own!==revision||run!==sequence)return;
        erase();const attempt=sequence,controller=new AbortController();request=controller;refresh.disabled=true;
        status.replaceChildren(n('span','Saving incident alert preference…','جارٍ حفظ تفضيل تنبيهات الحوادث…'));
        try{
            const d=await api('admin/operational-health/alert-preference','PUT',{enabled,expected_revision:expectedRevision,...(mode===undefined?{}:{delivery_mode:mode})},controller.signal);
            if(own!==revision||attempt!==sequence||controller.signal.aborted||document.hidden)return;
            if(d?.enabled!==enabled||d.consent_current!==enabled||d.scope!=='current_admin_local_inbox'||
                d.external_delivery_confirmed!==false||!consentRevision(d.revision)||Number(d.revision)!==Number(expectedRevision)+1||(mode!==undefined&&d.delivery_mode!==mode))throw Error('Unexpected preference receipt');
            await load();
        }catch(error){
            if(own===revision&&attempt===sequence&&!controller.signal.aborted){
                erase();status.replaceChildren(n('span','Alert preference not confirmed. Refresh before another action.','لم يتأكد تفضيل التنبيهات. حدّث قبل أي إجراء آخر.'));
            }
        }finally{if(own===revision&&attempt===sequence)refresh.disabled=false;}
    }
    async function acknowledge(item, own, run) {
        if(!api||document.hidden||own!==revision||run!==sequence)return;
        erase();const attempt=sequence, controller=new AbortController();request=controller;refresh.disabled=true;
        status.replaceChildren(n('span','Recording operator review…','جارٍ تسجيل مراجعة المشغل…'));
        try {
            const d=await api('admin/operational-health/acknowledge','POST',{
                condition_key:item.condition_key,transition_revision:item.transition_revision
            },controller.signal);
            if(own!==revision||attempt!==sequence||controller.signal.aborted||document.hidden)return;
            if(d?.condition_key!==item.condition_key||d.transition_revision!==item.transition_revision||
                d.incident_state!=='open'||d.external_actions!==false||typeof d.acknowledged_at!=='string')throw Error('Unexpected review receipt');
            await load();
        } catch(error) {
            if(own===revision&&attempt===sequence&&!controller.signal.aborted){
                erase();status.replaceChildren(n('span','Review not confirmed. Refresh before another action.','لم تتأكد المراجعة. حدّث قبل أي إجراء آخر.'));
            }
        } finally {if(own===revision&&attempt===sequence)refresh.disabled=false;}
    }
    async function load() {
        if(!api||document.hidden)return;erase();const own=revision, run=sequence, controller=new AbortController();request=controller;refresh.disabled=true;
        status.replaceChildren(n('span','Reading private process observations…','جارٍ قراءة ملاحظات العمليات الخاصة…'));
        try {
            const d=await api('admin/operational-health','GET',undefined,controller.signal);
            if(own!==revision||run!==sequence||controller.signal.aborted||document.hidden)return;
            if(!valid(d))throw Error('Unexpected health contract');
            status.replaceChildren(n('span','Snapshot loaded. Refresh for current observations.','تم تحميل اللقطة. حدّث لقراءة الملاحظات الحالية.'));
            output.append(plain('p',d.as_of),n('p',d.enabled?'Monitoring enabled':'Monitoring disabled by deployment configuration',d.enabled?'المراقبة مفعلة':'المراقبة متوقفة حسب إعداد النشر'));
            if(d.enabled&&!d.heartbeat_store_readable)output.append(n('p','Heartbeat storage is unavailable; observations remain unknown.','تخزين نبضات العمليات غير متاح؛ تبقى الملاحظات مجهولة.'));
            for(const c of d.components){const card=document.createElement('article');const label=c.component==='queue_worker'?['Configured queue worker','عامل قائمة الانتظار المضبوطة']:['Scheduler process','عملية الجدولة'];card.append(n('h4',...label),n('p',...states[c.state]));if(c.observed_at!==null)card.append(plain('p',c.observed_at));output.append(card);}
            const q=d.queue;output.append(n('h4','Default queue snapshot','لقطة قائمة الانتظار الافتراضية'));
            if(q.state!=='available')output.append(n('p','Queue counts unavailable for this snapshot or transport. Unknown is not zero.','أعداد قائمة الانتظار غير متاحة لهذه اللقطة أو وسيلة النقل. المجهول ليس صفراً.'));
            for(const [key,en,ar]of[['ready','Ready jobs','المهام الجاهزة'],['reserved','Reserved jobs','المهام المحجوزة'],['delayed','Delayed jobs','المهام المؤجلة'],['failed','Recorded failed jobs','المهام الفاشلة المسجلة'],['oldest_ready_age_seconds','Oldest ready job age (seconds)','عمر أقدم مهمة جاهزة (ثوانٍ)']]){const line=document.createElement('p');line.append(n('span',en+': ',ar+': '),q[key]===null?n('span','Unknown','غير معروف'):plain('span',q[key]));output.append(line);}
            if(d.email_handoff) {
                output.append(n('h4','Email handoff review (no automatic resend)','مراجعة تسليم البريد الإلكتروني (دون إعادة إرسال تلقائي)'));
                const e=d.email_handoff;
                if(e.state!=='available')output.append(n('p','Email handoff receipts unavailable. Unknown is not zero.','سجلات تسليم البريد غير متاحة. المجهول ليس صفراً.'));
                else for(const [key,en,ar] of [['outcome_unknown','Unknown transport outcomes','نتائج نقل غير مؤكدة'],['stale_claimed','Claims awaiting review (15+ minutes)','مطالبات تنتظر المراجعة (15 دقيقة فأكثر)'],...(e.overdue_queued!==undefined?[['overdue_queued','Queued for more than 15 minutes (not sent)','انتظار لأكثر من 15 دقيقة (لم تُرسل)']]:[])]) {
                    const line=document.createElement('p');line.append(n('span',en+': ',ar+': '),plain('span',e[key]));output.append(line);
                }
                output.append(n('p','Handoff never confirms mailbox delivery. No automatic retries occur.','تسليم الرسالة إلى الناقل لا يؤكد وصولها للبريد. لا تحدث إعادات إرسال تلقائية.'));
            }
            if(d.alert_preferences){
                const pref=d.alert_preferences;
                output.append(n('h4','My incident inbox alerts','تنبيهات الحوادث في صندوق الوارد الخاص بي'),
                    n('p','Opt in to local notices for currently open, unreviewed incidents. These incident notices stay in the local inbox unless you separately consent to generic incident email activity notices. SMS and push are not attempted.',
                        'اشترك في التنبيهات المحلية للحوادث المفتوحة التي لم تُراجع. تبقى تنبيهات الحوادث في صندوق الوارد المحلي ما لم توافق بشكل مستقل على بريد نشاط الحوادث العام. لا تتم محاولة إرسال رسائل نصية أو إشعارات فورية.'));
                output.append(pref.consent_current?n('p','Incident alerts enabled for this account','تنبيهات الحوادث مفعلة لهذا الحساب'):
                    n('p','Incident alerts not enabled for current account authority','تنبيهات الحوادث غير مفعلة لصلاحية الحساب الحالية'));
                const button=pref.consent_current?n('button','Disable incident alerts','إيقاف تنبيهات الحوادث'):
                    n('button','Enable incident alerts','تفعيل تنبيهات الحوادث');
                button.type='button';button.onclick=()=>setAlertPreference(!pref.consent_current,pref.revision,own,run);output.append(button);
                if(pref.delivery_mode!==undefined){
                    output.append(pref.delivery_mode===null?n('p','Recorded delivery mode requires review. Clear the previous preference.','يتطلب نطاق التنبيه المسجل مراجعة. ألغ التفضيل السابق.'):
                        n('p',pref.delivery_mode==='overdue_only'?'Alert mode: overdue reviews only':'Alert mode: all open unreviewed incidents',
                            pref.delivery_mode==='overdue_only'?'نطاق التنبيه: المراجعات المتأخرة فقط':'نطاق التنبيه: جميع الحوادث المفتوحة غير المراجعة'));
                    if(pref.delivery_mode!==null){
                        for(const [mode,en,ar] of [['all_open','Enable all open incident alerts','تفعيل تنبيهات جميع الحوادث المفتوحة'],['overdue_only','Enable overdue review alerts only','تفعيل تنبيهات المراجعات المتأخرة فقط']]){
                            if(pref.consent_current&&pref.delivery_mode===mode)continue;
                            const option=n('button',en,ar);option.type='button';
                            option.onclick=()=>setAlertPreference(true,pref.revision,own,run,mode);output.append(option);
                        }
                    }
                }
                if(pref.enabled&&!pref.consent_current){
                    const revoke=n('button','Clear previous alert preference','إلغاء تفضيل التنبيهات السابق');
                    revoke.type='button';revoke.onclick=()=>setAlertPreference(false,pref.revision,own,run);output.append(revoke);
                }
            }
            if(d.incidents) {
                const i=d.incidents;output.append(n('h4','Operational incident timeline (read-only)','السجل الزمني للحوادث التشغيلية (للقراءة فقط)'));
                output.append(n('p','Conditions are derived from local observations only. This snapshot does not verify external delivery or command retries.','الحالات مستمدة من الملاحظات المحلية فقط. لا تؤكد هذه اللقطة التسليم الخارجي أو إعادة الأوامر.'));
                if(i.scanner){output.append(n('h5','Incident scanner completion','اكتمال فحص الحوادث'),n('p',...states[i.scanner.state]));
                    if(i.scanner.last_completed_at!==null)output.append(plain('p',i.scanner.last_completed_at));
                    if(i.scanner.state!=='recent')output.append(n('p','No fresh committed scan; scheduler heartbeat alone is insufficient.','لا يوجد فحص مكتمل حديث؛ نبضة المجدول وحدها غير كافية.'));
                }
                if(!i.store_readable)output.append(n('p','Incident history unavailable; do not assume there are no incidents.','سجل الحوادث غير متاح؛ لا تفترض عدم وجود حوادث.'));
                else {
                    if(i.review_policy){
                        const target=i.review_policy.target_minutes;
                        if(target===null)output.append(n('p','Local review target unavailable. Escalation status is unknown.','مهلة المراجعة المحلية غير متاحة. حالة التصعيد غير معروفة.'));
                        else {
                            const line=document.createElement('p');
                            line.append(n('span','Local review target (minutes): ','مهلة المراجعة المحلية (دقائق): '),plain('span',target));
                            output.append(line);
                        }
                        output.append(n('p','Escalation is a local review priority, not external alert delivery.','التصعيد أولوية مراجعة محلية وليس تسليماً لتنبيه خارجي.'));
                    }
                    if(!i.open.length)output.append(n('p','No currently recorded open incidents. Unknown monitoring is not proof of health.','لا توجد حوادث مفتوحة مسجلة حالياً. عدم معرفة حالة المراقبة ليس دليلاً على السلامة.'));
                    for(const item of i.open){
                        const a=document.createElement('article');
                        a.append(n('h5',...incidentNames[item.condition_key]),n('p','Open / مفتوح','مفتوح / Open'),plain('p',item.opened_at));
                        if(item.condition_observation!==undefined){
                            a.append(item.condition_observation==='observed_open'
                                ?n('p','Condition observed open in the latest recent committed scan.','تم رصد الحالة مفتوحة في أحدث فحص مكتمل وحديث.')
                                :n('p','Retained open record; no current positive condition evidence. This is not proof of recovery.','سجل مفتوح محفوظ؛ لا يوجد دليل رصد إيجابي حالي للحالة. هذا لا يثبت التعافي.'));
                        }
                        if(item.review_escalation){
                            const escalationLabels={unknown:['Review urgency unknown','أولوية المراجعة غير معروفة'],pending:['Review due within target','المراجعة ضمن المهلة'],overdue:['Escalate: operator review overdue','تصعيد: مراجعة المشغل متأخرة'],acknowledged:['Review recorded; not resolved','تم تسجيل المراجعة؛ لم يتم الحل']};
                            a.append(n('p',...escalationLabels[item.review_escalation.state]));
                        }
                        if(item.transition_revision!==undefined){
                            if(item.acknowledged_at!==null)a.append(n('p','Operator review acknowledged; incident remains open.','تم تأكيد مراجعة المشغل؛ الحادث ما زال مفتوحاً.'),plain('time',item.acknowledged_at));
                            else {
                                const review=n('button','Acknowledge operator review','تأكيد مراجعة المشغل');review.type='button';
                                review.onclick=()=>acknowledge(item,own,run);a.append(review);
                            }
                        }
                        output.append(a);
                    }
                    if (i.resolved?.length) {
                        output.append(n('h5', 'Resolved incidents', 'الحوادث التي تم حلها'));
                        for (const item of i.resolved) {
                            const row = document.createElement('article');
                            row.append(n('p', ...incidentNames[item.condition_key]), plain('time', item.resolved_at));
                            output.append(row);
                        }
                    }
                    output.append(n('h5','Recent incident transitions','التغييرات الأخيرة في الحوادث'));
                    for(const event of i.recent_events){const a=document.createElement('article');a.append(n('p',...incidentNames[event.condition_key]),n('p',event.transition==='opened'?'Opened':'Resolved',event.transition==='opened'?'فُتحت':'تم حلها'),plain('p',event.observed_at));output.append(a);}
                }
            }
        } catch(error) {
            if(own===revision&&run===sequence&&!controller.signal.aborted){erase();status.replaceChildren(n('span','Process observations could not load. Refresh explicitly to retry.','تعذر تحميل ملاحظات العمليات. حدّث صراحة للمحاولة.'));}
        } finally {if(own===revision&&run===sequence)refresh.disabled=false;}
    }
    function setActor(actor, requestApi) {
        clear();if(actor?.role!=='admin')return;api=requestApi;
        root.append(n('p','Read-only snapshots of the configured default queue and scheduler. A recent process heartbeat does not prove successful jobs, all workers, charger connectivity or production readiness. No job contents are displayed and no retries are dispatched.',
            'لقطات للقراءة فقط لقائمة الانتظار الافتراضية والجدولة. لا تثبت نبضة حديثة نجاح المهام أو جميع العاملين أو اتصال الشواحن أو جاهزية الإنتاج. لا تُعرض محتويات المهام ولا تُرسل إعادة محاولات.'));
        refresh=n('button','Refresh process observations','تحديث ملاحظات العمليات');refresh.type='button';refresh.onclick=load;
        status=document.createElement('p');status.setAttribute('role','status');status.setAttribute('aria-live','polite');output=document.createElement('div');root.append(refresh,status,output);
    }
    document.addEventListener('visibilitychange',()=>{if(document.hidden&&api){erase();status.replaceChildren(n('span','Private snapshot cleared. Refresh when ready.','تم مسح اللقطة الخاصة. حدّث عندما تكون مستعداً.'));}});
    window.addEventListener('pagehide',clear);
    return {setActor};
})();
