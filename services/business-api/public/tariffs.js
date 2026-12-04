window.createTariffWorkspace = ({ root, api, ui, actor }) => {
    let generation = 0,
        detailGeneration = 0,
        request;
    const raw = (tag, text) => {
        const n = document.createElement(tag);
        n.textContent = text ?? "—";
        return n;
    };
    function clear() {
        generation++;
        detailGeneration++;
        request?.abort();
        root.replaceChildren();
        root.hidden = true;
    }
    function button(parent, label, action) {
        const b = ui("button", label);
        b.type = "button";
        b.onclick = async () => {
            b.disabled = true;
            try {
                await action();
            } finally {
                if (b.isConnected) b.disabled = false;
            }
        };
        parent.append(b);
        return b;
    }
    function pager(parent, data, load) {
        parent.append(
            ui("p", "Page {page} of {last} · {total} records", {
                page: data.current_page,
                last: data.last_page,
                total: data.total,
            }),
        );
        button(parent, "Previous", () => load(data.current_page - 1)).disabled =
            data.current_page <= 1;
        button(parent, "Next", () => load(data.current_page + 1)).disabled =
            data.current_page >= data.last_page;
    }
    async function load(page = 1) {
        clear();
        if (!["vendor", "admin"].includes(actor()?.role)) return;
        const epoch = generation;
        request = new AbortController();
        root.hidden = false;
        root.append(
            ui("h2", "Simulated pricing"),
            ui("p", "Tariff disclaimer"),
            ui("p", "Loading…"),
        );
        try {
            const result = await api(
                `finance/stations?page=${page}`,
                "GET",
                undefined,
                request.signal,
            );
            if (epoch !== generation) return;
            if (result.data.some((row) => row.evidence !== "SIMULATED"))
                throw new Error("Unsupported pricing evidence.");
            root.replaceChildren(
                ui("h2", "Simulated pricing"),
                ui("p", "Tariff disclaimer"),
            );
            button(root, "Refresh", () => load(page));
            const detail = document.createElement("div");
            detail.dataset.tariffDetail = "";
            for (const station of result.data) {
                const card = document.createElement("article");
                card.className = "station-card";
                card.append(
                    raw("h3", station.name),
                    raw("p", station.currency),
                );
                button(card, "Manage pricing", () => editor(station, detail));
                root.append(card);
            }
            if (!result.data.length)
                root.append(ui("p", "No pricing stations"));
            pager(root, result, load);
            root.append(detail);
        } catch (e) {
            if (epoch === generation) {
                root.replaceChildren(
                    ui("h2", "Simulated pricing"),
                    ui("p", "Pricing load failed"),
                );
                button(root, "Retry", () => load(page));
            }
        }
    }
    function verifySchedule(result, station) {
        const id = n => Number.isSafeInteger(n) && n > 0;
        const precision = n => Number.isInteger(n) && n >= 0 && n <= 3;
        const currency = n => typeof n === "string" && /^[A-Z]{3}$/.test(n);
        const utc = n => typeof n === "string" && /^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/.test(n) &&
            Number.isFinite(Date.parse(n)) && new Date(n).toISOString() === n.replace("Z", ".000Z");
        const effectiveAt = n => typeof n === "string" && utc(n.replace(" ", "T") + "Z");
        const serverTime = typeof result?.server_time === "string"
            ? result.server_time.replace(/\+00:00$/, "Z") : null;
        const tariff = n => n === null || (n && id(n.id) && n.station_id === station.id &&
            currency(n.currency) && precision(n.minor_units) && effectiveAt(n.effective_from) &&
            Number.isSafeInteger(n.rate_minor_per_kwh) && n.rate_minor_per_kwh >= 0 && n.rate_minor_per_kwh <= 1000000 &&
            [n.tax_bps, n.commission_bps].every(v => Number.isInteger(v) && v >= 0 && v <= 10000));
        if (!result || result.evidence !== "SIMULATED" || result.physical_availability_verified !== false ||
            !result.pricing_context || result.pricing_context.currency !== station.currency ||
            !precision(result.pricing_context.minor_units) || result.pricing_context.minor_units !== station.minor_units ||
            !tariff(result.active_tariff) || !tariff(result.pending_tariff) ||
            !utc(serverTime)) throw new Error("Invalid schedule evidence.");
        const clock = Date.parse(result.server_time);
        for (const kind of ["active", "pending"]) {
            const row = result[kind + "_tariff"];
            const matches = row !== null && row.currency === station.currency && row.minor_units === station.minor_units;
            if (result[kind + "_tariff_context_matches"] !== matches ||
                (row && ((Date.parse(row.effective_from.replace(" ", "T") + "Z") > clock) !== (kind === "pending"))))
                throw new Error("Invalid schedule authority.");
        }
        return result;
    }
    function bilingual(tag, en, ar) {
        const node = raw(tag, EvLocale.language === "ar" ? ar : en);
        node.dataset.en = en;
        node.dataset.ar = ar;
        return node;
    }
    let scheduleGeneration = 0;
    async function scheduleEditor(station, target, epoch, version) {
        const scheduleEpoch = ++scheduleGeneration;
        const current = () => scheduleEpoch === scheduleGeneration && epoch === generation && version === detailGeneration &&
            actor()?.role === "admin" && target.isConnected && !document.hidden;
        if (!current()) return;
        target.replaceChildren(bilingual("p", "Loading schedule…", "جارٍ تحميل الجدول…"));
        const path = `stations/${station.id}/tariffs/schedule`;
        try {
            const result = verifySchedule(await api(path, "GET", undefined, request.signal), station);
            if (!current()) return;
            const pending = result.pending_tariff, active = result.active_tariff;
            target.replaceChildren(
                bilingual("h4", "Scheduled simulator pricing", "التسعير التجريبي المجدول"),
                bilingual("p", "TEST only. UTC activation, no payment or charger command.", "اختبار فقط. التفعيل بالتوقيت العالمي دون دفع أو أمر شحن."),
                raw("p", "UTC · " + result.server_time),
            );
            const refresh = bilingual("button", "Refresh schedule", "تحديث الجدول");
            refresh.type = "button";
            refresh.onclick = () => {
                if (current() && refresh.isConnected && !refresh.disabled)
                    return scheduleEditor(station, target, epoch, version);
            };
            target.append(refresh);
            for (const [row, en, ar] of [[active, "Current", "الحالي"], [pending, "Pending", "المعلق"]]) {
                target.append(bilingual("p", en + ": " + (row ? "#" + row.id + " · " +
                    EvMoney.format(row.rate_minor_per_kwh, row.minor_units) + " " + row.currency + "/kWh · " + row.effective_from : "—"),
                    ar + ": " + (row ? "#" + row.id + " · " + EvMoney.format(row.rate_minor_per_kwh, row.minor_units) + " " + row.currency + "/kWh · " + row.effective_from : "—")));
            }
            const form = document.createElement("form");
            form.dataset.scheduledTariffForm = "";
            const source = pending || active;
            const compatible = source && source.currency === station.currency && source.minor_units === station.minor_units;
            for (const [name, en, ar, value] of [
                ["effective_at", "Activation UTC (YYYY-MM-DDTHH:mm:ssZ)", "التفعيل بالتوقيت العالمي", pending ? pending.effective_from.replace(" ", "T") + "Z" : ""],
                ["price", "Price per kWh", "السعر لكل كيلوواط ساعة", compatible ? EvMoney.format(source.rate_minor_per_kwh, station.minor_units) : ""],
                ["tax", "Tax percentage", "نسبة الضريبة", source ? EvMoney.format(source.tax_bps, 2) : ""],
                ["commission", "Commission percentage", "نسبة العمولة", source ? EvMoney.format(source.commission_bps, 2) : ""],
            ]) {
                const label = bilingual("label", en, ar), field = document.createElement("input");
                field.name = name; field.required = true; field.maxLength = 20; field.value = value;
                if (name === "effective_at") field.readOnly = pending !== null;
                else field.inputMode = "decimal";
                label.append(field); form.append(label);
            }
            const submit = bilingual("button", pending ? "Correct scheduled version" : "Schedule pricing version", pending ? "تصحيح الإصدار المجدول" : "جدولة إصدار التسعير");
            submit.type = "submit";
            const state = raw("p", ""); state.setAttribute("role", "status");
            form.append(submit, state); target.append(form);
            let sent = false;
            form.onsubmit = async event => {
                event.preventDefault();
                if (sent || !current() || !form.isConnected) return;
                const at = form.elements.effective_at.value;
                const time = Date.parse(at);
                const price = EvMoney.parse(form.elements.price.value, station.minor_units, 1000000);
                const tax = EvMoney.parse(form.elements.tax.value, 2, 10000);
                const commission = EvMoney.parse(form.elements.commission.value, 2, 10000);
                if (![price, tax, commission].every(Number.isSafeInteger) ||
                    !/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/.test(at) ||
                    !Number.isFinite(time) || new Date(time).toISOString() !== at.replace("Z", ".000Z") ||
                    time < Date.parse(result.server_time) + 60000 ||
                    time > Date.parse(result.server_time) + 30 * 86400000 ||
                    (pending && at !== pending.effective_from.replace(" ", "T") + "Z")) {
                    state.textContent = EvLocale.language === "ar" ? "راجع السعر ووقت التفعيل." : "Review exact prices and activation time.";
                    return;
                }
                sent = true;
                refresh.disabled = true;
                for (const field of form.elements) field.disabled = true;
                try {
                    const receipt = await api(path, "POST", {
                        effective_at: at, expected_active_tariff_id: active?.id ?? null,
                        expected_pending_tariff_id: pending?.id ?? null,
                        expected_currency: station.currency, expected_minor_units: station.minor_units,
                        rate_minor_per_kwh: price, tax_bps: tax, commission_bps: commission,
                        idempotency_key: crypto.randomUUID(),
                    });
                    if (!current()) return;
                    if (!Number.isSafeInteger(receipt?.id) || receipt.id <= 0 ||
                        receipt.station_id !== station.id || receipt.currency !== station.currency ||
                        receipt.minor_units !== station.minor_units || receipt.rate_minor_per_kwh !== price ||
                        receipt.tax_bps !== tax || receipt.commission_bps !== commission ||
                        receipt.effective_from !== at.replace("T", " ").replace("Z", ""))
                        throw new Error("Unverified schedule receipt.");
                    await scheduleEditor(station, target, epoch, version);
                } catch (_) {
                    if (current() && form.isConnected) {
                        refresh.disabled = false;
                        state.textContent = EvLocale.language === "ar" ? "راجع الجدول قبل إعادة الإرسال؛ قد يكون الإصدار محفوظاً." :
                            "Refresh schedule before submitting again; the version may already be saved.";
                    }
                }
            };
        } catch (_) {
            if (current()) {
                target.replaceChildren(bilingual("p", "Schedule unavailable", "الجدول غير متاح"));
                const retry = bilingual("button", "Refresh schedule", "تحديث الجدول");
                retry.type = "button";
                retry.onclick = () => { if (current() && retry.isConnected) return scheduleEditor(station, target, epoch, version); };
                target.append(retry);
            }
        }
    }
    async function editor(station, target, page = 1) {
        const epoch = generation,
            version = ++detailGeneration;
        target.replaceChildren(ui("p", "Loading…"));
        try {
            const result = await api(
                `stations/${station.id}/tariffs?page=${page}`,
                "GET",
                undefined,
                request.signal,
            );
            if (epoch !== generation || version !== detailGeneration) return;
            if (result.pricing_context?.evidence !== "SIMULATED")
                throw new Error("Unsupported pricing evidence.");
            station = { ...station, ...result.pricing_context };
            const effective = result.active_tariff;
            if (!Object.hasOwn(result, "active_tariff") ||
                typeof result.active_tariff_context_matches !== "boolean" ||
                typeof result.tariff_as_of !== "string" ||
                !Number.isFinite(Date.parse(result.tariff_as_of)) ||
                (effective === null && result.active_tariff_context_matches) ||
                (effective !== null && (!Number.isSafeInteger(effective?.id) ||
                    effective.id < 1 || effective.station_id !== station.id ||
                    !Number.isSafeInteger(effective.rate_minor_per_kwh) ||
                    effective.rate_minor_per_kwh < 0 || effective.rate_minor_per_kwh > 1000000 ||
                    !Number.isInteger(effective.tax_bps) || effective.tax_bps < 0 || effective.tax_bps > 10000 ||
                    !Number.isInteger(effective.commission_bps) || effective.commission_bps < 0 || effective.commission_bps > 10000 ||
                    (result.active_tariff_context_matches &&
                        (effective.currency !== station.currency || effective.minor_units !== station.minor_units)))))
                throw new Error("Invalid effective tariff authority.");
            const compatible = effective === null || result.active_tariff_context_matches;
            const matchingRow = effective && result.data.find(row => row.id === effective.id);
            if (matchingRow && ["station_id", "rate_minor_per_kwh", "tax_bps",
                "commission_bps", "currency", "minor_units", "effective_from"]
                .some(k => matchingRow[k] !== effective[k]))
                throw new Error("Conflicting effective tariff history.");
            target.replaceChildren(
                raw("h3", station.name),
                ui("p", "Tariff snapshot disclaimer"),
            );
            button(target, "Refresh pricing history", () =>
                editor(station, target),
            );
            const label = raw("p", "");
            label.dataset.en = effective === null ? "No effective pricing version." :
                "Effective pricing version #" + effective.id + " · " + result.tariff_as_of;
            label.dataset.ar = effective === null ? "لا يوجد إصدار تسعير سارٍ." :
                "إصدار التسعير الساري #" + effective.id + " · " + result.tariff_as_of;
            label.textContent = EvLocale.language === "ar" ? label.dataset.ar : label.dataset.en;
            if (effective !== null) label.dataset.effectiveTariff = String(effective.id);
            target.append(label);
            if (!compatible) target.append(raw("p",
                "Effective tariff denomination mismatch / اختلاف عملة أو دقة التسعير الساري"));
            if (
                compatible &&
                Number.isInteger(station.minor_units) &&
                station.minor_units >= 0 &&
                station.minor_units <= 3 &&
                page === 1
            ) {
                const latest = effective,
                    form = document.createElement("form");
                form.dataset.tariffForm = "";
                form.append(ui("h4", "Publish pricing version"));
                for (const [name, label, value] of [
                    [
                        "price",
                        "Price per kWh",
                        latest
                            ? EvMoney.format(
                                  latest.rate_minor_per_kwh,
                                  latest.minor_units,
                              )
                            : "",
                    ],
                    [
                        "tax",
                        "Tax percentage",
                        latest ? EvMoney.format(latest.tax_bps, 2) : "",
                    ],
                    ...(actor()?.role === "admin"
                        ? [
                              [
                                  "commission",
                                  "Commission percentage",
                                  latest
                                      ? EvMoney.format(latest.commission_bps, 2)
                                      : "",
                              ],
                          ]
                        : []),
                ]) {
                    const l = ui("label", label),
                        input = document.createElement("input");
                    input.name = name;
                    input.inputMode = "decimal";
                    input.required = true;
                    input.maxLength = 20;
                    input.value = value;
                    l.append(input);
                    form.append(l);
                }
                form.append(
                    ui("p", "Pricing maximum", {
                        amount: EvMoney.format(1000000, station.minor_units),
                        currency: station.currency,
                    }),
                );
                if (actor()?.role !== "admin")
                    form.append(ui("p", "Commission policy retained"));
                const state = ui("p", "");
                state.setAttribute("role", "status");
                const publish = ui("button", "Publish pricing version");
                publish.type = "submit";
                form.append(publish, state);
                const key = crypto.randomUUID();
                form.onsubmit = async (e) => {
                    e.preventDefault();
                    const price = EvMoney.parse(
                            form.elements.price.value,
                            station.minor_units,
                        ),
                        tax = EvMoney.parse(form.elements.tax.value, 2, 10000),
                        commission =
                            actor()?.role === "admin"
                                ? EvMoney.parse(
                                      form.elements.commission.value,
                                      2,
                                      10000,
                                  )
                                : 0;
                    if ([price, tax, commission].includes(null)) {
                        EvLocale.bind(state, "Invalid exact price");
                        return;
                    }
                    const fields = [...form.elements];
                    fields.forEach((n) => (n.disabled = true));
                    try {
                        await api(`stations/${station.id}/tariffs`, "POST", {
                            rate_minor_per_kwh: price,
                            tax_bps: tax,
                            commission_bps: commission,
                            idempotency_key: key,
                            expected_minor_units: station.minor_units,
                            expected_currency: station.currency,
                            expected_active_tariff_id: effective?.id ?? null,
                        });
                        if (
                            epoch === generation &&
                            version === detailGeneration
                        )
                            await editor(station, target);
                    } catch (error) {
                        if (
                            epoch === generation &&
                            version === detailGeneration
                        ) {
                            EvLocale.bind(
                                state,
                                [422, 429].includes(error.status)
                                    ? "Pricing rejected; correct or wait"
                                    : "Pricing outcome uncertain",
                            );
                            if ([422, 429].includes(error.status))
                                fields.forEach((n) => (n.disabled = false));
                        }
                    }
                };
                target.append(form);
            } else if (station.minor_units == null)
                target.append(ui("p", "Pricing region missing"));
            if (page === 1 && actor()?.role === "admin" && result.schedule_review_available === true) {
                const panel = document.createElement("section");
                panel.dataset.scheduleReview = "";
                const open = bilingual("button", "Review scheduled pricing", "مراجعة التسعير المجدول");
                open.type = "button";
                open.onclick = async () => {
                    if (!open.isConnected || open.disabled) return;
                    open.disabled = true;
                    await scheduleEditor(station, panel, epoch, version);
                    // Subsequent reads use the panel's explicit refresh, not
                    // a second opening callback racing a publication.
                };
                target.append(open, panel);
            }
            if (!result.data.length)
                target.append(ui("p", "No pricing versions"));
            for (const row of result.data) {
                const card = document.createElement("article");
                card.className = "station-card";
                card.append(
                    ui("h4", "Pricing version {id}", { id: row.id }),
                    raw(
                        "p",
                        `${EvMoney.format(row.rate_minor_per_kwh, row.minor_units)} ${row.currency} / kWh`,
                    ),
                );
                card.append(
                    ui("p", "Pricing percentages", {
                        tax: EvMoney.format(row.tax_bps, 2),
                        commission: EvMoney.format(row.commission_bps, 2),
                    }),
                    raw("p", row.effective_from),
                );
                target.append(card);
            }
            pager(target, result, (page) => editor(station, target, page));
        } catch (e) {
            if (epoch === generation && version === detailGeneration) {
                target.replaceChildren(ui("p", "Pricing load failed"));
                button(target, "Retry", () => editor(station, target, page));
            }
        }
    }
    return { clear, setActor: () => load() };
};
