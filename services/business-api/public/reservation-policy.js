"use strict";
window.EvReservationPolicy = (() => {
    function valid(terms) {
        return terms?.version === 1 && terms.slot_minutes === 30 && terms.arrival_before_minutes === 15 && terms.unused_expiry_minutes === 30 &&
            terms.no_show_fee_minor === 0 && terms.cancellation_fee_minor === 0 && terms.cancellation_rule === 'BEFORE_ADMITTED_OR_UNCERTAIN_START' &&
            terms.occupancy_basis === 'CANONICAL_LOGICAL_SESSION_ONLY' && terms.occupancy_enforcement === 'START_ADMISSION' && terms.physical_occupancy_verified === false &&
            terms.unresolved_session_requires_reconciliation === true && terms.automatic_stop === false && terms.evidence === 'SIMULATED_BUSINESS_POLICY' &&
            (!Object.prototype.hasOwnProperty.call(terms,'price_acceptance_required') || terms.price_acceptance_required === true);
    }
    function attach(root, terms, status, { hasReportedArrival = false, hasRecordedExpiry = false } = {}) {
        const supported = valid(terms);
        if (status === 'expired_unused' && (!hasRecordedExpiry || supported)) {
            const outcome = document.createElement('p');
            if (!hasRecordedExpiry) {
                outcome.dataset.en = 'An unused expiry receipt is unavailable.';
                outcome.dataset.ar = 'لا يتوفر سجل لانتهاء الحجز غير المستخدم.';
            } else if (hasReportedArrival) {
                outcome.dataset.en = 'The slot expired without a linked charging session after a self-reported arrival. No fee was charged. Physical attendance remains unverified.';
                outcome.dataset.ar = 'انتهت مدة الحجز دون جلسة شحن مرتبطة بعد الإبلاغ الذاتي عن الوصول. لم تُفرض رسوم. الحضور الفعلي غير مؤكد.';
            } else {
                outcome.dataset.en = 'The slot expired without a linked charging session. The no-show fee is zero, and the record does not verify physical attendance.';
                outcome.dataset.ar = 'انتهت مدة الحجز دون جلسة شحن مرتبطة. رسوم عدم الحضور صفر ولا يثبت السجل الحضور الفعلي.';
            }
            outcome.textContent = document.documentElement.lang === 'ar' ? outcome.dataset.ar : outcome.dataset.en;
            root.append(outcome);
        }
        if (!supported) return;
        const details = document.createElement('details'), summary = document.createElement('summary'), text = document.createElement('p');
        summary.dataset.en = '30-minute slot; no cancellation/no-show fee; physical space is unverified.';
        summary.dataset.ar = 'موعد 30 دقيقة؛ دون رسوم إلغاء أو عدم حضور؛ المكان الفعلي غير مؤكد.';
        text.dataset.en = 'Self-reported arrival opens 15 minutes before the slot. An unused booking expires at the slot end, unless an uncertain source operation needs review. Cancellation is available before an admitted or uncertain charging start. Active/uncertain logical sessions block starting another session on the same resource until completed or reconciled. No automatic physical stop or financial penalty occurs. A booking does not guarantee physical access or live charger availability.';
        text.dataset.ar = 'يبدأ تسجيل الوصول الذاتي قبل الموعد بـ15 دقيقة. ينتهي الحجز غير المستخدم بنهاية الموعد، إلا إذا احتاجت عملية مصدر غير مؤكدة للمراجعة. يتاح الإلغاء قبل بدء شحن مقبول أو غير مؤكد. تمنع الجلسات الجارية أو غير المؤكدة بدء جلسة أخرى لنفس المورد حتى اكتمالها أو تسويتها. لا يحدث إيقاف فعلي تلقائي أو غرامة مالية. الحجز لا يضمن الدخول الفعلي أو توفر الشاحن مباشرة.';
        if (terms.price_acceptance_required === true) {
            text.dataset.en += ' Review and explicitly accept current simulated charging prices before starting; this is separate from booking confirmation.';
            text.dataset.ar += ' راجع أسعار محاكاة الشحن الحالية واقبلها صراحة قبل البدء؛ وهذا منفصل عن تأكيد الحجز.';
        }
        for (const node of [summary,text]) node.textContent = document.documentElement.lang === 'ar' ? node.dataset.ar : node.dataset.en;
        details.append(summary,text); root.append(details);
    }
    return {valid, attach};
})();
