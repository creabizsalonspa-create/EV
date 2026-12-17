"use strict";

// Inventory associations only: no provisioning or remote control capability.
window.EvAdminProvisioningReview = (() => {
    const root = document.getElementById("admin-provisioning-review");
    if (!root) return {setActor() {}};
    let generation = 0, sequence = 0, api = null, pending = null;
    let input, output, status, form;
    const fields = {
        owned_site_count: ["Owned sites", "المواقع المملوكة"],
        inconsistent_site_count: ["Inconsistent sites", "المواقع غير المتطابقة"],
        charger_count: ["Owned chargers", "أجهزة الشحن المملوكة"],
        inconsistent_charger_count: ["Inconsistent chargers", "أجهزة الشحن غير المتطابقة"],
        connector_count: ["Connectors", "الموصلات"],
        consistent_mapping_count: ["Consistent mappings", "الارتباطات المتطابقة"],
        unmapped_connector_count: ["Unmapped connectors", "الموصلات غير المرتبطة"],
        inconsistent_station_mapping_count: ["Inconsistent station mappings", "ارتباطات المحطة غير المتطابقة"],
        foreign_station_mapping_count: ["Owned connectors mapped to other stations", "ارتباطات الموصلات المملوكة بمحطات أخرى"],
    };
    const states = {
        association_review_required: ["Association review required", "تتطلب الارتباطات مراجعة"],
        incomplete: ["Incomplete inventory", "المخزون غير مكتمل"],
        inventory_mapped: ["Inventory mapped locally", "المخزون مرتبط محلياً"],
    };
    const count = value => Number.isSafeInteger(value) && value >= 0;
    const stationId = value => /^[1-9][0-9]{0,15}$/.test(value) && Number.isSafeInteger(Number(value));
    function node(tag, value) {
        const el = document.createElement(tag);
        if (value !== undefined) el.textContent = String(value);
        return el;
    }
    function localized(tag, en, ar) {
        const el = node(tag, document.documentElement.lang === "ar" ? ar : en);
        el.dataset.en = en; el.dataset.ar = ar;
        return el;
    }
    function say(en, ar) { status.replaceChildren(localized("span", en, ar)); }
    function project(data, id) {
        if (data?.station_id !== id || data.evidence !== "LOCAL_INVENTORY_ASSOCIATIONS_ONLY"
            || !Object.hasOwn(states, data.state) || typeof data.source !== "string"
            || data.source.length < 1 || data.source.length > 100
            || data.physical_connectivity_verified !== false || data.production_provisioning_verified !== false
            || data.commands_sent !== false || data.external_requests_sent !== false
            || !Object.keys(fields).every(key => count(data[key]))
            || data.consistent_mapping_count > data.connector_count
            || data.unmapped_connector_count !== data.connector_count - data.consistent_mapping_count
            || typeof data.as_of !== "string"
            || !/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d{1,6})?Z$/.test(data.as_of)
            || !Number.isFinite(Date.parse(data.as_of))
            || new Date(data.as_of).toISOString().slice(0,19) !== data.as_of.slice(0,19)) throw Error("Invalid inventory evidence");
        const expected = data.owned_site_count !== 1 || data.inconsistent_site_count !== 0
            || data.inconsistent_charger_count !== 0 || data.inconsistent_station_mapping_count !== 0
            || data.foreign_station_mapping_count !== 0
            ? "association_review_required"
            : data.connector_count === 0 || data.charger_count === 0 || data.unmapped_connector_count !== 0
                ? "incomplete" : "inventory_mapped";
        if (data.state !== expected) throw Error("Contradictory inventory evidence");
        return Object.fromEntries(["station_id","source","state","as_of",...Object.keys(fields)].map(key => [key,data[key]]));
    }
    function erase() {
        sequence++; pending?.abort(); pending = null;
        output?.replaceChildren();
    }
    function clear() {
        generation++; erase(); api = null;
        root.replaceChildren();
        input = output = status = form = null;
    }
    async function inspect(epoch) {
        if (epoch !== generation || !api || document.hidden) return;
        erase();
        if (!stationId(input.value)) {
            say("Enter a valid station ID.", "أدخل معرف محطة صالحاً.");
            return;
        }
        const id = Number(input.value), seq = sequence, request = api;
        const controller = new AbortController(); pending = controller;
        const live = () => epoch === generation && seq === sequence && request === api
            && pending === controller && !controller.signal.aborted && !document.hidden;
        say("Inspecting local inventory…", "جاري فحص المخزون المحلي…");
        try {
            const data = project(await request("admin/operations/provisioning/" + id, "GET", undefined, controller.signal), id);
            if (!live()) return;
            const counts = node("dl");
            for (const [key, labels] of Object.entries(fields)) {
                const item = node("div");
                item.append(localized("dt", ...labels), node("dd", data[key]));
                counts.append(item);
            }
            const time = node("time", data.as_of); time.dateTime = data.as_of; time.dir = "ltr";
            output.append(localized("h4", ...states[data.state]),
                localized("p", "Station #" + id, "المحطة #" + id),
                node("p", data.source), counts,
                localized("p", "Observed at UTC", "وقت الملاحظة بالتوقيت العالمي"), time,
                localized("p", "Local associations only. Physical connectivity and production provisioning are not verified.",
                    "الارتباطات المحلية فقط. لم يتم التحقق من الاتصال الفعلي أو التجهيز للإنتاج."));
            say("Inventory observation loaded.", "تم تحميل ملاحظة المخزون.");
        } catch {
            if (live()) {
                output.replaceChildren();
                say("Inventory review unavailable. Inspect again explicitly.", "مراجعة المخزون غير متاحة. أعد الفحص صراحة.");
            }
        } finally { if (pending === controller) pending = null; }
    }
    function setActor(actor, request) {
        clear();
        if (actor?.role !== "admin" || typeof request !== "function") return;
        api = request;
        const epoch = generation;
        form = node("form");
        input = node("input"); input.type = "text"; input.inputMode = "numeric"; input.maxLength = 16; input.required = true;
        const label = node("label"); label.append(localized("span","Station ID","معرف المحطة"), input);
        const submit = localized("button","Inspect station inventory","فحص مخزون المحطة"); submit.type = "submit";
        output = node("section"); status = node("p");
        status.setAttribute("role","status"); status.setAttribute("aria-live","polite");
        input.oninput = () => { if (epoch === generation) {erase(); status.replaceChildren();} };
        form.onsubmit = event => { event.preventDefault(); return inspect(epoch); };
        form.append(label, submit);
        root.append(localized("p","Read-only review of station, company, charger and connector associations. No commands or external requests.",
            "مراجعة للقراءة فقط لارتباطات المحطة والشركة وأجهزة الشحن والموصلات. دون أوامر أو طلبات خارجية."), form, status, output);
    }
    document.addEventListener("visibilitychange", () => {
        if (api) { erase(); say("Private observation cleared. Inspect explicitly when ready.", "تم مسح الملاحظة الخاصة. افحص صراحة عند الاستعداد."); }
    });
    window.addEventListener("pagehide", clear);
    return {setActor};
})();
