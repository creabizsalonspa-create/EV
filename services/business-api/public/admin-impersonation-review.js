"use strict";

// Review evidence only; this surface never switches identities or creates sessions.
window.EvAdminImpersonationReview = (() => {
    const root = document.getElementById("admin-impersonation-review");
    if (!root) return {setActor() {}};
    let actor = null, api = null, generation = 0, pending = null, output, feedback, form;
    const text = (en, ar) => document.documentElement.lang === "ar" ? ar : en;
    const node = (tag, value) => { const n = document.createElement(tag); if (value !== undefined) n.textContent = String(value); return n; };
    const label = (tag, en, ar) => { const n = node(tag, text(en, ar)); n.dataset.en = en; n.dataset.ar = ar; return n; };
    const button = (en, ar, action) => { const n = label("button", en, ar); n.type = "button"; n.onclick = action; return n; };
    const positive = value => Number.isSafeInteger(value) && value > 0;
    const purpose = ["support_diagnosis", "account_issue_review"];
    const states = ["pending", "expired", "approved_for_review", "denied"];
    const time = value => typeof value === "string" && Number.isFinite(Date.parse(value));
    function verify(row) {
        if (!row || ![row.id,row.requester_id,row.target_id].every(positive) ||
            row.requester_id === row.target_id || !["customer","vendor"].includes(row.target_role) ||
            !purpose.includes(row.purpose) || !states.includes(row.state) ||
            typeof row.reason !== "string" || row.reason.trim().length < 20 || row.reason.length > 1000 ||
            !time(row.expires_at) || !["session_granted","target_identity_assumed","execution_available"].every(k => row[k] === false) ||
            ["requester_credential_proof","target_credential_proof","requester_factor_proof","reason_encrypted","token"].some(k => Object.hasOwn(row,k)))
            throw Error("Invalid review evidence");
        const decided = ["approved_for_review","denied"].includes(row.state);
        if (decided ? !positive(row.reviewer_id) || row.reviewer_id === row.requester_id ||
            !time(row.decided_at) || Date.parse(row.decided_at) >= Date.parse(row.expires_at)
            : row.reviewer_id !== null || row.decided_at !== null)
            throw Error("Invalid review decision");
        return row;
    }
    function clear() {
        generation++; pending?.abort(); pending = null;
        output?.replaceChildren();
    }
    function start() {
        clear();
        const controller = new AbortController(), epoch = generation;
        pending = controller;
        return {signal:controller.signal, current:()=>api !== null && epoch === generation && !controller.signal.aborted && !document.hidden};
    }
    function say(en, ar) { feedback.replaceChildren(label("span", en, ar)); }
    async function load(page = 1) {
        if (!api || document.hidden) return;
        const work = start();
        say("Loading private support reviews…", "جارٍ تحميل مراجعات الدعم الخاصة…");
        try {
            const result = await api("admin/impersonation-reviews?page=" + page, "GET", undefined, work.signal);
            if (!work.current()) return;
            if (!result || result.current_page !== page || result.per_page !== 25 ||
                !Number.isSafeInteger(result.total) || result.total < 0 ||
                result.last_page !== Math.max(1,Math.ceil(result.total/25)) ||
                !Array.isArray(result.data) || result.data.length !== Math.min(25, Math.max(0,result.total-(page-1)*25)))
                throw Error("Invalid review page");
            let prior = Infinity;
            for (const row of result.data) {
                verify(row);
                if (row.id >= prior) throw Error("Invalid review ordering");
                prior = row.id;
            }
            for (const row of result.data) {
                const card = node("article");
                card.append(node("h4","#"+row.id+" · "+row.state), node("p","Target #"+row.target_id+" · "+row.target_role),
                    node("p","Requester #"+row.requester_id+" · "+row.purpose), node("p",row.reason),
                    node("p",row.expires_at));
                if (row.state === "pending" && row.requester_id !== actor.id) {
                    const controls = node("div");
                    controls.append(button("Approve review only","الموافقة على المراجعة فقط",()=>decide(row,"approve",page,controls)),
                        button("Deny review","رفض المراجعة",()=>decide(row,"deny",page,controls)));
                    card.append(controls);
                }
                output.append(card);
            }
            if (!result.data.length) output.append(label("p","No matching reviews","لا توجد مراجعات مطابقة"));
            if (page > 1) output.append(button("Previous reviews","المراجعات السابقة",()=>load(page-1)));
            if (page < result.last_page) output.append(button("Next reviews","المراجعات التالية",()=>load(page+1)));
            say("Review evidence loaded. No target access granted.","تم تحميل أدلة المراجعة. لم يُمنح وصول إلى الحساب المستهدف.");
        } catch {
            if (work.current()) say("Reviews unavailable. Verify fresh MFA and refresh explicitly.","المراجعات غير متاحة. تحقق من المصادقة الحديثة وحدّث صراحة.");
        }
    }
    async function decide(row, decision, page, controls) {
        if (!api || document.hidden || row.requester_id === actor.id || row.state !== "pending" || !controls.isConnected) return;
        const work = start();
        try {
            const receipt = verify(await api("admin/impersonation-reviews/"+row.id+"/decision","POST",{decision},work.signal));
            if (!work.current()) return;
            if (receipt.id !== row.id || receipt.target_id !== row.target_id || receipt.requester_id !== row.requester_id ||
                receipt.target_role !== row.target_role || receipt.purpose !== row.purpose || receipt.expires_at !== row.expires_at ||
                receipt.reviewer_id !== actor.id || receipt.state !== (decision === "approve" ? "approved_for_review" : "denied"))
                throw Error("Unverified decision");
            await load(page);
        } catch {
            if (work.current()) say("Decision unconfirmed. Refresh before any further decision.","القرار غير مؤكد. حدّث قبل اتخاذ أي قرار آخر.");
        }
    }
    function setActor(user, request) {
        clear(); api = null; actor = null; root.replaceChildren(); output = null;
        if (user?.role !== "admin" || !positive(user.id)) return;
        actor = user; api = request;
        root.append(label("p","Support-access review only. Fresh MFA is required. Approval never grants a target session or identity.",
            "مراجعة وصول الدعم فقط. تلزم مصادقة حديثة. لا تمنح الموافقة جلسة أو هوية الحساب المستهدف."));
        form = node("form");
        const target = node("input"); target.name = "target_id"; target.required = true; target.maxLength = 16;
        const select = node("select"); select.name = "purpose";
        for (const value of purpose) { const option = node("option",value); option.value = value; select.append(option); }
        select.value = purpose[0];
        const reason = node("textarea"); reason.name = "reason"; reason.required = true; reason.minLength = 20; reason.maxLength = 1000;
        const submit = label("button","Request support review","طلب مراجعة الدعم"); submit.type = "submit";
        for (const [control,en,ar] of [[target,"Target account ID","معرف الحساب المستهدف"],[select,"Purpose","الغرض"],[reason,"Private reason","السبب الخاص"]]) {
            const l = node("label"); l.append(label("span",en,ar),control); form.append(l);
        }
        form.append(submit);
        form.onsubmit = async event => {
            event.preventDefault();
            if (!api || document.hidden || submit.disabled) return;
            const raw = target.value.trim(), why = reason.value.trim(), selected = select.value;
            if (!/^[1-9][0-9]{0,15}$/.test(raw) || !positive(Number(raw)) || Number(raw) === actor.id ||
                !purpose.includes(selected) || why.length < 20 || why.length > 1000) {
                say("Invalid support review request.","طلب مراجعة الدعم غير صالح."); return;
            }
            const work = start(); submit.disabled = true;
            try {
                const receipt = verify(await api("admin/impersonation-reviews","POST",{target_id:Number(raw),purpose:selected,reason:why},work.signal));
                if (!work.current()) return;
                if (receipt.requester_id !== actor.id || receipt.target_id !== Number(raw) ||
                    receipt.purpose !== selected || receipt.reason !== why || receipt.state !== "pending") throw Error("Unverified request");
                target.value = ""; reason.value = ""; await load(1);
            } catch {
                if (work.current()) say("Request unconfirmed. Refresh before submitting again.","الطلب غير مؤكد. حدّث قبل إرساله مجدداً.");
            } finally { submit.disabled = false; }
        };
        feedback = node("p"); feedback.setAttribute("role","status"); output = node("div");
        root.append(form,button("Refresh support reviews","تحديث مراجعات الدعم",()=>load(1)),feedback,output);
    }
    document.addEventListener("visibilitychange",()=>{if(document.hidden && api){clear(); root.querySelector?.("textarea") && (root.querySelector("textarea").value=""); say("Private reviews cleared.","تم مسح المراجعات الخاصة.");}});
    window.addEventListener("pagehide",()=>setActor(null,null));
    return {setActor};
})();