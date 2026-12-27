"use strict";

window.EvAdminStaffPermissions = (() => {
    const root = document.getElementById("admin-staff-permissions");
    const statusLabels = {active: "Active", invited: "Invited", revoked: "Revoked"};
    const pageLimit = 100000;
    const knownScopes = ["company.read", "inventory.read", "inventory.write", "charging.read"];
    const reviewLabels = {
        held: "Admin hold",
        inactive_membership: "Membership not active",
        not_evaluable: "Evidence requires review",
        inactive_account: "Account not active",
        email_unverified: "Email not verified",
        no_recognized_scopes: "No stored scopes",
        stored_scopes_present: "Stored scopes present; runtime authorization not verified",
    };
    function expectedReview(grant) {
        if (grant.admin_emergency_hold) return "held";
        if (grant.status !== "active") return "inactive_membership";
        if (!grant.company || !grant.user || !grant.permissions_integrity) return "not_evaluable";
        if (grant.user.account_status !== "active") return "inactive_account";
        if (!grant.user.email_verified) return "email_unverified";
        return grant.permissions.length ? "stored_scopes_present" : "no_recognized_scopes";
    }
    let currentFilters = null;
    let mutation = null;
    let currentRequest = null;
    let request = null;
    let status = null;
    let company = null;
    let staff = null;
    let hold = null;
    let message = null;
    let results = null;

    function node(tag, value) {
        const element = document.createElement(tag);
        if (value !== undefined) element.textContent = String(value);
        return element;
    }

    function text(tag, key, values) {
        return window.EvLocale.bind(node(tag), key, values);
    }

    function button(value, action) {
        const element = node("button", value);
        element.type = "button";
        element.onclick = action;
        return element;
    }

    function localizedButton(key, action) {
        return window.EvLocale.bind(button(key, action), key);
    }

    function localizedField(key, input) {
        return field(text("span", key), input);
    }

    function decisionFormCaption(form, action, grantId, key) {
        const heading = text("span", key, {id: grantId});
        heading.id = "permission-decision-" + action + "-" + grantId;
        heading.hidden = true;
        form.setAttribute("aria-labelledby", heading.id);
        return heading;
    }

    function setDecisionStatus(key, values, notice) {
        const summary = text("span", key, values);
        message.replaceChildren(...(notice
            ? [text("span", notice), node("span", " "), summary]
            : [summary]));
    }

    function field(caption, input) {
        const label = node("label");
        label.append(caption, input);
        return label;
    }

    function options(label, items) {
        const input = node("select");
        window.EvLocale.attribute(input, "aria-label", label);
        for (const [value, key] of items) {
            const option = text("option", key);
            option.value = value;
            input.append(option);
        }
        return input;
    }

    function positiveInteger(value) {
        return Number.isSafeInteger(value) && value > 0;
    }

    function active(controller) {
        return currentRequest === controller && request !== null && !controller.signal.aborted;
    }

    function invalidate() {
        currentRequest?.abort();
        currentRequest = null;
    }

    function validPage(response, page) {
        return response?.current_page === page && positiveInteger(response.last_page)
            && Number.isSafeInteger(response.total) && response.total >= 0
            && Array.isArray(response.data) && response.data.length <= 25
            && response.data.length <= response.total;
    }

    function pagination(page, lastPage, changePage) {
        const nav = node("div");
        nav.className = "pagination";
        const previous = localizedButton("Previous", () => changePage(page - 1));
        const next = localizedButton("Next", () => changePage(page + 1));
        previous.disabled = page <= 1;
        next.disabled = page >= Math.min(lastPage, pageLimit);
        nav.append(previous, text("span", "Page {page} / {last}", {page, last: lastPage}), next);
        return nav;
    }

    function validGrant(grant, scope) {
        return positiveInteger(grant?.id) && positiveInteger(grant.company_id)
            && positiveInteger(grant.user_id) && positiveInteger(grant.invitation_version)
            && typeof grant.status === "string" && Object.hasOwn(statusLabels, grant.status) && typeof grant.admin_emergency_hold === "boolean"
            && typeof grant.permissions_integrity === "boolean"
            && Array.isArray(grant.permissions) && grant.permissions.every(value => knownScopes.includes(value))
            && new Set(grant.permissions).size === grant.permissions.length
            && (grant.permissions_integrity || grant.permissions.length === 0)
            && (grant.user === null || (typeof grant.user?.email_verified === "boolean" && typeof grant.user?.account_status === "string"))
            && grant.delegation_review === expectedReview(grant)
            && (grant.company === null || grant.company?.id === grant.company_id)
            && (grant.user === null || grant.user?.id === grant.user_id)
            && (scope.company_id === null || scope.company_id === grant.company_id)
            && (scope.user_id === null || scope.user_id === grant.user_id)
            && (scope.status === null || scope.status === grant.status)
            && (scope.hold === null || (scope.hold === "held") === grant.admin_emergency_hold);
    }

    function actionControl(grant, controller, refresh, mutation) {
        const host = node("div");
        const releasing = grant.admin_emergency_hold;
        const revoked = grant.status === "revoked";
        const action = releasing ? "release" : "revoke";
        const [triggerKey, captionKey, reasonKey, confirmKey] = releasing
            ? ["Release Admin hold", "Release permission hold {id}", "Private hold release reason", "Confirm hold release"]
            : revoked
                ? ["Place Admin hold", "Place permission hold {id}", "Private hold placement reason", "Confirm Admin hold"]
                : ["Emergency revoke", "Revoke permission grant {id}", "Private revocation reason", "Confirm access revocation"];
        let formRevision = 0;
        const trigger = localizedButton(
            triggerKey,
            () => {
                if (!active(controller) || mutation.pending) return;
                const own = ++formRevision;
                const form = node("form");
                form.setAttribute("aria-label", captionKey.replace("{id}", grant.id));
                const caption = decisionFormCaption(form, action, grant.id, captionKey);
                const reason = node("textarea");
                reason.minLength = 10;
                reason.maxLength = 2000;
                reason.required = true;
                window.EvLocale.attribute(reason, "aria-label", reasonKey);
                const confirm = text("button", confirmKey);
                confirm.type = "submit";
                const cancel = localizedButton("Cancel", () => {
                    if (!active(controller) || mutation.pending || own !== formRevision) return;
                    formRevision++;
                    host.replaceChildren(trigger);
                    trigger.focus();
                });
                form.append(caption, localizedField("Private reason (10–2000 characters)", reason), confirm, cancel);
                form.onsubmit = async event => {
                    event.preventDefault();
                    if (!active(controller) || mutation.pending || confirm.disabled || own !== formRevision) return;
                    const explanation = reason.value.trim();
                    if (explanation.length < 10 || explanation.length > 2000) {
                        setDecisionStatus("A documented review reason is required.");
                        return;
                    }
                    mutation.setPending(true);
                    setDecisionStatus("Saving permission change…");
                    if (form.contains(document.activeElement)) message.focus();
                    confirm.disabled = true;
                    cancel.disabled = true;
                    let notice;
                    try {
                        const receipt = await request("admin/permission-grants/" + grant.id + "/" + action, "POST", {
                            expected_version: grant.invitation_version,
                            reason: explanation,
                        }, controller.signal);
                        if (receipt?.id !== grant.id || receipt.status !== "revoked"
                            || receipt.invitation_version !== grant.invitation_version + 1
                            || receipt.admin_emergency_hold !== !releasing
                            || (releasing && receipt.requires_fresh_invitation !== true)) {
                            throw new Error("Invalid permission receipt");
                        }
                        notice = releasing ? "Hold released. The company owner must re-invite staff."
                            : revoked ? "Admin hold placed. Re-invitation is blocked." : "Staff access revoked.";
                    } catch {
                        notice = "The change could not be confirmed. Review the current grant before trying again.";
                    }
                    if (active(controller)) {
                        mutation.setPending(false);
                        await refresh(notice);
                    }
                };
                host.replaceChildren(form);
                reason.focus();
            }
        );
        host.append(trigger);
        return host;
    }

    function restrictionControl(grant, controller, refresh, mutation) {
        const disclosure = node("details");
        disclosure.append(text("summary", "Restrict stored scopes"));
        const form = node("form");
        form.setAttribute("aria-label", "Restrict permission grant " + grant.id);
        const caption = decisionFormCaption(form, "restrict", grant.id, "Restrict permission grant {id}");
        const scopes = node("fieldset");
        scopes.append(text("legend", "Keep selected scopes"));
        const selections = grant.permissions.map(scope => {
            const input = node("input");
            input.type = "checkbox";
            input.name = "scope";
            input.value = scope;
            input.checked = true;
            scopes.append(field(node("span", scope), input));
            return input;
        });
        const reason = node("textarea");
        reason.required = true;
        reason.minLength = 10;
        reason.maxLength = 2000;
        const submit = text("button", "Save restrictions");
        submit.type = "submit";
        form.append(caption, scopes, localizedField("Private reason", reason), submit);
        disclosure.append(form);
        form.onsubmit = async event => {
            event.preventDefault();
            if (!active(controller) || mutation.pending || submit.disabled) return;
            const permissions = selections.filter(input => input.checked).map(input => input.value);
            const explanation = reason.value.trim();
            if (!permissions.length || permissions.length === selections.length || explanation.length < 10 || explanation.length > 2000) {
                setDecisionStatus("Keep at least one scope, remove at least one, and enter a review reason.");
                return;
            }
            mutation.setPending(true);
            setDecisionStatus("Saving permission change…");
            if (form.contains(document.activeElement)) message.focus();
            submit.disabled = true;
            let outcome;
            try {
                const receipt = await request("admin/permission-grants/" + grant.id + "/restrict", "POST", {
                    expected_version: grant.invitation_version,
                    permissions,
                    reason: explanation,
                }, controller.signal);
                if (receipt?.id !== grant.id || receipt.status !== "active"
                    || receipt.invitation_version !== grant.invitation_version + 1
                    || !Array.isArray(receipt.permissions) || receipt.permissions.length !== permissions.length
                    || !permissions.every((scope, index) => receipt.permissions[index] === scope)) {
                    throw new Error("Invalid permission restriction receipt");
                }
                outcome = "Staff permission scopes restricted.";
            } catch {
                outcome = "The restriction could not be confirmed. Review the current grant before trying again.";
            }
            if (active(controller)) {
                mutation.setPending(false);
                await refresh(outcome);
            }
        };
        return disclosure;
    }

    function privateHistory(grant, controller) {
        const container = node("div");
        const history = node("div");
        history.tabIndex = -1;
        history.setAttribute("aria-live", "polite");
        let historyRevision = 0;

        async function load(page = 1) {
            if (!active(controller) || open.disabled || !positiveInteger(page) || page > pageLimit) return;
            const own = ++historyRevision;
            const restoreFocus = container.contains(document.activeElement);
            open.disabled = true;
            history.replaceChildren(text("p", "Loading private history…"));
            if (restoreFocus) history.focus();
            try {
                const response = await request("admin/permission-grants/" + grant.id + "/revocations?page=" + page,
                    "GET", undefined, controller.signal);
                if (!active(controller) || own !== historyRevision) return;
                if (!validPage(response, page) || page > response.last_page || response.membership_id !== grant.id
                    || !response.data.every(record => positiveInteger(record?.id)
                        && positiveInteger(record.replaced_version)
                        && ["revoked", "released", "restricted"].includes(record.action)
                        && typeof record.created_at === "string" && typeof record.reason === "string" && record.reason.length <= 2000)
                    || response.data.some((record, i) => i > 0 && response.data[i - 1].id <= record.id)) {
                    throw new Error("Invalid permission history");
                }
                const events = node("ul");
                for (const record of response.data) {
                    const clock = window.EvStationTime.bindServerEventTime(node("time"), record.created_at);
                    const instant = window.EvStationTime.serverEventDateTime(record.created_at);
                    if (instant) clock.dateTime = instant;
                    const action = {
                        released: "Admin hold released", revoked: "Admin revoked", restricted: "Admin restricted scopes",
                    }[record.action];
                    const event = node("li");
                    event.append(clock, node("span", " · "), text("span", action),
                        node("span", " · " + record.reason + " · "),
                        text("span", "prior version {version}", {version: record.replaced_version}));
                    events.append(event);
                }
                if (!response.data.length) events.append(text("li", "No revocation events"));
                history.replaceChildren(events, pagination(page, response.last_page, next => {
                    if (own === historyRevision && next >= 1 && next <= response.last_page) return load(next);
                }));
            } catch {
                if (active(controller)) history.replaceChildren(text("p", "Private history unavailable."));
            } finally {
                open.disabled = false;
            }
        }

        const open = localizedButton("Private revocation history", () => load());
        container.append(open, history);
        return container;
    }

    async function load(page = 1, notice = "") {
        if (!request || mutation?.pending || !positiveInteger(page) || page > pageLimit) return;
        invalidate();
        results.replaceChildren();
        const companyText = company.value.trim();
        if (companyText && (!/^\d+$/.test(companyText) || !positiveInteger(Number(companyText)))) {
            setDecisionStatus("Enter a valid company ID.");
            return;
        }

        const staffText = staff.value.trim();
        if (staffText && (!/^\d+$/.test(staffText) || !positiveInteger(Number(staffText)))) {
            setDecisionStatus("Enter a valid staff account ID.");
            return;
        }

        const controller = new AbortController();
        currentRequest = controller;
        const scope = {
            company_id: companyText ? Number(companyText) : null,
            user_id: staffText ? Number(staffText) : null,
            status: status.value || null,
            hold: hold.value || null,
        };
        const filters = new URLSearchParams({page: String(page)});
        for (const [key, value] of Object.entries(scope)) {
            if (value !== null) filters.set(key, String(value));
        }
        setDecisionStatus("Loading permission grants…");
        try {
            const response = await request("admin/permission-grants?" + filters.toString(),
                "GET", undefined, controller.signal);
            if (!active(controller)) return;
            if (!validPage(response, page) || !response.filters
                || !Object.keys(scope).every(key => response.filters[key] === scope[key])
                || !response.data.every(grant => validGrant(grant, scope))
                || new Set(response.data.map(grant => grant.id)).size !== response.data.length
                || (page > response.last_page && response.data.length !== 0)) {
                throw new Error("Invalid permission grant page");
            }

            if (page > response.last_page) {
                return load(1, notice);
            }

            for (const grant of response.data) {
                const card = node("article");
                const title = node("h4");
                title.append(
                    grant.company?.name == null ? text("span", "Unknown company") : node("span", grant.company.name),
                    node("span", " · "),
                    grant.user?.name == null ? text("span", "Unknown staff member") : node("span", grant.user.name),
                );
                const identity = node("p");
                identity.append(node("span", (grant.user?.email ?? "") + " · "),
                    text("span", "Company"), node("span", " #" + grant.company_id));
                const recordedStatus = node("p");
                recordedStatus.append(text("span", "Permission status"), node("span", ": "),
                    text("span", statusLabels[grant.status]), node("span", " · "),
                    text("span", "Grant version"), node("span", " " + grant.invitation_version));
                const recordedScopes = node("p");
                recordedScopes.append(text("span", "Stored scopes"), node("span", ": "),
                    !grant.permissions_integrity ? text("span", "Scopes unavailable") :
                        grant.permissions.length ? node("span", grant.permissions.join(", ")) : text("span", "No stored scopes"));
                const review = node("p");
                review.append(text("span", "Delegated grant review"), node("span", ": "),
                    text("span", reviewLabels[grant.delegation_review]));
                card.append(title, identity, recordedStatus, recordedScopes, review);
                if (grant.admin_emergency_hold) {
                    card.append(text("p", "Admin security hold active. The company owner cannot re-invite this person."));
                } else if (grant.status === "revoked") {
                    card.append(text("p", "Company access is revoked. Place an Admin hold to block re-invitation."));
                }
                card.append(actionControl(grant, controller, outcome => load(page, outcome), mutation));
                if (!grant.admin_emergency_hold && grant.status === "active"
                    && grant.permissions_integrity && grant.permissions.length > 1) {
                    card.append(restrictionControl(grant, controller, outcome => load(page, outcome), mutation));
                }
                card.append(privateHistory(grant, controller));
                results.append(card);
            }
            if (!response.data.length) results.append(text("p", "No grants match these filters."));
            results.append(pagination(page, response.last_page, next => {
                if (active(controller)) return load(next);
            }));
            setDecisionStatus("{total} staff permission records.", {total: response.total}, notice);
        } catch {
            if (active(controller)) {
                results.replaceChildren(localizedButton("Retry", () => {
                    if (active(controller)) return load(page, notice);
                }));
                setDecisionStatus("Staff permission records unavailable.", {}, notice);
            }
        }
    }

    function setActor(user, api) {
        invalidate();
        currentFilters = null;
        mutation = null;
        request = null;
        root.replaceChildren();
        if (user?.role !== "admin") return;

        request = api;
        const filters = node("form");
        window.EvLocale.attribute(filters, "aria-label", "Permission grants filters");
        status = options("Grant status", [["", "All statuses"], ...Object.entries(statusLabels)]);
        hold = options("Admin hold", [["", "All holds"], ["held", "Held"], ["unheld", "Unheld"]]);
        company = node("input");
        company.type = "number";
        company.min = 1;
        company.max = Number.MAX_SAFE_INTEGER;
        window.EvLocale.attribute(company, "aria-label", "Company ID");
        staff = node("input");
        staff.type = "number";
        staff.min = 1;
        staff.max = Number.MAX_SAFE_INTEGER;
        window.EvLocale.attribute(staff, "aria-label", "Staff account ID");
        const submit = text("button", "Search");
        submit.type = "submit";
        filters.append(localizedField("Grant status", status), localizedField("Company ID (optional)", company),
            localizedField("Staff account ID", staff), localizedField("Admin hold", hold), submit);
        currentFilters = filters;
        const controls = [status, hold, company, staff, submit];
        mutation = {
            pending: false,
            setPending(value) {
                this.pending = value;
                for (const control of controls) control.disabled = value;
            },
        };
        filters.onsubmit = event => {
            event.preventDefault();
            if (filters === currentFilters) return load();
        };
        filters.oninput = () => {
            if (filters !== currentFilters || mutation.pending) return;
            invalidate();
            results.replaceChildren();
            setDecisionStatus("Search to apply the filters.");
        };
        message = node("p");
        message.tabIndex = -1;
        message.setAttribute("role", "status");
        message.setAttribute("aria-live", "polite");
        results = node("div");
        root.append(filters, message, results);
        load();
    }

    return {setActor};
})();
