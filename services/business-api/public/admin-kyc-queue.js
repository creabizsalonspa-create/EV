"use strict";

// Private Admin KYC triage using the existing authorized VendorOps workflow.
// This component neither stores evidence nor invents an alternate review API.
window.EvAdminKycQueue = (() => {
    const root = document.getElementById("admin-kyc-queue");
    let generation = 0;
    let currentAdminId = null;
    let currentFetch = null;
    let request = null;
    let status = null;
    let country = null;
    let licenseHealth = null;
    let state = null;
    let results = null;
    let currentPage = 1;

    function element(tag, value) {
        const node = document.createElement(tag);
        if (value !== undefined) node.textContent = String(value);
        return node;
    }

    function button(value, action) {
        const node = element("button", value);
        node.type = "button";
        node.onclick = action;
        return node;
    }

    const text = (tag, key, values) => window.EvLocale.bind(element(tag), key, values);
    const localizedButton = (key, action) => window.EvLocale.bind(button(key, action), key);
    const queueStatus = (key, values) => window.EvLocale.bind(state, key, values);
    const states = {
        submitted: "Submitted", approved: "Approved", rejected: "Rejected",
        changes_requested: "KYC changes requested", suspended: "KYC suspended", draft: "Draft",
    };
    const licenseAlerts = new Map([
        ["expired", "Expired — investigate"], ["due_30_days", "Expires within 30 local calendar days"],
        ["current", "Beyond 30 days"], ["unknown", "Unable to determine — check regional setup"],
    ]);

    function field(key, control) {
        const label = element("label");
        label.append(text("span", key), control);
        return label;
    }

    function detail(key, ...parts) {
        const row = element("p");
        row.append(text("span", key), element("span", " "), ...parts);
        return row;
    }

    function alive(expected, signal) {
        return generation === expected && request !== null && !signal.aborted;
    }

    function allowDecisions(company) {
        return {
            submitted: ["approved", "rejected", "changes_requested"],
            approved: ["suspended", "changes_requested"],
            suspended: ["approved", "changes_requested"],
        }[company.status] || [];
    }

    function renderCompany(company, expected, signal) {
        const companyId = Number(company.id);
        const card = element("article");
        if (!Number.isSafeInteger(companyId) || companyId <= 0) return card;

        const owner = detail("KYC owner:",
            company.owner?.name ? element("span", company.owner.name) : text("span", "KYC owner unknown"),
            element("span", " · "),
            company.owner?.email ? element("span", company.owner.email) : text("span", "KYC owner email unavailable"));
        if (company.owner?.account_status === "suspended") {
            owner.append(element("span", " · "), text("span", "KYC owner suspended"));
        }
        if (company.owner?.email_verified === false) {
            owner.append(element("span", " · "), text("span", "KYC owner email unverified"));
        }
        const license = detail("KYC license date alert:",
            text("span", licenseAlerts.get(company.license_health) ?? "KYC license date unconfigured"));
        if (company.license_local_date) {
            license.append(element("span", " · "), text("span", "KYC local date:"),
                element("span", " " + company.license_local_date));
        }
        card.append(
            element("h4", company.legal_name),
            detail("Company", element("span", "#" + companyId + " · " + company.country + " · "),
                text("span", Object.hasOwn(states, company.status) ? states[company.status] : "KYC review state unavailable")),
            owner,
            detail("License expires:", company.license_expires_on
                ? element("span", company.license_expires_on) : text("span", "KYC expiry not provided")),
            license,
            detail("Evidence on file:", element("span", company.document_count + " · "),
                Array.isArray(company.document_kinds) && company.document_kinds.length
                    ? element("span", company.document_kinds.join(", ")) : text("span", "No KYC documents")),
            text("p", "Document presence does not verify authenticity. Manual review required.")
        );

        const documentHost = element("div");
        const documentButton = localizedButton("Inspect private evidence", async () => {
            if (!alive(expected, signal)) return;
            documentButton.disabled = true;
            try {
                const docs = await request(
                    "vendor-ops/companies/" + companyId + "/documents?page=1",
                    "GET", undefined, signal
                );
                if (!alive(expected, signal)) return;
                const list = element("ul");
                const entries = Array.isArray(docs.data) ? docs.data : [];
                for (const doc of entries) {
                    const documentId = Number(doc.id);
                    if (!Number.isSafeInteger(documentId) || documentId <= 0) continue;
                    const item = element("li");
                    const link = element("a");
                    link.append(doc.kind ? element("span", doc.kind) : text("span", "KYC document"),
                        element("span", " · "),
                        doc.mime_type ? element("span", doc.mime_type) : text("span", "KYC file"));
                    link.href = "/api/vendor-ops/companies/" + companyId +
                        "/documents/" + documentId;
                    link.rel = "noopener noreferrer";
                    link.target = "_blank";
                    item.append(link);
                    list.append(item);
                }
                if (!entries.length) list.append(text("li", "No submitted documents."));
                documentHost.replaceChildren(
                    text("p", "Private downloads use the authenticated, no-store KYC endpoint."),
                    list
                );
            } catch {
                if (alive(expected, signal)) {
                    documentHost.replaceChildren(text("p", "Document review unavailable."));
                }
            } finally {
                documentButton.disabled = false;
            }
        });
        card.append(documentButton, documentHost);

        // Owners may inspect their cases, but cannot review them.
        // A current Admin may also be the company owner after a role
        // transition. Keep the record inspectable, but never render the
        // independent-review controls for the applicant themselves.
        const selfReview = currentAdminId !== null &&
            Number(company.owner?.id) === currentAdminId;
        const decisions = allowDecisions(company);
        if (selfReview) {
            card.append(text("p",
                "Independent Admin review required; you cannot review your own company."));
        } else if (decisions.length) {
            const form = element("form");
            const caption = text("span", "KYC decision for company {id}", {id: companyId});
            caption.id = "admin-kyc-decision-" + companyId;
            caption.hidden = true;
            form.setAttribute("aria-labelledby", caption.id);
            const choice = element("select");
            window.EvLocale.attribute(choice, "aria-label", "Review decision");
            for (const decision of decisions) {
                const option = text("option", states[decision]);
                option.value = decision;
                choice.append(option);
            }
            choice.value = decisions[0];
            const reason = element("textarea");
            reason.maxLength = 2000;
            reason.minLength = 10;
            reason.required = true;
            window.EvLocale.attribute(reason, "aria-label", "Private KYC review reason");
            const submit = localizedButton("Confirm KYC review", () => {});
            submit.type = "submit";
            form.append(caption, field("KYC decision", choice), field("Private KYC review reason", reason), submit);
            form.onsubmit = async (event) => {
                event.preventDefault();
                if (!alive(expected, signal)) return;
                if (reason.value.trim().length < 10) {
                    queueStatus("Explain the KYC decision with at least 10 characters.");
                    return;
                }
                if (choice.value === "approved" && (
                    company.owner?.account_status === "suspended" ||
                    company.owner?.email_verified !== true ||
                    !Array.isArray(company.document_kinds) ||
                    !company.document_kinds.includes("trade_license")
                )) {
                    queueStatus("Cannot approve without active owner, verified owner email and trade-license evidence.");
                    return;
                }
                submit.disabled = true;
                try {
                    if (choice.value === "approved") {
                        // Queue metadata proves only that a document row
                        // exists. Recheck the actual encrypted trade-license
                        // before offering a positive manual review decision.
                        const latest = await request(
                            "vendor-ops/companies/" + companyId,
                            "GET", undefined, signal
                        );
                        if (!alive(expected, signal)) return;
                        if (latest?.status !== company.status) {
                            queueStatus("Company review state changed. Refresh before deciding.");
                            return;
                        }
                        if (!latest.submission_readiness ||
                            latest.submission_readiness.license_valid !== true ||
                            latest.submission_readiness.trade_license_integrity_valid !== true) {
                            queueStatus("Cannot approve: trade-license evidence is unavailable, expired or failed integrity verification.");
                            return;
                        }
                    }
                    await request("vendor-ops/companies/" + companyId + "/review", "POST", {
                        status: choice.value,
                        reason: reason.value.trim(),
                    }, signal);
                    if (alive(expected, signal)) await load(currentPage);
                } catch {
                    if (alive(expected, signal)) queueStatus("KYC decision was not saved. Refresh the company review state.");
                } finally {
                    submit.disabled = false;
                }
            };
            card.append(form);
        } else {
            card.append(text("p", "No available review transition for this status."));
        }

        return card;
    }

    async function load(page = 1) {
        if (!request) return;
        currentFetch?.abort();
        const controller = new AbortController();
        currentFetch = controller;
        const epoch = generation;
        currentPage = page;
        const filter = new URLSearchParams({
            status: status.value,
            page: String(page),
        });
        if (country.value.trim()) filter.set("country", country.value.trim().toUpperCase());
        if (licenseHealth.value !== "all") filter.set("license_health", licenseHealth.value);
        results.replaceChildren();
        queueStatus("Loading private KYC cases…");
        try {
            const response = await request("admin/kyc-queue?" + filter.toString(),
                "GET", undefined, controller.signal);
            if (!alive(epoch, controller.signal) || currentFetch !== controller) return;
            const rows = Array.isArray(response.data) ? response.data : [];
            for (const company of rows) {
                results.append(renderCompany(company, epoch, controller.signal));
            }
            if (!rows.length) results.append(text("p", "No companies in this review queue."));
            const nav = element("div");
            nav.className = "pagination";
            const previous = localizedButton("Previous", () => load(page - 1));
            const next = localizedButton("Next", () => load(page + 1));
            previous.disabled = page <= 1;
            next.disabled = page >= response.last_page;
            nav.append(previous, text("span", "Page {page} / {last}", {page, last: response.last_page}), next);
            results.append(nav);
            queueStatus("{count} companies in review queue.", {count: response.total});
        } catch {
            if (alive(epoch, controller.signal)) {
                results.replaceChildren(localizedButton("Retry", () => load(page)));
                queueStatus("KYC queue unavailable.");
            }
        }
    }

    function setActor(user, api) {
        generation += 1;
        currentFetch?.abort();
        currentFetch = null;
        request = null;
        currentAdminId = null;
        root.replaceChildren();
        if (user?.role !== "admin") return;

        const adminId = Number(user.id);
        currentAdminId = Number.isSafeInteger(adminId) && adminId > 0
            ? adminId : null;
        request = api;
        const filters = element("form");
        window.EvLocale.attribute(filters, "aria-label", "KYC queue filters");
        status = element("select");
        for (const [value, label] of Object.entries(states)) {
            const option = text("option", label);
            option.value = value;
            status.append(option);
        }
        status.value = "submitted";
        country = element("input");
        country.type = "text";
        country.maxLength = 2;
        country.placeholder = "AE";
        window.EvLocale.attribute(country, "aria-label", "Country ISO code");
        licenseHealth = element("select");
        window.EvLocale.attribute(licenseHealth, "aria-label", "License expiry window");
        for (const [value, label] of [
            ["all", "All license dates"],
            ["expired", "KYC license expired"],
            ["due_30_days", "Expires within 30 days"],
            ["current", "Not due in 30 days"],
            ["unknown", "KYC license date unconfigured"]
        ]) {
            const option = text("option", label);
            option.value = value;
            licenseHealth.append(option);
        }
        licenseHealth.value = "all";
        const submit = localizedButton("Apply filters", () => {});
        submit.type = "submit";
        filters.append(field("Review state", status), field("Country (optional)", country),
            field("License date alert (local calendar)", licenseHealth), submit);
        filters.onsubmit = event => { event.preventDefault(); load(1); };
        state = element("p");
        state.setAttribute("role", "status");
        state.setAttribute("aria-live", "polite");
        results = element("div");
        root.append(filters, state, results);
        load(1);
    }

    return { setActor };
})();
