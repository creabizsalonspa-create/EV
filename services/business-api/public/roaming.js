/* OCPI data is partner-reported, never a booking or billing authority. */
window.createRoamingWorkspace = ({
    publicRoot,
    privateRoot,
    api,
    ui,
    actor,
    notice,
    openInvoice,
}) => {
    let publicRequest,
        privateRequest,
        generation = 0,
        details = 0;
    let catalogFilters = {};
    let contractReviewClear = () => {};
    let registrationClear = () => {};
    let sandboxClear = () => {};
    const retirePrivateViews = () => { contractReviewClear(); registrationClear(); sandboxClear(); };
    document.addEventListener('visibilitychange', () => { if (document.hidden) retirePrivateViews(); });
    window.addEventListener('pagehide', retirePrivateViews);
    const meterViews = new Map();
    const clearMeterViews = () => { for (const clear of meterViews.values()) clear(); };
    document.addEventListener('visibilitychange', () => { if (document.hidden) clearMeterViews(); });
    window.addEventListener('pagehide', clearMeterViews);
    const meterObserver = new MutationObserver(() => {
        for (const [card, clear] of meterViews) if (!card.isConnected) { clear(); meterViews.delete(card); }
    });
    meterObserver.observe(document.body, {childList:true,subtree:true});

    const raw = (tag, value) => {
        const node = document.createElement(tag);
        node.textContent = value ?? "";
        return node;
    };
    const reconciliationLabels = {
        partner_not_authorized_and_negotiated:
            "Partner authorization or negotiation is required",
        credit_requires_separate_reconciliation:
            "Credit record needs separate review",
        session_reference_missing: "CDR has no session reference",
        session_not_received:
            "Referenced partner session has not been received",
        session_not_completed: "Partner session is not completed",
        energy_precision_unsupported: "Energy precision needs review",
        energy_mismatch: "Session and CDR energy differ",
        session_meter_history_requires_review: "Accepted source meter history requires review",
        history_exceeds_comparison_limit:
            "Partner history exceeds automatic comparison limit",
        history_contains_unlinked_cdrs:
            "Partner history contains unlinked CDRs",
        multiple_cdrs_for_session: "Multiple CDRs claim the same session",
        currency_mismatch: "Session and CDR currencies differ",
        location_id_mismatch: "Session and CDR locations differ",
        evse_uid_mismatch: "Session and CDR EVSEs differ",
        connector_id_mismatch: "Session and CDR connectors differ",
        start_date_time_mismatch: "Session and CDR start times differ",
        end_date_time_mismatch: "Session and CDR end times differ",
        cost_excl_vat_missing_or_unsupported:
            "Net cost is missing or needs precision review",
        cost_incl_vat_missing_or_unsupported:
            "Gross cost is missing or needs precision review",
        cost_excl_vat_mismatch: "Session and CDR net costs differ",
        cost_incl_vat_mismatch: "Session and CDR gross costs differ",
    };
    const line = (parent, label, value, translatedValue, translatedArgs) => {
        const p = ui("p", label);
        p.append(raw("span", ` ${value ?? "—"}`));
        if (translatedValue) p.append(ui("span", translatedValue, translatedArgs));
        parent.append(p);
    };
    const button = (parent, label, action) => {
        const b = ui("button", label);
        b.type = "button";
        b.onclick = async () => {
            b.disabled = true;
            try {
                await action();
            } catch (e) {
                if (e.name !== "AbortError" && b.isConnected) notice(e);
            } finally {
                if (b.isConnected) b.disabled = b.dataset.uncertain === "true";
            }
        };
        parent.append(b);
        return b;
    };
    function pager(parent, result, load) {
        parent.append(
            ui("p", "Page {page} of {last} · {total} records", {
                page: result.current_page,
                last: result.last_page,
                total: result.total,
            }),
        );
        for (const [label, target, enabled] of [
            ["Previous", result.current_page - 1, result.current_page > 1],
            [
                "Next",
                result.current_page + 1,
                result.current_page < result.last_page,
            ],
        ])
            button(parent, label, () => load(target)).disabled = !enabled;
    }
    function connectorRatings(connector, ar) {
        const ratings = [];
        if (connector.format === "SOCKET") ratings.push(ar ? "مقبس" : "Socket");
        if (connector.format === "CABLE") ratings.push(ar ? "كابل" : "Cable");
        if (["AC_1_PHASE", "AC_2_PHASE", "AC_2_PHASE_SPLIT", "AC_3_PHASE", "DC"].includes(connector.power_type))
            ratings.push(connector.power_type);
        for (const [field, unit] of [
            ["max_voltage", ar ? "فولت" : "V"],
            ["max_amperage", ar ? "أمبير" : "A"],
            ["max_electric_power", ar ? "واط" : "W"],
        ]) {
            const value = connector[field];
            if (Number.isInteger(value) && value > 0 && value <= 2147483647)
                ratings.push(`${value} ${unit}`);
        }
        return ratings.length
            ? (ar ? "مواصفات الشريك المعلنة: " : "Partner-reported ratings: ") + ratings.join(" · ")
            : null;
    }
    function evseCapabilities(evse, ar) {
        const allowed = [
            "CHARGING_PROFILE_CAPABLE", "CHARGING_PREFERENCES_CAPABLE", "CHIP_CARD_SUPPORT",
            "CONTACTLESS_CARD_SUPPORT", "CREDIT_CARD_PAYABLE", "DEBIT_CARD_PAYABLE",
            "PED_TERMINAL", "REMOTE_START_STOP_CAPABLE", "RESERVABLE", "RFID_READER",
            "START_SESSION_CONNECTOR_REQUIRED", "TOKEN_GROUP_CAPABLE", "UNLOCK_CAPABLE",
        ];
        if (!Array.isArray(evse.capabilities) || evse.capabilities.length > allowed.length ||
            new Set(evse.capabilities).size !== evse.capabilities.length ||
            evse.capabilities.some(value => !allowed.includes(value))) return null;
        return evse.capabilities.length
            ? (ar ? "إمكانات نقطة الشحن المعلنة من الشريك: " : "Partner-reported EVSE capabilities: ") +
                evse.capabilities.join(" · ")
            : null;
    }
    function location(parent, item, metadata = null) {
        const card = document.createElement("article");
        card.className = "station-card";
        if (Number.isSafeInteger(metadata?.id))
            card.dataset.partnerLocationId = String(metadata.id);
        card.append(raw("h3", item.name || item.id));
        if (metadata?.provider_label_evidence === "PROVIDER_CONFIGURED_UNVERIFIED" &&
            typeof metadata.provider_label === "string" && metadata.provider_label.trim())
            line(card, "Roaming configured provider", metadata.provider_label);
        card.append(
            raw(
                "p",
                [item.address, item.city, item.country]
                    .filter(Boolean)
                    .join(" · "),
            ),
        );
        line(
            card,
            "Roaming coordinates",
            `${item.latitude}, ${item.longitude}`,
        );
        line(card, "Roaming source updated", item.last_updated);
        if (metadata?.distance_basis === "great_circle" && Number.isFinite(Number(metadata.distance_km)))
            line(card, "Roaming straight-line distance", `${Number(metadata.distance_km).toFixed(2)} km`);
        if (Number.isSafeInteger(metadata?.reported_source_age_minutes) && metadata.reported_source_age_minutes >= 0)
            line(card, "Roaming partner source age", "", "Roaming non-live age minutes", {
                minutes: metadata.reported_source_age_minutes,
            });
        if (metadata?.source_clock_evidence === "PARTNER_CLOCK_AHEAD")
            card.append(ui("p", "Roaming partner clock ahead warning"));
        else if (metadata?.source_clock_evidence === "SOURCE_TIMESTAMP_UNKNOWN")
            card.append(ui("p", "Roaming partner time unknown warning"));
        else if (Number.isSafeInteger(metadata?.reported_source_age_minutes) && metadata.reported_source_age_minutes >= 1440)
            card.append(ui("p", "Roaming stale partner source warning"));
        if (Number.isSafeInteger(metadata?.received_age_minutes) && metadata.received_age_minutes >= 0)
            line(card, "Roaming receipt age", "", "Roaming non-live age minutes", {
                minutes: metadata.received_age_minutes,
            });
        const policy = raw('p', window.EvPartnerCatalogPolicy?.text(metadata?.catalog_age_policy, document.documentElement.lang === 'ar') || 'Catalog-age policy unavailable.');
        policy.dataset.en = window.EvPartnerCatalogPolicy?.text(metadata?.catalog_age_policy, false) || 'Catalog-age policy unavailable.';
        policy.dataset.ar = window.EvPartnerCatalogPolicy?.text(metadata?.catalog_age_policy, true) || 'سياسة عمر الكتالوج غير متاحة.';
        card.append(policy);
        for (const evse of item.evses || []) {
            const group = document.createElement("div");
            line(group, "Roaming EVSE", evse.uid);
            line(group, "Roaming reported status", evse.reported_status);
            const capabilityEn = evseCapabilities(evse, false);
            if (capabilityEn) {
                const capabilityAr = evseCapabilities(evse, true);
                const capabilities = raw("p", document.documentElement.lang === "ar" ? capabilityAr : capabilityEn);
                capabilities.dataset.en = capabilityEn;
                capabilities.dataset.ar = capabilityAr;
                group.append(capabilities);
            }
            for (const connector of evse.connectors || []) {
                line(group, "Roaming connector", `${connector.id} · ${connector.standard}`);
                const en = connectorRatings(connector, false);
                if (en) {
                    const ar = connectorRatings(connector, true);
                    const rating = raw("p", document.documentElement.lang === "ar" ? ar : en);
                    rating.dataset.en = en;
                    rating.dataset.ar = ar;
                    group.append(rating);
                }
            }
            card.append(group);
        }
        card.append(ui("p", "Roaming unknown availability"));
        parent.append(card);
    }
    function discoverySearch() {
        const form = document.createElement("form");
        const field = (title, input) => {
            const label = ui("label", title);
            label.append(input);
            form.append(label);
            return input;
        };
        const query = document.createElement("input");
        query.name = "partner_q";
        query.maxLength = 80;
        query.value = catalogFilters.q || "";
        field("Search partner locations", query);
        const country = document.createElement("input");
        country.name = "partner_country";
        country.maxLength = 3;
        country.pattern = "[a-zA-Z]{3}";
        country.value = catalogFilters.country || "";
        field("Country code (e.g. ARE)", country);
        const connector = document.createElement("select");
        connector.name = "partner_connector";
        for (const [value, title] of [
            ["", "All connectors"],
            ["IEC_62196_T2_COMBO", "CCS2"],
            ["IEC_62196_T1_COMBO", "CCS1"],
            ["IEC_62196_T2", "Type 2"],
            ["CHADEMO", "CHAdeMO"],
        ]) {
            const option = ui("option", title);
            option.value = value;
            connector.append(option);
        }
        connector.value = catalogFilters.connector_standard || "";
        field("Connector", connector);
        const reportedStatus = document.createElement("select");
        reportedStatus.name = "reported_evse_status";
        for (const state of ["", "AVAILABLE", "BLOCKED", "CHARGING", "INOPERATIVE", "OUTOFORDER", "PLANNED", "REMOVED", "RESERVED", "UNKNOWN"]) {
            const option = ui("option", state || "Any partner-reported state");
            option.value = state;
            reportedStatus.append(option);
        }
        reportedStatus.value = catalogFilters.reported_evse_status || "";
        field("Partner-reported EVSE state (unverified, not live)", reportedStatus);
        const provider = document.createElement("input");
        provider.name = "partner_provider";
        provider.maxLength = 80;
        provider.value = catalogFilters.provider || "";
        field("Partner network label (unverified)", provider);
        const maxSourceAge = document.createElement("input");
        maxSourceAge.name = "max_source_age_hours";
        maxSourceAge.type = "number";
        maxSourceAge.step = "1";
        maxSourceAge.min = "1";
        maxSourceAge.max = "168";
        maxSourceAge.value = catalogFilters.max_source_age_hours || "";
        field("Maximum reported source age (hours, not live)", maxSourceAge);
        // Optional coordinates are a single grouped filter. They never request device location.
        const latitude = document.createElement("input");
        const longitude = document.createElement("input");
        const radius = document.createElement("input");
        for (const [input, name, min, max, value, label] of [
            [latitude, "latitude", -90, 90, catalogFilters.latitude, "Partner search latitude"],
            [longitude, "longitude", -180, 180, catalogFilters.longitude, "Partner search longitude"],
            [radius, "radius_km", 1, 200, catalogFilters.radius_km, "Partner search radius km"],
        ]) {
            input.name = name;
            input.type = "number";
            input.step = "any";
            input.min = String(min);
            input.max = String(max);
            input.value = value ?? "";
            field(label, input);
        }
        const nearby = [latitude, longitude, radius];
        const requireGroup = () => {
            const used = nearby.some(input => input.value.trim() !== "");
            for (const input of nearby) input.required = used;
        };
        for (const input of nearby) input.addEventListener("input", requireGroup);
        requireGroup();
        const submit = ui("button", "Search partner locations");
        submit.type = "submit";
        const clear = ui("button", "Clear partner filters");
        clear.type = "button";
        clear.onclick = () => {
            catalogFilters = {};
            void catalog(1, false);
        };
        form.append(submit, clear);
        form.onsubmit = async (event) => {
            event.preventDefault();
            submit.disabled = true;
            catalogFilters = {
                ...(query.value.trim() ? { q: query.value.trim() } : {}),
                ...(country.value.trim()
                    ? { country: country.value.trim().toUpperCase() }
                    : {}),
                ...(connector.value
                    ? { connector_standard: connector.value }
                    : {}),
                ...(reportedStatus.value ? { reported_evse_status: reportedStatus.value } : {}),
                ...(provider.value.trim() ? { provider: provider.value.trim() } : {}),
                ...(maxSourceAge.value.trim() ? { max_source_age_hours: maxSourceAge.value.trim() } : {}),
                ...(nearby.every(input => input.value.trim() !== "") ? {
                    latitude: latitude.value,
                    longitude: longitude.value,
                    radius_km: radius.value,
                } : {}),
            };
            await catalog(1);
        };
        return form;
    }
    async function catalog(page = 1, savedOnly = false) {
        const viewer = actor(),
            epoch = generation;
        if (savedOnly && viewer?.role !== "customer") return catalog(1, false);
        publicRequest?.abort();
        // Clear old partner pins before any refresh, filtering or revocation check.
        window.dispatchEvent(new CustomEvent("roaming-map-data", { detail: [] }));
        const request = new AbortController();
        publicRequest = request;
        publicRoot.setAttribute("aria-busy", "true");
        publicRoot.replaceChildren(
            ui("h2", "Roaming discovery"),
            ui("p", "Roaming disclaimer"),
            ui("p", "Loading…"),
        );
        try {
            const result = await api(
                `roaming/${savedOnly ? "favorites" : "locations"}?${new URLSearchParams({ ...(!savedOnly ? catalogFilters : {}), page: String(page) })}`,
                "GET",
                undefined,
                request.signal,
            );
            if (request.signal.aborted) return;
            if (
                savedOnly &&
                !result.data.length &&
                result.last_page >= 1 &&
                page > result.last_page
            )
                return catalog(result.last_page, true);
            let favorites = new Set();
            if (viewer?.role === "customer" && result.data.length) {
                if (savedOnly)
                    favorites = new Set(result.data.map((row) => row.id));
                else {
                    const status = await api(
                        "roaming/favorites/status",
                        "POST",
                        { record_ids: result.data.map((row) => row.id) },
                        request.signal,
                    );
                    favorites = new Set(status.favorite_record_ids);
                }
            }
            if (
                request.signal.aborted ||
                (viewer?.role === "customer" &&
                    (epoch !== generation ||
                        actor()?.id !== viewer?.id ||
                        actor()?.role !== "customer"))
            )
                return;
            publicRoot.replaceChildren(
                ui("h2", "Roaming discovery"),
                ui("p", "Roaming disclaimer"),
            );
            button(publicRoot, "Refresh", () => catalog(page, savedOnly));
            if (viewer?.role === "customer") {
                const toggle = button(
                    publicRoot,
                    savedOnly
                        ? "All partner locations"
                        : "Saved partner locations",
                    () => catalog(1, !savedOnly),
                );
                toggle.dataset.privateRoaming = "";
            }
            if (viewer?.role === "customer") {
                const history = button(
                    publicRoot,
                    "Review sandbox history",
                    () => sandboxWorkspace(),
                );
                history.dataset.privateRoaming = "";
            }
            if (!savedOnly) publicRoot.append(discoverySearch());
            const content = document.createElement("div");
            if (savedOnly) content.dataset.privateRoaming = "";
            const list = document.createElement("div");
            list.className = "station-grid";
            const mapRows = [];
            for (const row of result.data) {
                // Fail closed if a future API changes the safety contract.
                if (
                    row.evidence !== "PARTNER_REPORTED_UNVERIFIED" ||
                    row.availability !== "unknown" ||
                    row.remote_control !== false ||
                    row.reservable !== false
                )
                    throw new Error("Unexpected roaming capability.");
                if (row.location_available === false) {
                    const card = document.createElement("article");
                    card.append(
                        ui("p", "Saved partner location is unavailable"),
                    );
                    list.append(card);
                } else {
                    mapRows.push(row);
                    location(list, row.location, row);
                    line(
                        list.lastElementChild,
                        "Roaming received",
                        row.received_at,
                    );
                }
                if (viewer?.role === "customer") {
                    const saved = favorites.has(row.id);
                    const save = button(
                        list.lastElementChild,
                        saved
                            ? "Remove saved partner location"
                            : "Save partner location",
                        async () => {
                            if (
                                epoch !== generation ||
                                actor()?.id !== viewer.id ||
                                actor()?.role !== "customer"
                            )
                                return;
                            try {
                                await api(
                                    "roaming/favorites/" + row.id,
                                    saved ? "DELETE" : "PUT",
                                );
                                if (
                                    epoch === generation &&
                                    actor()?.id === viewer.id
                                )
                                    await catalog(page, savedOnly);
                            } catch (e) {
                                if (
                                    epoch === generation &&
                                    actor()?.id === viewer.id &&
                                    save.isConnected
                                ) {
                                    save.dataset.uncertain = "true";
                                    const note = ui(
                                        "p",
                                        "Saved location update uncertain. Refresh to check.",
                                    );
                                    note.dataset.privateRoaming = "";
                                    save.parentElement.append(note);
                                }
                                throw e;
                            }
                        },
                    );
                    save.dataset.privateRoaming = "";
                    if (row.location_available !== false) {
                        const offers = button(
                            list.lastElementChild,
                            "View sandbox offers",
                            () => sandboxWorkspace(row.id),
                        );
                        offers.dataset.privateRoaming = "";
                    }
                }
            }
            if (!result.data.length)
                list.append(
                    ui(
                        "p",
                        savedOnly
                            ? "No saved partner locations"
                            : Object.keys(catalogFilters).length
                              ? "No matching partner locations"
                              : "No published roaming locations",
                    ),
                );
            content.append(list);
            window.dispatchEvent(new CustomEvent("roaming-map-data", { detail: mapRows }));
            pager(content, result, (page) => catalog(page, savedOnly));
            publicRoot.append(content);
        } catch (e) {
            if (!request.signal.aborted) {
                publicRoot.replaceChildren(
                    ui("h2", "Roaming discovery"),
                    ui("p", "Roaming load failed"),
                );
                button(publicRoot, "Retry", () => catalog(page, savedOnly));
            }
        } finally {
            if (publicRequest === request)
                publicRoot.removeAttribute("aria-busy");
        }
    }
    window.addEventListener("partner-nearby-search", (event) => {
        if (!publicRoot.isConnected) return;
        const candidate = event.detail;
        if (!candidate || typeof candidate !== "object") return;
        const latitude = Number(candidate.latitude);
        const longitude = Number(candidate.longitude);
        const radius = Number(candidate.radius_km);
        if (![latitude, longitude, radius].every(Number.isFinite) ||
            Math.abs(latitude) > 90 || Math.abs(longitude) > 180 ||
            radius < 1 || radius > 200) return;
        // Explicit map-to-partner search is independent of stale text/country
        // filters, but never bypasses server-side partner authorization.
        catalogFilters = {
            latitude: latitude.toFixed(6),
            longitude: longitude.toFixed(6),
            radius_km: String(radius),
        };
        void catalog(1, false);
    });
    // This private workspace never changes the public discovery capability contract.
    let roamingPending = null,
        roamingVersion = 0;
    const roamingAttempts = new WeakMap();
    function sandboxContract(row) {
        if (
            row.evidence !== "SANDBOX_PARTNER_UNVERIFIED" ||
            row.billing_eligible !== false ||
            row.live_commands_enabled !== false ||
            (row.local_invoice_created !== false &&
                !(
                    row.local_invoice_created === true &&
                    Number.isInteger(row.test_invoice_id) &&
                    row.test_invoice_id > 0 &&
                    row.test_invoice_evidence ===
                        "SIMULATED_CANONICAL_LEDGER" &&
                    row.real_payment_processed === false
                )) ||
            (row.local_invoice_created === false &&
                row.test_invoice_id != null) ||
            row.physical_charging_verified !== false
        )
            throw new Error("Unexpected sandbox capability.");
        return row;
    }
    async function sandboxWorkspace(
        locationId = null,
        providerId = null,
        page = 1,
    ) {
        const { id: viewerId, role: viewerRole } = actor() ?? {};
        if (document.hidden || viewerId == null ||
            (providerId ? !["admin", "vendor"].includes(viewerRole) : viewerRole !== "customer")) return;
        const epoch = generation,
            version = ++roamingVersion;
        publicRoot
            .querySelectorAll("[data-roaming-sandbox]")
            .forEach((n) => n.remove());
        const panel = document.createElement("section");
        panel.dataset.privateRoaming = "";
        panel.dataset.roamingSandbox = "";
        const target = providerId ? privateRoot : publicRoot;
        target
            .querySelectorAll("[data-roaming-sandbox]")
            .forEach((n) => n.remove());
        target.append(panel);
        const sameViewer = () => {
            const active = actor();
            return epoch === generation &&
                active?.id === viewerId && active?.role === viewerRole;
        };
        const current = () => sameViewer() && version === roamingVersion &&
            !document.hidden && panel.isConnected;
        sandboxClear = () => { if (panel.isConnected) panel.remove(); };
        const ownsRequest = pending => pending?.actorId === viewerId && pending?.actorRole === viewerRole;
        const title = () => {
            panel.replaceChildren(
                ui("h3", "Sandbox roaming activity"),
                ui("p", "Sandbox roaming warning"),
            );
        };
        title();
        panel.append(ui("p", "Loading…"));
        const request = async (path, method = "GET", body) => {
            if (!current()) return null;
            const data = await api(path, method, body);
            return current() ? data : null;
        };
        const mutate = async (path, method, body) => {
            if (!current() || roamingPending) return;
            // Frozen identity is retained until an authoritative response. Never create
            // a replacement START or STOP after a lost HTTP response.
            roamingPending = {
                path,
                method,
                body: Object.freeze({ ...body }),
                actorId: viewerId,
                actorRole: viewerRole,
            };
            await retryPending();
        };
        const pendingControls = () => {
            if (!ownsRequest(roamingPending)) return;
            const frozen = roamingPending;
            const uncertainty = ui("p", "Sandbox response uncertain");
            panel.append(uncertainty);
            const retry = button(panel, "Retry same sandbox request", retryPending);
            const attempt = roamingAttempts.get(frozen);
            if (attempt) {
                retry.disabled = true;
                const enable = () => {
                    if (current() && retry.isConnected && roamingPending === frozen)
                        retry.disabled = false;
                };
                void attempt.then(acknowledged => {
                    if (!acknowledged) return enable();
                    if (current() && retry.isConnected) {
                        uncertainty.remove();
                        retry.remove();
                    }
                }, enable);
            }
        };
        const retryPending = async () => {
            const frozen = roamingPending;
            if (!current() || !ownsRequest(frozen) || roamingAttempts.has(frozen)) return;
            panel
                .querySelectorAll("button")
                .forEach((n) => (n.disabled = true));
            try {
                // A retired view may settle its own reservation without rendering its receipt.
                const attempt = Promise.resolve(api(
                    frozen.path,
                    frozen.method,
                    frozen.body,
                )).then(row => {
                    if (!sameViewer() || roamingPending !== frozen) return false;
                    if (!current() && !(frozen.path.endsWith("/sandbox-reservations") &&
                        row?.intent_kind === "reservation" &&
                        Number.isSafeInteger(row.id) && row.id > 0 &&
                        row.evse_uid === frozen.body.evse_uid &&
                        row.connector_id === frozen.body.connector_id &&
                        row.reservation_billing_supported === false &&
                        row.real_payment_processed === false)) return false;
                    sandboxContract(row);
                    roamingPending = null;
                    return true;
                }).finally(() => roamingAttempts.delete(frozen));
                roamingAttempts.set(frozen, attempt);
                const acknowledged = await attempt;
                if (!acknowledged || !current()) return;
                await sandboxWorkspace(null, providerId);
            } catch (e) {
                if (!current()) return;
                // The server enforces one unresolved order per driver and EVSE even
                // after navigation or app restart. Resolution never resends source work.
                title();
                pendingControls();
                button(panel, "Review sandbox history", () =>
                    sandboxWorkspace(null, providerId),
                );
                notice(e);
            }
        };
        const display = (row) => {
            sandboxContract(row);
            const card = document.createElement("article");
            card.dataset.sandboxOrder = row.id;
            card.className = "station-card";
            card.append(
                raw(
                    "h4",
                    `${row.location_name} · ${row.evse_uid} / ${row.connector_id}`,
                ),
            );
            for (const [label, value] of [
                ["Sandbox order state", row.state],
                ["Sandbox token state", row.token_state],
                ["Roaming reported status", row.source_status],
                ["Sandbox reported energy Wh", row.energy_wh],
                ["Sandbox source observed", row.source_observed_at],
                ["Sandbox reconciliation", row.reconciliation_state],
            ])
                line(card, label, value);
            const history = document.createElement('section');
            card.append(history);
            let historyThrough = null, historySequence = 0;
            meterViews.set(card, () => { historySequence++; historyThrough = null; history.replaceChildren(); });
            const meterHistory = async (page = 1) => {
                if (!current() || document.hidden || !card.isConnected || !Number.isSafeInteger(row.id) || row.id < 1) return;
                const sequence = ++historySequence;
                history.replaceChildren(ui('p', 'Loading…'));
                const path = providerId ? `ocpi/providers/${providerId}/sandbox-orders/${row.id}/meter-history` : `roaming/sandbox-orders/${row.id}/meter-history`;
                const report = await request(`${path}?page=${page}${historyThrough === null ? "" : "&through=" + historyThrough}`);
                if (!report || !current() || !card.isConnected || sequence !== historySequence) return;
                if (report.scope !== 'roaming_source_meter_history' || report.order_id !== row.id || report.evidence !== 'PARTNER_REPORTED_UNVERIFIED' || report.coverage !== 'ACCEPTED_VERSIONS_SINCE_INSTRUMENTATION' ||
                    (!Number.isSafeInteger(report.through_id) || report.through_id < 0 || (historyThrough !== null && report.through_id !== historyThrough)) || ['backfilled','physical_energy_verified','billing_authority','commands_sent'].some(k => report[k] !== false) || typeof report.source_bound !== 'boolean' ||
                    !Array.isArray(report.observations?.data) || report.observations.data.length > 25 || report.observations.current_page !== page || !Number.isSafeInteger(report.observations.last_page) || report.observations.last_page < 1) throw Error('Unexpected source history.');
                for (const point of report.observations.data) {
                    if (!['PENDING','ACTIVE','COMPLETED','INVALID','RESERVATION'].includes(point.status) ||
                        ['meter_regressed','precision_requires_review','source_clock_ahead'].some(k => typeof point[k] !== 'boolean') || typeof point.source_updated_at !== 'string' || typeof point.received_at !== 'string' ||
                        (point.reported_energy_kwh !== null && (typeof point.reported_energy_kwh !== 'string' || !/^(0|[1-9][0-9]{0,6})(?:\.[0-9]{1,9})?$/.test(point.reported_energy_kwh)))) throw Error('Unexpected meter observation.');
                }
                historyThrough = report.through_id;
                history.replaceChildren(ui('h5', 'Recorded source meter history'), ui('p', 'Source meter history disclaimer'));
                for (const point of report.observations.data) {
                    const entry = document.createElement('article');
                    entry.append(raw('p', `${point.status} · ${point.reported_energy_kwh ?? '—'} kWh`));
                    line(entry, 'Source meter timestamp', point.source_updated_at); line(entry, 'Source meter received', point.received_at);
                    if (point.meter_regressed) entry.append(ui('p', 'Source meter decreased'));
                    if (point.precision_requires_review) entry.append(ui('p', 'Source meter precision review'));
                    if (point.source_clock_ahead) entry.append(ui('p', 'Source meter clock ahead'));
                    history.append(entry);
                }
                if (!report.observations.data.length) history.append(ui('p', 'No recorded source meter observations'));
                pager(history, report.observations, meterHistory);
            };
            button(card, 'Recorded source meter history', () => { historyThrough = null; return meterHistory(); });
            if (row.intent_kind === "reservation") {
                card.append(ui("p", "Reservation preauthorization notice"));
                line(card, "Reservation expires", row.reservation_expires_at);
                if (row.reservation_source_cancelled === true)
                    card.append(ui("p", "Partner cancelled reservation"));
                card.append(
                    ui(
                        "p",
                        row.reservation_closed === true
                            ? "Reservation source closure observed"
                            : "Reservation capacity awaits source proof",
                    ),
                );
                if (!providerId && row.can_cancel_reservation === true)
                    button(card, "Cancel sandbox reservation", async () => {
                        if (!confirm(EvLocale.text("Reservation cancel confirmation")))
                            return;
                        await mutate(
                            `roaming/sandbox-orders/${row.id}/cancel-reservation`,
                            "POST",
                            { request_key: crypto.randomUUID(), consent: true },
                        );
                    }).disabled = !!roamingPending;
            }
            if (row.start_consent_current === false && !["source_active", "source_completed"].includes(row.state))
                card.append(ui("p", "Roaming start authorization revoked"));
            if (row.reported_cost)
                line(
                    card,
                    "Sandbox reported cost",
                    JSON.stringify(row.reported_cost),
                );
            for (const cmd of row.commands || [])
                card.append(
                    raw(
                        "p",
                        `${cmd.action} · ${cmd.state} · ${cmd.transport_result ?? "—"} · ${cmd.callback_result ?? "—"}`,
                    ),
                );
            if (
                (!providerId && row.can_preview_test_invoice === true) ||
                row.test_invoice_id
            ) {
                const invoiceArea = document.createElement("section");
                card.append(invoiceArea);
                if (providerId && row.test_invoice_id)
                    button(card, "View simulated roaming invoice", () =>
                        openInvoice?.(row.test_invoice_id),
                    );
                else
                    button(card, "Review simulated roaming invoice", () => {
                        if (
                            !current() ||
                            roamingPending ||
                            typeof openInvoice !== "function"
                        )
                            return;
                        window.mountOcpiTestInvoice({
                            container: invoiceArea,
                            api,
                            ui,
                            actor,
                            orderId: row.id,
                            current,
                            openInvoice,
                        });
                    }).disabled = !!roamingPending;
            }
            if (!providerId) {
                button(card, "Refresh sandbox source", async () => {
                    const updated = await request(
                        `roaming/sandbox-orders/${row.id}/reconcile`,
                        "POST",
                        {},
                    );
                    if (updated) await sandboxWorkspace();
                });
                if (row.can_stop === true)
                    button(card, "Request sandbox stop", async () => {
                        if (
                            !confirm(EvLocale.text("Sandbox stop confirmation"))
                        )
                            return;
                        await mutate(
                            `roaming/sandbox-orders/${row.id}/stop`,
                            "POST",
                            { request_key: crypto.randomUUID() },
                        );
                    }).disabled = !!roamingPending;
                if (row.can_revoke === true || row.can_complete_source_revocation === true)
                    button(card, row.can_complete_source_revocation === true ? "Complete sandbox source deactivation" : "Revoke sandbox authority", async () => {
                        if (
                            !confirm(
                                EvLocale.text("Sandbox revoke confirmation"),
                            )
                        )
                            return;
                        await mutate(
                            `roaming/sandbox-orders/${row.id}/authority`,
                            "DELETE",
                            {},
                        );
                    }).disabled = !!roamingPending;
            }
            panel.append(card);
        };
        try {
            if (locationId && !roamingPending) {
                const result = await request(
                    `roaming/locations/${locationId}/sandbox-offers`,
                );
                if (!result) return;
                if (
                    result.evidence !== "SANDBOX_PARTNER_UNVERIFIED" ||
                    result.live_commands_enabled !== false ||
                    result.billing_eligible !== false
                )
                    throw new Error("Unexpected sandbox offer.");
                title();
                line(panel, "Roaming provider", result.provider_name);
                for (const offer of result.offers) {
                    const form = document.createElement("form");
                    form.dataset.sandboxOffer = "";
                    form.append(
                        raw(
                            "p",
                            `${offer.evse_uid} / ${offer.connector_id} · ${offer.tariff_id}`,
                        ),
                    );
                    // Exact server tariff strings are displayed; no client billing math.
                    line(form, "Currency", offer.tariff.currency);
                    for (const element of offer.tariff.elements || []) {
                        for (const price of element.price_components || []) {
                            const unit = {
                                ENERGY: "per kWh",
                                TIME: "per charging hour",
                                PARKING_TIME: "per parking hour",
                                FLAT: "per session",
                            }[price.type];
                            line(
                                form,
                                "Reported tariff",
                                `${price.price} ${offer.tariff.currency} · `,
                                unit || "Unit unavailable",
                            );
                            const energyStep = price.type === "ENERGY";
                            line(
                                form,
                                "Billing step",
                                `${price.step_size} · ${energyStep ? "Wh" : ""}`,
                                energyStep ? null : price.type === "FLAT" ? "session" : "seconds",
                            );
                            line(
                                form,
                                "VAT percent",
                                price.vat ?? "",
                                price.vat == null ? "Not reported" : null,
                            );
                        }
                    }
                    const label = ui("label", "Sandbox explicit consent");
                    const consent = document.createElement("input");
                    consent.type = "checkbox";
                    consent.required = true;
                    label.prepend(consent);
                    form.append(label);
                    const submit = ui("button", "Start sandbox roaming");
                    submit.type = "submit";
                    form.append(submit);
                    form.onsubmit = async (e) => {
                        e.preventDefault();
                        if (!current() || !consent.checked || roamingPending)
                            return;
                        submit.disabled = true;
                        await mutate(
                            `roaming/locations/${locationId}/sandbox-orders`,
                            "POST",
                            {
                                request_key: crypto.randomUUID(),
                                evse_uid: offer.evse_uid,
                                connector_id: offer.connector_id,
                                tariff_id: offer.tariff_id,
                                offer_hash: offer.offer_hash,
                                terms_version: offer.terms_version,
                                consent: true,
                            },
                        );
                    };
                    panel.append(form);
                    if (
                        result.reservation_supported === true &&
                        offer.reservation_supported === true &&
                        result.reservation_terms_version ===
                            "sandbox-reservation-preauthorization-v1"
                    ) {
                        const reservation = document.createElement("form");
                        reservation.dataset.sandboxReservation = "";
                        reservation.append(
                            ui("h4", "Sandbox reservation"),
                            ui("p", "Reservation preauthorization notice"),
                        );
                        const duration = document.createElement("select");
                        duration.name = "reservation-duration";
                        for (const minutes of [5, 10, 15]) {
                            const option = document.createElement("option");
                            option.value = String(minutes);
                            option.textContent = String(minutes);
                            duration.append(option);
                        }
                        const durationLabel = ui("label", "Reservation minutes");
                        durationLabel.append(duration);
                        reservation.append(durationLabel);
                        const approval = ui("label", "Reservation explicit consent"),
                            checked = document.createElement("input");
                        checked.type = "checkbox";
                        checked.required = true;
                        approval.prepend(checked);
                        reservation.append(approval);
                        const book = ui("button", "Reserve sandbox EVSE");
                        book.type = "submit";
                        reservation.append(book);
                        reservation.onsubmit = async (event) => {
                            event.preventDefault();
                            if (!current() || !checked.checked || roamingPending) return;
                            book.disabled = true;
                            await mutate(
                                `roaming/locations/${locationId}/sandbox-reservations`,
                                "POST",
                                {
                                    request_key: crypto.randomUUID(),
                                    evse_uid: offer.evse_uid,
                                    connector_id: offer.connector_id,
                                    tariff_id: offer.tariff_id,
                                    offer_hash: offer.offer_hash,
                                    terms_version: result.reservation_terms_version,
                                    consent: true,
                                    duration_minutes: Number(duration.value),
                                },
                            );
                        };
                        panel.append(reservation);
                    }
                }
                if (!result.offers.length)
                    panel.append(ui("p", "No approved sandbox offers"));
                if (result.truncated)
                    panel.append(ui("p", "Sandbox offer limit reached"));
                button(panel, "Review sandbox history", () =>
                    sandboxWorkspace(),
                );
            } else {
                const result = await request(
                    providerId
                        ? `ocpi/providers/${providerId}/sandbox-orders?page=${page}`
                        : `roaming/sandbox-orders?page=${page}`,
                );
                if (!result) return;
                title();
                pendingControls();
                button(panel, "Refresh", () =>
                    sandboxWorkspace(null, providerId, page),
                );
                for (const row of result.data) display(row);
                if (!result.data.length)
                    panel.append(ui("p", "No sandbox activity"));
                pager(panel, result, (p) =>
                    sandboxWorkspace(null, providerId, p),
                );
            }
        } catch (e) {
            if (current()) {
                title();
                pendingControls();
                panel.append(ui("p", "Sandbox activity unavailable"));
                button(panel, "Review sandbox history", () =>
                    sandboxWorkspace(null, providerId),
                );
                notice(e);
            }
        }
    }
    function clear() {
        clearMeterViews(); meterViews.clear();
        generation++;
        publicRequest?.abort();
        window.dispatchEvent(new CustomEvent("roaming-map-data", { detail: [] }));
        window.resetOcpiTestInvoiceViews?.(actor()?.id ?? null);
        roamingVersion++;
        roamingPending = null;
        details++;
        privateRequest?.abort();
        privateRoot.replaceChildren();
        privateRoot.hidden = true;
        publicRoot
            .querySelectorAll("[data-private-roaming]")
            .forEach((node) => node.remove());
    }
    async function registration(parent, epoch, signal) {
        const viewerId = actor()?.id;
        if (document.hidden || !parent.isConnected || actor()?.role !== "admin") return;
        const box = document.createElement("section");
        let retired = false;
        const current = () => epoch === generation && box.isConnected &&
            !document.hidden && !retired && actor()?.id === viewerId && actor()?.role === "admin";
        registrationClear = () => {
            retired = true;
            if (box.isConnected) box.replaceChildren();
        };
        box.dataset.ocpiRegistration = "";
        parent.append(box);
        box.append(
            ui("h3", "Register roaming provider"),
            ui("p", "Roaming registration disclaimer"),
            ui("p", "Loading…"),
        );
        try {
            const [connections, owners] = await Promise.all([
                api("ocpi/connection-options", "GET", undefined, signal),
                api("ocpi/owner-options?page=1", "GET", undefined, signal),
            ]);
            if (!current()) return;
            box.replaceChildren(
                ui("h3", "Register roaming provider"),
                ui("p", "Roaming registration disclaimer"),
            );
            const options = connections.data.filter(
                (c) => c.configuration_valid && !c.assigned,
            );
            if (!options.length) {
                box.append(ui("p", "No approved roaming connections"));
                return;
            }
            const form = document.createElement("form");
            const field = (label, name, control) => {
                const wrapper = document.createElement("label");
                control.name = name;
                control.required = true;
                wrapper.append(ui("span", label), control);
                form.append(wrapper);
                return control;
            };
            const connection = field(
                "Approved connection",
                "connection_key",
                document.createElement("select"),
            );
            for (const option of options) {
                const node = raw("option", option.key);
                node.value = option.key;
                connection.append(node);
            }
            const owner = field(
                "Provider vendor",
                "owner_id",
                document.createElement("select"),
            );
            const ownerStatus = document.createElement("div");
            const ownerSearch = document.createElement("input");
            ownerSearch.name = "owner_search";
            ownerSearch.maxLength = 80;
            const searchLabel = document.createElement("label");
            searchLabel.append(ui("span", "Search provider vendors"), ownerSearch);
            form.append(searchLabel, ownerStatus);
            let ownerPage = 1,
                ownerGeneration = 0;
            async function showOwners(result) {
                owner.replaceChildren();
                for (const item of result.data) {
                    const node = raw("option", `${item.name} · #${item.id}`);
                    node.value = item.id;
                    owner.append(node);
                }
                owner.disabled = !result.data.length;
                ownerStatus.replaceChildren();
                if (!result.data.length)
                    ownerStatus.append(ui("span", "No provider vendors"));
                pager(ownerStatus, result, async (page) => {
                    ownerPage = page;
                    await loadOwners();
                });
            }
            async function loadOwners() {
                if (!current()) return;
                const version = ++ownerGeneration;
                owner.disabled = true;
                save.disabled = true;
                ownerStatus.replaceChildren(ui("p", "Loading…"));
                try {
                    const result = await api(
                        `ocpi/owner-options?page=${ownerPage}&q=${encodeURIComponent(ownerSearch.value.trim())}`,
                        "GET",
                        undefined,
                        signal,
                    );
                    if (!current() || version !== ownerGeneration) return;
                    await showOwners(result);
                } catch (e) {
                    if (current() && version === ownerGeneration) {
                        owner.replaceChildren();
                        ownerStatus.replaceChildren(
                            ui("p", "Roaming load failed"),
                        );
                        button(ownerStatus, "Retry", loadOwners);
                    }
                } finally {
                    if (current() && version === ownerGeneration)
                        save.disabled = !owner.value;
                }
            }
            button(form, "Search provider vendors", async () => {
                ownerPage = 1;
                await loadOwners();
            });
            const name = field(
                "Provider name",
                "name",
                document.createElement("input"),
            );
            name.maxLength = 150;
            const save = ui("button", "Register roaming provider");
            save.type = "submit";
            form.append(save);
            form.onsubmit = async (event) => {
                event.preventDefault();
                const canSubmit = () => current() && form.isConnected && !owner.disabled && !save.disabled && !!owner.value;
                if (!canSubmit() || !form.reportValidity()) return;
                if (!confirm(EvLocale.text("Roaming registration confirmation")) || !canSubmit()) return;
                for (const control of form.elements) control.disabled = true;
                try {
                    await api("ocpi/providers", "POST", {
                        name: name.value.trim(),
                        owner_id: Number(owner.value),
                        connection_key: connection.value,
                        authorized: false,
                    });
                    if (current()) await providers();
                } catch (e) {
                    if (current()) {
                        box.replaceChildren(
                            ui("h3", "Register roaming provider"),
                            ui("p", "Roaming registration uncertain"),
                        );
                        button(box, "Refresh", () => providers());
                        notice(e);
                    }
                }
            };
            box.append(form);
            await showOwners(owners);
            save.disabled = !owner.value;
        } catch (e) {
            if (current()) {
                box.replaceChildren(
                    ui("p", "Roaming registration unavailable"),
                );
                button(box, "Retry", () => providers());
            }
        }
    }
    async function contractReview(provider, host) {
        const epoch = generation, version = ++details, viewer = actor();
        let busy = false, retired = false;
        if (document.hidden || !host.isConnected || !['admin','vendor'].includes(viewer?.role)) return;
        const clearReview = () => { retired = true; if (epoch === generation && version === details) host.replaceChildren(); };
        contractReviewClear = clearReview;
        const current = () => epoch === generation && version === details &&
            viewer?.id === actor()?.id && viewer?.role === actor()?.role && host.isConnected && !document.hidden && !retired;
        const path = 'ocpi/providers/' + provider.id + '/contract-review';
        const copy = (tag, label) => window.EvLocale.bind(raw(tag), label);
        const detail = (label, value) => {
            const row = raw('p');
            row.append(copy('span', label), raw('span', ' ' + value));
            return row;
        };
        host.replaceChildren(copy('h3', 'Internal partner contract review'),
            copy('p', 'Loading internal review evidence…'));
        let result;
        try {
            result = await api(path, 'GET', undefined, privateRequest?.signal);
        } catch (error) {
            if (current()) {
                host.replaceChildren(copy('p', 'Contract review unavailable. No approval is assumed.'));
                button(host, 'Refresh contract review', () => { if (current() && !busy) return contractReview(provider, host); });
            }
            return;
        }
        if (!current()) return;
        // Reject contradictory or upgraded capability claims, rather than
        // rendering the review record as an operator signature or live access.
        const safe = result && ['missing', 'internally_reviewed', 'revoked'].includes(result.state) &&
            Number.isSafeInteger(result.revision) && result.revision >= 0 &&
            typeof result.review_valid_for_current_owner === 'boolean' &&
            result.source === 'INTERNAL_MANUAL_DOCUMENT_DIGEST_ONLY' &&
            result.external_partner_acceptance_verified === false &&
            result.contract_legally_executed_verified === false &&
            result.live_roaming_enabled === false &&
            result.payment_authority === false &&
            result.automatic_partner_requests === 0 && result.operational_enforcement_available === false &&
            typeof result.administrative_authorization_review_required === 'boolean' &&
            (!result.review_valid_for_current_owner || result.state === 'internally_reviewed');
        if (!safe) {
            host.replaceChildren(copy('p', 'Inconsistent contract review evidence; refresh for review.'));
            button(host, 'Refresh contract review', () => { if (current() && !busy) return contractReview(provider, host); });
            return;
        }
        const status = {
            missing: 'Missing',
            internally_reviewed: 'Internally reviewed only',
            revoked: 'Internal review revoked'
        };
        const state = raw('p');
        state.append(copy('span', 'Review state:'), raw('span', ' '), copy('span', status[result.state]));
        host.replaceChildren(copy('h3', 'Internal partner contract review'),
            copy('p', 'This is an internal document digest review, NOT a signed contract, partner acceptance or authorization for live charging or payment.'),
            state,
            detail('Revision:', result.revision),
            copy('p', result.review_valid_for_current_owner
                ? 'Internal review is current for this vendor.'
                : 'No current internal review approval.'));
        host.append(copy('p', result.administrative_authorization_review_required
            ? 'Internal review is required for new administrative authorization.'
            : 'Internal review policy is not enabled.'));
        if (result.valid_until && /^\d{4}-\d{2}-\d{2}$/.test(result.valid_until))
            host.append(detail('Review valid until:', result.valid_until));
        button(host, 'Refresh contract review', () => { if (current() && !busy) return contractReview(provider, host); });
        const historyOutput = raw('div');
        let historyReadPending = false;
        const historyNotice = label => {
            const feedback = copy('p', label);
            feedback.setAttribute('role', 'status');
            historyOutput.replaceChildren(feedback);
        };
        async function loadHistory(page = 1) {
            if (!current() || busy || historyReadPending || !Number.isSafeInteger(page) || page < 1 || page > 100000) return;
            historyReadPending = true;
            let audit;
            try {
                audit = await api(path + '/history' + (page === 1 ? '' : '?page=' + page), 'GET', undefined, privateRequest?.signal);
            } catch (error) {
                if (current() && !busy) historyNotice('Private contract review history unavailable.');
                return;
            } finally {
                historyReadPending = false;
            }
            if (!current() || busy) return;
            const records = audit?.history;
            const valid = audit && audit.scope === 'private_ocpi_contract_review_history' &&
                audit.external_partner_acceptance_verified === false &&
                audit.contract_legally_executed_verified === false &&
                audit.live_roaming_enabled === false && audit.payment_authority === false &&
                records && records.current_page === page && Array.isArray(records.data) &&
                Number.isSafeInteger(records.total) && records.total >= 0 &&
                Number.isSafeInteger(records.last_page) && records.last_page <= 100000 && page <= records.last_page &&
                records.last_page === Math.max(1, Math.ceil(records.total / 25)) &&
                records.data.length === Math.min(25, Math.max(0, records.total - (page - 1) * 25)) &&
                audit.operational_enforcement_available === false &&
                audit.administrative_authorization_review_required === result.administrative_authorization_review_required &&
                audit.current_revision === result.revision &&
                records.data.every((row, index, rows) => Number.isSafeInteger(row?.revision) &&
                    row.revision >= 1 && row.revision <= audit.current_revision &&
                    (index === 0 || row.revision < rows[index - 1].revision) &&
                    ['review', 'revoke'].includes(row.decision) &&
                    (row.recorded_at === null || typeof row.recorded_at === 'string'));
            if (!valid) {
                historyNotice('Contract audit data require reconciliation; no partial history shown.');
                return;
            }
            const section = document.createElement('section');
            section.dataset.contractReviewHistory = '';
            section.append(copy('h4', 'Stored internal review decisions'));
            if (!records.data.length)
                section.append(copy('p', 'No reviews for this owner.'));
            for (const row of records.data) {
                const item = document.createElement('article');
                const receipt = raw('p');
                const clock = window.EvStationTime.bindServerEventTime(raw('time'), row.recorded_at);
                const instant = window.EvStationTime.serverEventDateTime(row.recorded_at);
                if (instant) clock.dateTime = instant;
                receipt.append(raw('span', '#' + row.revision + ' · '),
                    copy('span', row.decision === 'review' ? 'Internal review recorded' : 'Internal review withdrawal recorded'),
                    raw('span', ' · '), clock);
                item.append(receipt);
                if (viewer?.role === 'admin') {
                    if (typeof row.reference_id === 'string') item.append(raw('p', row.reference_id));
                    if (typeof row.reason === 'string') item.append(raw('p', row.reason));
                    if (typeof row.evidence_sha256 === 'string') item.append(raw('p', row.evidence_sha256));
                }
                section.append(item);
            }
            if (records.last_page > 1) {
                pager(section, records, target => {
                    if (historyOutput.firstChild === section) return loadHistory(target);
                });
            }
            historyOutput.replaceChildren(section);
        }
        button(host, 'Read contract review history', () => loadHistory());
        host.append(historyOutput);
        if (viewer?.role !== 'admin') return;

        function reviewForm(decision) {
            const form = document.createElement('form');
            form.dataset.contractReviewAction = decision;
            const field = (label, element) => {
                const wrapper = document.createElement('label');
                wrapper.append(copy('span', label), element);
                form.append(wrapper);
                element.required = true;
                return element;
            };
            let reference, digest, expiry;
            if (decision === 'review') {
                reference = field('Internal case reference', document.createElement('input'));
                reference.maxLength = 120;
                reference.pattern = '[A-Za-z0-9][A-Za-z0-9_.-]{5,119}';
                digest = field('Reviewed document SHA-256 digest', document.createElement('input'));
                digest.pattern = '[a-f0-9]{64}';
                digest.maxLength = 64;
                expiry = field('Review validity date (UTC)', document.createElement('input'));
                expiry.type = 'date';
            }
            const reason = field('Internal review reason', document.createElement('textarea'));
            reason.minLength = 15;
            reason.maxLength = 1000;
            const submit = document.createElement('button');
            submit.type = 'submit';
            window.EvLocale.bind(submit, decision === 'review'
                ? 'Record internal review'
                : 'Revoke internal review');
            form.append(submit);
            host.append(form);
            let attempted = false;
            form.onsubmit = async event => {
                event.preventDefault();
                if (!current() || !form.isConnected || busy || attempted || !form.reportValidity() ||
                    !confirm(window.EvLocale.text('Record a manual internal decision? This does not activate a roaming partner.'))) return;
                // A strong fresh identity prevents accidental replay after an
                // ambiguous transport response; never auto-retry a mutation.
                if (!window.crypto?.getRandomValues) {
                    host.replaceChildren(copy('p', 'Secure operation identity unavailable.'));
                    return;
                }
                const bytes = window.crypto.getRandomValues(new Uint8Array(16));
                const identity = Array.from(bytes, value => value.toString(16).padStart(2, '0')).join('');
                const payload = {
                    decision, reason: reason.value, expected_revision: result.revision,
                    idempotency_key: identity
                };
                if (decision === 'review') {
                    payload.reference_id = reference.value;
                    payload.evidence_sha256 = digest.value;
                    payload.valid_until = expiry.value;
                }
                attempted = true;
                busy = true;
                for (const control of host.querySelectorAll('form input, form textarea, form button')) control.disabled = true;
                reason.value = '';
                if (reference) { reference.value = ''; digest.value = ''; expiry.value = ''; }
                try {
                    await api(path, 'POST', payload, privateRequest?.signal);
                    if (current()) await contractReview(provider, host);
                } catch (error) {
                    if (current()) {
                        busy = false;
                        host.replaceChildren(copy('p', 'Contract review outcome uncertain. Refresh before any further decision.'));
                        button(host, 'Refresh contract review', () => { if (current() && !busy) return contractReview(provider, host); });
                        notice(error);
                    }
                }
            };
        }
        reviewForm('review');
        if (result.state === 'internally_reviewed') {
            if (result.administrative_authorization_review_required && provider.authorized)
                host.append(copy('p', 'Revoke provider authorization before withdrawing the review.'));
            else reviewForm('revoke');
        }
    }

    async function cpoCatalog(provider, host) {
        const viewer = actor(), epoch = generation, version = ++details;
        const current = () => epoch === generation && version === details && host.isConnected
            && !document.hidden && !retired && actor()?.id === viewer?.id && actor()?.role === "admin";
        const language = () => document.documentElement.lang === "ar" ? "ar" : "en";
        const t = (en, ar) => ({en, ar});
        const node = (tag, text) => {
            const element = document.createElement(tag);
            if (typeof text === "string") element.textContent = text;
            else if (text) {
                element.dataset.en = text.en;
                element.dataset.ar = text.ar;
                element.textContent = text[language()];
            }
            return element;
        };
        const root = node("section");
        root.dataset.cpoCatalog = "";
        host.replaceChildren(root);
        contractReviewClear = () => { retired = true; if (epoch === generation && version === details) host.replaceChildren(); };
        const path = `ocpi/providers/${provider.id}/cpo-catalog`;
        let page = 1, busy = false, uncertain = false, retired = false;
        const title = t("CPO catalog publications", "منشورات كتالوج مشغّل الشحن");
        const moduleName = module => ({
            locations: t("Location", "الموقع"), tariffs: t("Tariff", "التعرفة"),
            sessions: t("Final session", "جلسة نهائية"), cdrs: t("Charge detail record", "سجل تفاصيل الشحن"),
        })[module];

        const action = (parent, label, work, confirmText) => {
            const control = node("button", label);
            control.type = "button";
            parent.append(control);
            control.onclick = async () => {
                if (busy || !current() || !control.isConnected || (uncertain && confirmText) || (confirmText && !confirm(confirmText[language()]))) return;
                busy = true;
                control.disabled = true;
                try { await work(); }
                catch {
                    if (current()) {
                        const feedback = node("p", t("Outcome unavailable. Refresh and review the recorded publication before retrying.", "النتيجة غير متاحة. حدّث الصفحة وراجع المنشور المسجل قبل المحاولة مجددًا."));
                        feedback.setAttribute("role", "alert");
                        uncertain = true;
                        root.replaceChildren(node('h3', title), feedback);
                        action(root, t('Refresh', 'تحديث'), load);
                    }
                } finally {
                    busy = false;
                    if (control.isConnected) control.disabled = false;
                }
            };
        };
        const change = async (module, source, next, expected = null) => {
            await api(`${path}/${module}/${source}`, "PUT", {action: next, confirmed: true, expected});
            if (current()) await load();
        };
        async function load() {
            const result = await api(`${path}?page=${page}`);
            if (!current()) return;
            uncertain = false;
            root.replaceChildren(node("h3", title));
            action(root, t("Refresh", "تحديث"), load);
            if (!result.configured) {
                root.append(node("p", t("No CPO catalog contract is configured for this provider.", "لم يُهيّأ عقد كتالوج لمشغّل الشحن لهذا الشريك.")));
                return;
            }
            const extended = Object.hasOwn(result, 'contract_review_required') || Object.hasOwn(result, 'contract_review_permits_new_publication');
            if (extended && (typeof result.contract_review_required !== 'boolean' ||
                typeof result.contract_review_permits_new_publication !== 'boolean' ||
                (!result.contract_review_required && !result.contract_review_permits_new_publication))) {
                throw Error('Invalid publication review evidence');
            }
            const newPublication = !extended || result.contract_review_permits_new_publication === true;
            if (!newPublication) root.append(node('p', t('Current internal contract review required for new publication and delivery. Existing withdrawal and reconciliation remain available.', 'المراجعة الداخلية الحالية للعقد مطلوبة للنشر والإرسال الجديد. يبقى السحب والمطابقة متاحين.')));
            root.append(node("p", t("Publish approved tariffs before locations that refer to them. Published EVSE availability is unknown.", "انشر التعرفات المعتمدة قبل المواقع المرتبطة بها. حالة توفّر وحدات الشحن المنشورة غير معروفة.")));
            if (newPublication) for (const module of ["tariffs", "locations", "sessions", "cdrs"]) {
                const label = node("label");
                const source = node("select");
                for (const id of result.sources[module] ?? []) {
                    if (!/^[1-9][0-9]{0,17}$/.test(id)) continue;
                    const option = node("option", `#${id}`);
                    option.value = id;
                    source.append(option);
                }
                if (source.options.length === 0) continue;
                label.append(node("span", moduleName(module)), source);
                root.append(label);
                action(root, t("Publish approved source", "نشر المصدر المعتمد"), () => change(module, source.value, "publish"),
                    t("Make this source visible to the approved roaming partner?", "هل تريد إتاحة هذا المصدر لشريك التجوال المعتمد؟"));
            }
            for (const row of result.history.data) {
                const item = node("article");
                const scope = moduleName(row.module) || t("Source", "المصدر");
                const state = row.withdrawn ? t("Withdrawn", "مسحوب") : t("Published", "منشور");
                item.append(
                    node("h4", t(`${scope.en} #${row.source_id}`, `${scope.ar} #${row.source_id}`)),
                    node("p", t(`${state.en} · ${row.published_at}`, `${state.ar} · ${row.published_at}`)),
                );
                if (!row.authority_current) item.append(node("p", t("Earlier authorization. Review and publish under the current contract.", "تفويض سابق. راجع وانشر بموجب العقد الحالي.")));
                if (newPublication && (!row.withdrawn || row.module === "locations")) action(item, t("Publish current source", "نشر المصدر الحالي"),
                    () => change(row.module, row.source_id, "publish", row.published_at),
                    t("Publish the current approved source?", "هل تريد نشر المصدر المعتمد الحالي؟"));
                if (!row.withdrawn && ["locations", "tariffs"].includes(row.module)) action(item, t("Withdraw publication", "سحب المنشور"),
                    () => change(row.module, row.source_id, "withdraw", row.published_at),
                    t("Withdraw this publication from the approved roaming partner?", "هل تريد سحب هذا المنشور من شريك التجوال المعتمد؟"));
                const delivery = {
                    dispatching: t("Delivery recorded; acknowledgement pending", "سُجّل الإرسال ولم يرد إقرار بعد"),
                    acknowledged: t("Sandbox receiver acknowledged", "أقرّ مستلم البيئة التجريبية"),
                    reconciled: t("Delivery confirmed by sandbox receiver read", "أُكّد الإرسال بقراءة المستلم التجريبي"),
                    unknown: t("Delivery outcome unknown. Review partner evidence.", "نتيجة الإرسال غير معروفة. راجع أدلة الشريك."),
                };
                if (row.delivery) item.append(node("p", delivery[row.delivery] || t("Review delivery", "راجع الإرسال")));
                if (result.sandbox_push && row.authority_current && !row.delivery && (newPublication || row.withdrawn === true)) action(item, t("Send to sandbox receiver", "إرسال إلى المستلم التجريبي"), async () => {
                    await api(`${path}/${row.module}/${row.source_id}/push`, "POST", {confirmed: true, published_at: row.published_at, operation_key: crypto.randomUUID()});
                    if (current()) await load();
                }, t("Send this publication to the approved sandbox receiver?", "هل تريد إرسال المنشور إلى المستلم التجريبي المعتمد؟"));
                if (result.sandbox_push && row.authority_current && ["unknown", "dispatching"].includes(row.delivery)) {
                    const receipt = row.module === "cdrs" ? node("input") : null;
                    if (receipt) {
                        const label = node("label");
                        receipt.maxLength = 36;
                        label.append(node("span", t("Peer-assigned CDR receipt ID", "معرّف إيصال تفاصيل الشحن من الشريك")), receipt);
                        item.append(label);
                    }
                    action(item, t("Reconcile sandbox delivery", "مطابقة الإرسال التجريبي"), async () => {
                        const body = {confirmed: true, published_at: row.published_at};
                        if (receipt) {
                            const id = receipt.value.trim();
                            if (!/^[A-Za-z0-9_-]{1,36}$/.test(id)) throw new Error("Invalid peer receipt ID");
                            body.cdr_receipt = id;
                        }
                        await api(`${path}/${row.module}/${row.source_id}/reconcile`, "POST", body);
                        if (current()) await load();
                    }, t("Read the approved sandbox receiver to verify this delivery?", "هل تريد قراءة المستلم التجريبي المعتمد للتحقق من الإرسال؟"));
                }
                root.append(item);
            }
            const go = async next => {page = next; await load();};
            if (page > 1) action(root, t("Previous", "السابق"), () => go(page - 1));
            if (page < result.history.last_page) action(root, t("Next", "التالي"), () => go(page + 1));
        }
        try { await load(); }
        catch {
            if (!current()) return;
            root.replaceChildren(node("h3", title), node("p", t("Catalog authority unavailable. Review provider credentials and negotiation.", "صلاحية الكتالوج غير متاحة. راجع بيانات اعتماد الشريك والتفاوض.")));
            action(root, t("Refresh", "تحديث"), load);
        }
    }

    async function providers(page = 1) {
        clear();
        if (!["vendor", "admin"].includes(actor()?.role)) return;
        const epoch = generation;
        const request = new AbortController();
        privateRequest = request;
        privateRoot.hidden = false;
        privateRoot.append(
            ui("h2", "Roaming operations"),
            ui("p", "Roaming operator disclaimer"),
            ui("p", "Loading…"),
        );
        try {
            const result = await api(
                `ocpi/providers?page=${page}`,
                "GET",
                undefined,
                request.signal,
            );
            if (epoch !== generation) return;
            privateRoot.replaceChildren(
                ui("h2", "Roaming operations"),
                ui("p", "Roaming operator disclaimer"),
            );
            button(privateRoot, "Refresh", () => providers(page));
            if (actor()?.role === "admin")
                await registration(privateRoot, epoch, request.signal);
            if (epoch !== generation) return;
            const detail = document.createElement("div");
            detail.dataset.roamingDetail = "";
            for (const provider of result.data) {
                const card = document.createElement("article");
                card.className = "station-card";
                card.append(raw("h3", provider.name));
                card.append(
                    ui(
                        "p",
                        provider.authorized
                            ? "Roaming authorized"
                            : "Roaming revoked",
                    ),
                );
                line(card, "Roaming protocol", provider.version);
                line(card, "Roaming last sync", provider.last_synced_at);
                for (const module of [
                    "locations",
                    "tariffs",
                    "sessions",
                    "cdrs",
                ])
                    button(card, `Roaming ${module}`, () =>
                        records(provider, module, detail),
                    );
                button(card, "Partner billing reconciliation", () => {
                    const epoch = generation,
                        version = ++details;
                    detail.replaceChildren();
                    window.mountPartnerBilling({
                        root: detail,
                        provider,
                        api,
                        actor,
                        ui,
                        signal: privateRequest.signal,
                        valid: () =>
                            epoch === generation && version === details,
                    });
                });
                button(card, "Stored partner catalog observations", () => {
                    if (epoch !== generation) return;
                    const viewer = actor(), version = ++details;
                    return window.EvPartnerCatalogObservations.open({host: detail, providerId: provider.id, api,
                        current: () => epoch === generation && version === details && actor()?.id === viewer?.id && actor()?.role === viewer?.role});
                });
                button(card, "Scheduled partner synchronization", () => {
                    if (epoch !== generation) return;
                    const viewer = actor(), version = ++details;
                    return window.EvOcpiSyncPlans.open({host: detail, providerId: provider.id, api,
                        current: () => epoch === generation && version === details && actor()?.id === viewer?.id && actor()?.role === viewer?.role});
                });
                if (actor()?.role === "admin") {
                    button(card, "CPO catalog publications", () => cpoCatalog(provider, detail));
                }
                button(card, "Partner contract review", () => {
                    if (epoch === generation && card.isConnected && !document.hidden) return contractReview(provider, detail);
                });
                button(card, "Roaming credentials", () =>
                    credentialWorkspace(provider, detail),
                );
                button(card, "Sandbox roaming activity", () =>
                    sandboxWorkspace(null, provider.id),
                );
                if (provider.authorized) {
                    button(card, "Roaming negotiate", async () => {
                        if (
                            !confirm(
                                EvLocale.text("Roaming external confirmation"),
                            )
                        )
                            return;
                        await api(
                            `ocpi/providers/${provider.id}/negotiate`,
                            "POST",
                            {},
                        );
                        if (epoch === generation) await providers(page);
                    });
                }
                if (actor()?.role === "admin")
                    button(
                        card,
                        provider.authorized
                            ? "Roaming revoke"
                            : "Roaming authorize",
                        async () => {
                            if (
                                !confirm(
                                    EvLocale.text(
                                        "Roaming authorization confirmation",
                                    ),
                                )
                            )
                                return;
                            await api(
                                `ocpi/providers/${provider.id}/authorization`,
                                "PATCH",
                                { authorized: !provider.authorized },
                            );
                            if (epoch === generation) {
                                await providers(page);
                                await catalog();
                            }
                        },
                    );
                privateRoot.append(card);
            }
            if (!result.data.length)
                privateRoot.append(ui("p", "No roaming providers"));
            pager(privateRoot, result, providers);
            privateRoot.append(detail);
        } catch (e) {
            if (epoch === generation) {
                privateRoot.replaceChildren(
                    ui("h2", "Roaming operations"),
                    ui("p", "Roaming load failed"),
                );
                button(privateRoot, "Retry", () => providers(page));
            }
        }
    }
    async function credentialWorkspace(provider, target, page = 1) {
        const {id: viewerId, role: viewerRole} = actor() ?? {};
        if (document.hidden || !target.isConnected || !["admin", "vendor"].includes(viewerRole)) return;
        const epoch = generation,
            version = ++details;
        let retired = false;
        const sameViewer = () => {
            const active = actor();
            return active?.id === viewerId && active?.role === viewerRole;
        };
        const current = () => epoch === generation && version === details && target.isConnected &&
            !document.hidden && !retired && sameViewer();
        contractReviewClear = () => {
            retired = true;
            if (epoch === generation && version === details) target.replaceChildren();
        };
        target.replaceChildren(
            ui("h3", "Roaming credentials"),
            ui("p", "Loading…"),
        );
        let result;
        try {
            result = await api(
                `ocpi/providers/${provider.id}/credentials?page=${page}`,
                "GET",
                undefined,
                privateRequest.signal,
            );
        } catch (e) {
            if (current()) {
                target.replaceChildren(
                    ui("p", "Roaming credentials unavailable"),
                );
                button(target, "Refresh", () =>
                    credentialWorkspace(provider, target, page),
                );
            }
            return;
        }
        if (!current()) return;
        target.replaceChildren(
            raw("h3", provider.name),
            ui("h4", "Roaming credentials"),
            ui("p", "Roaming credentials disclaimer"),
        );
        target.append(
            ui(
                "p",
                result.configured
                    ? "Roaming managed credentials configured"
                    : "Roaming credentials unavailable",
            ),
            ui("p", `Roaming credential state ${result.state}`),
        );
        const summary = format => {
            const node = raw("p");
            node.dataset.en = format(false);
            node.dataset.ar = format(true);
            node.textContent = node.dataset[document.documentElement.lang === "ar" ? "ar" : "en"];
            return node;
        };
        for (const [key, en, ar] of [
            ['configured_receiver_modules', 'Configured partner reception', 'استقبال الشريك المهيأ'],
            ['active_receiver_modules', 'Active credential reception', 'استقبال التفويض النشط']
        ]) {
            if (Array.isArray(result[key])) target.append(summary(arabic => `${arabic ? ar : en}: ${result[key].filter(x => ['locations', 'tariffs', 'sessions', 'cdrs'].includes(x)).join(', ') || '—'}`));
        }
        const matrix = result.capability_matrix;
        if (result.charging_commands_enabled !== false || result.billing_eligible !== false) {
            target.replaceChildren(ui("p", "Roaming credentials unavailable"));
            button(target, "Refresh", () => credentialWorkspace(provider, target, page));
            return;
        }
        const modules = ["locations", "tariffs", "sessions", "cdrs"];
        const booleans = [
            "partner_sender_negotiated", "local_receiver_configured",
            "local_receiver_active", "local_sender_configured",
            "local_sender_active", "sandbox_delivery_software_enabled",
        ];
        const safeMatrix = matrix == null || (
            typeof matrix === "object" &&
            matrix.evidence === "NEGOTIATED_AND_CONFIGURED_SOFTWARE_ONLY" &&
            matrix.live_roaming_verified === false &&
            matrix.physical_availability_verified === false &&
            matrix.partner_conformance_verified === false &&
            matrix.payment_authority === false &&
            typeof matrix.credentials_current === "boolean" &&
            (matrix.peer_role === null || ["CPO", "EMSP"].includes(matrix.peer_role)) &&
            ((!Object.hasOwn(matrix, "sandbox_command_policy_ready") &&
                !Object.hasOwn(matrix, "sandbox_reservation_policy_ready")) ||
                (typeof matrix.sandbox_command_policy_ready === "boolean" &&
                    typeof matrix.sandbox_reservation_policy_ready === "boolean" &&
                    (!matrix.sandbox_command_policy_ready || (matrix.credentials_current && matrix.peer_role === "CPO")) &&
                    (!matrix.sandbox_reservation_policy_ready || matrix.sandbox_command_policy_ready))) &&
            Array.isArray(matrix.modules) && matrix.modules.length === 4 &&
            matrix.modules.every((m, index) =>
                m && typeof m === "object" && m.module === modules[index] &&
                booleans.every(key => typeof m[key] === "boolean") &&
                (!m.local_receiver_active || m.local_receiver_configured) &&
                (!Object.hasOwn(m, "local_receiver_request_ready") ||
                    (typeof m.local_receiver_request_ready === "boolean" &&
                        (!m.local_receiver_request_ready || m.local_receiver_active))) &&
                (!m.local_sender_active || (m.local_sender_configured && matrix.credentials_current)) &&
                (!m.sandbox_delivery_software_enabled || m.local_sender_active) &&
                (!Object.hasOwn(m, "partner_receiver_negotiated") ||
                    (typeof m.partner_receiver_negotiated === "boolean" &&
                        (!m.partner_receiver_negotiated || matrix.credentials_current) &&
                        (!m.sandbox_delivery_software_enabled || m.partner_receiver_negotiated)))
            )
        );
        const extendedMatrix = matrix && ["contract_review_required","contract_review_permits_new_work","local_role",
            "local_token_sender_configured","local_token_sender_credential_ready","partner_token_receiver_negotiated",
            "partner_command_receiver_negotiated","local_token_sender_request_ready"].some(key => Object.hasOwn(matrix,key));
        const safeExtension = !extendedMatrix || (
            ["contract_review_required","contract_review_permits_new_work","local_token_sender_configured",
                "local_token_sender_credential_ready","partner_token_receiver_negotiated","partner_command_receiver_negotiated"]
                .every(key => typeof matrix[key] === "boolean") &&
            (matrix.local_role === null || ["CPO","EMSP"].includes(matrix.local_role)) &&
            (matrix.contract_review_required || matrix.contract_review_permits_new_work) &&
            (!matrix.local_token_sender_configured || (matrix.local_role === "EMSP" && matrix.peer_role === "CPO")) &&
            (!matrix.local_token_sender_credential_ready || (matrix.local_token_sender_configured && matrix.credentials_current)) &&
            (!Object.hasOwn(matrix,"local_token_sender_request_ready") ||
                (typeof matrix.local_token_sender_request_ready === "boolean" &&
                    (!matrix.local_token_sender_request_ready || (matrix.local_token_sender_credential_ready &&
                        matrix.partner_token_receiver_negotiated && matrix.partner_command_receiver_negotiated)))) &&
            (!(matrix.partner_token_receiver_negotiated || matrix.partner_command_receiver_negotiated) || matrix.credentials_current) &&
            (matrix.contract_review_permits_new_work || !matrix.sandbox_command_policy_ready) &&
            Array.isArray(matrix.modules) && matrix.modules.every(m =>
                m && typeof m.partner_read_request_ready === "boolean" &&
                (!m.partner_read_request_ready || (m.partner_sender_negotiated &&
                    (matrix.contract_review_permits_new_work || ["sessions","cdrs"].includes(m.module)))) &&
                (matrix.contract_review_permits_new_work || !m.sandbox_delivery_software_enabled) &&
                (matrix.contract_review_permits_new_work || ["sessions","cdrs"].includes(m.module) ||
                    (!m.local_receiver_request_ready && !m.local_sender_active)))
        );
        if (!safeMatrix || !safeExtension) {
            // Never expose lifecycle actions or historical private operations
            // after contradictory module evidence. Explicit refresh only.
            target.replaceChildren(ui("p", "Roaming credentials unavailable"),
                summary(ar => ar
                    ? "بيانات قدرات الشريك غير متسقة؛ أعد التحديث للمراجعة."
                    : "Partner capability evidence is inconsistent; refresh to review."));
            button(target, "Refresh", () => credentialWorkspace(provider, target, page));
            return;
        }
        if (matrix) {
            const yesNo = (value, ar) => value ? (ar ? "نعم" : "yes") : (ar ? "لا" : "no");
            target.append(summary(ar => ar
                ? "وحدات الشريك المُهيأة أو المتفاوض عليها فقط؛ لا تمثل موافقة للتجوال الفعلي أو صلاحية للشحن."
                : "Configured or negotiated modules only — not live roaming approval or charging authority."));
            if (typeof matrix.sandbox_command_policy_ready === "boolean") {
                target.append(summary(ar => `${ar ? "سياسة أوامر الاختبار" : "Sandbox command policy"}: ${yesNo(matrix.sandbox_command_policy_ready, ar)} · ${ar ? "سياسة الحجز التجريبي" : "Sandbox reservation policy"}: ${yesNo(matrix.sandbox_reservation_policy_ready, ar)}`));
            }
            if (extendedMatrix) {
                target.append(summary(ar => (ar ? "الدور المحلي: " : "Local role: ") + (matrix.local_role || "—") +
                    " · " + (ar ? "مراجعة العقد للعمل الجديد: " : "Contract review permits new work: ") + yesNo(matrix.contract_review_permits_new_work, ar)));
                target.append(summary(ar => (ar ? "مرسل رموز الاختبار مهيأ: " : "Sandbox token sender configured: ") + yesNo(matrix.local_token_sender_configured, ar) +
                    " · " + (ar ? "جاهزية بيانات اعتماد مرسل الرموز: " : "Token sender credential readiness: ") + yesNo(matrix.local_token_sender_credential_ready, ar) +
                    " · " + (ar ? "مستقبل الرموز المتفاوض عليه: " : "Peer token receiver negotiated: ") + yesNo(matrix.partner_token_receiver_negotiated, ar) +
                    " · " + (ar ? "مستقبل الأوامر المتفاوض عليه: " : "Peer command receiver negotiated: ") + yesNo(matrix.partner_command_receiver_negotiated, ar)));
                if (typeof matrix.local_token_sender_request_ready === "boolean")
                    target.append(summary(ar => (ar ? "جاهزية بروتوكول الرموز التجريبي: " : "Sandbox token protocol readiness: ") + yesNo(matrix.local_token_sender_request_ready, ar)));
            }
            for (const capability of matrix.modules) {
                if (!["locations", "tariffs", "sessions", "cdrs"].includes(capability.module)) continue;
                target.append(summary(ar => {
                    const labels = [
                        ["partner_sender_negotiated", ar ? "قراءة الشريك" : "Partner read"],
                        ...(extendedMatrix ? [["partner_read_request_ready", ar ? "جاهزية طلب القراءة" : "Read request ready"]] : []),
                        ["local_receiver_active", ar ? "استقبال محلي" : "Local receive"],
                        ...(typeof capability.local_receiver_request_ready === "boolean" ? [["local_receiver_request_ready", ar ? "جاهزية طلب الاستقبال" : "Receive requests ready"]] : []),
                        ["local_sender_active", ar ? "إرسال محلي" : "Local send"],
                        ...(typeof capability.partner_receiver_negotiated === "boolean" ? [["partner_receiver_negotiated", ar ? "مستقبل الشريك المتفاوض عليه" : "Peer receiver negotiated"]] : []),
                        ["sandbox_delivery_software_enabled", ar ? "إرسال تجريبي" : "Sandbox delivery"],
                    ];
                    return `${capability.module}: ${labels.map(([key, label]) =>
                        `${label} ${yesNo(capability[key] === true, ar)}`).join(" · ")}`;
                }));
            }
        }
        if (result.bootstrap_expires_at) {
            const expiry = raw("p");
            expiry.append(ui("span", "Roaming enrollment expires"), raw("span", " " + result.bootstrap_expires_at));
            target.append(expiry);
        }
        if (result.exchanged_at) target.append(raw("p", result.exchanged_at));
        button(target, "Refresh", () =>
            credentialWorkspace(provider, target, page),
        );
        if (viewerRole === "admin")
            for (const action of result.available_actions) {
                const form = document.createElement("form");
                const label = document.createElement("label"),
                    note = document.createElement("textarea");
                note.required = true;
                note.minLength = 10;
                note.maxLength = 2000;
                label.append(ui("span", "Roaming credentials reason"), note);
                const submit = ui("button", `Roaming credentials ${action}`);
                submit.type = "submit";
                form.append(label, submit);
                target.append(form);
                form.onsubmit = async (event) => {
                    event.preventDefault();
                    const canSubmit = () => current() && form.isConnected && !form.dataset.attempted;
                    if (!canSubmit() || !form.reportValidity()) return;
                    if (!confirm(EvLocale.text("Roaming external confirmation")) || !canSubmit()) return;
                    const body = {
                        action,
                        reason: note.value,
                        idempotency_key: crypto.randomUUID(),
                    };
                    form.dataset.attempted = "true";
                    for (const input of target.querySelectorAll(
                        "input,textarea,button",
                    ))
                        input.disabled = true;
                    try {
                        await api(
                            `ocpi/providers/${provider.id}/credentials`,
                            "POST",
                            body,
                        );
                        if (current()) {
                            await providers();
                            const fresh = privateRoot.querySelector(
                                "[data-roaming-detail]",
                            );
                            if (fresh && !retired && sameViewer())
                                await credentialWorkspace(provider, fresh);
                        }
                    } catch (e) {
                        if (current()) {
                            target.replaceChildren(
                                ui("p", "Roaming credentials uncertain"),
                            );
                            button(target, "Refresh", () =>
                                credentialWorkspace(provider, target),
                            );
                            notice(e);
                        }
                    }
                };
            }
        for (const operation of result.operations.data) {
            const receipt = raw("p");
            receipt.append(
                raw("span", `#${operation.id} · `),
                ui("span", `Roaming credential action ${operation.action}`),
                raw("span", " · "),
                ui("span", `Roaming credential state ${operation.state}`),
                raw("span", ` · ${operation.attempted_at || operation.created_at}`),
            );
            target.append(receipt);
        }
        pager(target, result.operations, (p) =>
            credentialWorkspace(provider, target, p),
        );
    }
    async function records(provider, module, target, page = 1) {
        const epoch = generation,
            version = ++details;
        target.replaceChildren(
            ui("h3", `Roaming ${module}`),
            ui("p", "Loading…"),
        );
        let result;
        try {
            result = await api(
                `ocpi/providers/${provider.id}/records/${module}?page=${page}`,
                "GET",
                undefined,
                privateRequest.signal,
            );
        } catch (e) {
            if (epoch === generation && version === details) {
                target.replaceChildren(
                    ui("h3", `Roaming ${module}`),
                    ui("p", "Roaming load failed"),
                );
                button(target, "Retry", () =>
                    records(provider, module, target, page),
                );
            }
            return;
        }
        if (epoch !== generation || version !== details) return;
        target.replaceChildren(
            ui("h3", `Roaming ${module}`),
            ui("p", "Roaming operator disclaimer"),
        );
        if (provider.authorized && provider.version === "2.2.1")
            button(target, "Roaming synchronize", async () => {
                if (!confirm(EvLocale.text("Roaming external confirmation")))
                    return;
                await api(
                    `ocpi/providers/${provider.id}/sync/${module}`,
                    "POST",
                    {},
                );
                if (epoch === generation && version === details) {
                    await records(provider, module, target);
                    await catalog();
                }
            });
        for (const row of result.data) {
            const card = document.createElement("article");
            card.className = "station-card";
            card.append(raw("h4", row.external_id));
            if (row.catalog_retired === true) card.append(raw('p', document.documentElement.lang === 'ar' ? 'تعرفة مسحوبة من الشريك. محفوظة للسجل فقط وليست عرضاً حالياً.' : 'Withdrawn partner tariff. Historical source only; not a current offer.'));
            line(card, "Roaming received", row.received_at);
            if (module === "locations") location(card, row.normalized);
            else {
                const n = row.normalized;
                line(card, "Currency", n.currency);
                if (module === "tariffs") {
                    for (const element of n.elements || [])
                        for (const component of element.price_components ||
                            []) {
                            line(
                                card,
                                "Roaming price component",
                                component.type,
                            );
                            line(card, "Roaming unit price", component.price);
                            line(
                                card,
                                "Roaming step size",
                                component.step_size,
                            );
                            line(card, "Roaming VAT", component.vat);
                        }
                } else {
                    if (n.status)
                        line(card, "Roaming reported status", n.status);
                    line(card, "Roaming start time", n.start_date_time);
                    line(card, "Roaming end time", n.end_date_time);
                    line(card, "Roaming energy", n.energy_kwh);
                    line(card, "Roaming location", n.location_id);
                    line(card, "Roaming EVSE", n.evse_uid);
                    line(card, "Roaming connector", n.connector_id);
                    line(card, "Roaming net cost", n.cost?.excl_vat);
                    line(card, "Roaming gross cost", n.cost?.incl_vat);
                }
                line(card, "Roaming source updated", n.last_updated);
            }
            if (row.reconciliation) {
                const report = row.reconciliation;
                card.append(
                    ui(
                        "p",
                        report.status === "source_consistent"
                            ? "Partner session and CDR agree"
                            : "Partner reconciliation requires review",
                    ),
                );
                card.append(
                    ui("p", "Source comparison does not authorize billing"),
                );
                if (report.credit_review) {
                    card.append(
                        ui(
                            "p",
                            report.credit_review.reference_state === "matched"
                                ? "Credit CDR original reference matched"
                                : "Credit CDR original reference requires review",
                        ),
                        ui("p", "Credit reference does not authorize a refund"),
                    );
                }
                for (const issue of report.issues || [])
                    card.append(
                        ui(
                            "p",
                            reconciliationLabels[issue] ||
                                "Source fields require review",
                        ),
                    );
            }
            target.append(card);
        }
        if (!result.data.length) target.append(ui("p", "No roaming records"));
        pager(target, result, (page) =>
            records(provider, module, target, page),
        );
    }
    return {
        catalog,
        setActor: async () => {
            await providers();
            await catalog(1);
        },
        clear,
    };
};
