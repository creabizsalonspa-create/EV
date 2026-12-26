/* Financial facts stay separate. No browser-side accounting or fabricated analytics. */
function utcDay(value) {
    if (typeof value !== "string" || !/^\d{4}-\d{2}-\d{2}$/.test(value)) return NaN;
    const date = new Date(value + "T00:00:00Z");
    if (!Number.isFinite(date.getTime()) || date.toISOString().slice(0, 10) !== value) return NaN;
    return date.getTime() / 86400000;
}

export function validReportPeriod(period) {
    if (period?.timezone !== "UTC") return false;
    const start = utcDay(period.from);
    const days = utcDay(period.to) - start + 1;
    return days >= 1 && days <= 366 &&
        utcDay(period.previous_from) === start - days &&
        utcDay(period.previous_to) === start - 1;
}

function comparisonKey(row) {
    return JSON.stringify([row.category, row.currency, row.minor_units, row.state, row.evidence]);
}

export function validComparisonRows(result) {
    if (!Array.isArray(result?.groups) || !Array.isArray(result.points?.groups)) return false;
    const periods = new Set(["current", "previous"]);
    const seen = new Set();
    for (const row of result.groups) {
        if (!periods.has(row?.period) || typeof row.currency !== "string" ||
            !/^[A-Z]{3}$/.test(row.currency) || !Number.isInteger(row.minor_units) ||
            row.minor_units < 0 || row.minor_units > 3 ||
            !Number.isSafeInteger(row.amount_minor) ||
            !Number.isSafeInteger(row.record_count) || row.record_count < 1) return false;
        const key = row.period + comparisonKey(row);
        if (seen.has(key)) return false;
        seen.add(key);
    }
    return result.points.groups.every(row =>
        periods.has(row?.period) && Number.isSafeInteger(row.points));
}

export function validRunRates(rows) {
    if (!Array.isArray(rows)) return false;
    const seen = new Set();
    for (const row of rows) {
        if (typeof row?.currency !== "string" || !/^[A-Z]{3}$/.test(row.currency) ||
            !Number.isInteger(row.minor_units) || row.minor_units < 0 || row.minor_units > 3 ||
            typeof row.evidence !== "string" || !row.evidence.trim() ||
            !Number.isSafeInteger(row.subscriptions) || row.subscriptions < 1 ||
            !Number.isSafeInteger(row.annual_equivalent_minor) || row.annual_equivalent_minor < 0)
            return false;
        // Match the API's half-up rounding without overflowing safe integer bounds.
        const annual = BigInt(row.annual_equivalent_minor);
        if (row.monthly_equivalent_minor !== Number((annual + 6n) / 12n)) return false;
        const key = JSON.stringify([row.currency, row.minor_units, row.evidence]);
        if (seen.has(key)) return false;
        seen.add(key);
    }
    return true;
}

