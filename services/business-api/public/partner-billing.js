/* Read-only source-to-ledger workbench; no source price becomes payment authority. */
function validatePartnerBillingPage(result, providerId, page) {
    const object = (value) => value && typeof value === "object" && !Array.isArray(value);
    const amount = (value) => Number.isSafeInteger(value) && value >= 0;
    if (
        !object(result) ||
        result.schema_version !== 1 ||
        result.provider_id !== providerId ||
        result.read_only !== true ||
        result.billing_authority !== false ||
        result.payment_execution !== false ||
        result.current_page !== page ||
        !Number.isSafeInteger(result.last_page) ||
        result.last_page < page ||
        result.last_page > 100000 ||
        !Number.isInteger(result.per_page) ||
        result.per_page < 1 ||
        result.per_page > 25 ||
        !amount(result.total) ||
        !Array.isArray(result.data)
    ) {
        throw Error("Unverified report");
    }

    const remaining = result.total - (page - 1) * result.per_page;
    const expected = Math.max(0, Math.min(remaining, result.per_page));
    if (
        result.last_page !== Math.max(1, Math.ceil(result.total / result.per_page)) ||
        result.data.length !== expected
    ) {
        throw Error("Inconsistent source pagination");
    }

    const allowedFields = new Set([
        "id", "external_id", "country_code", "party_id", "currency",
        "credit", "received_at", "source", "billing",
    ]);
    for (const row of result.data) {
        if (
            !object(row) ||
            Object.keys(row).some((key) => !allowedFields.has(key)) ||
            typeof row.external_id !== "string" ||
            typeof row.country_code !== "string" ||
            typeof row.party_id !== "string" ||
            typeof row.credit !== "boolean" ||
            !object(row.source) ||
            !object(row.billing)
        ) {
            throw Error("Invalid CDR source");
        }
        const billing = row.billing;
        if (billing.status !== "test_invoice_linked") {
            if (Object.hasOwn(billing, "invoice")) throw Error("Unlinked invoice evidence");
            continue;
        }
        const invoice = billing.invoice;
        if (
            !object(invoice) ||
            !Number.isSafeInteger(invoice.id) ||
            invoice.id < 1 ||
            typeof invoice.number !== "string" ||
            invoice.number === "" ||
            typeof invoice.currency !== "string" ||
            !/^[A-Z]{3}$/.test(invoice.currency) ||
            !Number.isInteger(invoice.minor_units) ||
            invoice.minor_units < 0 ||
            invoice.minor_units > 3 ||
            !amount(invoice.total_minor) ||
            !["paid_minor", "refunded_minor", "unpaid_credited_minor", "due_minor", "refund_review_count"]
                .every((key) => amount(billing[key])) ||
            typeof billing.ledger_balanced !== "boolean"
        ) {
            throw Error("Inexact canonical invoice");
        }
    }
}

