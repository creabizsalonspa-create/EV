/* Posted documents are private immutable snapshots; downloads recheck the session. */
window.mountFinancialDocuments = ({
    container,
    api,
    ui,
    actor,
    sourceKind = null,
    sourceId = null,
}) => {
    const originalActor = actor(), owner = originalActor?.id, role = originalActor?.role;
    let busy = false, generation = 0, lifecycle = 0;
    let preferredDocumentLocale;
    const owned = () => owner != null && container.isConnected &&
        actor() === originalActor && actor()?.id === owner && actor()?.role === role;
    const alive = () => owned() && !document.hidden;
    const validId = id => Number.isSafeInteger(id) && id > 0;
    const kinds = new Set(["charging_invoice", "charging_credit", "charging_unpaid_credit",
        "subscription_invoice", "subscription_credit", "vendor_settlement", "corporate_statement"]);
    const validRecord = d => d && validId(d.id) && validId(d.source_id) &&
        kinds.has(d.source_kind) && ["en", "ar"].includes(d.locale) &&
        /^CB-TDOC-[A-Z]{2}-(P|V[1-9][0-9]*)-[0-9]{4}-[0-9]{9}$/.test(d.number) &&
        /^[a-f0-9]{64}$/.test(d.pdf_sha256) && /^[a-f0-9]{64}$/.test(d.csv_sha256) &&
        d.legal_status === "TEST_DOCUMENT_NOT_LEGALLY_APPROVED" && d.external_provider_verified === false;
    const inScope = d => (sourceKind == null || d.source_kind === sourceKind) &&
        (sourceId == null || d.source_id === Number(sourceId));
    const t = (tag, en, ar) => {
        window.EV_MESSAGES[en] ||= { en, ar };
        return ui(tag, en);
    };
    const node = (tag, value) => {
        const n = document.createElement(tag);
        n.textContent = String(value ?? "");
        return n;
    };
    const state = node("p", ""),
        content = node("div", "");
    state.setAttribute("role", "status");
    container.dataset.financialDocuments = "true";
    container.append(
        t(
            "p",
            "Private PDF and CSV documents. Issuer details require legal review; test references do not replace official invoice numbers.",
            "مستندات PDF وCSV خاصة. بيانات الجهة المصدرة تحتاج مراجعة قانونية؛ المراجع التجريبية لا تستبدل أرقام الفواتير الرسمية.",
        ),
        state,
        content,
    );
    async function run(fn) {
        if (busy || !alive()) return;
        const attempt = lifecycle;
        const startedInsideContent = content.contains(document.activeElement);
        let focusReopen = false;
        busy = true;
        container.setAttribute("aria-busy", "true");
        for (const e of container.querySelectorAll("button")) e.disabled = true;
        try {
            await fn();
        } catch (e) {
            if (
                alive() && attempt === lifecycle &&
                !["SessionChangedError", "AbortError"].includes(e.name)
            ) {
                const active = document.activeElement;
                focusReopen = startedInsideContent &&
                    (content.contains(active) || active === document.body);
                content.replaceChildren();
                state.replaceChildren(t("span", "Document request unconfirmed. Reopen the list to inspect the source.", "لم يتأكد طلب المستند. أعد فتح القائمة لفحص المصدر."));
            }
        } finally {
            if (attempt !== lifecycle) return;
            busy = false;
            if (alive()) {
                container.removeAttribute("aria-busy");
                for (const e of container.querySelectorAll("button"))
                    e.disabled = false;
                if (focusReopen) open.focus();
            }
        }
    }
    function button(parent, en, ar, fn) {
        const b = t("button", en, ar);
        b.type = "button";
        const view = lifecycle;
        b.onclick = () => {
            if (view !== lifecycle || !b.isConnected || b.disabled || !alive()) return;
            return run(fn);
        };
        parent.append(b);
        return b;
    }
    function form(parent, fields, en, ar, submit) {
        const f = document.createElement("form");
        f.className = "finance-form";
        let key = crypto.randomUUID();
        const view = lifecycle;
        for (const [
            name,
            label,
            arabic,
            value,
            options,
            required = true,
        ] of fields) {
            const l = document.createElement("label"),
                input = document.createElement(options ? "select" : "input");
            input.name = name;
            input.required = required;
            if (options)
                for (const [v, text] of options) {
                    const [english, arabic] = text.split(" / ");
                    const o = arabic
                        ? t("option", english, arabic)
                        : node("option", text);
                    o.value = v;
                    input.append(o);
                }
            else {
                input.type = ["source_id", "vendor_id", "minor_units"].includes(
                    name,
                )
                    ? "number"
                    : "text";
                input.maxLength = ["address", "address_ar"].includes(name)
                    ? 500
                    : 160;
                if (input.type === "number") {
                    input.min = name === "minor_units" ? 0 : 1;
                    input.step = 1;
                }
            }
            input.value = value ?? "";
            l.append(t("span", label, arabic), input);
            f.append(l);
        }
        const b = t("button", en, ar);
        b.type = "submit";
        f.append(b);
        f.oninput = () => {
            key = crypto.randomUUID();
        };
        f.onsubmit = (e) => {
            e.preventDefault();
            if (view !== lifecycle || !f.isConnected || !alive() || busy) return;
            run(() => submit(Object.fromEntries(new FormData(f)), key));
        };
        parent.append(f);
    }
    function record(parent, d) {
        const row = node("article", "");
        row.className = "finance-row";
        const sources = {
            charging_invoice: ["Charging invoice", "فاتورة شحن"],
            charging_unpaid_credit: [
                "Unpaid charging credit (no cash)",
                "تسوية شحن غير مدفوعة دون حركة نقدية",
            ],
            charging_credit: ["Charging credit note", "إشعار دائن للشحن"],
            subscription_invoice: ["Subscription invoice", "فاتورة اشتراك"],
            subscription_credit: [
                "Subscription credit note",
                "إشعار دائن للاشتراك",
            ],
            vendor_settlement: [
                "Vendor settlement statement",
                "بيان تسوية المورد",
            ],
            corporate_statement: ["Corporate statement", "بيان الشركة"],
        };
        const source = node("p", "");
        source.append(
            t(
                "span",
                ...(sources[d.source_kind] || [
                    "Financial document",
                    "مستند مالي",
                ]),
            ),
            node("span", ` #${d.source_id} · ${d.locale}`),
        );
        row.append(node("h4", d.number), source);
        if (d.current_source_state) {
            const line = document.createElement("p");
            const states = {
                pending: ["Pending", "قيد الانتظار"],
                approved: ["Approved", "معتمد"],
                rejected: ["Rejected", "مرفوض"],
                simulated_paid: [
                    "Simulated payment recorded",
                    "سُجل دفع محاكى",
                ],
                provider_paid: [
                    "TEST provider payout recorded",
                    "سُجل تحويل لدى مزود الاختبار",
                ],
                issued: ["Issued", "صادر"],
                overdue: ["Overdue", "متأخر"],
                collection_attention: [
                    "Collection requires investigation",
                    "التحصيل يحتاج مراجعة",
                ],
            };
            line.append(
                t("span", "Current source state", "حالة السجل الحالية"),
                document.createTextNode(" · "),
                t(
                    "span",
                    ...(states[d.current_source_state] || [
                        "Review source status",
                        "راجع حالة السجل",
                    ]),
                ),
            );
            row.append(
                line,
                t(
                    "p",
                    "Downloaded statements preserve their generation-time status and do not prove a bank transfer.",
                    "تحتفظ البيانات المنزلة بحالتها وقت الإصدار ولا تثبت تحويلاً بنكياً.",
                ),
            );
        }
        for (const format of ["pdf", "csv"]) {
            const a = t(
                "a",
                `Download ${format.toUpperCase()}`,
                `تنزيل ${format.toUpperCase()}`,
            );
            a.href = `/api/financial/documents/${Number(d.id)}/download/${format}`;
            a.onclick = e => {
                if (!alive() || !a.isConnected || busy) e.preventDefault();
            };
            a.download = "";
            a.referrerPolicy = "no-referrer";
            row.append(a, document.createTextNode(" "));
        }
        parent.append(row);
    }
    function syncDocumentLanguage() {
        if (!owned()) {
            window.removeEventListener("ev:locale", syncDocumentLanguage);
            return;
        }
        const control = content.querySelector('select[name="locale"]');
        if (control) {
            const { EvLanguages } = window;
            EvLanguages.updateSelector(control, preferredDocumentLocale ?? EvLanguages.language);
        }
    }
    window.addEventListener("ev:locale", syncDocumentLanguage);
    async function load(page = 1) {
        const seq = ++generation;
        state.replaceChildren(
            t("span", "Loading documents…", "جار تحميل المستندات…"),
        );
        const query = new URLSearchParams({page: String(page)});
        if (sourceKind != null) query.set("source_kind", sourceKind);
        if (sourceId != null) query.set("source_id", String(sourceId));
        const data = await api(`financial/documents?${query}`);
        if (!alive() || seq !== generation) return;
        if (!Array.isArray(data.data) || data.current_page !== page ||
            !Number.isSafeInteger(data.last_page) || data.last_page < page ||
            data.last_page > 100000 || data.data.some(d => !validRecord(d) || !inScope(d)) ||
            new Set(data.data.map(d => d.id)).size !== data.data.length)
            throw new Error("Unsupported document records");
        state.textContent = "";
        content.replaceChildren();
        form(
            content,
            [
                [
                    "source_kind",
                    "Document source",
                    "مصدر المستند",
                    sourceKind || "charging_invoice",
                    [
                        ["charging_invoice", "Charging invoice / فاتورة شحن"],
                        [
                            "charging_unpaid_credit",
                            "Unpaid charging credit (no cash) / تسوية شحن غير مدفوعة دون حركة نقدية",
                        ],
                        [
                            "charging_credit",
                            "Charging credit / إشعار دائن للشحن",
                        ],
                        [
                            "subscription_invoice",
                            "Subscription invoice / فاتورة اشتراك",
                        ],
                        [
                            "subscription_credit",
                            "Subscription credit / إشعار دائن للاشتراك",
                        ],
                        [
                            "vendor_settlement",
                            "Vendor settlement / بيان تسوية المورد",
                        ],
                        [
                            "corporate_statement",
                            "Corporate statement / بيان الشركة",
                        ],
                    ],
                ],
                [
                    "source_id",
                    "Source record ID",
                    "رقم السجل الأصلي",
                    sourceId || "",
                ],
                [
                    "locale",
                    "Document language",
                    "لغة المستند",
                    "en",
                    [
                        ["en", "English"],
                        ["ar", "العربية"],
                    ],
                ],
            ],
            "Generate private document",
            "إنشاء مستند خاص",
            async (v) => {
                const attempt = lifecycle;
                const body = {...v, source_kind: sourceKind ?? v.source_kind,
                    source_id: Number(sourceId ?? v.source_id)};
                if (!validId(body.source_id) || !kinds.has(body.source_kind) ||
                    (body.locale !== "en" && (body.locale !== "ar" || !window.EvLanguages.arabicEnabled)) ||
                    !inScope(body))
                    throw new Error("Invalid source");
                const d = await api("financial/documents", "POST", body);
                if (!alive() || attempt !== lifecycle) return;
                if (!validRecord(d) || d.source_kind !== body.source_kind ||
                    d.source_id !== body.source_id || d.locale !== body.locale)
                    throw new Error("Foreign document response");
                await load();
                if (alive() && attempt === lifecycle) state.textContent = d.number;
            },
        );
        const language = content.querySelector('select[name="locale"]');
        language.onchange = () => {
            if (alive() && language.isConnected) preferredDocumentLocale = language.value;
        };
        syncDocumentLanguage();
        if (sourceKind != null) content.querySelector('[name="source_kind"]').disabled = true;
        if (sourceId != null) content.querySelector('[name="source_id"]').readOnly = true;
        if (!data.data.length)
            content.append(
                t(
                    "p",
                    "No documents yet. Generate one from an accessible posted invoice or credit note.",
                    "لا توجد مستندات بعد. أنشئ مستنداً من فاتورة أو إشعار دائن مصرح لك بالوصول إليه.",
                ),
            );
        for (const d of data.data) record(content, d);
        if (data.current_page > 1)
            button(content, "Previous documents", "المستندات السابقة", () =>
                load(page - 1),
            );
        if (data.current_page < data.last_page)
            button(content, "Next documents", "المستندات التالية", () =>
                load(page + 1),
            );
        if (actor()?.role === "admin")
            button(
                content,
                "Issuer configuration",
                "إعدادات الجهة المصدرة",
                () => profiles(),
            );
    }
    async function profiles(page = 1) {
        const seq = ++generation,
            data = await api(`financial/profiles?page=${page}`);
        if (!alive() || seq !== generation) return;
        content.replaceChildren();
        state.textContent = "";
        content.append(
            t(
                "p",
                "Publish reviewed issuer disclosures only. Versions are immutable. A matching effective profile is required for each invoice jurisdiction and currency.",
                "انشر بيانات الجهة المصدرة بعد المراجعة فقط. الإصدارات ثابتة. يلزم ملف نافذ يطابق اختصاص وعملة كل فاتورة.",
            ),
        );
        form(
            content,
            [
                [
                    "vendor_id",
                    "Vendor ID (empty for platform)",
                    "رقم المورد (اتركه فارغاً للمنصة)",
                    "",
                    null,
                    false,
                ],
                ["country", "Country code", "رمز الدولة", "AE"],
                ["currency", "Currency", "العملة", "AED"],
                [
                    "minor_units",
                    "Currency decimal places",
                    "المنازل العشرية للعملة",
                    2,
                ],
                [
                    "legal_name",
                    "Legal issuer name (English)",
                    "اسم الجهة القانوني بالإنجليزية",
                    "",
                ],
                [
                    "legal_name_ar",
                    "Legal issuer name (Arabic)",
                    "اسم الجهة القانوني بالعربية",
                    "",
                ],
                [
                    "address",
                    "Issuer address (English)",
                    "عنوان الجهة بالإنجليزية",
                    "",
                ],
                [
                    "address_ar",
                    "Issuer address (Arabic)",
                    "عنوان الجهة بالعربية",
                    "",
                ],
                [
                    "tax_registration",
                    "Tax registration (if applicable)",
                    "التسجيل الضريبي (إن وجد)",
                    "",
                    null,
                    false,
                ],
                [
                    "effective_from",
                    "Effective from (ISO date and timezone)",
                    "نافذ من (تاريخ ISO والمنطقة الزمنية)",
                    new Date().toISOString(),
                ],
            ],
            "Publish issuer version",
            "نشر إصدار الجهة",
            async (v, key) => {
                const attempt = lifecycle;
                if (role !== "admin") return;
                await api("financial/profiles", "POST", {
                    ...v,
                    vendor_id: v.vendor_id ? Number(v.vendor_id) : null,
                    minor_units: Number(v.minor_units),
                    tax_registration: v.tax_registration || null,
                    idempotency_key: key,
                });
                if (alive() && attempt === lifecycle) await profiles();
            },
        );
        for (const d of data.data) {
            const row = node("article", "");
            row.className = "finance-row";
            row.append(
                node("h4", `${d.legal_name} · v${d.version}`),
                node("p", `${d.country} · ${d.currency}`),
                window.EvStationTime.bindServerEventTime(node("p", ""), d.effective_from),
            );
            content.append(row);
        }
        if (data.current_page > 1)
            button(
                content,
                "Previous issuer versions",
                "إصدارات الجهة السابقة",
                () => profiles(page - 1),
            );
        if (data.current_page < data.last_page)
            button(
                content,
                "Next issuer versions",
                "إصدارات الجهة التالية",
                () => profiles(page + 1),
            );
        button(content, "Back to documents", "العودة إلى المستندات", () =>
            load(),
        );
    }
    const open = t("button", "Open financial documents", "فتح المستندات المالية");
    open.type = "button";
    open.onclick = () => {
        if (alive() && open.isConnected && !open.disabled) return run(() => load());
    };
    container.append(open);
    const hide = () => {
        if (!owned()) {
            document.removeEventListener("visibilitychange", hide);
            return;
        }
        if (document.hidden) {
            lifecycle++;
            generation++;
            preferredDocumentLocale = undefined;
            busy = false;
            content.replaceChildren();
            state.replaceChildren(t("span", "Private documents hidden. Reopen to refresh.", "المستندات الخاصة مخفية. أعد فتحها للتحديث."));
            container.removeAttribute("aria-busy");
            open.disabled = true;
        } else {
            open.disabled = false;
        }
    };
    document.addEventListener("visibilitychange", hide);
};
