"use strict";

// Read-only provenance from the existing operator_role_changes ledger.
// A ticket reference is NOT proof of the shell operator's identity.
window.EvAdminOperatorRoleHistory = (() => {
    const root = document.getElementById("admin-role-history");
    let generation = 0;
    let controller = null;
    let request = null;
    let target = null;
    let role = null;
    let rows = null;
    let status = null;
    let cursor = null;
    let more = false;
    let activeFilters = null;
    const pageLimit = 25;
    const help = "CLI role history is read-only. Ticket references are not operator identities.";
    const roleLabels = new Map([["customer", "Customer role"], ["vendor", "Vendor role"], ["admin", "Admin role"]]);
    function roleValue(role) {
        const key = roleLabels.get(role);
        return key ? text("span", key) : node("span", role);
    }

    function node(tag, value) {
        const e = document.createElement(tag);
        if (value !== undefined) e.textContent = String(value);
        return e;
    }
    function text(tag, key, values) {
        return window.EvLocale.bind(node(tag), key, values);
    }
    function button(label, action) {
        const b = text("button", label);
        b.type = "button";
        b.onclick = action;
        return b;
    }
    function field(label, input) {
        const wrapper = node("label");
        wrapper.append(text("span", label), input);
        return wrapper;
    }
    function current(epoch, active) {
        return generation === epoch && request !== null && !document.hidden &&
            controller === active && !active.signal.aborted;
    }
    function removePageAction() {
        const action = Array.from(rows.children).find(child => child.getAttribute("data-role-more") === "true");
        const focused = action && action === document.activeElement;
        action?.remove();
        return focused;
    }
    function showPageAction(label, callback, restoreFocus) {
        const epoch = generation;
        const action = button(label, () => {
            if (epoch !== generation || !Array.from(rows.children).includes(action) ||
                action.getAttribute("aria-disabled") === "true") return;
            action.setAttribute("aria-disabled", "true");
            return callback();
        });
        action.setAttribute("data-role-more", "true");
        rows.append(action);
        if (restoreFocus) action.focus();
    }
    function clear() {
        generation++;
        controller?.abort();
        controller = null;
        request = null;
        activeFilters = null;
        root.replaceChildren();
    }
    function retireHistory() {
        if (!request) return;
        controller?.abort();
        controller = null;
        activeFilters = null;
        cursor = null;
        more = false;
        target.value = "";
        role.value = "";
        rows.replaceChildren();
        window.EvLocale.bind(status, help);
    }
    window.addEventListener("pagehide", retireHistory);
    document.addEventListener("visibilitychange", () => {
        if (document.hidden) retireHistory();
    });
    function readFilters() {
        const filters = {};
        if (target.value.trim()) filters.target_user_id = target.value.trim();
        if (role.value) filters.assigned_role = role.value;
        return filters;
    }
    function pageEvents(data, filters, before) {
        if (!Array.isArray(data?.events) || data.events.length > pageLimit ||
            data.limit !== pageLimit || data.operator_identity_available !== false ||
            typeof data.has_more !== "boolean") throw Error("Invalid role history page");
        let upper = before;
        for (const event of data.events) {
            if (!Number.isSafeInteger(event?.id) || event.id <= 0 ||
                (upper !== null && event.id >= upper) ||
                !Number.isSafeInteger(event.target_user_id) || event.target_user_id <= 0 ||
                (filters.target_user_id && event.target_user_id !== Number(filters.target_user_id)) ||
                (filters.assigned_role && event.assigned_role !== filters.assigned_role))
                throw Error("Role history is outside the requested page");
            upper = event.id;
        }
        const next = data.has_more && data.events.length ? data.events.at(-1).id : null;
        if (data.next_before_id !== next || (data.has_more && next === null))
            throw Error("Invalid role history cursor");
        return data.events;
    }
    async function load(reset = true, filters = reset ? readFilters() : activeFilters) {
        if (!request || document.hidden || (!reset && (!more || cursor === null))) return;
        controller?.abort();
        const active = new AbortController();
        controller = active;
        const epoch = generation;
        const before = reset ? null : cursor;
        const q = new URLSearchParams({limit: String(pageLimit), ...filters});
        if (before !== null) q.set("before_id", String(before));
        if (reset) {
            activeFilters = filters;
            cursor = null;
            more = false;
            if (removePageAction()) status.focus();
            rows.replaceChildren();
        }
        window.EvLocale.bind(status, "Loading privileged role changes…");
        try {
            const data = await request("admin/operator-role-changes?" + q.toString(),
                "GET", undefined, active.signal);
            if (!current(epoch, active)) return;

            const events = pageEvents(data, filters, before);
            const restoreFocus = removePageAction();
            for (const event of events) {
                const clock = window.EvStationTime.bindServerEventTime(node("time"), event.created_at);
                const instant = window.EvStationTime.serverEventDateTime(event.created_at);
                if (instant) clock.dateTime = instant;
                const item = node("article");
                const title = node("h4");
                title.append(text("span", "Role history account"), node("span", " #" + event.target_user_id + " · "),
                    event.target_name ? node("span", event.target_name) : text("span", "Unknown account"));
                const assignment = node("p");
                assignment.append(node("span", (event.target_email || "") + " · "),
                    text("span", "Previous role"), node("span", ": "), roleValue(event.previous_role),
                    node("span", " · "), text("span", "Assigned role"), node("span", ": "), roleValue(event.assigned_role));
                const provenance = node("p");
                provenance.append(text("span", "Role history source"), node("span", ": " + event.source + " · "),
                    text("span", "Ticket reference"), node("span", ": "),
                    event.ticket_reference ? node("span", event.ticket_reference) : text("span", "No ticket reference"));
                item.append(title, assignment, provenance, clock);
                rows.append(item);
            }
            cursor = data.next_before_id;
            more = data.has_more;
            if (!more && !rows.children.length) rows.append(text("p", "No role changes match these filters."));
            window.EvLocale.bind(status, "{count} role changes loaded; shell operator identity must be verified from privileged host logs.",
                {count: events.length});
            if (more) showPageAction("Load older role changes", () => load(false), restoreFocus);
            else if (restoreFocus) status.focus();
        } catch (error) {
            if (!current(epoch, active)) return;
            const restoreFocus = removePageAction();
            if ([401, 403, 404, 419].includes(error?.status)) {
                retireHistory();
                window.EvLocale.bind(status, "Role change history unavailable.");
                if (restoreFocus) status.focus();
                return;
            }
            window.EvLocale.bind(status, "Role change history unavailable.");
            showPageAction("Retry", () => load(reset, filters), restoreFocus);
        }
    }
    function setActor(user, api) {
        clear();
        if (user?.role !== "admin") return;
        request = api;
        const form = node("form");
        window.EvLocale.attribute(form, "aria-label", "Operator role history filters");
        target = node("input");
        target.type = "number";
        target.min = 1;
        window.EvLocale.attribute(target, "aria-label", "Target account ID");
        role = node("select");
        window.EvLocale.attribute(role, "aria-label", "Assigned role");
        for (const [value, title] of [["", "All assigned roles"], ...roleLabels]) {
            const option = text("option", title);
            option.value = value;
            role.append(option);
        }
        const search = button("Search role history", () => {});
        search.type = "submit";
        form.append(field("Account ID (optional)", target),
            field("Assigned role", role), search);
        const epoch = generation;
        form.onsubmit = event => {
            event.preventDefault();
            if (epoch === generation) load(true);
        };
        status = text("p", help);
        status.setAttribute("role", "status");
        status.tabIndex = -1;
        rows = node("div");
        root.append(form, status, rows);
        load(true);
    }
    return {setActor, clear};
})();