window.mountPartnerBilling = ({
    root,
    provider,
    api,
    actor,
    ui,
    valid,
    signal,
}) => {
    let generation = 0;
    const ar = () => document.documentElement.lang.startsWith("ar");
    const t = (en, arabic) => [en, arabic];
    let updateExportLinks = [];
    const accessibleLabel = (node, en, arabic) => {
        window.EV_MESSAGES[en] ||= { en, ar: arabic };
        window.EvLocale.attribute(node, "aria-label", en);
    };
    const el = (tag, value) => {
        const node = document.createElement(tag);
        if (Array.isArray(value)) {
            [node.dataset.en, node.dataset.ar] = value;
            node.textContent = value[ar() ? 1 : 0];
        } else {
            node.textContent = value;
        }
        return node;
    };
    const live = () =>
        valid() && root.isConnected && !signal.aborted && !document.hidden;
    const filters = {};
    const labels = {
        test_invoice_linked: [
            "Canonical TEST invoice linked",
            "تم ربط فاتورة الاختبار الأصلية",
        ],
        not_invoiced: [
            "No canonical invoice; no collection inferred",
            "لا توجد فاتورة أصلية؛ لا يفترض تحصيل",
        ],
        original_requires_review: [
            "Original credit reference needs review",
            "مرجع الإشعار الدائن الأصلي يتطلب مراجعة",
        ],
        scope_requires_review: [
            "Invoice ownership requires review",
            "ملكية الفاتورة تتطلب مراجعة",
        ],
        source_requires_review: [
            "Source fingerprints require review",
            "بصمات المصدر تتطلب مراجعة",
        ],
        unpaid: ["Unpaid", "غير مدفوعة"],
        paid: ["Paid in TEST ledger", "مدفوعة في سجل الاختبار"],
        credited: [
            "Credited without cash collection",
            "تمت التسوية دون تحصيل نقدي",
        ],
        partially_paid: ["Partially paid", "مدفوعة جزئياً"],
        refunded: ["Refunded in TEST ledger", "مستردة في سجل الاختبار"],
        partially_refunded: ["Partially refunded", "مستردة جزئياً"],
    };
    const label = (key) =>
        Object.hasOwn(labels, key) ? labels[key] : t("Requires review", "تتطلب مراجعة");
    async function load(page = 1) {
        const epoch = ++generation;
        updateExportLinks = [];
        root.replaceChildren(
            el(
                "h3",
                t("Partner billing reconciliation", "مطابقة فوترة الشريك"),
            ),
        );
        root.dataset.partnerBilling = "";
        const form = document.createElement("form");
        for (const [key, en, arabic, max] of [
            ["currency", "Currency", "العملة", 3],
            ["country_code", "Country code", "رمز الدولة", 2],
            ["party_id", "Party ID", "رمز الطرف", 3],
        ]) {
            const holder = document.createElement("label");
            const input = document.createElement("input");
            input.name = key;
            input.maxLength = max;
            input.value = filters[key] || "";
            holder.append(el("span", t(en, arabic)), input);
            form.append(holder);
        }
        const kind = document.createElement("select");
        kind.name = "kind";
        accessibleLabel(kind, "CDR kind", "نوع سجل الشحن");
        for (const [value, en, arabic] of [
            ["all", "All records", "كل السجلات"],
            ["charges", "Charges", "الشحنات"],
            ["credits", "Credits", "الإشعارات الدائنة"],
        ]) {
            const option = el("option", t(en, arabic));
            option.value = value;
            kind.append(option);
        }
        kind.value = filters.kind || "all";
        form.append(kind);
        const apply = el("button", t("Apply filters", "تطبيق المرشحات"));
        apply.type = "submit";
        form.append(apply);
        form.onsubmit = (event) => {
            event.preventDefault();
            if (!live()) return;
            for (const [key, value] of new FormData(form)) {
                if (value.trim()) filters[key] = value.trim().toUpperCase();
                else delete filters[key];
            }
            filters.kind = kind.value;
            load();
        };
        root.append(
            form,
            el(
                "p",
                t(
                    "Read-only partner reports and canonical TEST ledger. This does not settle a partner, authorize billing or prove a bank payment.",
                    "تقارير الشريك وسجل الاختبار الأصلي للعرض فقط. لا تُسوى مستحقات الشريك ولا تُصرح فوترة ولا يُثبت دفع مصرفي.",
                ),
            ),
        );
        const content = document.createElement("div");
        root.append(content);
        try {
            const result = await api(
                `ocpi/providers/${provider.id}/billing-reconciliation?${new URLSearchParams({ ...filters, page })}`,
                "GET",
                undefined,
                signal,
            );
            if (!live() || epoch !== generation) return;
            // Validate every row before mounting invoice documents or enabling exports.
            validatePartnerBillingPage(result, provider.id, page);
            const exports = document.createElement("nav");
            accessibleLabel(exports, "Private reconciliation exports", "تصدير المطابقة الخاصة");
            for (const [format, en, arabic] of [
                ["csv", "Download filtered CSV", "تنزيل CSV المرشح"],
                ["pdf", "Download filtered PDF", "تنزيل PDF المرشح"],
            ]) {
                const link = el("a", t(en, arabic));
                const update = () => {
                    link.href = `/api/ocpi/providers/${provider.id}/billing-reconciliation/${format}?${new URLSearchParams({ ...filters, locale: ar() ? "ar" : "en" })}`;
                };
                update();
                updateExportLinks.push(update);
                link.onclick = (event) => {
                    if (!live()) event.preventDefault();
                    else update();
                };
                link.download = "";
                link.referrerPolicy = "no-referrer";
                exports.append(link, document.createTextNode(" · "));
            }
            content.append(
                exports,
                el(
                    "p",
                    t(
                        "Exports use applied filters across all pages (maximum 250 records). Credit rows reference original invoices; do not sum rows as revenue.",
                        "يستخدم التصدير المرشحات المطبقة لكل الصفحات (٢٥٠ سجلًا كحد أقصى). تشير الإشعارات الدائنة للفواتير الأصلية؛ لا تجمع السجلات كإيراد.",
                    ),
                ),
            );
            for (const row of result.data) {
                const card = document.createElement("article");
                card.className = "station-card";
                card.append(
                    el(
                        "h4",
                        `${row.country_code} · ${row.party_id} · ${row.external_id}`,
                    ),
                    el(
                        "p",
                        row.credit
                            ? t("Source credit", "إشعار دائن من المصدر")
                            : t("Source charge", "شحنة من المصدر"),
                    ),
                );
                card.append(
                    el(
                        "p",
                        row.source?.status === "source_consistent"
                            ? t(
                                  "Partner session and CDR agree",
                                  "تتطابق جلسة الشريك وسجل الشحن",
                              )
                            : t(
                                  "Partner source requires review",
                                  "يتطلب مصدر الشريك مراجعة",
                              ),
                    ),
                );
                const billing = row.billing || {};
                card.append(el("p", label(billing.status)));
                if (billing.status === "test_invoice_linked") {
                    const invoice = billing.invoice;
                    card.append(
                        el("p", invoice.number),
                        el("p", label(billing.state)),
                    );
                    if (billing.ledger_balanced !== true)
                        card.append(
                            el(
                                "p",
                                t(
                                    "Ledger requires reconciliation",
                                    "السجل المالي يتطلب مطابقة",
                                ),
                            ),
                        );
                    for (const [key, en, arabic] of [
                        ["total_minor", "Original total", "الإجمالي الأصلي"],
                        [
                            "paid_minor",
                            "Collected in TEST ledger",
                            "المحصّل في سجل الاختبار",
                        ],
                        [
                            "refunded_minor",
                            "Refunded in TEST ledger",
                            "المسترد في سجل الاختبار",
                        ],
                        [
                            "unpaid_credited_minor",
                            "Noncash credit",
                            "تسوية غير نقدية",
                        ],
                        ["due_minor", "Amount due", "المبلغ المستحق"],
                    ]) {
                        const amount =
                            key === "total_minor" ? invoice[key] : billing[key];
                        const line = document.createElement("p");
                        line.append(el("span", t(en, arabic)),
                            document.createTextNode(`: ${invoice.currency} ${EvMoney.format(amount, invoice.minor_units)}`));
                        card.append(line);
                    }
                    const reviews = document.createElement("p");
                    reviews.append(el("span", t("Refund reviews (not refunds)", "مراجعات الاسترداد وليست استردادات")),
                        document.createTextNode(`: ${billing.refund_review_count}`));
                    card.append(reviews);
                    const documents = document.createElement("div");
                    card.append(documents);
                    window.mountFinancialDocuments?.({
                        container: documents,
                        sourceKind: "charging_invoice",
                        sourceId: invoice.id,
                        api,
                        ui,
                        actor: () =>
                            live() && epoch === generation ? actor() : null,
                    });
                }
                content.append(card);
            }
            if (!result.data.length)
                content.append(
                    el(
                        "p",
                        t(
                            "No matching source records",
                            "لا توجد سجلات مصدر مطابقة",
                        ),
                    ),
                );
            for (const [en, arabic, next, show] of [
                ["Previous", "السابق", page - 1, page > 1],
                ["Next", "التالي", page + 1, page < result.last_page],
            ])
                if (show) {
                    const button = el("button", t(en, arabic));
                    button.type = "button";
                    button.onclick = () => {
                        if (live()) load(next);
                    };
                    content.append(button);
                }
        } catch {
            if (!live() || epoch !== generation) return;
            content.replaceChildren(
                el(
                    "p",
                    t(
                        "Report unavailable. Refresh to retrieve current source state.",
                        "التقرير غير متاح. حدّث لجلب حالة المصدر الحالية.",
                    ),
                ),
            );
            const retry = el("button", t("Refresh", "تحديث"));
            retry.type = "button";
            retry.onclick = () => {
                if (live()) load(page);
            };
            content.append(retry);
        }
    }
    window.addEventListener("ev:locale", () => {
        if (live()) updateExportLinks.forEach((update) => update());
    }, { signal });
    document.addEventListener(
        "visibilitychange",
        () => {
            if (document.hidden) {
                generation++;
                updateExportLinks = [];
                root.replaceChildren();
            } else if (live()) {
                const refresh = el("button", t("Refresh", "تحديث"));
                refresh.type = "button";
                refresh.onclick = () => {
                    if (live()) load();
                };
                root.append(refresh);
            }
        },
        { signal },
    );
    signal.addEventListener(
        "abort",
        () => {
            generation++;
            updateExportLinks = [];
            root.replaceChildren();
        },
        { once: true },
    );
    load();
};
