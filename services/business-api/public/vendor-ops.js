/* Authenticated company workflow. No KYC evidence or company data in browser storage. */
window.createVendorWorkspace = ({
    root,
    api,
    ui,
    actor,
    csrf,
    notice,
    expired,
}) => {
    let generation = 0,
        detailGeneration = 0,
        controller = null,
        selected = null,
        regions = [];
    const downloads = new Set();
    const base = "vendor-ops/";
    const raw = (tag, value) => {
        const n = document.createElement(tag);
        n.textContent = value;
        return n;
    };
    function eventClock(value) {
        return window.EvStationTime.bindServerEventTime(document.createElement("p"), value);
    }
    const documentKind = (kind) =>
        ({
            trade_license: "Trade license",
            identity: "Identity",
            agreement: "Agreement",
        })[kind] || kind;
    const permissionName = (value) =>
        ({
            "company.read": "Read company",
            "charging.read": "Read recorded charging sessions",
            "inventory.read": "Read inventory",
            "inventory.write": "Manage inventory",
        })[value] || value;
    function permissions(values) {
        const list = document.createElement("ul");
        for (const value of values)
            list.append(ui("li", permissionName(value)));
        return list;
    }
    const companyStatus = (status) => ({
        translate:
            "company.status." +
            ([
                "draft",
                "submitted",
                "approved",
                "rejected",
                "changes_requested",
                "suspended",
            ].includes(status)
                ? status
                : "unknown"),
    });
    function clear() {
        for (const url of downloads) URL.revokeObjectURL(url);
        downloads.clear();
        generation++;
        detailGeneration++;
        controller?.abort();
        selected = null;
        root.replaceChildren();
        root.hidden = true;
    }
    const valid = (epoch) => epoch === generation && actor();
    async function run(action, button) {
        const epoch = generation;
        if (button) button.disabled = true;
        try {
            await action(epoch);
        } catch (error) {
            if (valid(epoch) && error.name !== "AbortError") notice(error);
        } finally {
            if (button?.isConnected) button.disabled = false;
        }
    }
    function button(parent, label, action) {
        const b = ui("button", label);
        b.type = "button";
        b.onclick = () => run(action, b);
        parent.append(b);
        return b;
    }
    function form(parent, title, specs, submit) {
        const f = document.createElement("form");
        f.dataset.vendorForm = title;
        const creationKey = crypto.randomUUID();
        const operationInput = document.createElement("input");
        operationInput.type = "hidden";
        operationInput.name = "idempotency_key";
        operationInput.value = creationKey;
        f.append(operationInput);
        f.append(ui("h3", title));
        for (const spec of specs) {
            if (spec.checks) {
                const group = document.createElement("fieldset");
                group.className = "vendor-permissions";
                group.append(ui("legend", spec.label));
                for (const [value, text] of Object.entries(spec.checks)) {
                    const label = ui("label", text),
                        checkbox = document.createElement("input");
                    checkbox.type = "checkbox";
                    checkbox.name = spec.name;
                    checkbox.value = value;
                    label.append(checkbox);
                    group.append(label);
                }
                f.append(group);
                continue;
            }

            const label = ui("label", spec.label),
                input = document.createElement(
                    spec.choices ? "select" : "input",
                );
            input.name = spec.name;
            if (spec.choices)
                for (const [value, text] of Object.entries(spec.choices)) {
                    const o = new Option(text, value);
                    EvLocale.bind(o, text);
                    input.append(o);
                }
            else {
                input.type = spec.type || "text";
                input.maxLength = spec.max || 150;
            }
            input.required = !spec.optional;
            if (spec.name === "trade_license_number")
                input.autocomplete = "off";
            if (spec.value !== undefined) input.value = spec.value;
            if (spec.type === "number") {
                input.min = spec.min ?? "1";
                if (spec.limit) input.max = spec.limit;
                if (spec.step) input.step = spec.step;
            }
            if (spec.type === "date")
                input.min = new Date(Date.now() + 86400000)
                    .toISOString()
                    .slice(0, 10);
            if (spec.type === "file")
                input.accept = "application/pdf,image/jpeg,image/png";
            EvLocale.attribute(input, "aria-label", spec.label);
            label.append(input);
            f.append(label);
        }
        const save = ui("button", "Save");
        save.type = "submit";
        f.append(save);
        f.onsubmit = (event) => {
            event.preventDefault();
            run(async (epoch) => {
                const data = new FormData(f),
                    values = Object.fromEntries(data);
                for (const spec of specs)
                    if (spec.checks) values[spec.name] = data.getAll(spec.name);
                for (const spec of specs)
                    if (spec.optional && values[spec.name] === "")
                        delete values[spec.name];
                await submit(values, f, epoch);
            }, save);
        };
        parent.append(f);
        return f;
    }
    function pager(parent, result, load) {
        const p = document.createElement("div");
        p.className = "pagination";
        p.append(
            ui("p", "Page {page} of {last} · {total} records", {
                page: result.current_page,
                last: result.last_page,
                total: result.total,
            }),
        );
        const prev = button(p, "Previous", () => load(result.current_page - 1)),
            next = button(p, "Next", () => load(result.current_page + 1));
        prev.disabled = result.current_page <= 1;
        next.disabled = result.current_page >= result.last_page;
        parent.append(p);
    }
    async function paged(parent, path, render, page = 1, epoch = generation) {
        parent.setAttribute("aria-busy", "true");
        try {
            let result;
            try {
                result = await api(
                    base + path + "?page=" + page,
                    "GET",
                    undefined,
                    controller?.signal,
                );
            } catch (error) {
                if (!valid(epoch) || !parent.isConnected || error.name === "AbortError") return;
                if ([401, 419].includes(error.status)) { expired(); return; }
                // A failed read has no authority over independent sections.
                // Render a visible error and offer an explicit read-only retry.
                parent.replaceChildren(ui("p", "Section data unavailable. Refresh to retry."));
                button(parent, "Refresh section", () => paged(parent, path, render, page, epoch));
                notice(error);
                return;
            }
            if (!valid(epoch) || !parent.isConnected) return;
            parent.replaceChildren();
            for (const row of result.data) await render(row, parent);
            if (!result.data.length) parent.append(ui("p", "No records."));
            pager(parent, result, (p) => paged(parent, path, render, p, epoch));
        } finally {
            if (parent.isConnected) parent.removeAttribute("aria-busy");
        }
    }
    async function download(company, document, epoch) {
        const response = await fetch(
            "/api/" +
                base +
                "companies/" +
                company.id +
                "/documents/" +
                document.id,
            {
                credentials: "same-origin",
                redirect: "error",
                headers: {
                    Accept: "application/json",
                },
                signal: controller.signal,
            },
        );
        if (!valid(epoch)) return;
        if ([401, 419].includes(response.status)) {
            expired();
            throw Object.assign(
                new Error("Your session has ended. Please sign in again."),
                { status: response.status },
            );
        }
        if (!response.ok)
            throw Object.assign(
                new Error("Private evidence download failed."),
                { status: response.status },
            );
        const blob = await response.blob(),
            type = blob.type.split(";")[0];
        if (
            !["application/pdf", "image/jpeg", "image/png"].includes(type) ||
            blob.size !== Number(document.size_bytes) ||
            blob.size > 5 * 1024 * 1024
        )
            throw new Error("Private evidence download failed.");
        if (!valid(epoch)) return;
        const url = URL.createObjectURL(blob);
        downloads.add(url);
        const link = window.document.createElement("a");
        link.href = url;
        link.download =
            "kyc-document-" +
            document.id +
            "." +
            {
                "application/pdf": "pdf",
                "image/jpeg": "jpg",
                "image/png": "png",
            }[type];
        window.document.body.append(link);
        link.click();
        link.remove();
        setTimeout(() => {
            URL.revokeObjectURL(url);
            downloads.delete(url);
        }, 1000);
    }
    async function upload(company, values, f, epoch, current) {
        const file = values.document;
        if (!file?.size || file.size > 5 * 1024 * 1024)
            throw new Error("Choose a PDF, JPEG or PNG up to 5 MiB.");
        const response = await fetch(
            "/api/" + base + "companies/" + company.id + "/documents",
            {
                method: "POST",
                credentials: "same-origin",
                redirect: "error",
                headers: { Accept: "application/json", "X-CSRF-TOKEN": csrf() },
                body: new FormData(f),
                signal: controller.signal,
            },
        );
        if (!valid(epoch)) return;
        if ([401, 419].includes(response.status)) {
            expired();
            throw Object.assign(
                new Error("Your session has ended. Please sign in again."),
                { status: response.status },
            );
        }
        if (!response.ok)
            throw Object.assign(new Error("Please check the entered values."), {
                status: response.status,
            });
        await response.json(); // Finish the JSON exchange before replacing the upload form.
        if (valid(epoch) && current()) {
            f.reset();
            await detail(company);
        }
    }
    function recordedSessions(company, expectedEpoch) {
        if(!valid(expectedEpoch))return;
        const epoch=generation,version=++detailGeneration;
        const current=()=>valid(epoch)&&version===detailGeneration;
        if(!current()||document.hidden||company.capabilities?.charging_read!==true)return;
        selected=company;
        window.EvCompanySessionObservations.open({host:root.querySelector('[data-company-detail]'),api,company,current,onExpired:expired});
    }
    async function detail(company) {
        const epoch = generation,
            version = ++detailGeneration;
        selected = company;
        const current = () => valid(epoch) && version === detailGeneration;
        const host = root.querySelector("[data-company-detail]");
        host.replaceChildren(
            ui("h3", "Company details"),
            raw("h4", company.legal_name),
        );
        const caps = company.capabilities || {},
            owner = caps.owner,
            admin = caps.reviewer;
        if (owner || admin)
            button(host, document.documentElement.lang === 'ar' ? 'اتفاقية الشركة' : 'Vendor agreement', () =>
                window.EvVendorAgreements.open({host, api, company, current, notice}),
            );
        if (owner || admin)
            button(host, "Signed firmware releases", () =>
                firmwareReleases(company, host, epoch),
            );
        button(host, "Rider authorization requests", () =>
            riderRequests(company, host, epoch),
        );
        host.append(
            ui("p", "Company status: {status}", {
                status: companyStatus(company.status),
            }),
            ui("p", "Company workflow disclaimer"),
            ui("p", "License expiry: {date}", {
                date: company.license_expires_on?.slice(0, 10),
            }),
        );
        if (caps.inventory_read)
            button(host, "Charging operational analytics", () =>
                operationalAnalytics(company, host, epoch),
            );
        const editable =
            owner &&
            ["draft", "changes_requested", "rejected"].includes(company.status);
        const operational =
            company.status === "approved" &&
            caps.inventory_operational === true;
        button(host, "Refresh company", async () => {
            if (!caps.company_read) {
                await setActor(actor());
                return;
            }
            const refreshedCompany = await api(
                base + "companies/" + company.id,
            );
            if (current()) await detail(refreshedCompany);
        });
        if (editable) {
            form(
                host,
                "Edit company",
                [
                    {
                        name: "legal_name",
                        label: "Legal name",
                        value: company.legal_name,
                    },
                    {
                        name: "country",
                        label: "Country",
                        choices: Object.fromEntries(
                            regions.map((r) => [r.country, r.country]),
                        ),
                        value: company.country,
                    },
                    {
                        name: "trade_license_number",
                        label: "Replacement trade license number",
                        max: 100,
                        optional: true,
                    },
                    {
                        name: "license_expires_on",
                        label: "License expiry",
                        type: "date",
                        value: company.license_expires_on?.slice(0, 10),
                    },
                ],
                async (v, f, e) => {
                    const c = await api(
                        base + "companies/" + company.id,
                        "PATCH",
                        v,
                    );
                    if (valid(e) && current())
                        await detail({
                            ...c,
                            capabilities: c.capabilities || caps,
                        });
                },
            );
            form(
                host,
                "Upload private evidence",
                [
                    {
                        name: "kind",
                        label: "Document kind",
                        choices: {
                            trade_license: "Trade license",
                            identity: "Identity",
                            agreement: "Agreement",
                        },
                    },
                    { name: "document", label: "Evidence file", type: "file" },
                ],
                (v, f, e) => upload(company, v, f, e, current),
            );
            // Listing metadata cannot establish whether the private trade
            // license can still be read and verified. Check fresh server
            // readiness before enabling a submit action in this view.
            const readinessNotice = ui("p", "Checking trade-license evidence…");
            host.append(readinessNotice);
            const submitButton = button(
                host,
                "Submit for internal review",
                async () => {
                    const c = await api(
                        base + "companies/" + company.id + "/submit",
                        "POST",
                    );
                    if (current())
                        await detail({
                            ...c,
                            capabilities: c.capabilities || caps,
                        });
                },
            );
            submitButton.disabled = true;
            void (async () => {
                try {
                    const latest = await api(
                        base + "companies/" + company.id,
                        "GET",
                        undefined,
                        controller?.signal,
                    );
                    if (!current()) return;
                    const ready = latest?.submission_readiness;
                    if (!ready || ready.editable !== true) {
                        EvLocale.bind(
                            readinessNotice,
                            "Company details changed. Refresh to continue.",
                        );
                    } else if (ready.trade_license_present !== true) {
                        EvLocale.bind(
                            readinessNotice,
                            "Upload trade-license evidence before submitting.",
                        );
                    } else if (ready.license_valid !== true) {
                        EvLocale.bind(
                            readinessNotice,
                            "Update the expired trade-license details before submitting.",
                        );
                    } else if (ready.trade_license_integrity_valid !== true) {
                        EvLocale.bind(
                            readinessNotice,
                            "Trade-license evidence is unavailable or failed integrity verification. Upload a replacement.",
                        );
                    } else if (ready.can_submit === true) {
                        EvLocale.bind(
                            readinessNotice,
                            "Trade-license evidence is ready for manual review.",
                        );
                        submitButton.disabled = false;
                    } else {
                        EvLocale.bind(
                            readinessNotice,
                            "Company is not ready for submission. Refresh to check again.",
                        );
                    }
                } catch (error) {
                    if (current()) {
                        EvLocale.bind(
                            readinessNotice,
                            "Unable to verify submission readiness. Refresh company to retry.",
                        );
                    }
                }
            })();
        }
        if (admin) {
            const targets = {
                submitted: {
                    approved: "Approve",
                    rejected: "Reject",
                    changes_requested: "Request changes",
                },
                approved: {
                    suspended: "Suspend",
                    changes_requested: "Request changes",
                },
                suspended: {
                    approved: "Approve",
                    changes_requested: "Request changes",
                },
            }[company.status];
            if (targets)
                form(
                    host,
                    "Internal review decision",
                    [
                        { name: "status", label: "Decision", choices: targets },
                        { name: "reason", label: "Review reason", max: 2000 },
                    ],
                    async (v, f, e) => {
                        const c = await api(
                            base + "companies/" + company.id + "/review",
                            "POST",
                            v,
                        );
                        if (valid(e) && current())
                            await detail({
                                ...c,
                                capabilities: c.capabilities || caps,
                            });
                    },
                );
        }
        if (caps.private_evidence) {
            const docs = document.createElement("div"),
                history = document.createElement("div");
            host.append(
                ui("h3", "Private documents"),
                docs,
                ui("h3", "Review history"),
                history,
            );
            await paged(
                docs,
                "companies/" + company.id + "/documents",
                (d, p) => {
                    const a = document.createElement("a");
                    a.href =
                        "/api/" +
                        base +
                        "companies/" +
                        company.id +
                        "/documents/" +
                        d.id;
                    a.download = "";
                    a.onclick = (event) => {
                        event.preventDefault();
                        run(() => download(company, d, epoch));
                    };
                    EvLocale.bind(a, "{kind} · {type} · {size} bytes", {
                        kind: { translate: documentKind(d.kind) },
                        type: d.mime_type,
                        size: d.size_bytes,
                    });
                    const entry = document.createElement("p");
                    entry.append(a);
                    p.append(entry);
                },
                1,
                epoch,
            );
            if (!current()) return;
            await paged(
                history,
                "companies/" + company.id + "/reviews",
                (r, p) => {
                    p.append(
                        ui("p", "Review transition: {from} → {to}", {
                            from: companyStatus(r.from_status),
                            to: companyStatus(r.to_status),
                        }),
                        raw("p", r.reason),
                    );
                },
                1,
                epoch,
            );
        }
        if (!current()) return;
        if (owner) {
            const staff = document.createElement("div");
            host.append(ui("h3", "Company staff"), staff);
            form(
                host,
                "Invite company staff",
                [
                    { name: "email", label: "Email", type: "email", max: 254 },
                    {
                        name: "permissions",
                        label: "Staff access",
                        checks: {
                            "company.read": "Read company",
            "charging.read": "Read recorded charging sessions",
                            "inventory.read": "Read inventory",
                            "inventory.write": "Manage inventory",
                        },
                    },
                ],
                async (v, f, e) => {
                    const permissions = v.permissions;
                    if (!permissions.length)
                        throw new Error(
                            "Choose at least one staff permission.",
                        );
                    await api(
                        base + "companies/" + company.id + "/staff",
                        "POST",
                        { email: v.email, permissions },
                    );
                    if (valid(e) && current()) {
                        notice(
                            "Invitation recorded if the account is eligible. Acceptance is required.",
                        );
                        await detail(company);
                    }
                },
            );
            await paged(
                staff,
                "companies/" + company.id + "/staff",
                (m, p) => {
                    const row = document.createElement("article");
                    row.append(
                        ui("p", "Member #{id}: {status}", {
                            id: m.user_id,
                            status: { translate: m.status },
                        }),
                        permissions(m.permissions),
                    );
                    if (
                        (m.status === "active" || m.status === "invited") &&
                        !m.admin_revoked_at
                    ) {
                        const scopeEditor = form(
                            row,
                            "Change company staff permissions",
                            [
                                {
                                    name: "permissions",
                                    label: "New staff permissions",
                                    checks: {
                                        "company.read": "Read company",
            "charging.read": "Read recorded charging sessions",
                                        "inventory.read": "Read inventory",
                                        "inventory.write": "Manage inventory",
                                    },
                                },
                            ],
                            async (v, f, eventEpoch) => {
                                if (!v.permissions.length)
                                    throw new Error(
                                        "Choose at least one staff permission.",
                                    );
                                if (
                                    !confirm(
                                        EvLocale.text(
                                            "Replace the existing grant? The staff member loses access until accepting the new permissions.",
                                        ),
                                    )
                                )
                                    return;
                                await api(
                                    base +
                                        "companies/" +
                                        company.id +
                                        "/staff/" +
                                        m.id +
                                        "/permissions",
                                    "PATCH",
                                    {
                                        expected_version: m.invitation_version,
                                        permissions: v.permissions,
                                    },
                                );
                                if (valid(eventEpoch) && current()) {
                                    notice(
                                        "Permissions updated. Staff access is suspended until the new invitation is accepted.",
                                    );
                                    await detail(company);
                                }
                            },
                        );
                        for (const checkbox of scopeEditor.querySelectorAll(
                            'input[name="permissions"]',
                        )) {
                            checkbox.checked = m.permissions.includes(
                                checkbox.value,
                            );
                        }
                    }
                    if (m.status !== "revoked")
                        button(row, "Revoke access", async () => {
                            if (
                                !confirm(
                                    EvLocale.text("Revoke company access?"),
                                )
                            )
                                return;
                            await api(
                                base +
                                    "companies/" +
                                    company.id +
                                    "/staff/" +
                                    m.id,
                                "DELETE",
                            );
                            if (current()) await detail(company);
                        });
                    p.append(row);
                },
                1,
                epoch,
            );
        }
        if (!current()) return;
        const inventory = document.createElement("div");
        host.append(
            ui("h3", "Company inventory"),
            ui("p", "Inventory metadata disclaimer"),
            inventory,
        );
        if (caps.inventory_write && operational) {
            const siteForm = form(
                host,
                "Create site",
                [
                    { name: "name", label: "Site name" },
                    {
                        name: "country",
                        label: "Country",
                        value: company.country,
                        max: 2,
                    },
                    {
                        name: "timezone",
                        label: "Timezone",
                        value:
                            regions.find((r) => r.country === company.country)
                                ?.timezone || "UTC",
                        max: 100,
                    },
                    { name: "address", label: "Address", max: 300 },
                    {
                        name: "latitude",
                        label: "Latitude",
                        type: "number",
                        min: -90,
                        limit: 90,
                        step: "any",
                    },
                    {
                        name: "longitude",
                        label: "Longitude",
                        type: "number",
                        min: -180,
                        limit: 180,
                        step: "any",
                    },
                ],
                async (v, f, e) => {
                    if (v.station_id === "") delete v.station_id;
                    await api(
                        base + "companies/" + company.id + "/sites",
                        "POST",
                        v,
                    );
                    if (valid(e) && current()) await detail(company);
                },
            );
            stationPicker(company, siteForm, epoch);
        }
        if (caps.inventory_read)
            await paged(
                inventory,
                "companies/" + company.id + "/sites",
                (site, p) => {
                    const row = document.createElement("article");
                    row.append(raw("h4", site.name), raw("p", site.address));
                    button(row, "Open chargers", () =>
                        chargers(company, site, row, operational, epoch),
                    );
                    // The station-wide policy belongs to the actual station
                    // owner, not an invited staff member or an Admin reviewer.
                    // Display it from the linked station ID only; never infer
                    // a station from site coordinates or charger identifiers.
                    if (
                        caps.owner === true &&
                        Number.isSafeInteger(site.station_id) &&
                        site.station_id > 0
                    ) {
                        button(row, "Manage station availability blocks", () => {
                            if (
                                !current() ||
                                !row.isConnected ||
                                actor()?.role !== "vendor" ||
                                actor()?.id !== company.owner_id
                            ) return;
                            row.querySelector("[data-station-block-editor]")?.remove();
                            const shell = document.createElement("section");
                            shell.dataset.stationBlockEditor = "";
                            const editor = document.createElement("div");
                            button(shell, "Close station availability blocks", () => {
                                shell.remove();
                            });
                            shell.append(editor);
                            row.append(shell);
                            if (typeof window.EvStationBlocks?.mount !== "function") {
                                editor.append(ui("p", "Station blocks unavailable"));
                                return;
                            }
                            window.EvStationBlocks.mount(editor, {
                                stationId: site.station_id,
                                api: (path, method, body) =>
                                    api(path, method || "GET", body, controller?.signal),
                                current: () =>
                                    current() &&
                                    !document.hidden &&
                                    shell.isConnected &&
                                    actor()?.role === "vendor" &&
                                    actor()?.id === company.owner_id,
                            });
                        });
                    }
                    p.append(row);
                },
                1,
                epoch,
            );
        else inventory.append(ui("p", "Inventory access is not granted."));
    }
    function stationPicker(company, form, epoch) {
        const label = ui("label", "Catalog station link"),
            select = document.createElement("select");
        select.name = "station_id";
        select.append(ui("option", "No catalog link"));
        select.options[0].value = "";
        label.append(select);
        form.insertBefore(label, form.querySelector("button[type=submit]"));
        const note = ui("p", "Catalog link gate notice"),
            controls = document.createElement("div"),
            search = document.createElement("input");
        EvLocale.attribute(
            search,
            "aria-label",
            "Search owned catalog stations",
        );
        search.maxLength = 100;
        const searchLabel = ui("label", "Search owned catalog stations");
        searchLabel.append(search);
        controls.append(searchLabel);
        form.append(note, controls);
        const cache = new Map();
        let requestVersion = 0;
        async function load(page = 1) {
            const version = ++requestVersion;
            select.setAttribute("aria-busy", "true");
            try {
                const result = await api(
                    base +
                        "companies/" +
                        company.id +
                        "/catalog-stations?" +
                        new URLSearchParams({
                            page,
                            ...(search.value ? { q: search.value } : {}),
                        }),
                );
                if (
                    !valid(epoch) ||
                    version !== requestVersion ||
                    !form.isConnected
                )
                    return;
                const selected = select.value;
                select.replaceChildren(ui("option", "No catalog link"));
                select.options[0].value = "";
                for (const station of result.data) {
                    cache.set(String(station.id), station);
                    select.append(
                        new Option(
                            station.name + " · " + station.country,
                            String(station.id),
                        ),
                    );
                }
                if (
                    selected &&
                    cache.has(selected) &&
                    !result.data.some((s) => String(s.id) === selected)
                ) {
                    const station = cache.get(selected);
                    select.append(
                        new Option(
                            station.name + " · " + station.country,
                            selected,
                        ),
                    );
                }
                select.value = selected;
                controls.querySelectorAll("button").forEach((n) => n.remove());
                button(controls, "Search catalog choices", () => load());
                button(controls, "Previous catalog choices", () =>
                    load(result.current_page - 1),
                ).disabled = result.current_page <= 1;
                button(controls, "Next catalog choices", () =>
                    load(result.current_page + 1),
                ).disabled = result.current_page >= result.last_page;
            } catch (e) {
                if (valid(epoch) && form.isConnected) {
                    controls
                        .querySelectorAll("button")
                        .forEach((n) => n.remove());
                    controls.append(ui("p", "Catalog choices unavailable"));
                    button(controls, "Retry", () => load(page));
                }
            } finally {
                if (
                    valid(epoch) &&
                    version === requestVersion &&
                    form.isConnected
                )
                    select.removeAttribute("aria-busy");
            }
        }
        select.onchange = () => {
            const station = cache.get(select.value);
            if (station)
                for (const name of [
                    "country",
                    "timezone",
                    "latitude",
                    "longitude",
                ])
                    form.elements[name].value = station[name];
        };
        load();
    }

    async function chargers(company, site, parent, operational, epoch) {
        parent.querySelector("[data-chargers]")?.remove();
        const pane = document.createElement("div");
        pane.dataset.chargers = "";
        parent.append(pane);
        if (company.capabilities.inventory_write && operational)
            form(
                pane,
                "Create charger",
                [
                    {
                        name: "asset_reference",
                        label: "Asset reference",
                        max: 80,
                    },
                    { name: "manufacturer", label: "Manufacturer", max: 100 },
                    { name: "model", label: "Model", max: 100 },
                    {
                        name: "ocpp_protocol",
                        label: "OCPP protocol",
                        choices: { 1.6: "1.6", "2.0.1": "2.0.1" },
                    },
                    {
                        name: "source",
                        label: "Inventory source",
                        choices: {
                            discovery: "Discovery only",
                            simulator: "Simulator",
                            direct_unverified: "Direct unverified",
                            partner_unverified: "Partner unverified",
                        },
                    },
                ],
                async (v, f, e) => {
                    await api(
                        base +
                            "companies/" +
                            company.id +
                            "/sites/" +
                            site.id +
                            "/chargers",
                        "POST",
                        v,
                    );
                    if (valid(e))
                        await chargers(
                            company,
                            site,
                            parent,
                            operational,
                            epoch,
                        );
                },
            );
        const list = document.createElement("div");
        pane.append(list);
        await paged(
            list,
            "companies/" + company.id + "/sites/" + site.id + "/chargers",
            (charger, p) => {
                const row = document.createElement("article");
                row.append(
                    raw("h4", charger.asset_reference),
                    raw("p", charger.manufacturer + " · " + charger.model),
                );
                button(row, "Open connectors", () =>
                    connectors(company, charger, row, operational, epoch),
                );
                button(row, "Canonical EVSE mapping", () =>
                    topology(company, charger, row, operational, epoch),
                );
                button(row, "Secure charger admission", () =>
                    admission(company, charger, row, epoch),
                );
                button(row, "Signed firmware operations", () =>
                    firmwareOperations(company, charger, row, epoch),
                );
                if (charger.source === "simulator")
                    button(row, "Charger availability commands", () =>
                        availabilityOperations(company, charger, row, epoch),
                    );
                button(row, "Safe reset operations", () =>
                    resets(company, charger, row, epoch),
                );
                button(row, "Source diagnostics", () =>
                    diagnostics(company, charger, row, epoch),
                );
                if (charger.source === "direct_unverified")
                    button(row, "Diagnostic files", () =>
                        diagnosticFiles(company, charger, row, epoch),
                    );
                button(row, "Device operating settings", () =>
                    configurationReads(company, charger, row, epoch),
                );
                p.append(row);
            },
            1,
            epoch,
        );
    }
    async function firmwareReleases(company, parent, epoch, page = 1) {
        parent.querySelector("[data-firmware-releases]")?.remove();
        const pane = document.createElement("section");
        pane.dataset.firmwareReleases = "";
        parent.append(pane);
        const path = base + `companies/${company.id}/firmware-releases`;
        const result = await api(
            path + `?page=${page}`,
            "GET",
            undefined,
            controller?.signal,
        );
        if (!valid(epoch) || !pane.isConnected) return;
        pane.append(
            ui("h3", "Signed firmware releases"),
            ui("p", "Signed firmware disclaimer"),
        );
        const refresh = () => firmwareReleases(company, parent, epoch, page);
        button(pane, "Refresh", refresh);
        if (
            result.can_publish &&
            result.adapter_enabled &&
            result.configured_candidates.length
        )
            form(
                pane,
                "Approve configured firmware",
                [
                    {
                        name: "catalog_key",
                        label: "Configured signed release",
                        choices: Object.fromEntries(
                            result.configured_candidates.map((v) => [
                                v.key,
                                `${v.manufacturer} · ${v.model} · ${v.version}${v.compatibility_declared ? " · " + EvLocale.text("Compatibility signature will be verified on approval") : ""}`,
                            ]),
                        ),
                    },
                    {
                        name: "note",
                        label: "Operator recovery note",
                        max: 2000,
                    },
                ],
                async (body) => {
                    await api(
                        path,
                        "POST",
                        { catalog_key: body.catalog_key, note: body.note },
                        controller?.signal,
                    );
                    if (valid(epoch) && pane.isConnected) await refresh();
                },
            );
        for (const release of result.data) {
            const row = document.createElement("article");
            row.dataset.firmwareRelease = release.id;
            row.append(
                raw(
                    "h4",
                    `${release.manufacturer} · ${release.model} · ${release.version}`,
                ),
                raw("p", release.sha256),
                raw("p", release.signer_fingerprint),
                raw("p", release.size),
            );
            row.append(ui("p", release.compatibility_policy ? "Approved signed compatibility policy" : "Legacy model check; no declared signed upgrade path"));
            if (release.compatibility_policy) row.append(
                raw("p", `${EvLocale.text("OCPP protocols")}: ${release.compatibility_policy.protocols.join(" · ")}`),
                raw("p", `${EvLocale.text("Allowed current firmware")}: ${release.compatibility_policy.from_versions.join(" · ")}`),
            );
            if (release.revoked_at)
                row.append(ui("p", "Firmware release revoked"));
            else if (result.can_publish && result.adapter_enabled)
                form(
                    row,
                    "Revoke signed release",
                    [
                        {
                            name: "note",
                            label: "Operator recovery note",
                            max: 2000,
                        },
                    ],
                    async (body) => {
                        await api(
                            path + `/${release.id}`,
                            "DELETE",
                            { note: body.note },
                            controller?.signal,
                        );
                        if (valid(epoch) && pane.isConnected) await refresh();
                    },
                );
            pane.append(row);
        }
        if (result.current_page > 1)
            button(pane, "Previous", () =>
                firmwareReleases(company, parent, epoch, page - 1),
            );
        if (result.current_page < result.last_page)
            button(pane, "Next", () =>
                firmwareReleases(company, parent, epoch, page + 1),
            );
    }
    async function firmwareOperations(
        company,
        charger,
        parent,
        epoch,
        page = 1,
        releasePage = 1,
    ) {
        const viewer = actor();
        if (!viewer || !valid(epoch) || !parent.isConnected) return;
        parent.querySelector("[data-firmware-operations]")?.remove();
        const pane = document.createElement("section");
        pane.dataset.firmwareOperations = "";
        parent.append(pane);
        const path =
            base +
            `companies/${company.id}/chargers/${charger.id}/firmware-operations`;
        const current = () => valid(epoch) && actor() === viewer && pane.isConnected;
        pane.append(
            ui("h3", "Signed firmware operations"),
            ui("p", "Signed firmware disclaimer"),
        );
        const refresh = (nextPage = page, nextReleasePage = releasePage) => {
            if (current()) {
                return firmwareOperations(company, charger, parent, epoch, nextPage, nextReleasePage);
            }
        };
        button(pane, "Refresh", () => refresh());
        const unavailable = () => {
            const status = ui("p", "Section data unavailable. Refresh to retry.");
            status.setAttribute("role", "status");
            pane.append(status);
        };
        const readPage = async (url, expectedPage, validRow) => {
            try {
                const data = await api(url, "GET", undefined, controller?.signal);
                if (!current()) return null;
                if (data?.current_page === expectedPage &&
                    Number.isSafeInteger(data.last_page) && data.last_page >= 1 &&
                    Array.isArray(data.data) && data.data.length <= 25 &&
                    (expectedPage <= data.last_page || data.data.length === 0) &&
                    data.data.every((row) => row && Number.isSafeInteger(row.id) &&
                        row.id > 0 && typeof row.version === "string" && validRow(row)) &&
                    new Set(data.data.map((row) => row.id)).size === data.data.length) {
                    return data;
                }
                unavailable();
            } catch (error) {
                if (!current() || error.name === "AbortError") return null;
                if ([401, 419].includes(error.status)) {
                    expired();
                    return null;
                }
                unavailable();
            }
            return null;
        };
        const result = await readPage(path + `?page=${page}`, page, (operation) =>
            typeof operation.status === "string" && typeof operation.sha256 === "string",
        );
        if (!current() || !result) return;
        if (result.physical_execution_verified !== false ||
            typeof result.can_manage !== "boolean" || typeof result.adapter_enabled !== "boolean") {
            unavailable();
            return;
        }
        if (result.adapter_enabled) {
            button(pane, "Check live source firmware compatibility", async () => {
                // Capture this authenticated viewer. An in-flight private
                // source read must never populate a replacement login, even
                // if the workspace has not yet been torn down.
                const sourceViewer = actor();
                if (!sourceViewer || !valid(epoch) || !pane.isConnected || document.hidden)
                    return;
                pane.querySelector("[data-firmware-compatibility]")?.remove();
                const preview = document.createElement("section");
                preview.dataset.firmwareCompatibility = "";
                pane.append(preview);
                const current = () => valid(epoch) && actor() === sourceViewer &&
                    preview.isConnected && !document.hidden;
                try {
                    const matrix = await api(
                        path.replace(/firmware-operations$/, "firmware-compatibility"),
                        "GET",
                        undefined,
                        controller?.signal,
                    );
                    if (!current()) return;
                    if (!matrix || matrix.source_snapshot_verified !== true ||
                        matrix.charger_id !== charger.id ||
                        matrix.manufacturer !== charger.manufacturer ||
                        matrix.model !== charger.model ||
                        matrix.protocol !== charger.ocpp_protocol ||
                        matrix.physical_hardware_accepted !== false ||
                        matrix.firmware_dispatch_authorized !== false ||
                        !Array.isArray(matrix.releases)) {
                        throw new Error("Source compatibility shape requires review");
                    }
                    preview.append(
                        ui("h4", "Authenticated source snapshot"),
                        ui("p", "Source firmware: {version}", {version: matrix.observed_source_firmware}),
                        ui("p", "Last source heartbeat: {at}", {at: matrix.source_last_message_at}),
                        ui("p", "Source evidence does not prove physical installation or authorize firmware dispatch."),
                    );
                    for (const release of matrix.releases) {
                        if (!release || typeof release !== "object") continue;
                        preview.append(ui(
                            "p",
                            "{version}: {status}",
                            {
                                version: String(release.version),
                                status: {
                                    translate: release.matches_observed_source === true &&
                                        release.signed_compatibility_policy === true &&
                                        release.signer_currently_trusted === true &&
                                        release.revoked === false
                                        ? "Signed source match"
                                        : "Not verified for this source",
                                },
                            },
                        ));
                    }
                } catch (_) {
                    if (current()) {
                        preview.replaceChildren(ui(
                            "p",
                            "Source compatibility unavailable; no release recommended.",
                        ));
                    }
                }
            });
        }
        if (result.can_manage && result.adapter_enabled) {
            const releases = await readPage(
                base +
                    `companies/${company.id}/firmware-releases?` +
                    new URLSearchParams({
                        page: String(releasePage),
                        manufacturer: charger.manufacturer,
                        model: charger.model,
                        active: "true",
                    }),
                releasePage,
                (release) => release.revoked_at === null &&
                    release.manufacturer === charger.manufacturer && release.model === charger.model,
            );
            if (!current()) return;
            if (releases?.current_page > 1)
                button(pane, "Previous", () => refresh(page, releasePage - 1));
            if (releases && releases.current_page < releases.last_page)
                button(pane, "Next", () => refresh(page, releasePage + 1));
            if (releases?.data.length)
                form(
                    pane,
                    "Request signed firmware",
                    [
                        {
                            name: "release_id",
                            label: "Approved signed release",
                            choices: Object.fromEntries(
                                releases.data.map((v) => [v.id, v.version]),
                            ),
                        },
                        {
                            name: "reason",
                            label: "Operator recovery note",
                            max: 2000,
                        },
                    ],
                    async (body) => {
                        if (!current()) return;
                        await api(
                            path,
                            "POST",
                            { ...body, release_id: Number(body.release_id) },
                            controller?.signal,
                        );
                        if (current()) await refresh();
                    },
                );
            else if (releases) pane.append(ui("p", "No compatible signed firmware"));
        }
        for (const operation of result.data) {
            const row = document.createElement("article");
            row.dataset.firmwareOperation = operation.id;
            row.append(
                raw("h4", `#${operation.id} · ${operation.version}`),
                operation.status === "not_dispatched" ? ui("p", "Blocked before firmware command submission; review or cancel") : raw("p", operation.status),
                raw("p", operation.sha256),
                eventClock(operation.created_at),
            );
            const blockedAt = operation.pre_dispatch_blocked_at;
            const canCancel = operation.can_cancel === true &&
                ((operation.status === "requested" && operation.attempted_at === null) ||
                    (operation.status === "not_dispatched" &&
                        typeof blockedAt === "string" && blockedAt.trim().length > 0));
            const canReview = operation.can_cancel === false &&
                ["transport_submitted", "outcome_unknown", "dispatching"]
                .includes(operation.status) && typeof operation.attempted_at === "string" &&
                operation.attempted_at.trim().length > 0;
            const action = canCancel ? "cancel" : canReview ? "review" : null;
            if (operation.reviewed_at === null && result.can_manage && result.adapter_enabled && action)
                form(
                    row,
                    action === "cancel"
                        ? "Cancel firmware before dispatch"
                        : "Review firmware source evidence",
                    [
                        {
                            name: "note",
                            label: "Operator recovery note",
                            max: 2000,
                        },
                    ],
                    async (body) => {
                        if (!current()) return;
                        await api(
                            path + `/${operation.id}/${action}`,
                            "POST",
                            { note: body.note },
                            controller?.signal,
                        );
                        if (current()) await refresh();
                    },
                );
            pane.append(row);
        }
        if (result.current_page > 1)
            button(pane, "Previous", () => refresh(page - 1));
        if (result.current_page < result.last_page)
            button(pane, "Next", () => refresh(page + 1));
    }
    async function availabilityOperations(company, charger, parent, epoch, page = 1) {
        if (!valid(epoch) || !parent.isConnected) return;
        parent.querySelector("[data-availability-operations]")?.remove();
        const pane = document.createElement("section");
        pane.dataset.availabilityOperations = "";
        parent.append(pane);
        const signal = controller?.signal;
        const path = base + `companies/${company.id}/chargers/${charger.id}/availability-operations`;
        const current = () => valid(epoch) && pane.isConnected;
        const load = (next) => availabilityOperations(company, charger, parent, epoch, next);
        const data = await api(path + `?page=${page}`, "GET", undefined, signal);
        if (!current()) return;
        pane.append(ui("h3", "Charger availability commands"), ui("p", "Availability simulation notice"));
        button(pane, "Refresh", () => load(page));
        if (data.can_request) {
            const targets = { "": "Entire charger" };
            for (const connector of data.connectors)
                targets[`id-${connector.id}`] = `#${connector.connector_number}`;
            form(
                pane,
                "Request simulated availability change",
                [
                    { name: "connector_id", label: "Target", choices: targets, optional: true },
                    { name: "requested_state", label: "Requested state", choices: { Operative: "Operative", Inoperative: "Inoperative" } },
                    { name: "reason", label: "Reason", max: 500 },
                ],
                async (body) => {
                    if (!current()) return;
                    await api(path, "POST", { ...body, connector_id: body.connector_id?.replace(/^id-/, "") || null }, signal);
                    if (current()) await load(1);
                },
            );
        }
        const outcomes = {
            pending: "Pending",
            dispatching: "Pending",
            transport_submitted: "Awaiting simulator response",
            accepted: "Simulator accepted",
            rejected: "Simulator rejected",
            scheduled: "Simulator scheduled",
            outcome_unknown: "Outcome unknown",
            not_dispatched: "Not sent",
        };
        for (const operation of data.data) {
            if (operation.evidence !== "SIMULATED_SOURCE" || operation.physical_availability_verified !== false) continue;
            const row = document.createElement("article");
            row.append(
                raw("h4", `#${operation.id}`),
                ui("p", operation.requested_state),
                ui("p", outcomes[operation.status] || "Outcome unknown"),
                eventClock(operation.created_at),
            );
            if (operation.can_observe)
                button(row, "Check simulator response", async () => {
                    if (!current()) return;
                    await api(path + `/${operation.id}/observe`, "POST", {}, signal);
                    if (current()) await load(page);
                });
            pane.append(row);
        }
        if (data.current_page > 1) button(pane, "Previous", () => load(page - 1));
        if (data.current_page < data.last_page) button(pane, "Next", () => load(page + 1));
    }
    async function resets(company, charger, parent, epoch, page = 1) {
        parent.querySelector("[data-reset-operations]")?.remove();
        const pane = document.createElement("section");
        pane.dataset.resetOperations = "";
        parent.append(pane);
        const path =
            base +
            `companies/${company.id}/chargers/${charger.id}/reset-operations`;
        const result = await api(
            path + `?page=${page}`,
            "GET",
            undefined,
            controller?.signal,
        );
        if (!valid(epoch) || !pane.isConnected) return;
        pane.append(
            ui("h3", "Safe reset operations"),
            ui("p", "Safe reset disclaimer"),
        );
        const refresh = () => resets(company, charger, parent, epoch, page);
        button(pane, "Refresh", refresh);
        if (result.can_manage && result.adapter_enabled)
            form(
                pane,
                "Request safe reset",
                [{ name: "reason", label: "Reset reason", max: 2000 }],
                async (body) => {
                    await api(path, "POST", body, controller?.signal);
                    if (valid(epoch) && pane.isConnected) await refresh();
                },
            );
        for (const operation of result.data) {
            const row = document.createElement("article");
            row.dataset.resetOperation = operation.id;
            row.append(
                raw("h4", `#${operation.id} · ${operation.reset_type}`),
                raw("p", operation.status),
                eventClock(operation.created_at),
            );
            if (operation.reviewed_at)
                row.append(ui("p", "Reset source reviewed"));
            else if (result.can_manage && result.adapter_enabled)
                form(
                    row,
                    "Review source after reset",
                    [
                        {
                            name: "note",
                            label: "Operator recovery note",
                            max: 2000,
                        },
                    ],
                    async (body) => {
                        await api(
                            path + `/${operation.id}/review`,
                            "POST",
                            { note: body.note },
                            controller?.signal,
                        );
                        if (valid(epoch) && pane.isConnected) await refresh();
                    },
                );
            pane.append(row);
        }
        if (result.current_page > 1)
            button(pane, "Previous", () =>
                resets(company, charger, parent, epoch, page - 1),
            );
        if (result.current_page < result.last_page)
            button(pane, "Next", () =>
                resets(company, charger, parent, epoch, page + 1),
            );
    }
    async function configurationReads(
        company,
        charger,
        parent,
        epoch,
        page = 1,
        pending = null,
    ) {
        if (!valid(epoch)) return;
        parent.querySelector("[data-source-diagnostics]")?.remove();
        parent.querySelector("[data-configuration-reads]")?.remove();
        const pane = document.createElement("section");
        pane.dataset.configurationReads = "";
        parent.append(pane);
        const path =
            base +
            `companies/${company.id}/chargers/${charger.id}/configuration-reads`;
        const current = () => valid(epoch) && pane.isConnected;
        const check = (row) => {
            if (
                row.evidence !== "SIMULATED_SOURCE" ||
                row.settings_changed !== false ||
                row.physical_charging_verified !== false
            )
                throw new Error("Unexpected settings capability.");
        };
        const state = (value) =>
            ({
                source_observed: "Device reply observed",
                transport_submitted: "Awaiting device reply",
                device_rejected: "Device rejected the read",
                not_dispatched: "Read was not sent",
                invalid_source_response: "Invalid device reply",
                observed: "Observed",
                unsupported: "Not supported",
                invalid_value: "Invalid device value",
            })[value] || "Outcome uncertain";
        const labels = {
            HeartbeatInterval: "Heartbeat interval (seconds)",
            "OCPPCommCtrlr.HeartbeatInterval": "Heartbeat interval (seconds)",
            MeterValueSampleInterval: "Meter sample interval (seconds)",
            NumberOfConnectors: "Connector count",
            "SampledDataCtrlr.TxUpdatedInterval":
                "Transaction update interval (seconds)",
            "ClockCtrlr.TimeZone": "Time zone",
        };
        const safeValue = (row) => {
            if (row.status !== "observed" || typeof row.value !== "string")
                return "—";
            if (row.key === "ClockCtrlr.TimeZone")
                return row.value === "UTC" ||
                    (row.value.length <= 64 &&
                        /^[A-Za-z_+-]+\/[A-Za-z_+/-]+$/.test(row.value))
                    ? row.value
                    : "—";
            return /^[0-9]{1,5}$/.test(row.value) && Number(row.value) <= 86400
                ? row.value
                : "—";
        };
        const header = () =>
            pane.replaceChildren(
                ui("h3", "Device operating settings"),
                ui("p", "Settings read disclaimer"),
            );
        const request = async (intent) => {
            if (!current()) return;
            header();
            pane.append(ui("p", "Loading…"));
            try {
                const result = await api(
                    path,
                    "POST",
                    intent,
                    controller?.signal,
                );
                check(result);
                if (current())
                    await configurationReads(
                        company,
                        charger,
                        parent,
                        epoch,
                        page,
                    );
            } catch (error) {
                if (!current()) return;
                header();
                pane.append(
                    ui(
                        "p",
                        "Read unavailable. Refresh source history before another action.",
                    ),
                );
                if (![401, 403, 404, 419].includes(error.status))
                    button(pane, "Resolve read request", () => request(intent));
                button(pane, "Refresh source history", () =>
                    configurationReads(
                        company,
                        charger,
                        parent,
                        epoch,
                        page,
                        intent,
                    ),
                );
                notice(error);
            }
        };
        header();
        pane.append(ui("p", "Loading…"));
        try {
            const result = await api(
                path + "?page=" + page,
                "GET",
                undefined,
                controller?.signal,
            );
            if (!current()) return;
            if (result.settings_writes_enabled !== false)
                throw new Error("Unexpected settings capability.");
            result.data.forEach(check);
            header();
            button(pane, "Refresh source history", () =>
                configurationReads(
                    company,
                    charger,
                    parent,
                    epoch,
                    page,
                    pending,
                ),
            );
            if (result.can_request)
                button(
                    pane,
                    pending ? "Resolve read request" : "Read device settings",
                    () =>
                        request(
                            pending || {
                                idempotency_key: crypto.randomUUID(),
                                reason: "Inspect device operating settings",
                            },
                        ),
                );
            if (pending) pane.append(ui("p", "Resolve previous settings read"));
            if (!result.data.length)
                pane.append(ui("p", "No settings reads yet."));
            for (const row of result.data) {
                const card = document.createElement("article");
                card.className = "station-card";
                card.append(
                    raw("p", "OCPP " + row.protocol),
                    ui("p", state(row.status)),
                );
                if (row.observed_at)
                    card.append(eventClock(row.observed_at));
                for (const setting of row.snapshot || [])
                    if (labels[setting.key]) {
                        card.append(
                            ui("p", "Settings reading", {
                                field: { translate: labels[setting.key] },
                                value: safeValue(setting),
                            }),
                            ui("p", state(setting.status)),
                        );
                    }
                if (
                    [
                        "transport_submitted",
                        "outcome_unknown",
                        "dispatching",
                    ].includes(row.status)
                )
                    button(card, "Check device reply", async () => {
                        if (!current()) return;
                        const observed = await api(
                            path + "/" + row.id + "/observe",
                            "POST",
                            {},
                            controller?.signal,
                        );
                        check(observed);
                        if (current())
                            await configurationReads(
                                company,
                                charger,
                                parent,
                                epoch,
                                page,
                                pending,
                            );
                    });
                pane.append(card);
            }
            if (result.current_page > 1)
                button(pane, "Previous", () =>
                    configurationReads(
                        company,
                        charger,
                        parent,
                        epoch,
                        page - 1,
                        pending,
                    ),
                );
            if (result.current_page < result.last_page)
                button(pane, "Next", () =>
                    configurationReads(
                        company,
                        charger,
                        parent,
                        epoch,
                        page + 1,
                        pending,
                    ),
                );
        } catch (error) {
            if (current()) {
                header();
                pane.append(
                    ui(
                        "p",
                        "Read unavailable. Refresh source history before another action.",
                    ),
                );
                button(pane, "Refresh source history", () =>
                    configurationReads(
                        company,
                        charger,
                        parent,
                        epoch,
                        page,
                        pending,
                    ),
                );
                notice(error);
            }
        }
    }
    async function operationalAnalytics(company, parent, epoch) {
        if (!valid(epoch)) return;
        parent.querySelector("[data-operational-analytics]")?.remove();
        const pane = document.createElement("section");
        pane.dataset.operationalAnalytics = "";
        parent.append(pane);
        const current = () => valid(epoch) && pane.isConnected;
        const path = base + `companies/${company.id}/operational-analytics`;
        pane.append(
            ui("h3", "Charging operational analytics"),
            ui("p", "Operational analytics source notice"),
        );
        const form = document.createElement("form");
        const fields = {};
        const now = new Date();
        for (const [name, title, type, value] of [
            [
                "from",
                "From (UTC)",
                "date",
                new Date(now.getTime() - 6 * 86400000)
                    .toISOString()
                    .slice(0, 10),
            ],
            ["to", "To (UTC)", "date", now.toISOString().slice(0, 10)],
            ["site_id", "Site number (optional)", "number", ""],
        ]) {
            const label = ui("label", title),
                input = document.createElement("input");
            input.type = type;
            input.name = "operational_" + name;
            input.defaultValue = value;
            if (type === "date") input.required = true;
            else {
                input.min = "1";
                input.step = "1";
            }
            label.append(input);
            form.append(label);
            fields[name] = input;
        }
        const submit = ui("button", "Apply and refresh");
        submit.type = "submit";
        form.append(submit);
        pane.append(form);
        const content = document.createElement("section");
        content.setAttribute("aria-live", "polite");
        pane.append(content);
        let version = 0,
            request;
        const metrics = {
            mapped_evses: "Mapped EVSEs",
            mapped_connectors: "Mapped connectors",
            possible_connector_seconds: "Current mapped connector window seconds",
            source_started: "Source starts",
            source_completed: "Completed source sessions",
            pending_source: "Awaiting source start at snapshot",
            completed_energy_wh: "Completed energy (Wh)",
            observed_busy_seconds: "Observed EVSE busy seconds",
            possible_evse_seconds: "Current EVSE window seconds",
            status_known_seconds: "Fresh status evidence seconds",
            status_unknown_seconds: "Unknown connector seconds",
            reported_fault_seconds: "Reported fault seconds",
            reported_non_fault_unavailable_seconds: "Reported unavailable seconds without a fault",
            reported_downtime_seconds: "Reported fault or unavailable seconds",
            other_known_status_seconds: "Other known status seconds (not verified uptime)",
            maximum_session_interval_average_w:
                "Maximum observed session interval average (W)",
            maximum_observed_site_interval_average_w:
                "Maximum sum of observed interval averages (W), not grid peak",
            demand_observed_seconds: "Seconds with usable demand intervals",
            demand_ambiguous_evse_seconds: "Excluded overlapping EVSE seconds",
            excluded_sessions: "Sessions requiring review",
        };
        async function load() {
            if (!current() || document.hidden) return;
            const own = ++version;
            request?.abort();
            request = new AbortController();
            const filters = Object.fromEntries(
                Object.entries(fields)
                    .filter(([, v]) => v.value)
                    .map(([k, v]) => [k, v.value]),
            );
            submit.disabled = true;
            content.replaceChildren(ui("p", "Loading…"));
            try {
                const data = await api(
                    path + "?" + new URLSearchParams(filters),
                    "GET",
                    undefined,
                    request.signal,
                );
                if (!current() || version !== own || document.hidden) return;
                if (
                    data.company_id !== company.id ||
                    data.evidence !== "SIMULATED_SOURCE" ||
                    data.physical_uptime_verified !== false ||
                    data.physical_site_demand_verified !== false ||
                    data.billing_authority !== false ||
                    typeof data.financial_visible !== "boolean" ||
                    data.from !== filters.from || data.to !== filters.to ||
                    !Number.isSafeInteger(data.window_seconds) ||
                    data.window_seconds < 1 || data.window_seconds > 31 * 86400 ||
                    !Array.isArray(data.sites) || data.sites.length > 500 ||
                    !Array.isArray(data.invoice_facts)
                )
                    throw Error("Unexpected analytics authority.");
                const expectedSite = filters.site_id === undefined ? null : Number(filters.site_id);
                if (expectedSite !== null &&
                    (!Number.isSafeInteger(expectedSite) || expectedSite < 1 || data.sites.length !== 1))
                    throw Error("Unexpected analytics authority.");
                const siteIds = new Set();
                content.replaceChildren(
                    raw("p", data.from + " — " + data.to + " UTC"),
                    raw("p", data.as_of),
                    ui("p", "Demand interval scope"),
                );
                const links = document.createElement("nav");
                for (const [kind, title] of [
                    ["export", "Download report CSV"],
                    ["pdf", "Download report PDF"],
                ]) {
                    const link = ui("a", title);
                    const query = {
                        ...filters,
                        ...(kind === "pdf"
                            ? {
                                  locale:
                                      document.documentElement.lang === "ar"
                                          ? "ar"
                                          : "en",
                              }
                            : {}),
                    };
                    link.href =
                        "/api/" +
                        path +
                        "/" +
                        kind +
                        "?" +
                        new URLSearchParams(query);
                    link.onclick = (event) => {
                        if (!current() || version !== own || !link.isConnected || document.hidden) {
                            event.preventDefault();
                            return;
                        }
                        if (kind === "pdf")
                            link.href =
                                "/api/" +
                                path +
                                "/pdf?" +
                                new URLSearchParams({
                                    ...filters,
                                    locale:
                                        document.documentElement.lang === "ar"
                                            ? "ar"
                                            : "en",
                                });
                    };
                    link.rel = "noopener";
                    link.download =
                        "charging-operations." +
                        (kind === "pdf" ? "pdf" : "csv");
                    links.append(link);
                }
                content.append(links);
                for (const row of data.sites) {
                    if (!row || typeof row.name !== "string" ||
                        !Number.isSafeInteger(row.site_id) || row.site_id < 1 ||
                        siteIds.has(row.site_id) || (expectedSite !== null && row.site_id !== expectedSite))
                        throw Error("Unexpected analytics authority.");
                    siteIds.add(row.site_id);
                    if (!Number.isSafeInteger(row.mapped_connectors) || row.mapped_connectors < 0 || row.mapped_connectors > 1000 ||
                        !Number.isSafeInteger(row.mapped_evses) || row.mapped_evses < 0 || row.mapped_evses > 500 ||
                        row.possible_connector_seconds !== row.mapped_connectors * data.window_seconds ||
                        row.possible_evse_seconds !== row.mapped_evses * data.window_seconds ||
                        row.observed_busy_seconds > row.possible_evse_seconds ||
                        row.demand_observed_seconds > data.window_seconds ||
                        (row.maximum_observed_site_interval_average_w === null && row.demand_observed_seconds !== 0))
                        throw Error("Inconsistent source coverage.");
                    const unavailableSeconds = Object.hasOwn(row, "reported_non_fault_unavailable_seconds")
                        ? row.reported_non_fault_unavailable_seconds
                        : 0;
                    if (row.reported_downtime_seconds !== row.reported_fault_seconds + unavailableSeconds ||
                        row.other_known_status_seconds + row.reported_downtime_seconds !== row.status_known_seconds ||
                        row.status_known_seconds + row.status_unknown_seconds !== row.possible_connector_seconds)
                        throw Error("Inconsistent source coverage.");
                    if (Object.hasOwn(row, "reported_non_fault_unavailable_seconds") &&
                        (!Number.isSafeInteger(row.status_known_seconds) ||
                            !Number.isSafeInteger(row.reported_fault_seconds) ||
                            !Number.isSafeInteger(row.reported_non_fault_unavailable_seconds) ||
                            row.reported_non_fault_unavailable_seconds < 0 ||
                            row.reported_non_fault_unavailable_seconds >
                                row.status_known_seconds - row.reported_fault_seconds))
                        throw Error("Inconsistent source coverage.");
                    const card = document.createElement("article");
                    card.append(raw("h4", row.name + " · #" + row.site_id));
                    for (const [key, title] of Object.entries(metrics)) {
                        const unknown =
                            (key === "maximum_observed_site_interval_average_w" &&
                                row[key] === null) ||
                            (key === "reported_non_fault_unavailable_seconds" &&
                                !Object.hasOwn(row, key));
                        if (!unknown && (!Number.isSafeInteger(row[key]) || row[key] < 0))
                            throw Error("Inexact source metric.");
                        card.append(
                            ui("p", "Operational metric: {label} — {value}", {
                                label: { translate: title },
                                value: unknown ? { translate: "Unknown" } : row[key],
                            }),
                        );
                    }
                    content.append(card);
                }
                if (data.feedback_groups !== undefined) {
                    if (
                        data.feedback_physical_charging_verified !== false ||
                        data.feedback_scope !==
                            "currently_published_revisions_created_in_window" ||
                        !Array.isArray(data.feedback_groups)
                    )
                        throw Error("Unknown feedback report contract.");
                    content.append(
                        ui("h4", "Moderated charging feedback"),
                        ui("p", "Feedback report window"),
                    );
                    for (const row of data.feedback_groups) {
                        if (
                            !data.sites.some(
                                (s) => s.site_id === row.site_id,
                            ) ||
                            ![
                                "SIMULATED_SOURCE_OBSERVED",
                                "SIMULATED_APP_ONLY",
                            ].includes(row.evidence) ||
                            !Number.isSafeInteger(row.ratings) ||
                            row.ratings < 1 ||
                            !Number.isSafeInteger(row.rating_sum) ||
                            row.rating_sum < row.ratings ||
                            row.rating_sum > row.ratings * 5
                        )
                            throw Error("Invalid feedback metric.");
                        content.append(
                            ui(
                                "p",
                                row.evidence === "SIMULATED_SOURCE_OBSERVED"
                                    ? "Observed simulator feedback"
                                    : "App-only simulator feedback",
                            ),
                        );
                        content.append(
                            ui(
                                "p",
                                "Feedback totals: {count} ratings · {sum} points · site {site}",
                                {
                                    count: row.ratings,
                                    sum: row.rating_sum,
                                    site: row.site_id,
                                },
                            ),
                        );
                    }
                    if (!data.feedback_groups.length)
                        content.append(
                            ui("p", "No approved feedback in report window"),
                        );
                }
                if (data.financial_visible)
                    content.append(
                        ui("h4", "Invoice references, not cash or settlements"),
                    );
                const invoiceGroups = new Set();
                for (const row of data.invoice_facts) {
                    if (
                        !data.financial_visible ||
                        !row || typeof row.currency !== "string" ||
                        !Number.isSafeInteger(row.invoices) || row.invoices < 1 ||
                        !Number.isSafeInteger(row.invoiced_minor) || row.invoiced_minor < 0 ||
                        row.vendor_allocated_minor < 0 ||
                        !Number.isSafeInteger(row.vendor_allocated_minor) ||
                        !Number.isInteger(row.minor_units) ||
                        row.minor_units < 0 ||
                        row.minor_units > 3 ||
                        !/^[A-Z]{3}$/.test(row.currency) ||
                        row.evidence !== "SIMULATED"
                    )
                        throw Error("Invalid invoice fact.");
                    const group = row.currency + ":" + row.minor_units;
                    if (invoiceGroups.has(group)) throw Error("Duplicate invoice group.");
                    invoiceGroups.add(group);
                    content.append(ui("p", "Invoiced amount"));
                    content.append(
                        raw(
                            "p",
                            row.currency +
                                " " +
                                EvMoney.format(
                                    row.invoiced_minor,
                                    row.minor_units,
                                ) +
                                " · " +
                                row.evidence,
                        ),
                    );
                    content.append(
                        ui("p", "Vendor allocated amount"),
                        raw(
                            "p",
                            row.currency +
                                " " +
                                EvMoney.format(
                                    row.vendor_allocated_minor,
                                    row.minor_units,
                                ),
                        ),
                    );
                }
            } catch (error) {
                if (current() && version === own) {
                    content.replaceChildren(
                        ui(
                            "p",
                            "Operational report unavailable. Apply filters to retry.",
                        ),
                    );
                    if (error.name !== "AbortError") notice(error);
                }
            } finally {
                if (current() && version === own) submit.disabled = false;
            }
        }
        // A report and both downloads belong to the submitted filters only.
        const invalidate = () => {
            version++;
            request?.abort();
            request = undefined;
            content.replaceChildren();
            submit.disabled = false;
        };
        // Draft edits keep completed results bound to their applied filters.
        // A pending refresh has no completed snapshot to preserve.
        const cancelPending = () => {
            if (submit.disabled) invalidate();
        };
        form.addEventListener("input", cancelPending);
        form.addEventListener("change", cancelPending);
        form.addEventListener("reset", invalidate);
        const visibility = () => {
            if (document.hidden) invalidate();
        };
        document.addEventListener("visibilitychange", visibility);
        window.addEventListener("pagehide", invalidate);
        const observer = new MutationObserver(() => {
            if (!current()) {
                observer.disconnect();
                document.removeEventListener("visibilitychange", visibility);
                window.removeEventListener("pagehide", invalidate);
                invalidate();
            }
        });
        // A company switch can detach an ancestor without mutating parent.
        for (let node = pane.parentNode; node; node = node.parentNode)
            observer.observe(node, { childList: true });
        form.onsubmit = (event) => {
            event.preventDefault();
            load();
        };
        await load();
    }

    async function diagnosticFiles(
        company,
        charger,
        parent,
        epoch,
        page = 1,
        pending = null,
        repairOrder = null,
    ) {
        if (!valid(epoch)) return;
        const sourceHost = parent.closest(
            "[data-source-diagnostics]",
        )?.parentElement;
        if (sourceHost && sourceHost !== parent)
            return diagnosticFiles(
                company,
                charger,
                sourceHost,
                epoch,
                page,
                pending,
                repairOrder,
            );
        parent.querySelector("[data-diagnostic-files]")?.remove();
        parent.querySelector("[data-source-diagnostics]")?.remove();
        parent.querySelector("[data-configuration-reads]")?.remove();
        const pane = document.createElement("section");
        pane.dataset.diagnosticFiles = "";
        parent.append(pane);
        const current = () => valid(epoch) && pane.isConnected;
        const path =
            base +
            `companies/${company.id}/chargers/${charger.id}/diagnostic-logs`;
        pane.append(
            ui("h3", "Diagnostic files"),
            ui("p", "Diagnostic files privacy notice"),
        );
        let sending = false;
        const refresh = button(pane, "Refresh diagnostic history", () => {
            if (!current() || document.hidden || sending) return;
            return diagnosticFiles(
                company,
                charger,
                parent,
                epoch,
                page,
                pending,
                repairOrder,
            );
        });
        const history = document.createElement("section");
        pane.append(history);
        const reads = new AbortController();
        let invalidated = false;
        const historyCurrent = () => !invalidated && !document.hidden && current();
        const invalidateHistory = () => {
            if (invalidated) return;
            invalidated = true;
            observer.disconnect();
            reads.abort();
            history.replaceChildren();
        };
        const observer = new MutationObserver(() => {
            if (!current()) invalidateHistory();
        });
        const hidden = () => {
            if (document.hidden) invalidateHistory();
        };
        controller.signal.addEventListener("abort", invalidateHistory, {
            once: true,
            signal: reads.signal,
        });
        const lifecycle = { signal: reads.signal };
        document.addEventListener("visibilitychange", hidden, lifecycle);
        window.addEventListener("pagehide", invalidateHistory, lifecycle);
        // Replacing the workspace can detach the pane without mutating its parent.
        for (let node = pane.parentNode; node; node = node.parentNode)
            observer.observe(node, { childList: true });
        async function send(intent) {
            if (!historyCurrent() || sending) return;
            sending = true;
            pending = intent;
            pane.querySelectorAll("button").forEach((b) => (b.disabled = true));
            try {
                await api(path, "POST", intent);
                if (historyCurrent())
                    await diagnosticFiles(
                        company,
                        charger,
                        parent,
                        epoch,
                        page,
                        null,
                        repairOrder,
                    );
            } catch (error) {
                if (historyCurrent()) {
                    notice(error);
                    await diagnosticFiles(
                        company,
                        charger,
                        parent,
                        epoch,
                        page,
                        pending,
                        repairOrder,
                    );
                }
            } finally {
                sending = false;
                if (current()) refresh.disabled = false;
            }
        }
        async function changeDiagnosticHistory(method, suffix, body) {
            if (!historyCurrent() || sending) return;
            sending = true;
            const buttons = pane.querySelectorAll("button:not([disabled])");
            buttons.forEach((button) => (button.disabled = true));
            try {
                await api(path + suffix, method, body);
                if (historyCurrent())
                    await diagnosticFiles(
                        company,
                        charger,
                        parent,
                        epoch,
                        page,
                        pending,
                        repairOrder,
                    );
            } catch (error) {
                if (historyCurrent()) notice(error);
            } finally {
                sending = false;
                if (current()) buttons.forEach((button) => (button.disabled = false));
            }
        }
        function downloadable(row) {
            return row.can_download === true &&
                Number.isSafeInteger(row.file_size) &&
                row.file_size >= 1 &&
                row.file_size <= 524288 &&
                typeof row.file_sha256 === "string" &&
                /^[a-f0-9]{64}$/.test(row.file_sha256);
        }
        async function download(row) {
            if (!historyCurrent() || !downloadable(row)) return;
            const response = await fetch(
                "/api/" + path + "/" + row.id + "/download",
                {
                    credentials: "same-origin",
                    redirect: "error",
                    signal: reads.signal,
                },
            );
            if (!historyCurrent()) return;
            if ([401, 419].includes(response.status)) {
                expired();
                return;
            }
            if (
                !response.ok ||
                response.headers.get("content-type")?.split(";")[0] !==
                    "application/octet-stream"
            )
                throw Error("Private diagnostic download unavailable.");
            const encoding = response.headers.get("content-encoding");
            const length = response.headers.get("content-length");
            if (!response.body || ((!encoding || encoding.toLowerCase() === "identity") &&
                length !== null && length !== String(row.file_size))) {
                await response.body?.cancel();
                throw Error("Diagnostic integrity mismatch.");
            }
            const reader = response.body.getReader(),
                parts = [];
            let size = 0;
            try {
                while (true) {
                    const item = await reader.read();
                    if (item.done) break;
                    size += item.value.length;
                    if (size > row.file_size)
                        throw Error("Diagnostic file exceeds limit.");
                    parts.push(item.value);
                }
            } finally {
                try {
                    await reader.cancel();
                } catch {
                    // A failed stream may reject cancellation as well.
                } finally {
                    reader.releaseLock();
                }
            }
            if (!historyCurrent()) return;
            const bytes = new Uint8Array(size);
            let offset = 0;
            for (const part of parts) {
                bytes.set(part, offset);
                offset += part.length;
            }
            const hash = [
                ...new Uint8Array(await crypto.subtle.digest("SHA-256", bytes)),
            ]
                .map((x) => x.toString(16).padStart(2, "0"))
                .join("");
            if (!historyCurrent()) return;
            if (size !== row.file_size || hash !== row.file_sha256)
                throw Error("Diagnostic integrity mismatch.");
            const url = URL.createObjectURL(
                new Blob([bytes], { type: "application/octet-stream" }),
            );
            downloads.add(url);
            const link = document.createElement("a");
            link.href = url;
            link.download = "charger-log-" + row.id + ".bin";
            document.body.append(link);
            link.click();
            link.remove();
            setTimeout(() => {
                URL.revokeObjectURL(url);
                downloads.delete(url);
            }, 1000);
        }
        try {
            if (!historyCurrent()) return;
            const result = await api(
                path +
                    "?" +
                    new URLSearchParams({
                        page: String(page),
                        ...(repairOrder
                            ? { repair_order_id: String(repairOrder) }
                            : {}),
                    }),
                "GET",
                undefined,
                reads.signal,
            );
            if (!historyCurrent()) return;
            if (
                !result ||
                typeof result.can_request !== "boolean" ||
                typeof result.can_manage !== "boolean" ||
                !["SIMULATED_SOURCE", "AUTHENTICATED_SOURCE"].includes(
                    result.evidence,
                ) ||
                result.maximum_file_bytes !== 524288 ||
                result.charging_capacity_changed !== false ||
                !Array.isArray(result.data) ||
                result.current_page !== page ||
                !Number.isSafeInteger(result.last_page) ||
                result.last_page < page ||
                !Number.isSafeInteger(result.total) ||
                result.total < result.data.length ||
                result.data.length > 25
            )
                throw Error("Unexpected diagnostic capability.");
            // Reject an inconsistent page before mounting any receipt or
            // action, even when its earlier rows are individually valid.
            if (result.data.some((row) =>
                !row ||
                !Number.isSafeInteger(row.id) ||
                row.id <= 0 ||
                (repairOrder !== null && row.repair_order_id !== repairOrder) ||
                !["1.6", "2.0.1"].includes(row.protocol) ||
                row.evidence !== result.evidence ||
                row.physical_device_verified !== false ||
                typeof row.can_download !== "boolean"
            ) || new Set(result.data.map((row) => row.id)).size !== result.data.length)
                throw Error("Unexpected diagnostic receipt.");
            history.append(
                ui(
                    "p",
                    result.evidence === "AUTHENTICATED_SOURCE"
                        ? "Registered diagnostic source"
                        : "Simulated diagnostic source",
                ),
            );
            if (pending) {
                history.append(
                    ui(
                        "p",
                        "Diagnostic request outcome unknown. Review history or resolve the original identity. No automatic redispatch.",
                    ),
                );
                if (result.can_request)
                    button(history, "Resolve diagnostic request", () =>
                        send(pending),
                    );
                button(
                    history,
                    "Clear pending form after reviewing history",
                    () => {
                        if (!historyCurrent() || sending) return;
                        return diagnosticFiles(
                            company,
                            charger,
                            parent,
                            epoch,
                            page,
                            null,
                            repairOrder,
                        );
                    },
                );
            } else if (result.can_request) {
                form(
                    history,
                    "Request diagnostic file",
                    [
                        {
                            name: "reason",
                            label: "Diagnostic reason",
                            max: 500,
                        },
                        ...(repairOrder === null ? [{
                            name: "repair_order_id",
                            label: "Repair work order (optional)",
                            type: "number",
                            optional: true,
                        }] : []),
                    ],
                    async (values) => {
                        if (values.reason.trim().length < 10) return;
                        await send({
                            request_key: crypto.randomUUID(),
                            reason: values.reason.trim(),
                            ...(repairOrder !== null
                                ? { repair_order_id: repairOrder }
                                : values.repair_order_id
                                  ? { repair_order_id: Number(values.repair_order_id) }
                                  : {}),
                        });
                    },
                );
            }
            const states = {
                requested: "Diagnostic request recorded",
                dispatching: "Diagnostic delivery pending",
                transport_submitted: "Diagnostic source transport submitted",
                outcome_unknown: "Diagnostic delivery unknown",
                not_dispatched: "Diagnostic not dispatched",
                device_rejected: "Diagnostic device rejected",
            };
            const failureLabels = {
                source_preflight: "Source identity or connection requires review",
                service_credentials: "Service credentials require review",
                source_recheck: "Source changed before dispatch; inspect registration and connection",
                local_consent: "Current local authorization or request requires review",
                transport_unconfirmed: "Transport outcome unconfirmed; inspect the original request before any new request",
            };
            const statusLabels = {
                Uploading: "Diagnostic device uploading",
                Uploaded: "Diagnostic source uploaded",
                UploadFailed: "Diagnostic source upload failed",
                UploadFailure: "Diagnostic source upload failed",
                BadMessage: "Diagnostic source upload failed",
                NotSupportedOperation: "Diagnostic source upload failed",
                PermissionDenied: "Diagnostic source upload failed",
                legacy_status_unattributed:
                    "Legacy diagnostic status is unattributed",
            };
            function diagnosticClock(field, value) {
                const clock = eventClock(value);
                clock.dataset.diagnosticClock = field;
                return clock;
            }
            for (const row of result.data) {
                const card = document.createElement("article");
                card.dataset.diagnosticReceipt = row.id;
                card.append(
                    raw("h4", "#" + row.id + " · OCPP " + row.protocol),
                    ui(
                        "p",
                        states[row.dispatch_state] ||
                            "Diagnostic source review required",
                    ),
                    ui("p", "Diagnostic upload expires"),
                    diagnosticClock("expires_at", row.expires_at),
                );
                if (Object.hasOwn(failureLabels, row.dispatch_failure_stage)) {
                    card.append(ui("p", failureLabels[row.dispatch_failure_stage]));
                }
                if (row.repair_order_id)
                    card.append(
                        ui("p", "Repair work order #{id}", {
                            id: row.repair_order_id,
                        }),
                    );
                if (row.expired)
                    card.append(ui("p", "Diagnostic upload expired"));
                if (row.cancelled_at)
                    card.append(
                        ui(
                            "p",
                            "Diagnostic upload revoked and content removed",
                        ),
                    );
                if (row.accepted_at)
                    card.append(
                        ui("p", "Canonical diagnostic acceptance observed"),
                    );
                if (statusLabels[row.device_status])
                    card.append(ui("p", statusLabels[row.device_status]));
                if (row.file_received_at)
                    card.append(
                        ui("p", "Diagnostic file received"),
                        diagnosticClock("file_received_at", row.file_received_at),
                        ui("p", "Diagnostic file retention expires"),
                        diagnosticClock("file_expires_at", row.file_expires_at),
                        raw("p", row.file_size + " B"),
                        raw("p", row.file_sha256),
                    );
                if (downloadable(row)) {
                    const status = document.createElement("p");
                    status.setAttribute("role", "status");
                    button(card, "Download private diagnostic file", async () => {
                        if (!historyCurrent()) return;
                        status.replaceChildren(ui("span", "Downloading private diagnostic file…"));
                        try {
                            await download(row);
                            if (historyCurrent()) status.replaceChildren();
                        } catch (error) {
                            if (!historyCurrent()) return;
                            status.replaceChildren();
                            if (error.name !== "AbortError")
                                status.append(ui("span", "Private diagnostic download failed. Try again or refresh diagnostic history."));
                        }
                    });
                    card.append(status);
                }
                if (!row.cancelled_at)
                    button(card, "Inspect diagnostic source", () =>
                        changeDiagnosticHistory("POST", "/" + row.id + "/observe", {}),
                    );
                if (result.can_manage && !row.cancelled_at)
                    button(
                        card,
                        "Revoke diagnostic upload and remove file",
                        () => {
                            if (!historyCurrent() || sending) return;
                            if (!confirm(
                                document.documentElement.lang === "ar"
                                    ? "إلغاء صلاحية الرفع وحذف الملف المخزن؟ قد يستكمل الجهاز طلبه الأصلي؛ لا يُرسل أمر إلغاء للجهاز."
                                    : "Revoke upload and remove the stored file? The device may finish its original request; no device cancel is sent.",
                            )) return;
                            return changeDiagnosticHistory("DELETE", "/" + row.id);
                        },
                    );
                history.append(card);
            }
            pager(history, result, (target) => {
                if (!historyCurrent() || sending) return;
                return diagnosticFiles(
                    company,
                    charger,
                    parent,
                    epoch,
                    target,
                    pending,
                    repairOrder,
                );
            });
        } catch (error) {
            if (historyCurrent()) notice(error);
        }
    }

    async function repairOrders(
        company,
        charger,
        parent,
        epoch,
        page = 1,
        pending = null,
        selectedAlert = null,
    ) {
        if (!valid(epoch)) return;
        parent.querySelector("[data-repair-orders]")?.remove();
        const pane = document.createElement("section");
        pane.dataset.repairOrders = "";
        parent.append(pane);
        const current = () => valid(epoch) && pane.isConnected;
        const histories = new Map();
        const historyLifetime = new AbortController();
        let historyEpoch = 0;
        const retireHistories = () => {
            historyEpoch++;
            for (const [history, opener] of histories) {
                history.replaceChildren();
                opener.disabled = false;
            }
        };
        controller.signal.addEventListener("abort", () => historyLifetime.abort(), {
            once: true,
            signal: historyLifetime.signal,
        });
        document.addEventListener("visibilitychange", () => {
            if (document.hidden) retireHistories();
        }, { signal: historyLifetime.signal });
        window.addEventListener("pagehide", retireHistories, { signal: historyLifetime.signal });
        const historyObserver = new MutationObserver(() => {
            if (!current()) historyLifetime.abort();
        });
        historyObserver.observe(root, { childList: true, subtree: true });
        historyLifetime.signal.addEventListener("abort", () => {
            historyObserver.disconnect();
            retireHistories();
        }, { once: true });
        const path =
            base +
            `companies/${company.id}/chargers/${charger.id}/repair-orders`;
        pane.append(
            ui("h3", "Repair work orders"),
            ui(
                "p",
                "Repair documentation does not release charging capacity or verify physical repair.",
            ),
        );
        button(pane, "Refresh", () =>
            repairOrders(company, charger, parent, epoch, page, pending),
        );
        async function send(intent) {
            if (!current()) return;
            pending = intent;
            pane.querySelectorAll("button").forEach(
                (button) => (button.disabled = true),
            );
            try {
                await api(path, "POST", intent);
                if (current()) {
                    await repairOrders(company, charger, parent, epoch, page);
                    const faults = parent.querySelector("[data-fault-alerts]");
                    if (faults?.dataset.alertPage)
                        await run(() =>
                            faultAlerts(company, charger, faults, epoch, Number(faults.dataset.alertPage)),
                        );
                }
            } catch (error) {
                if (current()) {
                    notice(error);
                    await repairOrders(
                        company,
                        charger,
                        parent,
                        epoch,
                        page,
                        pending,
                    );
                }
            }
        }
        function action(parent, label, alert, version, state) {
            button(parent, label, async () => {
                const note = window.prompt(
                    document.documentElement.lang === "ar"
                        ? "ملاحظة الإصلاح (10 أحرف على الأقل)"
                        : "Repair note (at least 10 characters)",
                );
                if (!current() || !note || note.trim().length < 10) return;
                await send({
                    request_key: crypto.randomUUID(),
                    alert_id: alert,
                    expected_version: version,
                    state,
                    note: note.trim(),
                });
            });
        }
        try {
            const data = await api(`${path}?page=${page}`);
            if (!current()) return;
            if (
                data.commands_sent !== false ||
                data.capacity_changed !== false ||
                data.physical_repair_verified !== false ||
                typeof data.can_manage !== "boolean"
            )
                throw Error("Unexpected repair capability.");
            if (pending) {
                pane.append(
                    ui(
                        "p",
                        "Repair update uncertain. Resolve the original request before another update.",
                    ),
                );
                if (data.can_manage)
                    button(pane, "Resolve original repair update", () =>
                        send(pending),
                    );
                button(
                    pane,
                    "Clear pending form after reviewing repair history",
                    () => repairOrders(company, charger, parent, epoch, page),
                );
            } else if (data.can_manage) {
                // The source alert id is selected from the scoped paginated fault list.
                const form = document.createElement("form");
                const label = ui("label", "Fault alert number");
                const field = document.createElement("input");
                field.type = "number";
                field.min = "1";
                field.step = "1";
                field.required = true;
                field.name = "repair_alert";
                field.value = selectedAlert ? String(selectedAlert) : "";
                label.append(field);
                form.append(label);
                const submit = ui("button", "Open repair work order");
                submit.type = "submit";
                form.append(submit);
                form.onsubmit = async (event) => {
                    event.preventDefault();
                    submit.disabled = true;
                    try {
                        await actionCreate(Number(field.value));
                    } finally {
                        if (current()) submit.disabled = false;
                    }
                };
                async function actionCreate(alert) {
                    const note = window.prompt(
                        document.documentElement.lang === "ar"
                            ? "ملاحظة الإصلاح (10 أحرف على الأقل)"
                            : "Repair note (at least 10 characters)",
                    );
                    if (
                        !current() ||
                        !Number.isSafeInteger(alert) ||
                        alert < 1 ||
                        !note ||
                        note.trim().length < 10
                    )
                        return;
                    await send({
                        request_key: crypto.randomUUID(),
                        alert_id: alert,
                        expected_version: 0,
                        state: "open",
                        note: note.trim(),
                    });
                }
                pane.append(form);
            }
            const states = {
                open: "Repair open",
                in_progress: "Repair in progress",
                review: "Repair awaiting review",
                closed: "Repair review closed",
            };
            for (const row of data.data) {
                const card = document.createElement("article");
                card.dataset.repairOrderId = String(row.id);
                card.append(
                    raw("h4", `#${row.id} · ${row.alert_id}`),
                    ui("p", states[row.state] || "Repair state unavailable"),
                    eventClock(row.updated_at),
                );
                card.append(
                    ui(
                        "p",
                        row.recovery_observation_id
                            ? "Source recovery observed"
                            : "Source recovery not observed",
                    ),
                );
                const history = document.createElement("section");
                history.setAttribute("aria-live", "polite");
                history.tabIndex = -1;
                window.EvLocale.attribute(history, "aria-label", "Repair history");
                // Keep focus on the stable region before the action disables
                // and replaces the focused pagination or retry button.
                history.addEventListener("click", (event) => {
                    const control = event.target instanceof Element && event.target.closest("button");
                    if (control && control === document.activeElement) {
                        history.focus();
                    }
                }, true);
                let historyRequest = 0;
                function showHistoryUnavailable(page) {
                    history.replaceChildren(ui("p", "Section data unavailable. Refresh to retry."));
                    button(history, "Refresh section", () => loadHistory(page));
                }
                async function loadHistory(page = 1) {
                    if (document.hidden || !current()) return;
                    const view = historyEpoch;
                    const request = ++historyRequest;
                    const currentHistory = () => !document.hidden && current() &&
                        view === historyEpoch && request === historyRequest;
                    const pagination = history.querySelector(":scope > .pagination");
                    const loading = ui("p", "Loading…");
                    history.replaceChildren(loading);
                    if (pagination) history.append(pagination);
                    let events;
                    try {
                        events = await api(`${path}/${row.id}/history?page=${page}`);
                    } catch (error) {
                        if (!currentHistory()) return;
                        if (error.name === "AbortError") {
                            history.replaceChildren();
                            return;
                        }
                        if ([401, 419].includes(error.status)) {
                            history.replaceChildren();
                            expired();
                            return;
                        }
                        showHistoryUnavailable(page);
                        return;
                    }
                    if (!currentHistory()) return;
                    if (!Array.isArray(events?.data) || events.current_page !== page ||
                        !Number.isSafeInteger(events.last_page) || events.last_page < page ||
                        !Number.isSafeInteger(events.total) || events.total < events.data.length ||
                        events.data.length > 25 || events.data.some(item =>
                            typeof item?.state !== "string" || typeof item.note !== "string")) {
                        showHistoryUnavailable(page);
                        return;
                    }
                    history.replaceChildren();
                    if (!events.data.length) history.append(ui("p", "No records."));
                    for (const item of events.data) {
                        history.append(
                            ui(
                                "p",
                                states[item.state] ||
                                    "Repair state unavailable",
                            ),
                            raw("p", item.note),
                            eventClock(item.created_at),
                        );
                        if (item.state !== "closed") continue;
                        const receipt = item.closure_evidence;
                        const labels = [
                            ["fault", "Fault #{id}"],
                            ["recovery", "Recovery #{id}"],
                            ["latest", "Latest observation #{id}"],
                        ];
                        const sourceObservation = (row) => {
                            const id = row?.source_event_id;
                            const occurredAt = window.EvStationTime.serverEventOrder(row?.occurred_at);
                            return Number.isInteger(id) && id > 0 && id <= 2147483647 && occurredAt !== null
                                ? { id, occurredAt }
                                : null;
                        };
                        const fault = sourceObservation(receipt?.fault);
                        const recovery = sourceObservation(receipt?.recovery);
                        const latest = sourceObservation(receipt?.latest);
                        const reviewedAt = window.EvStationTime.serverEventOrder(receipt?.reviewed_at);
                        const complete =
                            receipt?.status === "source_recovery_recorded" &&
                            receipt.physical_repair_verified === false &&
                            fault && recovery && latest && reviewedAt !== null &&
                            fault.id < recovery.id && recovery.id <= latest.id &&
                            fault.occurredAt < recovery.occurredAt &&
                            recovery.occurredAt <= latest.occurredAt &&
                            latest.occurredAt <= reviewedAt &&
                            reviewedAt - latest.occurredAt < 300_000_000n &&
                            (recovery.id !== latest.id || recovery.occurredAt === latest.occurredAt);
                        if (!complete) {
                            history.append(
                                ui("p", "Closure evidence requires review"),
                            );
                            continue;
                        }
                        history.append(
                            ui("p", "Historical source recovery recorded"),
                            eventClock(receipt.reviewed_at),
                        );
                        for (const [key, label] of labels) {
                            const row = receipt[key];
                            const clock = eventClock(row.occurred_at);
                            clock.dataset.repairEvidenceClock = key;
                            clock.dataset.sourceEventId = row.source_event_id;
                            history.append(ui("p", label, { id: row.source_event_id }), clock);
                        }
                        history.append(
                            ui("p", "Physical repair not verified"),
                        );
                    }
                    pager(history, events, loadHistory);
                }
                button(card, "Diagnostic files", () =>
                    diagnosticFiles(
                        company,
                        charger,
                        parent,
                        epoch,
                        1,
                        null,
                        row.id,
                    ),
                );
                const opener = ui("button", "Repair history");
                opener.type = "button";
                opener.onclick = async () => {
                    if (!current() || document.hidden || opener.disabled) return;
                    const view = historyEpoch;
                    opener.disabled = true;
                    try {
                        await run(() => loadHistory());
                    } finally {
                        if (current() && view === historyEpoch) opener.disabled = false;
                    }
                };
                histories.set(history, opener);
                card.append(opener, history);
                if (data.can_manage && !pending) {
                    const transitions = {
                        open: [["Begin repair", "in_progress"]],
                        in_progress: [
                            ["Submit repair review", "review"],
                            ["Reopen repair", "open"],
                        ],
                        review: [
                            ["Continue repair", "in_progress"],
                            ...(row.recovery_observation_id
                                ? [["Close repair review", "closed"]]
                                : []),
                        ],
                        closed: [["Reopen repair", "open"]],
                    };
                    for (const [title, state] of transitions[row.state] || [])
                        action(card, title, row.alert_id, row.version, state);
                }
                pane.append(card);
            }
            pager(pane, data, (target) =>
                repairOrders(company, charger, parent, epoch, target, pending),
            );
        } catch (error) {
            if (current()) notice(error);
        }
    }

    async function diagnostics(company, charger, parent, epoch, before = null) {
        if (!valid(epoch)) return;
        parent.querySelector("[data-source-diagnostics]")?.remove();
        parent.querySelector("[data-configuration-reads]")?.remove();
        const pane = document.createElement("section");
        pane.dataset.sourceDiagnostics = "";
        const direct = charger.source === "direct_unverified";
        parent.append(pane);
        pane.append(
            ui("h3", direct ? "Registered direct source inspection" : "Source diagnostics"),
            ui("p", direct ? "Registered source observations only; local mapping, physical availability and control are not verified." : "Source diagnostics disclaimer"),
        );
        button(pane, "Refresh", () =>
            diagnostics(company, charger, parent, epoch),
        );
        // Explicit GET only: no poll, charger command or implied physical
        // availability. Private results belong to the captured actor.
        const liveViewer = actor();
        button(pane, "Read live connector source", async () => {
            if (!valid(epoch) || actor() !== liveViewer ||
                document.hidden || !pane.isConnected) return;
            pane.querySelector("[data-live-connector-snapshot]")?.remove();
            const live = document.createElement("section");
            live.dataset.liveConnectorSnapshot = "";
            pane.append(live);
            live.append(ui("p", direct ? "Checking registered direct source…" : "Checking authenticated local connector source…"));
            let invalidated = false;
            const current = () => !invalidated && valid(epoch) && actor() === liveViewer &&
                !document.hidden && live.isConnected;
            // A former live observation is not a persisted permission or
            // current state when the browser leaves the foreground.
            document.addEventListener("visibilitychange", () => {
                if (document.hidden) {
                    invalidated = true;
                    if (live.isConnected) live.replaceChildren();
                }
            }, { signal: controller?.signal });
            try {
                const result = await api(
                    base + `companies/${company.id}/chargers/${charger.id}/live-connectors`,
                    "GET", undefined, controller?.signal,
                );
                if (!current()) return;
                const statuses = [
                    "Available", "Occupied", "Preparing", "Charging",
                    "SuspendedEV", "SuspendedEVSE", "Finishing",
                    "Reserved", "Unavailable", "Faulted",
                ];
                if (!result || result.company_id !== company.id ||
                    result.charger_id !== charger.id ||
                    result.protocol !== charger.ocpp_protocol ||
                    result.evidence !== (direct ? "REGISTERED_DIRECT_SOURCE" : "SIMULATED_CSMS_SOURCE") ||
                    result.physical_availability_verified !== false ||
                    result.remote_control_authorized !== false ||
                    result.commands_sent !== false ||
                    result.source_identity_rechecked !== true ||
                    typeof result.source_topology_matches_local !== "boolean" ||
                    (direct && (result.source_topology_matches_local !== false ||
                        result.local_mapping_verified !== false ||
                        typeof result.source_topology_complete !== "boolean" ||
                        typeof result.source_online !== "boolean")) ||
                    !Array.isArray(result.connectors) ||
                    (!direct && result.connectors.length < 1) || result.connectors.length > 100 ||
                    (direct && result.source_topology_complete && result.connectors.length === 0)) {
                    throw Error("Unexpected live connector source contract.");
                }
                const targets = new Set();
                for (const row of result.connectors) {
                    if (!row || (direct ? row.mapping_id !== null
                        : (!Number.isSafeInteger(row.mapping_id) || row.mapping_id <= 0)) ||
                        !Number.isSafeInteger(row.source_evse_number) ||
                        !Number.isSafeInteger(row.source_connector_number) ||
                        row.source_connector_number <= 0 ||
                        (direct ? row.operator_maintenance_blocked !== null
                            : typeof row.operator_maintenance_blocked !== "boolean") ||
                        (direct && (row.source_connector_number > 100 ||
                            (result.protocol === "1.6" ? row.source_evse_number !== 0 :
                                row.source_evse_number < 1 || row.source_evse_number > 1000))) ||
                        !["recent", "stale", "unknown"].includes(row.state) ||
                        (row.state === "recent"
                            ? (!statuses.includes(row.reported_status) ||
                                (direct ? (result.source_topology_complete !== true ||
                                    (result.protocol === "1.6" ? row.reported_status === "Occupied" :
                                        !["Available", "Occupied", "Reserved", "Unavailable", "Faulted"].includes(row.reported_status)))
                                    : result.source_topology_matches_local !== true) ||
                                result.source_online !== true ||
                                typeof row.source_event_at !== "string")
                            : row.reported_status !== null) ||
                        (row.error_code !== null &&
                            (typeof row.error_code !== "string" ||
                                row.error_code.length > 80 ||
                                (!["", "NoError"].includes(row.error_code) &&
                                    row.reported_status !== "Faulted"))) ||
                        row.physical_available !== false ||
                        row.remote_control_authorized !== false) {
                        throw Error("Unexpected source connector shape.");
                    }
                    const target = row.source_evse_number + ":" + row.source_connector_number;
                    if (direct && targets.has(target)) throw Error("Duplicate direct connector target.");
                    targets.add(target);
                }
                const coverage = direct ? result.review_coverage : undefined;
                if (coverage !== undefined && (!coverage ||
                    coverage.evidence !== "DIRECT_CONNECTOR_REVIEW_COVERAGE_ONLY" ||
                    !["requires_review", "all_identities_reviewed"].includes(coverage.state) ||
                    ["charging_mapping_created", "physical_availability_verified", "remote_control_authorized"].some(k => coverage[k] !== false) ||
                    !["inventory_count", "source_target_count", "current_review_count"].every(k =>
                        Number.isSafeInteger(coverage[k]) && coverage[k] >= 0 && coverage[k] <= 101) ||
                    coverage.source_target_count !== result.connectors.length ||
                    coverage.current_review_count > Math.min(coverage.inventory_count, coverage.source_target_count) ||
                    (coverage.state === "all_identities_reviewed" && (!result.source_online || !result.source_topology_complete ||
                        coverage.inventory_count < 1 || coverage.inventory_count > 100 ||
                        coverage.inventory_count !== coverage.source_target_count ||
                        coverage.inventory_count !== coverage.current_review_count ||
                        result.connectors.some(row => row.state !== "recent"))))) {
                    throw Error("Unexpected connector review coverage.");
                }
                live.replaceChildren(
                    ui("h4", direct ? "Registered direct source snapshot" : "Local CSMS connector source snapshot"),
                    ui("p", "No physical connector availability or command authorization is verified."),
                    ui("p", direct
                        ? (result.source_topology_complete ? "Source topology reported; local mappings not verified"
                            : "Source topology incomplete; live status unknown")
                        : result.source_topology_matches_local
                            ? "Source connector targets match the local inventory"
                            : "Source connector topology requires review"),
                );
                if (direct) {
                    live.append(ui("p", !coverage ? "Connector review coverage unknown" :
                        coverage.state === "all_identities_reviewed" ? "All connector identities reviewed; charging not authorized" :
                        "Connector identity review incomplete"));
                    if (coverage) live.append(raw("p", `${coverage.current_review_count}/${coverage.inventory_count}`));
                }
                for (const row of result.connectors) {
                    const card = document.createElement("article");
                    card.append(raw("h5", direct ? `${row.source_evse_number}/${row.source_connector_number}` : `#${row.mapping_id} · ${row.source_evse_number}/${row.source_connector_number}`));
                    card.append(ui("p", row.state === "recent"
                        ? "Recent source status: {status}"
                        : row.state === "stale"
                            ? "Stale source; live status unknown"
                            : "Source connector status unknown", {
                        status: row.reported_status ?? "",
                    }));
                    if (row.operator_maintenance_blocked)
                        card.append(ui("p", "Operator maintenance block active"));
                    live.append(card);
                }
            } catch (_) {
                if (current()) live.replaceChildren(
                    ui("p", direct ? "Registered source unavailable; no control is authorized." : "Local connector source unavailable; no control is authorized."),
                );
            }
        });
        if (direct) return; // No simulator-specific reads or mutation actions.
        button(pane, "Repair work orders", () =>
            repairOrders(company, charger, pane, epoch),
        );
        button(pane, "Diagnostic files", () =>
            diagnosticFiles(company, charger, parent, epoch),
        );
        const faults = document.createElement("section");
        faults.dataset.faultAlerts = "";
        pane.append(faults);
        button(pane, "Fault alerts", () =>
            faultAlerts(company, charger, faults, epoch),
        );
        const path =
            base +
            `companies/${company.id}/chargers/${charger.id}/source-diagnostics` +
            (before ? `?before=${before}` : "");
        try {
            const result = await api(
                path,
                "GET",
                undefined,
                controller?.signal,
            );
            if (!valid(epoch) || !pane.isConnected) return;
            if (result.can_manage_faults)
                button(pane, "Inspect source faults", async () => {
                    const inspected = await api(
                        base +
                            `companies/${company.id}/chargers/${charger.id}/fault-alerts/inspect` +
                            (before ? `?before=${before}` : ""),
                        "POST",
                        {},
                        controller?.signal,
                    );
                    if (valid(epoch) && pane.isConnected) {
                        await faultAlerts(company, charger, faults, epoch);
                        if (inspected.next_before)
                            button(pane, "Inspect older source faults", () =>
                                diagnostics(
                                    company,
                                    charger,
                                    parent,
                                    epoch,
                                    inspected.next_before,
                                ),
                            );
                    }
                });
            const duration = result.status_durations;
            if (
                duration?.basis === "BOUNDED_SIMULATED_STATUS_OBSERVATIONS" &&
                duration.physical_uptime_verified === false
            ) {
                pane.append(ui("p", "Observed status durations over 24 hours"));
                pane.append(
                    ui(
                        "p",
                        "Each observation covers at most five minutes. Gaps are unknown; this is not physical uptime or live availability.",
                    ),
                );
                pane.append(
                    raw(
                        "p",
                        `${duration.window_started_at} — ${duration.window_ended_at}`,
                    ),
                );
                if (duration.state === "requires_review")
                    pane.append(
                        ui("p", "Status duration analysis requires review"),
                    );
                if (duration.state === "not_observed")
                    pane.append(
                        ui("p", "Status duration history not observed"),
                    );
                for (const component of duration.components || []) {
                    pane.append(
                        raw(
                            "p",
                            `EVSE ${component.evse_number} / ${component.connector_number}`,
                        ),
                    );
                    pane.append(ui("p", "Observed status seconds"));
                    for (const [status, seconds] of Object.entries(
                        component.observed_status_seconds || {},
                    ))
                        pane.append(raw("p", `${status}: ${seconds}`));
                    pane.append(ui("p", "Unknown seconds"));
                    pane.append(raw("p", component.unknown_seconds));
                }
            }
            const monitor = result.automatic_monitor;
            pane.append(ui("p", "Automatic fault monitoring"));
            pane.append(
                ui(
                    "p",
                    monitor
                        ? {
                              caught_up: "Fault monitor caught up",
                              catching_up: "Fault monitor catching up",
                              not_observed: "Fault monitor awaiting source",
                              requires_review: "Fault monitor requires review",
                          }[monitor.state] || "Fault monitor not observed"
                        : "Fault monitor not observed",
                ),
            );
            if (monitor?.checked_at) pane.append(eventClock(monitor.checked_at));
            pane.append(raw("p", result.protocol));
            pane.append(
                ui(
                    "p",
                    result.source_registered
                        ? "Source registered"
                        : "Source not observed",
                ),
            );
            if (result.source_registered) {
                pane.append(
                    ui(
                        "p",
                        result.source_online
                            ? "Source reports online"
                            : "Source reports offline",
                    ),
                );
                pane.append(
                    ui(
                        "p",
                        result.recent_message_observed
                            ? "Recent source message"
                            : "No recent source message",
                    ),
                );
                pane.append(
                    eventClock(result.last_message_at),
                    raw("p", result.firmware_version || "—"),
                );
            }
            for (const event of result.events) {
                const card = document.createElement("article");
                card.append(
                    raw(
                        "p",
                        `${event.evseId ?? "—"}/${event.connectorId ?? "—"} · ${event.connectorStatus} · ${event.errorCode ?? "—"}`,
                    ),
                    eventClock(event.timestamp),
                );
                pane.append(card);
            }
            if (result.next_before)
                button(pane, "Next", () =>
                    diagnostics(
                        company,
                        charger,
                        parent,
                        epoch,
                        result.next_before,
                    ),
                );
        } catch (error) {
            if (valid(epoch) && pane.isConnected) {
                pane.append(ui("p", "Source diagnostics unavailable"));
                if ([401, 419].includes(error.status)) expired();
            }
        }
    }
    async function faultAlerts(company, charger, pane, epoch, page = 1) {
        if (!valid(epoch) || !pane.isConnected) return;
        pane.replaceChildren(
            ui("h3", "Fault alerts"),
            ui("p", "Fault acknowledgment disclaimer"),
        );
        const path =
            base +
            `companies/${company.id}/chargers/${charger.id}/fault-alerts`;
        const result = await api(
            path + `?page=${page}`,
            "GET",
            undefined,
            controller?.signal,
        );
        if (!valid(epoch) || !pane.isConnected) return;
        pane.dataset.alertPage = String(result.current_page);
        for (const alert of result.data) {
            const row = document.createElement("article");
            row.dataset.faultAlert = alert.id;
            row.append(raw("p", `#${alert.id}`));
            button(row, "Repair work orders", () =>
                repairOrders(
                    company,
                    charger,
                    pane.parentElement,
                    epoch,
                    1,
                    null,
                    alert.id,
                ),
            );
            row.append(
                raw(
                    "p",
                    `${alert.evse_number}/${alert.connector_number} · ${alert.status} · ${alert.error_code ?? "—"}`,
                ),
                eventClock(alert.occurred_at),
            );
            row.append(
                ui(
                    "p",
                    alert.recovery_observed_at
                        ? "Recovery source observed"
                        : "No recovery source observed",
                ),
            );
            if (alert.repair_review_closed_at)
                row.append(ui("p", "Repair review closed"));
            if (alert.acknowledged_at)
                row.append(ui("p", "Fault acknowledged"));
            else if (result.can_manage_faults)
                form(
                    row,
                    "Acknowledge fault",
                    [
                        {
                            name: "note",
                            label: "Operator recovery note",
                            max: 2000,
                        },
                    ],
                    async (values) => {
                        await api(
                            path + `/${alert.id}/acknowledge`,
                            "PATCH",
                            { note: values.note },
                            controller?.signal,
                        );
                        if (valid(epoch) && pane.isConnected)
                            await faultAlerts(
                                company,
                                charger,
                                pane,
                                epoch,
                                page,
                            );
                    },
                );
            pane.append(row);
        }
        if (result.current_page > 1)
            button(pane, "Previous", () =>
                faultAlerts(company, charger, pane, epoch, page - 1),
            );
        if (result.current_page < result.last_page)
            button(pane, "Next", () =>
                faultAlerts(company, charger, pane, epoch, page + 1),
            );
    }
    async function admission(company, charger, parent, epoch) {
        if (!valid(epoch)) return;
        parent.querySelector("[data-admission]")?.remove();
        const pane = document.createElement("section");
        pane.dataset.admission = "";
        parent.append(pane);
        pane.append(
            ui("h3", "Secure charger admission"),
            ui("p", "Admission disclaimer"),
        );
        const path =
            base + `companies/${company.id}/chargers/${charger.id}/admission`;
        const live = () => valid(epoch) && pane.isConnected;
        const refresh = () => admission(company, charger, parent, epoch);
        if (charger.source === "direct_unverified" && window.mountChargerSourceRegistration) {
            const source = document.createElement("section");
            source.dataset.chargerSourceRegistration = "";
            pane.append(source);
            window.mountChargerSourceRegistration({
                root: source,
                endpoint: base + `companies/${company.id}/chargers/${charger.id}/source-registration`,
                actor, api, expired, valid: live, signal: controller?.signal,
                refreshAdmission: refresh,
            });
        }
        button(pane, "Refresh admission", refresh);
        const result = await api(path, "GET", undefined, controller?.signal);
        if (!live()) return;
        const profile = result.profile;
        if (!profile && result.can_manage && charger.source !== "direct_unverified")
            form(
                pane,
                "Prepare identity",
                [
                    { name: "identity", label: "Charger identity", max: 100 },
                    {
                        name: "certificate_sha256",
                        label: "Certificate SHA-256 (optional)",
                        optional: true,
                        max: 64,
                    },
                ],
                async (values, _form, e) => {
                    await api(
                        path,
                        "POST",
                        {
                            identity: values.identity,
                            certificate_sha256:
                                values.certificate_sha256 || null,
                        },
                        controller?.signal,
                    );
                    if (valid(e) && live()) await refresh();
                },
            );
        if (!profile) return;
        pane.append(
            raw("p", profile.identity + " · OCPP " + profile.protocol),
            ui("p", "Credential version: {version}", {
                version: profile.credential_version,
            }),
            ui(
                "p",
                profile.enabled ? "Admission enabled" : "Admission disabled",
            ),
        );
        if (profile.expires_at)
            pane.append(ui("p", "Charger credential expiry"), eventClock(profile.expires_at));
        const stateKey = "admission.state." + result.credential_state;
        if (result.credential_state) pane.append(ui("p", stateKey));
        if (result.certificate_management_available === true)
            button(pane, "Charger certificates", () => {
                pane.querySelector("[data-charger-certificates]")?.remove();
                const certificates = document.createElement("section");
                certificates.dataset.chargerCertificates = "";
                pane.append(certificates);
                window.mountChargerCertificates({
                    root: certificates,
                    endpoint: path + "/certificates",
                    profileId: profile.id,
                    actor,
                    api,
                    valid: live,
                    signal: controller.signal,
                    refreshAdmission: refresh,
                });
            });
        const history = document.createElement("div");
        pane.append(history);
        async function events(page = 1) {
            history.replaceChildren(ui("p", "Loading…"));
            const rows = await api(
                path + "/events?page=" + page,
                "GET",
                undefined,
                controller?.signal,
            );
            if (!live()) return;
            history.replaceChildren(ui("h4", "Credential history"));
            for (const event of rows.data) {
                const item = document.createElement("article");
                const actionKey = "admission.event." + event.action;
                item.append(
                    ui("p", actionKey),
                    ui("p", "Credential version: {version}", {
                        version: event.credential_version,
                    }),
                    ui(
                        "span",
                        event.actor_type === "system"
                            ? "System operation"
                            : "Operator action",
                    ),
                    eventClock(event.created_at),
                );
                history.append(item);
            }
            if (rows.current_page > 1)
                button(history, "Previous", () => events(page - 1));
            if (rows.current_page < rows.last_page)
                button(history, "Next", () => events(page + 1));
        }
        button(pane, "Credential history", () => events());
        async function change(revoke) {
            if (
                !confirm(
                    EvLocale.text(
                        revoke ? "Admission revocation" : "Admission rotation",
                    ),
                )
            )
                return;
            try {
                const reply = await api(
                    path + "/credential",
                    revoke ? "DELETE" : "POST",
                    revoke
                        ? undefined
                        : {
                              expected_version: profile.credential_version,
                              days: 30,
                          },
                    controller?.signal,
                );
                if (!live()) return;
                if (revoke) {
                    await refresh();
                    return;
                }
                // Never store a charger credential in local/session storage or notices.
                pane.replaceChildren(ui("p", "One-time credential notice"));
                const secret = document.createElement("textarea");
                secret.readOnly = true;
                secret.value = reply.secret;
                secret.autocomplete = "off";
                secret.setAttribute(
                    "aria-label",
                    EvLocale.text("One-time charger secret"),
                );
                pane.append(secret);
                const hide = () => {
                    secret.value = "";
                    pane.replaceChildren(ui("p", "Credential hidden"));
                    if (live()) button(pane, "Refresh admission", refresh);
                };
                button(pane, "Hide secret", hide);
                setTimeout(() => {
                    secret.value = "";
                    if (live()) hide();
                }, 30000);
            } catch (error) {
                if (live()) {
                    pane.replaceChildren(
                        ui("p", "Admission outcome unconfirmed"),
                    );
                    button(pane, "Refresh admission", refresh);
                }
                throw error;
            }
        }
        if (result.can_manage) {
            button(pane, "Issue / rotate credential", () => change(false));
            button(pane, "Revoke credential", () => change(true));
        }
    }
    async function topology(company, charger, parent, operational, epoch) {
        if (!valid(epoch)) return;
        parent.querySelector("[data-topology]")?.remove();
        const pane = document.createElement("section");
        pane.dataset.topology = "";
        parent.append(pane);
        pane.append(
            ui("h3", "Canonical EVSE mapping"),
            ui("p", "Canonical mapping disclaimer"),
        );
        const path = `companies/${company.id}/chargers/${charger.id}`;
        const request = async (path, method, body) => {
            try {
                return await api(base + path, method, body, controller?.signal);
            } catch (error) {
                if (
                    valid(epoch) &&
                    pane.isConnected &&
                    (!error.status || error.status >= 500)
                ) {
                    pane.replaceChildren(
                        ui("p", "Mapping outcome unconfirmed"),
                    );
                    button(pane, "Refresh", () =>
                        topology(company, charger, parent, operational, epoch),
                    );
                }
                throw error;
            }
        };
        if (company.capabilities.inventory_write && operational)
            form(
                pane,
                "Create EVSE",
                [
                    {
                        name: "number",
                        label: "EVSE number",
                        type: "number",
                        min: 1,
                        limit: 1000,
                    },
                    {
                        name: "mode",
                        label: "Simulator mode",
                        choices: {
                            application: "Application simulator",
                            csms: "CSMS simulator",
                        },
                    },
                    {
                        name: "binding_id",
                        label: "Provisioned source binding ID",
                        type: "number",
                        optional: true,
                    },
                    {
                        name: "source_evse_number",
                        label: "Source EVSE number",
                        type: "number",
                        min: 0,
                        limit: 1000,
                        value: 0,
                    },
                ],
                async (data) => {
                    if (!confirm(EvLocale.text("Canonical mapping disclaimer")))
                        return;
                    await request(`${path}/evses`, "POST", {
                        number: Number(data.number),
                        mode: data.mode,
                        binding_id: data.binding_id
                            ? Number(data.binding_id)
                            : null,
                        source_evse_number: Number(data.source_evse_number),
                    });
                    if (valid(epoch))
                        await topology(
                            company,
                            charger,
                            parent,
                            operational,
                            epoch,
                        );
                },
            );
        const sources = document.createElement("div");
        pane.append(ui("h4", "Provisioned simulator sources"), sources);
        await paged(
            sources,
            `${path}/source-options`,
            (source, p) =>
                p.append(raw("p", `#${source.id} · OCPP ${source.protocol}`)),
            1,
            epoch,
        );
        const list = document.createElement("div");
        pane.append(list);
        await paged(
            list,
            `${path}/evses`,
            (evse, p) => {
                const row = document.createElement("article");
                row.dataset.evseId = evse.id;
                row.append(
                    ui("h4", "EVSE {number}", { number: evse.number }),
                    raw("p", `#${evse.id}`),
                    ui(
                        "p",
                        evse.mode === "csms"
                            ? "CSMS simulator"
                            : "Application simulator",
                    ),
                );
                if (company.capabilities.inventory_write && operational)
                    button(row, "Map connector", async () => {
                        row.querySelector("[data-mapping-choices]")?.remove();
                        const choices = document.createElement("div");
                        choices.dataset.mappingChoices = "";
                        row.append(choices);
                        await paged(
                            choices,
                            `${path}/connectors`,
                            (connector, p) => {
                                const choice = document.createElement("div");
                                choice.dataset.connectorId = connector.id;
                                choice.append(
                                    raw(
                                        "p",
                                        `${connector.connector_number} · ${connector.connector_type} · ${connector.max_power_kw} kW`,
                                    ),
                                );
                                if (connector.canonical_mapping_id)
                                    choice.append(
                                        ui("p", "Connector already mapped"),
                                    );
                                else
                                    form(
                                        choice,
                                        "Map connector",
                                        evse.mode === "csms"
                                            ? [
                                                  {
                                                      name: "source_connector_number",
                                                      label: "Source connector number",
                                                      type: "number",
                                                      limit: 100,
                                                  },
                                              ]
                                            : [],
                                        async (data) => {
                                            if (
                                                !confirm(
                                                    EvLocale.text(
                                                        "Canonical mapping disclaimer",
                                                    ),
                                                )
                                            )
                                                return;
                                            await request(
                                                `${path}/evses/${evse.id}/connectors/${connector.id}/mapping`,
                                                "POST",
                                                {
                                                    source_connector_number:
                                                        evse.mode === "csms"
                                                            ? Number(
                                                                  data.source_connector_number,
                                                              )
                                                            : null,
                                                },
                                            );
                                            if (valid(epoch))
                                                await topology(
                                                    company,
                                                    charger,
                                                    parent,
                                                    operational,
                                                    epoch,
                                                );
                                        },
                                    );
                                p.append(choice);
                            },
                            1,
                            epoch,
                        );
                    });
                p.append(row);
            },
            1,
            epoch,
        );
    }
    async function riderRequests(company, parent, epoch, page = 1) {
        parent.querySelector("[data-rider-grants]")?.remove();
        const pane = document.createElement("section");
        pane.dataset.riderGrants = "";
        parent.append(pane);
        pane.append(
            ui("h3", "Rider authorization requests"),
            ui("p", "Rider approval disclaimer"),
        );
        const result = await api(
            base + `companies/${company.id}/rider-grants?page=${page}`,
            "GET",
            undefined,
            controller?.signal,
        );
        if (!valid(epoch) || !pane.isConnected) return;
        const refresh = () => riderRequests(company, parent, epoch, page);
        button(pane, "Refresh", refresh);
        for (const grant of result.data) {
            const row = document.createElement("article");
            row.dataset.riderGrant = grant.id;
            const activity = document.createElement("div");
            row.append(activity);
            button(row, "Charging access activity", () =>
                window.loadRiderAccessHistory({
                    root: activity,
                    path:
                        base +
                        `companies/${company.id}/rider-grants/${grant.id}/activity`,
                    api,
                    ui,
                    valid: () => valid(epoch),
                    signal: controller?.signal,
                }),
            );
            row.append(
                raw("h4", grant.label),
                raw(
                    "p",
                    `${grant.token_type} · ••••${grant.suffix} · ${grant.state}`,
                ),
                raw("p", grant.provisioning_state),
                ...(grant.provisioning_state === "requires_inspection" ? [ui("p", "Rider publication requires inspection")] : []),
            );
            if (!grant.revoked_at && !grant.token_revoked_at)
                form(
                    row,
                    "Review rider approval",
                    [
                        {
                            name: "state",
                            label: "Approval decision",
                            choices: {
                                approved: "Approve",
                                rejected: "Reject",
                                revoked: "Revoke",
                            },
                        },
                        {
                            name: "expires_at",
                            label: "Approval expiry UTC",
                            max: 20,
                            optional: true,
                        },
                        {
                            name: "note",
                            label: "Operator recovery note",
                            max: 2000,
                        },
                    ],
                    async (body) => {
                        if (!body.expires_at) delete body.expires_at;
                        await api(
                            base +
                                `companies/${company.id}/rider-grants/${grant.id}/review`,
                            "POST",
                            body,
                            controller?.signal,
                        );
                        if (valid(epoch) && pane.isConnected) await refresh();
                    },
                );
            if (
                result.source_adapter_enabled === true &&
                (Object.hasOwn(grant, "can_publish_source")
                    ? grant.can_publish_source === true
                    : grant.state === "approved" && !grant.revoked_at && !grant.token_revoked_at)
            )
                button(row, "Provision rider source", async () => {
                    if (!confirm(EvLocale.text("Confirm rider source publication")) || !valid(epoch) || !pane.isConnected) return;
                    await api(
                        base +
                            `companies/${company.id}/rider-tokens/${grant.token_id}/provision`,
                        "POST",
                        {},
                        controller?.signal,
                    );
                    if (valid(epoch) && pane.isConnected) await refresh();
                });
            if (result.source_adapter_enabled === true && (Object.hasOwn(grant, "can_retire_source")
                ? grant.can_retire_source === true
                : (grant.token_revoked_at || (grant.token_expires_at && Number.isFinite(Date.parse(grant.token_expires_at)) && Date.parse(grant.token_expires_at) <= Date.now())))) {
                row.append(ui("p", "Rider retirement snapshot disclaimer"));
                button(row, "Retire inactive rider source", async () => {
                    if (!confirm(EvLocale.text("Confirm inactive rider retirement")) || !valid(epoch) || !pane.isConnected) return;
                    await api(base + `companies/${company.id}/rider-tokens/${grant.token_id}/retire-source`, "POST", {}, controller?.signal);
                    if (valid(epoch) && pane.isConnected) await refresh();
                });
            }
            pane.append(row);
        }
        if (result.current_page > 1)
            button(pane, "Previous", () =>
                riderRequests(company, parent, epoch, page - 1),
            );
        if (result.current_page < result.last_page)
            button(pane, "Next", () =>
                riderRequests(company, parent, epoch, page + 1),
            );
    }
    async function maintenanceWindows(
        company,
        charger,
        connector,
        parent,
        epoch,
        page = 1,
    ) {
        if (!valid(epoch) || !parent.isConnected) return;
        parent.querySelector("[data-maintenance-windows]")?.remove();
        const pane = document.createElement("section");
        pane.dataset.maintenanceWindows = "";
        parent.append(pane);
        pane.append(
            ui("h3", "Scheduled maintenance"),
            ui("p", "Scheduled maintenance disclaimer"),
        );
        const path =
            base +
            `companies/${company.id}/chargers/${charger.id}/connectors/${connector.id}/maintenance-windows`;
        const refresh = () =>
            maintenanceWindows(
                company,
                charger,
                connector,
                parent,
                epoch,
                page,
            );
        const status = ui("p", "Loading maintenance windows");
        status.setAttribute("role", "status");
        pane.append(status);
        let result;
        try {
            result = await api(
                path + `?page=${page}`, "GET", undefined, controller?.signal,
            );
            if (!Array.isArray(result?.data) || result.current_page !== page ||
                !Number.isSafeInteger(result.last_page) || result.last_page < 1 ||
                (page > result.last_page && result.data.length !== 0) ||
                result.data.some(row => !row || row.connector_id !== connector.id ||
                    !Number.isSafeInteger(row.id) || row.id < 1 ||
                    row.evidence !== "SIMULATED_ADMISSION_POLICY" || row.commands_sent !== false) ||
                new Set(result.data.map(row => row.id)).size !== result.data.length) {
                throw Error("Invalid maintenance response.");
            }
        } catch {
            if (!valid(epoch) || !pane.isConnected) return;
            status.replaceChildren(ui("span", "Maintenance windows unavailable"));
            button(pane, "Refresh", refresh);
            return;
        }
        if (!valid(epoch) || !pane.isConnected) return;
        if (result.data.length === 0)
            status.replaceChildren(ui("span", "No scheduled maintenance"));
        else
            status.remove();
        button(pane, "Refresh", refresh);
        if (company.capabilities.inventory_write)
            form(
                pane,
                "Schedule maintenance",
                [
                    {
                        name: "starts_at",
                        label: "Maintenance starts (UTC ISO)",
                        max: 20,
                    },
                    {
                        name: "ends_at",
                        label: "Maintenance ends (UTC ISO)",
                        max: 20,
                    },
                    { name: "reason", label: "Maintenance reason", max: 1000 },
                ],
                async (values) => {
                    if (!valid(epoch) || !pane.isConnected) return;
                    await api(path, "POST", values, controller?.signal);
                    if (valid(epoch) && pane.isConnected) await refresh();
                },
            );
        for (const maintenance of result.data) {
            const row = document.createElement("article");
            row.dataset.maintenanceWindow = maintenance.id;
            row.append(
                ui("p", "Maintenance window starts"),
                eventClock(maintenance.starts_at),
                ui("p", "Maintenance window ends"),
                eventClock(maintenance.ends_at),
                raw("p", maintenance.reason),
            );
            if (maintenance.cancelled_at)
                row.append(ui("p", "Maintenance cancelled"));
            else if (
                company.capabilities.inventory_write &&
                company.capabilities.inventory_operational
            )
                button(row, "Cancel maintenance", async () => {
                    if (!valid(epoch) || !pane.isConnected) return;
                    if (
                        !confirm(
                            EvLocale.text(
                                "Cancel scheduled maintenance confirmation",
                            ),
                        )
                    )
                        return;
                    if (!valid(epoch) || !pane.isConnected) return;
                    await api(
                        path + `/${maintenance.id}`,
                        "DELETE",
                        undefined,
                        controller?.signal,
                    );
                    if (valid(epoch) && pane.isConnected) await refresh();
                });
            pane.append(row);
        }
        if (result.current_page > 1)
            button(pane, "Previous", () =>
                maintenanceWindows(
                    company,
                    charger,
                    connector,
                    parent,
                    epoch,
                    page - 1,
                ),
            );
        if (result.current_page < result.last_page)
            button(pane, "Next", () =>
                maintenanceWindows(
                    company,
                    charger,
                    connector,
                    parent,
                    epoch,
                    page + 1,
                ),
            );
    }
    async function directConnectorReview(company, charger, connector, parent, epoch) {
        if (!valid(epoch) || document.hidden) return;
        parent.querySelector("[data-direct-connector-review]")?.remove();
        const pane = document.createElement("section");
        pane.dataset.directConnectorReview = "";
        parent.append(pane);
        const viewer = actor();
        let invalidated = false, busy = false;
        const current = () => !invalidated && valid(epoch) && actor() === viewer &&
            !document.hidden && pane.isConnected;
        document.addEventListener("visibilitychange", () => {
            if (document.hidden) {
                invalidated = true;
                if (pane.isConnected) pane.replaceChildren();
            }
        }, {signal: controller?.signal});
        const path = base + `companies/${company.id}/chargers/${charger.id}/direct-connector-reviews`;
        const result = document.createElement("div");
        const heading = ui("h4", "Direct connector identity review");
        pane.append(heading, ui("p", "Review records identity only. Charging, physical availability and control remain disabled."), result);
        const validReceipt = row => row && Number.isSafeInteger(row.id) && row.id > 0 &&
            row.connector_id === connector.id && Number.isSafeInteger(row.source_evse_number) &&
            (charger.ocpp_protocol === "1.6" ? row.source_evse_number === 0 :
                row.source_evse_number >= 1 && row.source_evse_number <= 1000) &&
            Number.isSafeInteger(row.source_connector_number) && row.source_connector_number >= 1 &&
            row.source_connector_number <= 100 && typeof row.current_registration_matches === "boolean" &&
            ["current", "renewal_required", "inventory_changed", "operator_review_required"].includes(row.review_state) &&
            row.current_registration_matches === (row.review_state === "current") &&
            typeof row.source_observed_at === "string" && typeof row.reviewed_at === "string" &&
            row.evidence === "DIRECT_CONNECTOR_REVIEW_ONLY" && row.charging_mapping_created === false &&
            row.physical_availability_verified === false && row.remote_control_authorized === false;
        async function read() {
            if (!current() || busy) return;
            busy = true;
            result.replaceChildren(ui("p", "Reading connector review…"));
            try {
                const page = await api(path + "?connector_id=" + connector.id, "GET", undefined, controller?.signal);
                if (!current()) return;
                if (!page || page.current_page !== 1 || page.last_page !== 1 ||
                    !Array.isArray(page.data) || page.data.length > 1 ||
                    page.total !== page.data.length || page.data.some(row => !validReceipt(row)))
                    throw Error("Invalid connector review receipt.");
                render(page.data[0] ?? null);
            } catch (_) {
                if (current()) result.replaceChildren(ui("p", "Connector review unavailable. Read again explicitly."));
            } finally { busy = false; }
        }
        function render(receipt) {
            result.replaceChildren();
            if (receipt) {
                const labels = {
                    current: "Stored connector review matches current registration",
                    renewal_required: "Stored review requires registration reconciliation",
                    inventory_changed: "Connector inventory changed; operator investigation required",
                    operator_review_required: "Connector review requires operator investigation",
                };
                result.append(ui("p", labels[receipt.review_state]),
                    raw("p", `#${receipt.id} · ${receipt.source_evse_number}/${receipt.source_connector_number}`),
                    eventClock(receipt.reviewed_at));
                if (receipt.review_state !== "renewal_required") return;
            } else {
                result.append(ui("p", "No connector review recorded"));
            }
            if (!company.capabilities?.owner || !company.capabilities?.inventory_operational ||
                !["1.6", "2.0.1"].includes(charger.ocpp_protocol)) return;
            const form = document.createElement("form");
            const evse = document.createElement("input"), number = document.createElement("input");
            evse.type = number.type = "number";
            evse.required = number.required = true;
            evse.step = number.step = "1";
            evse.min = charger.ocpp_protocol === "1.6" ? "0" : "1";
            evse.max = charger.ocpp_protocol === "1.6" ? "0" : "1000";
            if (charger.ocpp_protocol === "1.6") { evse.value = "0"; evse.readOnly = true; }
            number.min = "1"; number.max = "100";
            if (receipt) {
                evse.value = String(receipt.source_evse_number);
                number.value = String(receipt.source_connector_number);
                evse.readOnly = number.readOnly = true;
            }
            const eLabel = ui("label", "Source EVSE number"), nLabel = ui("label", "Source connector number");
            eLabel.append(evse); nLabel.append(number);
            const submit = ui("button", receipt ? "Re-review same connector identity" : "Record connector identity review"); submit.type = "submit";
            form.append(eLabel, nLabel, ui("p", receipt
                ? "A newer source event is required; the original review will be retained."
                : "The server rechecks the exact recent source target before saving."), submit);
            result.append(form);
            form.onsubmit = async event => {
                event.preventDefault();
                if (!current() || busy || !form.isConnected) return;
                const e = Number(evse.value), n = Number(number.value);
                if (!evse.value || !number.value || !Number.isSafeInteger(e) ||
                    (charger.ocpp_protocol === "1.6" ? e !== 0 : e < 1 || e > 1000) ||
                    !Number.isSafeInteger(n) || n < 1 || n > 100 ||
                    (receipt && (receipt.source_evse_number !== e || receipt.source_connector_number !== n))) return;
                busy = true;
                // Freeze the intent and remove the form before the write.
                // An uncertain response requires an explicit GET, never a retry.
                result.replaceChildren(ui("p", "Verifying source connector review…"));
                try {
                    const receipt = await api(path, "POST", {
                        connector_id: connector.id, source_evse_number: e, source_connector_number: n,
                    }, controller?.signal);
                    if (!current()) return;
                    if (!validReceipt(receipt) || receipt.source_evse_number !== e ||
                        receipt.source_connector_number !== n || receipt.current_registration_matches !== true)
                        throw Error("Unexpected review receipt.");
                    render(receipt);
                } catch (_) {
                    if (current()) result.replaceChildren(ui("p", "Review outcome uncertain; read stored review before another submission."));
                } finally { busy = false; }
            };
        }
        button(pane, "Read stored connector review", read);
    }

    async function connectors(company, charger, parent, operational, epoch) {
        parent.querySelector("[data-connectors]")?.remove();
        const pane = document.createElement("div");
        pane.dataset.connectors = "";
        parent.append(pane);
        if (company.capabilities.inventory_write && operational)
            form(
                pane,
                "Create connector",
                [
                    {
                        name: "connector_number",
                        label: "Connector number",
                        type: "number",
                        limit: 100,
                    },
                    {
                        name: "connector_type",
                        label: "Connector type",
                        choices: {
                            CCS2: "CCS2",
                            Type2: "Type2",
                            CHAdeMO: "CHAdeMO",
                        },
                    },
                    {
                        name: "max_power_kw",
                        label: "Maximum power kW",
                        type: "number",
                        limit: 1000,
                    },
                ],
                async (v, f, e) => {
                    await api(
                        base +
                            "companies/" +
                            company.id +
                            "/chargers/" +
                            charger.id +
                            "/connectors",
                        "POST",
                        v,
                    );
                    if (valid(e))
                        await connectors(
                            company,
                            charger,
                            parent,
                            operational,
                            epoch,
                        );
                },
            );
        const list = document.createElement("div");
        pane.append(list);
        await paged(
            list,
            "companies/" +
                company.id +
                "/chargers/" +
                charger.id +
                "/connectors",
            (c, p) => {
                const row = document.createElement("article");
                row.append(
                    ui("p", "Connector #{id} · {type} · {power} kW", {
                        id: c.connector_number,
                        type: c.connector_type,
                        power: c.max_power_kw,
                    }),
                    ui(
                        "p",
                        c.maintenance_blocked
                            ? "Maintenance blocked"
                            : "Maintenance not blocked",
                    ),
                );
                button(row, "Scheduled maintenance", () =>
                    maintenanceWindows(company, charger, c, row, epoch),
                );
                if (charger.source === "direct_unverified")
                    button(row, "Direct connector identity review", () =>
                        directConnectorReview(company, charger, c, row, epoch),
                    );
                if (company.capabilities.inventory_write)
                    form(
                        row,
                        "Set maintenance",
                        [
                            {
                                name: "maintenance_blocked",
                                label: "Maintenance state",
                                choices: operational
                                    ? { true: "Block", false: "Unblock" }
                                    : { true: "Block" },
                            },
                            {
                                name: "maintenance_reason",
                                label: "Maintenance reason",
                                max: 1000,
                            },
                        ],
                        async (v, f, e) => {
                            await api(
                                base +
                                    "companies/" +
                                    company.id +
                                    "/chargers/" +
                                    charger.id +
                                    "/connectors/" +
                                    c.id +
                                    "/maintenance",
                                "PATCH",
                                {
                                    ...v,
                                    maintenance_blocked:
                                        v.maintenance_blocked === "true",
                                },
                            );
                            if (valid(e))
                                await connectors(
                                    company,
                                    charger,
                                    parent,
                                    operational,
                                    epoch,
                                );
                        },
                    );
                p.append(row);
            },
            1,
            epoch,
        );
    }
    // Read-only path to the existing authorized vendor fault alert UI.
    // Never acknowledge the alert, release capacity or send charger commands.
    // Read-only source-monitor review; never automatically inspect source,
    // acknowledge a fault or run any physical device control operation.
    async function openMonitorNotice(companyId, chargerId) {
        if (![companyId, chargerId].every(
            (id) => Number.isSafeInteger(id) && id > 0,
        )) throw new Error("Invalid simulator monitor navigation target.");
        const epoch = generation;
        if (!valid(epoch)) return;
        const company = await api(base + "companies/" + companyId);
        if (!valid(epoch)) return;
        await detail(company);
        if (!valid(epoch)) return;
        const host = root.querySelector("[data-company-detail]");
        if (!host || !host.isConnected) return;
        const pane = document.createElement("section");
        pane.dataset.notificationMonitorReview = String(chargerId);
        host.append(pane);
        await diagnostics(company, { id: chargerId }, pane, epoch);
        if (!valid(epoch) || !pane.isConnected) return;
        pane.scrollIntoView({ block: "center", behavior: "smooth" });
    }

    async function openRepairNotice(companyId, chargerId, orderId) {
        if (![companyId, chargerId, orderId].every(
            (id) => Number.isSafeInteger(id) && id > 0,
        )) throw new Error("Invalid simulator repair navigation target.");
        const epoch = generation;
        if (!valid(epoch)) return;
        const company = await api(base + "companies/" + companyId);
        if (!valid(epoch)) return;
        await detail(company);
        if (!valid(epoch)) return;
        const host = root.querySelector("[data-company-detail]");
        if (!host || !host.isConnected) return;
        const pane = document.createElement("section");
        pane.dataset.notificationRepairReview = String(orderId);
        host.append(pane);
        const target = await api(
            base + "companies/" + companyId + "/chargers/" + chargerId +
            "/repair-orders?focus_order_id=" + orderId,
        );
        if (!valid(epoch) || !pane.isConnected) return;
        if (!Number.isSafeInteger(target?.focus_page) || target.focus_page < 1 ||
            target.physical_repair_verified !== false ||
            target.commands_sent !== false) {
            throw new Error("Unable to verify the scoped repair work order.");
        }
        await repairOrders(company, { id: chargerId }, pane, epoch, target.focus_page);
        if (!valid(epoch) || !pane.isConnected) return;
        const found = Array.from(pane.querySelectorAll("[data-repair-order-id]")).find(
            (node) => Number(node.dataset.repairOrderId) === orderId,
        );
        if (found) found.scrollIntoView({ block: "center", behavior: "smooth" });
        else pane.append(ui("p", "Repair work order not on this page. Use Next to review older orders."));
    }

    async function openFaultNotice(companyId, chargerId, alertId) {
        if (![companyId, chargerId, alertId].every(
            (id) => Number.isSafeInteger(id) && id > 0,
        )) throw new Error("Invalid simulator fault navigation target.");
        const epoch = generation;
        if (!valid(epoch)) return;
        const company = await api(base + "companies/" + companyId);
        if (!valid(epoch)) return;
        await detail(company);
        if (!valid(epoch)) return;
        const host = root.querySelector("[data-company-detail]");
        if (!host || !host.isConnected) return;
        const pane = document.createElement("section");
        pane.dataset.notificationFaultReview = String(alertId);
        host.append(pane);
        await faultAlerts(company, { id: chargerId }, pane, epoch);
        if (!valid(epoch) || !pane.isConnected) return;
        const found = Array.from(pane.querySelectorAll("[data-fault-alert]")).find(
            (node) => Number(node.dataset.faultAlert) === alertId,
        );
        if (found) found.scrollIntoView({ block: "center", behavior: "smooth" });
        else pane.append(ui("p", "Fault alert not on this page. Use Next to review older alerts."));
    }

    async function setActor(user) {
        clear();
        if (!user) return;
        root.hidden = false;
        controller = new AbortController();
        const clearFirmwareSource = () => {
            root.querySelectorAll("[data-firmware-compatibility]").forEach(
                (preview) => preview.remove(),
            );
        };
        const lifecycle = { signal: controller.signal };
        document.addEventListener("visibilitychange", () => {
            if (document.hidden) clearFirmwareSource();
        }, lifecycle);
        window.addEventListener("pagehide", clearFirmwareSource, lifecycle);
        const epoch = generation;
        root.append(
            ui("h2", "Company workspace"),
            ui("p", "Company workflow disclaimer"),
        );
        button(root, "Refresh companies", () => setActor(actor()));
        try {
            regions = await api("regions");
            if (!valid(epoch)) return;
            if (user.role !== "admin" && !regions.length)
                root.append(ui("p", "Configure a region before applying."));
            if (user.role !== "admin" && regions.length)
                form(
                    root,
                    "Apply as a company",
                    [
                        { name: "legal_name", label: "Legal name" },
                        {
                            name: "country",
                            label: "Country",
                            choices: Object.fromEntries(
                                regions.map((r) => [r.country, r.country]),
                            ),
                        },
                        {
                            name: "trade_license_number",
                            label: "Trade license number",
                            max: 100,
                        },
                        {
                            name: "license_expires_on",
                            label: "License expiry",
                            type: "date",
                        },
                    ],
                    async (v, f, e) => {
                        const c = await api(base + "companies", "POST", {
                            ...v,
                            country: v.country.toUpperCase(),
                        });
                        if (valid(e)) {
                            f.reset();
                            await setActor(actor());
                            if (
                                actor()?.id === c.owner_id &&
                                root.querySelector("[data-company-detail]")
                            )
                                await detail({
                                    ...c,
                                    capabilities: {
                                        owner: true,
                                        company_read: true,
                                        charging_read: true,
                                        inventory_read: true,
                                        inventory_write: true,
                                        private_evidence: true,
                                    },
                                });
                        }
                    },
                );
            const companies = document.createElement("div"),
                invites = document.createElement("div"),
                detailHost = document.createElement("div");
            detailHost.dataset.companyDetail = "";
            root.append(
                ui("h3", "Your companies"),
                companies,
                ui("h3", "Staff invitations"),
                invites,
                detailHost,
            );
            await paged(
                companies,
                "companies",
                (c, p) => {
                    const row = document.createElement("article");
                    row.append(
                        raw("h4", c.legal_name),
                        ui("p", "Company status: {status}", {
                            status: companyStatus(c.status),
                        }),
                    );
                    button(row, "Open company", () => detail(c));
                    if(c.capabilities?.charging_read===true)
                        button(row,"Recorded charging sessions",()=>recordedSessions(c,epoch));
                    p.append(row);
                },
                1,
                epoch,
            );
            if (!valid(epoch)) return;
            if (!actor()?.email_verified_at) {
                invites.append(ui("p", "Verify your email before viewing company staff invitations."));
                return;
            }
            await paged(
                invites,
                "staff-invitations",
                (m, p) => {
                    const row = document.createElement("article");
                    row.append(
                        raw("h4", m.company?.legal_name || ""),
                        ui("p", "Company #{id}", { id: m.company_id }),
                        permissions(m.permissions),
                    );
                    button(row, "Accept staff invitation", async () => {
                        if (
                            !confirm(
                                EvLocale.text(
                                    "Accept these company permissions?",
                                ) +
                                    " " +
                                    (m.company?.legal_name || "") +
                                    " " +
                                    m.permissions
                                        .map((p) =>
                                            EvLocale.text(permissionName(p)),
                                        )
                                        .join(", "),
                            )
                        )
                            return;
                        await api(
                            base + "staff-invitations/" + m.id + "/accept",
                            "POST",
                            { expected_version: m.invitation_version },
                        );
                        if (valid(epoch)) await setActor(actor());
                    });
                    p.append(row);
                },
                1,
                epoch,
            );
        } catch (error) {
            if (valid(epoch) && error.name !== "AbortError") {
                notice(error);
                root.append(
                    ui(
                        "p",
                        "Company workspace could not load. Refresh to retry.",
                    ),
                );
            }
        }
    }
    return { clear, setActor, openFaultNotice, openMonitorNotice, openRepairNotice };
};
