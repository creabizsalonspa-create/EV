"use strict";

// Review-only support governance: no identity switch, token or session execution.
window.EvAdminImpersonationReviews = (() => {
    const root = document.getElementById("admin-impersonation-reviews");
    let generation = 0, active = null, api = null, actor = null;
    let list = null, status = null, form = null, view = 0;
    let pageInactive = false;
    const states = {
        pending: ["Pending", "قيد الانتظار"],
        expired: ["Expired", "منتهي الصلاحية"],
        approved_for_review: ["Approved for review only", "موافقة للمراجعة فقط"],
        denied: ["Denied", "مرفوض"],
        withdrawn: ["Withdrawn", "مسحوب"],
    };
    const purposes = {
        support_diagnosis: ["Support diagnosis", "تشخيص الدعم"],
        account_issue_review: ["Account issue review", "مراجعة مشكلة الحساب"],
    };
    const safeId = value => Number.isSafeInteger(value) && value > 0;
    const tr = (en, ar) => document.documentElement?.lang === "ar" ? ar : en;
    const expiryFormat = Object.fromEntries(["en-GB", "ar"].map(language => [
        language, new Intl.DateTimeFormat(language, {
            timeZone: "UTC", dateStyle: "medium", timeStyle: "medium", hourCycle: "h23",
        }),
    ]));
    function node(tag, value) {
        const element = document.createElement(tag);
        if (value !== undefined) element.textContent = String(value);
        return element;
    }
    function localized(element, en, ar) {
        element.dataset.en = en;
        element.dataset.ar = ar;
        element.textContent = tr(en, ar);
        return element;
    }
    function label(en, ar, input) {
        const result = node("label");
        result.append(localized(node("span"), en, ar), input);
        return result;
    }
    function button(en, ar, callback) {
        const result = localized(node("button"), en, ar);
        result.type = "button";
        result.onclick = callback;
        return result;
    }
    function reviewExpiry(value) {
        if (typeof value !== "string" || value.length > 64) return null;
        // A PostgreSQL timestamptz projection uses a space and may omit zero offset minutes.
        const source = value.replace(
            /^(\d{4}-\d{2}-\d{2}) (\d{2}:\d{2}:\d{2}(?:\.\d{1,6})?)([+-]\d{2})(:\d{2})?$/,
            (_, date, time, hours, minutes) => date + "T" + time + hours + (minutes ?? ":00"),
        );
        return window.EvStationTime.serverEventDateTime(source);
    }
    function validRow(row) {
        return row && safeId(row.id) && safeId(row.requester_id) && safeId(row.target_id)
            && ["customer", "vendor"].includes(row.target_role)
            && typeof row.purpose === "string" && Object.hasOwn(purposes, row.purpose)
            && typeof row.state === "string" && Object.hasOwn(states, row.state)
            && reviewExpiry(row.expires_at) !== null
            && (row.reviewer_id === null || safeId(row.reviewer_id))
            && row.reason_available === true && !Object.hasOwn(row, "reason")
            && row.session_granted === false && row.target_identity_assumed === false
            && row.execution_available === false;
    }
    function canReadOrSubmit(epoch) {
        return generation === epoch && api !== null && !document.hidden && !pageInactive;
    }
    function current(epoch, controller) {
        return canReadOrSubmit(epoch) && active === controller && !controller.signal.aborted;
    }
    function say(en, ar) { localized(status, en, ar); }
    function start(epoch) {
        if (!canReadOrSubmit(epoch) || active) return null;
        active = new AbortController();
        return active;
    }
    function suspendReview() {
        if (!api) return;
        view++;
        active?.abort();
        active = null;
        form.reset();
        list.replaceChildren();
        say("Private review details cleared. Load review records to check the current state before retrying.",
            "تم مسح تفاصيل المراجعة الخاصة. حمّل سجلات المراجعة للتحقق من الحالة الحالية قبل إعادة المحاولة.");
    }
    document.addEventListener("visibilitychange", () => {
        if (document.hidden) suspendReview();
    });
    window.addEventListener("pagehide", () => {
        pageInactive = true;
        suspendReview();
    });
    window.addEventListener("pageshow", () => { pageInactive = false; });
    function failure() {
        view++;
        list.replaceChildren();
        say("Review unavailable. Fresh Admin MFA may be required. Refresh before retrying; no action is assumed.",
            "المراجعة غير متاحة. قد يلزم تحقق حديث للمسؤول. حدّث قبل إعادة المحاولة؛ لا يُفترض تنفيذ أي إجراء.");
    }
    async function load(epoch, page = 1) {
        const controller = start(epoch);
        if (!controller) return;
        const revision = ++view;
        list.replaceChildren();
        say("Loading review records…", "جاري تحميل سجلات المراجعة…");
        try {
            const result = await api("admin/impersonation-reviews?page=" + page, "GET", undefined, controller.signal);
            if (!current(epoch, controller)) return;
            if (!result || !Array.isArray(result.data) || result.data.length > 25
                || result.current_page !== page || !safeId(result.last_page)
                || result.last_page < page || result.last_page > 100000
                || result.data.some((row, i) => !validRow(row) || (i > 0 && result.data[i-1].id <= row.id))) throw Error("invalid page");
            for (const row of result.data) {
                const article = node("article"), reason = node("p");
                const [purposeEn, purposeAr] = purposes[row.purpose];
                const [stateEn, stateAr] = states[row.state];
                const [roleEn, roleAr] = row.target_role === "customer" ? ["Customer", "عميل"] : ["Vendor", "مورّد"];
                const expiry = new Date(reviewExpiry(row.expires_at));
                const clock = localized(node("time"),
                    expiryFormat["en-GB"].format(expiry) + " (UTC)",
                    expiryFormat.ar.format(expiry) + " (UTC)");
                clock.dateTime = expiry.toISOString();
                const deadline = node("p");
                deadline.append(localized(node("span"), "Expires: ", "ينتهي: "), clock);
                article.append(localized(node("h4"), "Review #" + row.id, "مراجعة #" + row.id),
                    localized(node("p"),
                        "Requester: " + row.requester_id + " · Target: " + row.target_id + " (" + roleEn + ")",
                        "مقدم الطلب: " + row.requester_id + " · الحساب المستهدف: " + row.target_id + " (" + roleAr + ")"),
                    localized(node("p"), purposeEn + " · " + stateEn, purposeAr + " · " + stateAr),
                    deadline,
                    button("Read private reason", "قراءة السبب الخاص", () => revision === view && readReason(epoch, row.id, reason)), reason);
                if (row.state === "pending" && actor !== row.requester_id) {
                    article.append(button("Approve for review only", "موافقة للمراجعة فقط", () => revision === view && decide(epoch, row.id, "approve")),
                        button("Deny review", "رفض المراجعة", () => revision === view && decide(epoch, row.id, "deny")));
                } else if (row.state === "pending" && actor === row.requester_id) {
                    article.append(button("Withdraw my review request", "سحب طلب المراجعة", () => revision === view && decide(epoch, row.id, "withdraw")));
                }
                list.append(article);
            }
            if (page > 1) list.append(button("Previous", "السابق", () => revision === view && load(epoch, page - 1)));
            if (page < result.last_page) list.append(button("Next", "التالي", () => revision === view && load(epoch, page + 1)));
            say("Review-only records loaded. Identity assumption is unavailable.", "تم تحميل سجلات المراجعة فقط. لا يمكن انتحال الهوية.");
        } catch {
            if (current(epoch, controller)) failure();
        } finally { if (active === controller) active = null; }
    }
    async function readReason(epoch, id, output) {
        const controller = start(epoch);
        if (!controller) return;
        output.textContent = "";
        try {
            const result = await api("admin/impersonation-reviews/" + id + "/reason", "GET", undefined, controller.signal);
            if (!current(epoch, controller)) return;
            if (!result || result.id !== id || typeof result.reason !== "string" || result.reason.length > 1000
                || result.session_granted !== false || result.execution_available !== false) throw Error("invalid reason");
            output.textContent = result.reason;
        } catch { if (current(epoch, controller)) failure(); }
        finally { if (active === controller) active = null; }
    }
    async function mutate(epoch, path, body, expectedState, expectedId) {
        const controller = start(epoch);
        if (!controller) return;
        view++;
        list.replaceChildren();
        let accepted = false;
        try {
            const result = await api(path, "POST", body, controller.signal);
            if (!current(epoch, controller)) return;
            if (!validRow(result) || result.state !== expectedState
                || (expectedId !== null && result.id !== expectedId)
                || (expectedId === null && (result.target_id !== body.target_id || result.requester_id !== actor))) throw Error("invalid review response");
            form.reset();
            accepted = true;
        } catch { if (current(epoch, controller)) failure(); }
        finally { if (active === controller) active = null; }
        if (accepted && generation === epoch) await load(epoch);
    }
    function decide(epoch, id, decision) {
        return mutate(epoch, "admin/impersonation-reviews/" + id + "/decision", {decision},
            decision === "approve" ? "approved_for_review" : decision === "withdraw" ? "withdrawn" : "denied", id);
    }
    function setActor(user, request) {
        generation++;
        active?.abort();
        active = null;
        api = null;
        actor = null;
        root?.replaceChildren();
        if (!root || user?.role !== "admin" || !safeId(user.id)) return;
        api = request; actor = user.id;
        const epoch = generation;
        form = node("form");
        const target = node("input"), purpose = node("select"), reason = node("textarea");
        target.type = "text"; target.inputMode = "numeric"; target.maxLength = 16; target.required = true;
        for (const [value, [en, ar]] of Object.entries(purposes)) {
            const option = localized(node("option"), en, ar); option.value = value; purpose.append(option);
        }
        reason.required = true; reason.minLength = 20; reason.maxLength = 1000;
        const submit = button("Request independent review", "طلب مراجعة مستقلة", () => {});
        submit.type = "submit";
        form.append(label("Target account ID", "معرف الحساب المستهدف", target),
            label("Purpose", "الغرض", purpose), label("Private reason (no credentials)", "سبب خاص (دون بيانات اعتماد)", reason), submit);
        status = node("p"); status.setAttribute("role", "status"); status.setAttribute("aria-live", "polite");
        list = node("div");
        form.onsubmit = event => {
            event.preventDefault();
            if (!canReadOrSubmit(epoch) || active) return;
            const id = Number(target.value), explanation = reason.value.trim();
            if (!/^[1-9][0-9]{0,15}$/.test(target.value) || !safeId(id)
                || id === actor || !Object.hasOwn(purposes, purpose.value)
                || explanation.length < 20 || explanation.length > 1000) {
                say("Enter a valid account ID, purpose and private reason.", "أدخل معرف حساب وغرضاً وسبباً خاصاً صالحاً.");
                return;
            }
            return mutate(epoch, "admin/impersonation-reviews", {target_id:id, purpose:purpose.value, reason:explanation}, "pending", null);
        };
        root.append(localized(node("p"), "Fresh Admin MFA and independent review required. Approval never grants a target session.",
            "يلزم تحقق حديث للمسؤول ومراجعة مستقلة. الموافقة لا تمنح جلسة للحساب المستهدف."),
            form, button("Load review records", "تحميل سجلات المراجعة", () => load(epoch)), status, list);
    }
    return {setActor};
})();
