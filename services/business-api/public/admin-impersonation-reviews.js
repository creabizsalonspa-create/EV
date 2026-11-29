"use strict";

// Review-only support governance: no identity switch, token or session execution.
window.EvAdminImpersonationReviews = (() => {
    const root = document.getElementById("admin-impersonation-reviews");
    let generation = 0, active = null, api = null, actor = null;
    let list = null, status = null, form = null, view = 0;
    const states = ["pending", "expired", "approved_for_review", "denied"];
    const purposes = ["support_diagnosis", "account_issue_review"];
    const safeId = value => Number.isSafeInteger(value) && value > 0;
    const tr = (en, ar) => document.documentElement?.lang === "ar" ? ar : en;
    function node(tag, value) {
        const element = document.createElement(tag);
        if (value !== undefined) element.textContent = String(value);
        return element;
    }
    function label(en, ar, input) {
        const result = node("label");
        result.append(node("span", tr(en, ar)), input);
        return result;
    }
    function button(en, ar, callback) {
        const result = node("button", tr(en, ar));
        result.type = "button";
        result.onclick = callback;
        return result;
    }
    function validRow(row) {
        return row && safeId(row.id) && safeId(row.requester_id) && safeId(row.target_id)
            && row.requester_id !== row.target_id
            && ["customer", "vendor"].includes(row.target_role)
            && purposes.includes(row.purpose) && states.includes(row.state)
            && typeof row.expires_at === "string" && row.expires_at.length <= 64 && Number.isFinite(Date.parse(row.expires_at))
            && (["pending","expired"].includes(row.state) ? row.reviewer_id === null && row.decided_at === null :
                safeId(row.reviewer_id) && row.reviewer_id !== row.requester_id && row.reviewer_id !== row.target_id &&
                typeof row.decided_at === "string" && Number.isFinite(Date.parse(row.decided_at)) &&
                Date.parse(row.decided_at) < Date.parse(row.expires_at))
            && row.reason_available === true && !Object.hasOwn(row, "reason")
            && row.session_granted === false && row.target_identity_assumed === false
            && row.execution_available === false;
    }
    function current(epoch, controller) {
        return generation === epoch && api !== null && active === controller && !controller.signal.aborted;
    }
    function say(en, ar) { status.textContent = tr(en, ar); }
    function start(epoch) {
        if (generation !== epoch || !api || active) return null;
        active = new AbortController();
        return active;
    }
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
                article.append(node("h4", tr("Review #", "مراجعة #") + row.id),
                    node("p", tr("Requester: ", "مقدم الطلب: ") + row.requester_id
                        + tr(" · Target: ", " · الحساب المستهدف: ") + row.target_id + " (" + row.target_role + ")"),
                    node("p", row.purpose + " · " + row.state),
                    node("p", tr("Expires: ", "ينتهي: ") + row.expires_at),
                    button("Read private reason", "قراءة السبب الخاص", () => revision === view && readReason(epoch, row.id, reason)), reason);
                if (row.state === "pending" && actor !== row.requester_id) {
                    article.append(button("Approve for review only", "موافقة للمراجعة فقط", () => revision === view && decide(epoch, row.id, "approve")),
                        button("Deny review", "رفض المراجعة", () => revision === view && decide(epoch, row.id, "deny")));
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
                || (expectedId !== null && (result.id !== expectedId || result.reviewer_id !== actor))
                || (expectedId === null && (result.target_id !== body.target_id || result.requester_id !== actor || result.purpose !== body.purpose))) throw Error("invalid review response");
            form.reset();
            accepted = true;
        } catch { if (current(epoch, controller)) failure(); }
        finally { if (active === controller) active = null; }
        if (accepted && generation === epoch) await load(epoch);
    }
    function decide(epoch, id, decision) {
        return mutate(epoch, "admin/impersonation-reviews/" + id + "/decision", {decision},
            decision === "approve" ? "approved_for_review" : "denied", id);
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
        for (const [value,en,ar] of [["support_diagnosis","Support diagnosis","تشخيص الدعم"],["account_issue_review","Account issue review","مراجعة مشكلة الحساب"]]) {
            const option = node("option", tr(en,ar)); option.value = value; purpose.append(option);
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
            if (generation !== epoch || !api || active) return;
            const id = Number(target.value), explanation = reason.value.trim();
            if (!/^[1-9][0-9]{0,15}$/.test(target.value) || !safeId(id)
                || id === actor || !purposes.includes(purpose.value)
                || explanation.length < 20 || explanation.length > 1000) {
                say("Enter a valid account ID, purpose and private reason.", "أدخل معرف حساب وغرضاً وسبباً خاصاً صالحاً.");
                return;
            }
            return mutate(epoch, "admin/impersonation-reviews", {target_id:id, purpose:purpose.value, reason:explanation}, "pending", null);
        };
        root.append(node("p", tr("Fresh Admin MFA and independent review required. Approval never grants a target session.",
            "يلزم تحقق حديث للمسؤول ومراجعة مستقلة. الموافقة لا تمنح جلسة للحساب المستهدف.")),
            form, button("Load review records", "تحميل سجلات المراجعة", () => load(epoch)), status, list);
    }
    return {setActor};
})();