export function mountFinancialAnalytics({ container, api, ui, actor }) {
    const identity = actor()?.id,
        controller = new AbortController();
    let busy = false,
        epoch = 0,
        report = null,
        filters = {};
    const alive = () => container.isConnected && actor()?.id === identity;
    const t = (tag, en, ar) => {
        window.EV_MESSAGES[en] ||= { en, ar };
        return ui(tag, en);
    };
    const accessibleLabel = (node, en, ar) => {
        window.EV_MESSAGES[en] ||= { en, ar };
        // The locale controller re-translates these named attributes when
        // language changes; never combine two languages in one screen-reader label.
        node.dataset.i18nAria = en;
        node.setAttribute(
            "aria-label",
            window.EvLocale?.text(en) ??
                (document.documentElement.lang === "ar" ? ar : en),
        );
        return node;
    };
    const n = (tag, value) => {
        const e = document.createElement(tag);
        e.textContent = String(value ?? "");
        return e;
    };
    const status = n("p", ""),
        content = n("div", "");
    status.setAttribute("role", "status");
    container.dataset.financialAnalytics = "true";
    container.append(
        t(
            "p",
            "Financial source records · UTC periods · test evidence remains labeled. Invoices, receipts and instructions are separate facts, never one revenue total.",
            "سجلات المصدر المالي · فترات UTC · تبقى أدلة الاختبار مميزة. الفواتير والمقبوضات والتعليمات حقائق منفصلة وليست إجمالياً واحداً للإيراد.",
        ),
        status,
        content,
    );
    const observer = new MutationObserver(() => {
        if (!alive()) {
            epoch++;
            report = null;
            controller.abort();
            observer.disconnect();
        }
    });
    observer.observe(container.parentNode || container, { childList: true });
    async function perform(task) {
        if (busy || !alive()) return;
        busy = true;
        container.inert = true;
        container.setAttribute("aria-busy", "true");
        status.replaceChildren(
            t(
                "span",
                "Loading financial source records…",
                "جار تحميل سجلات المصدر المالي…",
            ),
        );
        try {
            await task();
            if (alive()) status.textContent = "";
        } catch (e) {
            if (
                alive() &&
                !["AbortError", "SessionChangedError"].includes(e.name)
            ) {
                status.replaceChildren(
                    t(
                        "span",
                        "The report could not be loaded. Check the date/currency filters or refresh your session.",
                        "تعذر تحميل التقرير. تحقق من مرشحات التاريخ والعملة أو حدّث جلستك.",
                    ),
                );
                if (actor()?.role === "admin")
                    status.append(n("span", " · " + e.message));
            }
        } finally {
            busy = false;
            if (alive()) {
                container.inert = false;
                container.removeAttribute("aria-busy");
            }
        }
    }
    function button(parent, en, ar, fn) {
        const b = t("button", en, ar);
        b.type = "button";
        b.onclick = () => perform(fn);
        parent.append(b);
        return b;
    }
    const money = (amount, currency, digits) =>
        `${currency} ${amount < 0 ? "−" : ""}${EvMoney.format(Math.abs(amount), digits)}`;
    const label = (dictionary, key) => {
        const values = dictionary?.[key] || [key, key];
        return t("span", ...values);
    };
    function links(parent) {
        const links = n("nav", "");
        accessibleLabel(links, "Private report downloads", "تنزيلات التقرير الخاصة");
        for (const [kind, en, ar] of [
            ["export", "Download report CSV", "تنزيل التقرير CSV"],
            ["pdf", "Download report PDF", "تنزيل التقرير PDF"],
        ]) {
            const q = { ...filters };
            if (kind === "pdf")
                q.locale = document.documentElement.lang === "ar" ? "ar" : "en";
            const a = t("a", en, ar);
            a.href =
                "/api/financial/analytics/" +
                kind +
                "?" +
                new URLSearchParams(q);
            a.onclick = (event) => {
                if (!alive() || !report || !a.isConnected) {
                    event.preventDefault();
                    return;
                }
                if (kind === "pdf") {
                    const current = {
                        ...filters,
                        locale:
                            document.documentElement.lang === "ar"
                                ? "ar"
                                : "en",
                    };
                    a.href =
                        "/api/financial/analytics/pdf?" +
                        new URLSearchParams(current);
                }
            };
            a.download = "";
            a.referrerPolicy = "no-referrer";
            links.append(a, document.createTextNode(" · "));
        }
        parent.append(links);
    }
    function display() {
        content.replaceChildren();
        const form = document.createElement("form");
        form.className = "finance-form";
        for (const [name, en, ar, type] of [
            ["from", "From date (UTC)", "من تاريخ (UTC)", "date"],
            ["to", "To date (UTC)", "إلى تاريخ (UTC)", "date"],
            ["currency", "Currency (optional)", "العملة (اختياري)", "text"],
        ]) {
            const l = t("label", en, ar),
                input = document.createElement("input");
            input.name = name;
            input.type = type;
            input.value = filters[name] || "";
            if (name === "currency") {
                input.maxLength = 3;
                input.pattern = "[A-Z]{3}";
            }
            l.append(input);
            form.append(l);
        }
        const apply = t(
            "button",
            "Apply financial filters",
            "تطبيق المرشحات المالية",
        );
        apply.type = "submit";
        form.append(apply);
        form.oninput = () => {
            if (!form.isConnected || !report) return;
            report = null;
            while (form.nextSibling) form.nextSibling.remove();
            status.replaceChildren(t("span", "Apply filters to refresh the report.", "طبّق المرشحات لتحديث التقرير."));
        };
        form.onsubmit = (e) => {
            e.preventDefault();
            if (!form.isConnected) return;
            const v = Object.fromEntries(new FormData(form));
            for (const k of Object.keys(v)) if (!v[k]) delete v[k];
            perform(() => load(v));
        };
        content.append(form);
        if (!report) return;
        const detail = document.createDocumentFragment();
        links(detail);
        const scope = t(
            "p",
            "Current and previous equal-length periods. Instruction states and receivable aging reflect the current state, not historical reconstruction.",
            "فترتان متساويتان حالية وسابقة. حالات التعليمات وأعمار المستحقات تعكس الحالة الحالية وليست إعادة بناء تاريخية.",
        );
        for (const [from, to, en, ar] of [
            [report.period.from, report.period.to, "Current period", "الفترة الحالية"],
            [report.period.previous_from, report.period.previous_to, "Previous period", "الفترة السابقة"],
        ]) {
            const line = document.createElement("div"), dates = n("bdi", `${from} → ${to} UTC`);
            dates.dir = "ltr";
            dates.dataset.analyticsPeriod = "true";
            line.append(t("span", en, ar), document.createTextNode(" · "), dates);
            scope.append(line);
        }
        detail.append(scope);
        const categoryFilter = document.createElement("select"),
            filterLabel = t("label", "Financial activity", "النشاط المالي");
        accessibleLabel(categoryFilter, "Financial activity", "النشاط المالي");
        categoryFilter.append(
            Object.assign(
                t("option", "All financial categories", "جميع الفئات المالية"),
                { value: "" },
            ),
        );
        for (const c of [...new Set(report.groups.map((g) => g.category))]) {
            const o = label(report.category_labels, c);
            const option = t(
                "option",
                ...(report.category_labels[c] || [c, c]),
            );
            option.value = c;
            categoryFilter.append(option);
        }
        filterLabel.append(categoryFilter);
        detail.append(filterLabel);
        const rows = n("div", "");
        detail.append(rows);
        function draw() {
            rows.replaceChildren();
            const pairs = new Map();
            for (const g of report.groups) {
                if (categoryFilter.value && g.category !== categoryFilter.value)
                    continue;
                const key = comparisonKey(g);
                const pair = pairs.get(key) || {
                    meta: g,
                    current: 0,
                    previous: 0,
                    currentCount: 0,
                    previousCount: 0,
                };
                pair[g.period] = g.amount_minor;
                pair[g.period + "Count"] = g.record_count;
                pairs.set(key, pair);
            }
            if (!pairs.size)
                rows.append(
                    t(
                        "p",
                        "No financial postings match these filters.",
                        "لا توجد قيود مالية تطابق هذه المرشحات.",
                    ),
                );
            for (const p of pairs.values()) {
                const card = n("article", "");
                card.className = "finance-row";
                card.dataset.analyticsCategory = p.meta.category;
                card.dataset.analyticsCurrency = p.meta.currency;
                const h = n("h4", "");
                h.append(label(report.category_labels, p.meta.category));
                card.append(h);
                const state = n("p", "");
                state.append(
                    label(report.state_labels, p.meta.state),
                    n("span", " · " + p.meta.evidence),
                );
                card.append(state);
                for (const [period, en, ar] of [
                    ["current", "Current period", "الفترة الحالية"],
                    ["previous", "Previous period", "الفترة السابقة"],
                ]) {
                    const line = t("p", en, ar);
                    line.append(
                        document.createTextNode(" · "),
                        n(
                            "strong",
                            money(
                                p[period],
                                p.meta.currency,
                                p.meta.minor_units,
                            ),
                        ),
                        n("span", ` · ${p[period + "Count"]}`),
                    );
                    const meter = document.createElement("meter");
                    meter.min = 0;
                    meter.max = Math.max(p.current, p.previous, 1);
                    meter.value = p[period];
                    meter.style.width = "100%";
                    meter.style.accentColor = "var(--accent)";
                    accessibleLabel(
                        meter,
                        period === "current" ? "Current period" : "Previous period",
                        period === "current" ? "الفترة الحالية" : "الفترة السابقة",
                    );
                    meter.setAttribute(
                        "aria-valuetext",
                        money(p[period], p.meta.currency, p.meta.minor_units),
                    );
                    card.append(line, meter);
                }
                rows.append(card);
            }
        }
        categoryFilter.onchange = draw;
        draw();
        const run = n("article", "");
        run.className = "finance-row";
        run.append(
            t(
                "h4",
                "Paid-cycle recurring equivalents",
                "المكافئات الدورية للفترات المدفوعة",
            ),
            t(
                "p",
                "Current paid, non-cancelling cycles, net of posted credits. Rounded monthly equivalent; not recognized revenue or a collection guarantee. For customers/vendors this is their own subscription cost.",
                "الفترات الحالية المدفوعة غير المقرر إلغاؤها بعد الإشعارات الدائنة المسجلة. المكافئ الشهري مقرب وليس إيراداً معترفاً به أو ضمان تحصيل. للعميل والمورد هو تكلفة اشتراكه الخاصة.",
            ),
        );
        if (!report.recurring_run_rates.length)
            run.append(
                t(
                    "p",
                    "No qualifying paid recurring cycles.",
                    "لا توجد فترات مدفوعة دورية مؤهلة.",
                ),
            );
        for (const r of report.recurring_run_rates) {
            const line = t(
                "p",
                "Monthly / annual equivalent",
                "المكافئ الشهري / السنوي",
            );
            line.append(
                n(
                    "strong",
                    ` · ${money(r.monthly_equivalent_minor, r.currency, r.minor_units)} / ${money(r.annual_equivalent_minor, r.currency, r.minor_units)}`,
                ),
                n("span", " · " + r.evidence),
            );
            run.append(line);
        }
        detail.append(run);
        const points = n("article", "");
        points.className = "finance-row";
        points.append(
            t(
                "h4",
                "Non-cash reward point movements",
                "حركات نقاط المكافآت غير النقدية",
            ),
            t(
                "p",
                "Points have no cash value. Posted movements do not include unposted expiry or reversal adjustments.",
                "لا قيمة نقدية للنقاط. الحركات المسجلة لا تشمل تعديلات الانتهاء أو العكس التي لم تسجل بعد.",
            ),
        );
        const kinds = {
            earn: ["Earned", "مكتسب"],
            redeem: ["Redeemed", "مستبدل"],
            release: ["Released", "محرر"],
            expiry: ["Expired", "منتهٍ"],
            reversal: ["Reversed", "معكوس"],
        };
        for (const p of report.points.groups) {
            const line = n("p", "");
            line.append(
                t("span", ...(kinds[p.kind] || [p.kind, p.kind])),
                document.createTextNode(" · "),
                t(
                    "span",
                    p.period === "current"
                        ? "Current period"
                        : "Previous period",
                    p.period === "current"
                        ? "الفترة الحالية"
                        : "الفترة السابقة",
                ),
                n("strong", ` · ${p.points}`),
            );
            points.append(line);
        }
        if (!report.points.groups.length)
            points.append(
                t(
                    "p",
                    "No posted point movements in these periods.",
                    "لا توجد حركات نقاط مسجلة في هاتين الفترتين.",
                ),
            );
        detail.append(points);
        content.append(detail);
    }
    async function load(query = filters) {
        const version = ++epoch;
        report = null;
        filters = { ...query };
        display();
        const result = await api(
            "financial/analytics?" + new URLSearchParams(query),
            "GET",
            undefined,
            controller.signal,
        );
        if (!alive() || version !== epoch) return;
        if (!validReportPeriod(result?.period) ||
            (query.from && result.period.from !== query.from) ||
            (query.to && result.period.to !== query.to) ||
            !validComparisonRows(result) || !validRunRates(result.recurring_run_rates) ||
            (query.currency && [...result.groups, ...result.recurring_run_rates]
                .some(row => row?.currency !== query.currency))) {
            throw new Error("Financial report does not match the requested filters.");
        }
        report = result;
        filters = { ...query, from: result.period.from, to: result.period.to };
        display();
    }
    button(container, "Open financial analytics", "فتح التحليلات المالية", () =>
        load(),
    );
}
