"use strict";

// Admin-only account directory and audited moderation. No raw HTML or private KYC
// material; the server must independently authorize and whitelist every field.
window.EvAdminAccounts = (() => {
    const root = document.getElementById("admin-accounts");
    let revision = 0;
    let currentRequest = null;
    let request = null;
    let currentPage = 1;
    let search = null;
    let role = null;
    let verified = null;
    let accountStatus = null;
    let companySearch = null;
    let companyCountry = null;
    let companyStatus = null;
    let output = null;
    let state = null;
    let filters = [];
    const accountRoles = new Map([["customer", "Customer"], ["vendor", "Vendor"], ["admin", "Admin"]]);
    const companyStatuses = new Map([
        ["draft", "Draft"],
        ["submitted", "Submitted"],
        ["approved", "Approved"],
        ["rejected", "Rejected"],
        ["changes_requested", "Changes required"],
        ["suspended", "Suspended"],
    ]);

    function element(tag, value) {
        const node = document.createElement(tag);
        if (value !== undefined) node.textContent = String(value);
        return node;
    }

    function localized(tag, key, values) {
        return window.EvLocale.bind(element(tag), key, values);
    }

    function setState(key, values, notice) {
        const message = localized("span", key, values);
        if (notice) {
            state.replaceChildren(localized("span", notice), element("span", " "), message);
        } else {
            state.replaceChildren(message);
        }
    }

    function button(label, handler) {
        const node = localized("button", label);
        node.type = "button";
        node.onclick = handler;
        return node;
    }

    function field(label, control) {
        const node = element("label");
        node.append(localized("span", label), control);
        return node;
    }

    function select(options) {
        const control = element("select");
        for (const [value, label] of options) {
            const option = localized("option", label);
            option.value = value;
            control.append(option);
        }
        return control;
    }

    function validGeneration(value) {
        return typeof value === "string" && /^(0|[1-9][0-9]{0,18})$/.test(value) &&
            BigInt(value) <= 9223372036854775807n;
    }

    function active(expected, signal) {
        return revision === expected && !signal.aborted && request !== null;
    }

    function retireResults() {
        currentRequest?.abort();
        currentRequest = null;
        output.replaceChildren();
        setState("Search to apply the filters.");
    }

    window.addEventListener("pagehide", () => {
        if (!request) return;
        for (const control of filters) control.disabled = false;
        retireResults();
    });

    function matchesStructuredFilters(account, params) {
        const roleFilter = params.get("role");
        const verifiedFilter = params.get("verified");
        const statusFilter = params.get("account_status");
        const countryFilter = params.get("company_country");
        const companyStatusFilter = params.get("company_status");
        return (!roleFilter || account.role === roleFilter) &&
            (!verifiedFilter || account.email_verified === (verifiedFilter === "yes")) &&
            (!statusFilter || account.account_status === statusFilter) &&
            ((!countryFilter && !companyStatusFilter) || account.companies.some(company =>
                (!countryFilter || company.country === countryFilter) &&
                (!companyStatusFilter || company.status === companyStatusFilter)));
    }

    async function load(page = 1, notice = "") {
        if (!request || !Number.isSafeInteger(page) || page < 1 || page > 100000) return;
        currentRequest?.abort();
        const controller = new AbortController();
        currentRequest = controller;
        const expected = revision;
        // Decisions share the directory controller. A competing refresh would
        // abort the response even when the server already committed the change.
        const controls = filters;
        let saving = false;
        const setSaving = value => {
            saving = value;
            for (const control of controls) control.disabled = value;
        };
        const current = () => active(expected, controller.signal) && currentRequest === controller;
        const params = new URLSearchParams({ page: String(page) });
        const q = search.value.trim();
        if (q) params.set("q", q);
        if (role.value) params.set("role", role.value);
        if (verified.value) params.set("verified", verified.value);
        if (accountStatus.value) params.set("account_status", accountStatus.value);
        if (companySearch.value.trim()) params.set("company_q", companySearch.value.trim());
        if (companyCountry.value.trim()) params.set("company_country", companyCountry.value.trim().toUpperCase());
        if (companyStatus.value) params.set("company_status", companyStatus.value);
        setState("Loading private account directory", undefined, notice);
        output.replaceChildren();
        try {
            const response = await request("admin/accounts?" + params.toString(), "GET", undefined, controller.signal);
            if (!current()) return;
            if (response?.current_page !== page || !Number.isSafeInteger(response.last_page) || response.last_page < 1 ||
                !Number.isSafeInteger(response.total) || response.total < 0 || !Array.isArray(response.data) || response.data.length > 25 ||
                new Set(response.data.map(account => account?.id)).size !== response.data.length ||
                !response.data.every(account => Number.isSafeInteger(account?.id) && account.id > 0 &&
                    ['customer','vendor','admin'].includes(account.role) && ['active','suspended'].includes(account.account_status) &&
                    typeof account.name === 'string' && typeof account.email === 'string' &&
                    typeof account.email_verified === 'boolean' && Array.isArray(account.companies) &&
                    account.companies.every(company => typeof company?.legal_name === 'string' &&
                        typeof company.country === 'string' && typeof company.status === 'string') &&
                    matchesStructuredFilters(account, params) &&
                    (account.role === 'admin' ? account.moderation_revision === null : validGeneration(account.moderation_revision)))) throw Error('Invalid account directory');
            if (page > response.last_page) {
                if (response.data.length) throw Error('Invalid account directory page');
                return load(response.last_page, notice);
            }
            currentPage = response.current_page;
            const table = element("table");
            table.className = "audit-table";
            const header = element("thead");
            const titles = element("tr");
            for (const heading of ["Account", "Role", "Verified", "Account status", "Business review", "Moderation"]) {
                titles.append(localized("th", heading));
            }
            header.append(titles);
            table.append(header);
            const body = element("tbody");
            for (const account of response.data) {
                const tr = element("tr");
                const identity = element("td");
                identity.append(element("strong", account.name), element("p", account.email), element("small", "#" + account.id));
                tr.append(identity);
                tr.append(localized("td", accountRoles.get(account.role)));
                tr.append(localized("td", account.email_verified ? "Verified" : "Unverified"));
                const currentStatus = account.account_status === "suspended" ? "suspended" : "active";
                tr.append(localized("td", currentStatus === "suspended" ? "Suspended" : "Active"));
                const businesses = element("td");
                if (!account.companies.length) {
                    window.EvLocale.bind(businesses, "No owned company");
                } else {
                    for (const company of account.companies) {
                        const row = element("p");
                        const status = companyStatuses.get(company.status);
                        row.append(
                            element("span", company.legal_name + " · " + company.country + " · "),
                            status ? localized("span", status) : element("span", company.status),
                        );
                        businesses.append(row);
                    }
                }
                tr.append(businesses);

                const actionCell = element("td");
                let actionRevision = 0;
                let decisionUnconfirmed = false;
                if (account.role === "admin") {
                    window.EvLocale.bind(actionCell, "Protected Admin account");
                } else {
                    const nextStatus = currentStatus === "active" ? "suspended" : "active";
                    const action = button(nextStatus === "suspended" ? "Suspend" : "Restore", () => {
                        if (!current() || saving || decisionUnconfirmed) return;
                        const own = ++actionRevision;
                        const form = element("form");
                        const reason = element("textarea");
                        reason.minLength = 10;
                        reason.maxLength = 2000;
                        reason.required = true;
                        window.EvLocale.attribute(reason, "aria-label", "Moderation reason");
                        const submit = button("Confirm decision", () => {});
                        submit.type = "submit";
                        const cancel = button("Cancel", () => {
                            if (!current() || saving || own !== actionRevision || submit.disabled) return;
                            actionRevision++;
                            actionCell.replaceChildren(action, history);
                        });
                        form.append(field("Private reason (10-2000 characters)", reason), submit, cancel);
                        form.onsubmit = async (event) => {
                            event.preventDefault();
                            if (!current() || saving || own !== actionRevision || submit.disabled) return;
                            if (reason.value.trim().length < 10 || reason.value.trim().length > 2000) {
                                setState("Enter a review reason of 10–2000 characters.");
                                return;
                            }
                            submit.disabled = true;
                            setSaving(true);
                            setState("Saving moderation decision…");
                            try {
                                const receipt = await request("admin/accounts/" + account.id + "/moderate", "PATCH", {
                                    expected_status: currentStatus,
                                    expected_revision: account.moderation_revision,
                                    account_status: nextStatus,
                                    reason: reason.value.trim()
                                }, controller.signal);
                                if (current() && own === actionRevision) {
                                    if (receipt?.id !== account.id || receipt.account_status !== nextStatus ||
                                        !validGeneration(receipt.moderation_revision) ||
                                        BigInt(receipt.moderation_revision) !== BigInt(account.moderation_revision) + 1n)
                                        throw Error("Unexpected moderation receipt");
                                    setSaving(false);
                                    await load(currentPage, "Moderation saved.");
                                }
                            } catch {
                                if (current() && own === actionRevision) {
                                    decisionUnconfirmed = true;
                                    actionRevision++;
                                    actionCell.replaceChildren(history);
                                    setState("Moderation outcome unconfirmed. Refresh before another decision.");
                                }
                            } finally {
                                if (current()) setSaving(false);
                                submit.disabled = false;
                            }
                        };
                        actionCell.replaceChildren(form);
                    });
                    async function loadHistory(historyPage = 1) {
                        if (!current() || saving || !Number.isSafeInteger(historyPage) || historyPage < 1 || historyPage > 100000) return;
                        const own = ++actionRevision;
                        actionCell.replaceChildren(localized("p", "Loading private review history…"));
                        try {
                            const response = await request("admin/accounts/" + account.id + "/moderations" +
                                (historyPage === 1 ? "" : "?page=" + historyPage), "GET", undefined, controller.signal);
                            if (!current() || own !== actionRevision) return;
                            if (response?.target_user_id !== account.id || !Array.isArray(response.data) || response.data.length > 25 ||
                                !Number.isSafeInteger(response.current_page) || response.current_page !== historyPage ||
                                !Number.isSafeInteger(response.last_page) || response.last_page < historyPage || response.last_page > 100000 ||
                                new Set(response.data.map(event => event?.id)).size !== response.data.length ||
                                response.data.some((event, i) => i > 0 && response.data[i - 1]?.id <= event?.id) ||
                                !response.data.every(event => event && Number.isSafeInteger(event.id) && event.id > 0 &&
                                    Number.isSafeInteger(event.actor_user_id) && event.actor_user_id > 0 &&
                                    ["active","suspended"].includes(event.from_status) &&
                                    ["active","suspended"].includes(event.to_status) && event.from_status !== event.to_status &&
                                    typeof event.created_at === "string" && typeof event.reason === "string" && event.reason.length <= 2000))
                                throw Error("Unexpected private history");
                            const list = element("ul");
                            for (const event of response.data) {
                                const item = element("li");
                                const clock = window.EvStationTime.bindServerEventTime(element("time"), event.created_at);
                                const instant = window.EvStationTime.serverEventDateTime(event.created_at);
                                if (instant) clock.dateTime = instant;
                                item.append(
                                    localized("span", "From {from} to {to}", {
                                        from: {translate: event.from_status === "active" ? "Active" : "Suspended"},
                                        to: {translate: event.to_status === "active" ? "Active" : "Suspended"},
                                    }),
                                    element("span", " · "),
                                    localized("span", "Reviewed by Admin account #{id}", {id: event.actor_user_id}),
                                    element("span", " · "),
                                    clock,
                                    element("span", " · " + event.reason),
                                );
                                list.append(item);
                            }
                            if (!response.data.length) list.append(localized("li", "No moderation history"));
                            const nav = element("div");
                            const previous = button("Previous history", () => {
                                if (own === actionRevision && historyPage > 1) loadHistory(historyPage - 1);
                            });
                            const next = button("Next history", () => {
                                if (own === actionRevision && historyPage < response.last_page) loadHistory(historyPage + 1);
                            });
                            previous.disabled = historyPage <= 1;
                            next.disabled = historyPage >= response.last_page;
                            nav.append(previous, localized("span", "Page {page} / {last}", {page: historyPage, last: response.last_page}), next);
                            actionCell.replaceChildren(...(decisionUnconfirmed ? [history, list, nav] : [action, history, list, nav]));
                        } catch {
                            if (current() && own === actionRevision) {
                                actionCell.replaceChildren(...(decisionUnconfirmed ? [history] : [action, history]));
                                setState("Private moderation history unavailable.");
                            }
                        }
                    }
                    const history = button("Review history", () => loadHistory());
                    actionCell.append(action, history);
                }
                tr.append(actionCell);
                body.append(tr);
            }
            table.append(body);
            const scroller = element("div");
            scroller.className = "table-scroll";
            scroller.tabIndex = 0;
            scroller.setAttribute("role", "region");
            window.EvLocale.attribute(scroller, "aria-label", "Private Admin account directory");
            scroller.append(table);
            const nav = element("div");
            nav.className = "pagination";
            const paginate = (target) => {
                if (current() && !saving && target >= 1 &&
                    target <= Math.min(response.last_page, 100000)) return load(target);
            };
            const prev = button("Previous", () => paginate(page - 1));
            const next = button("Next", () => paginate(page + 1));
            prev.disabled = currentPage <= 1;
            next.disabled = currentPage >= Math.min(response.last_page, 100000);
            nav.append(prev, localized("span", "Page {page} / {last}", {page: currentPage, last: response.last_page}), next);
            output.replaceChildren(scroller, nav);
            setState("{count} matching accounts. Admin review actions are audited.", {count: response.total}, notice);
        } catch (error) {
            if (current()) {
                output.replaceChildren();
                setState("Account directory unavailable. Retry", undefined, notice);
                const retry = button("Retry", () => {
                    if (current()) return load(page, notice);
                });
                output.append(retry);
            }
        }
    }

    function setActor(account, api) {
        revision += 1;
        currentRequest?.abort();
        currentRequest = null;
        request = null;
        filters = [];
        root.replaceChildren();
        if (account?.role !== "admin") return;
        request = api;
        const actorRevision = revision;
        const form = element("form");
        window.EvLocale.attribute(form, "aria-label", "Account filters");
        search = element("input");
        search.type = "search";
        search.maxLength = 100;
        window.EvLocale.attribute(search, "placeholder", "Name or email");
        role = select([["", "All"], ...accountRoles]);
        verified = select([["", "Any"], ["yes", "Verified"], ["no", "Unverified"]]);
        accountStatus = select([["", "All statuses"], ["active", "Active"], ["suspended", "Suspended"]]);
        companySearch = element("input");
        companySearch.type = "search";
        companySearch.maxLength = 100;
        window.EvLocale.attribute(companySearch, "placeholder", "Business legal name");
        companyCountry = element("input");
        companyCountry.type = "text";
        companyCountry.maxLength = 2;
        companyCountry.placeholder = "AE";
        companyStatus = select([["", "Any company status"], ...companyStatuses]);
        const submit = localized("button", "Search");
        submit.type = "submit";
        form.append(field("Account name/email", search),
            field("Role", role),
            field("Email verification", verified),
            field("Account status", accountStatus),
            field("Business name", companySearch),
            field("Business country", companyCountry),
            field("Business review", companyStatus), submit);
        filters = [search, role, verified, accountStatus, companySearch, companyCountry, companyStatus, submit];
        form.oninput = () => {
            if (revision !== actorRevision || submit.disabled) return;
            retireResults();
        };
        form.onsubmit = event => {
            event.preventDefault();
            if (revision === actorRevision && !submit.disabled) load(1);
        };
        state = element("p");
        state.setAttribute("role", "status");
        state.setAttribute("aria-live", "polite");
        output = element("div");
        root.append(form, state, output);
        load(1);
    }

    return { setActor };
})();
