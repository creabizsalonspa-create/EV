/* Hosted payment controls consume canonical backend state; return URLs prove nothing. */
export function mountHostedCheckout({
    container,
    api,
    ui,
    actor,
    family = "invoice",
}) {
    if (!["invoice", "corporate"].includes(family))
        throw Error("Unsupported checkout family.");
    const corporate = family === "corporate";
    const endpoint = corporate
        ? "commercial/corporate/hosted-checkouts"
        : "commercial/hosted-checkouts";
    let sourceContext = null;
    const owner = actor()?.id,
        role = actor()?.role,
        abort = new AbortController();
    let busy = false,
        epoch = 0,
        selected = null,
        page = 1;
    const alive = () => container.isConnected && actor()?.id === owner && actor()?.role === role;
    const n = (tag, value) => {
        const e = document.createElement(tag);
        e.textContent = String(value ?? "");
        return e;
    };
    const t = (tag, en, ar) => {
        window.EV_MESSAGES[en] ||= { en, ar };
        return ui(tag, en);
    };
    const status = n("p", ""),
        detail = n("div", ""),
        history = n("div", "");
    status.setAttribute("role", "status");
    container.dataset.hostedCheckout = "true";
    container.append(
        t(
            "p",
            "Hosted TEST checkout · authorization and payment are confirmed only by the backend/provider. Returning from a browser does not mean paid. No real money is verified.",
            "دفع مستضاف اختباري · يؤكد الخادم والمزود التفويض والدفع فقط. العودة من المتصفح لا تعني نجاح الدفع. لا يُثبت تحويل أموال حقيقية.",
        ),
        status,
        detail,
        history,
    );
    const guard = new MutationObserver(() => {
        if (!alive()) {
            epoch++;
            abort.abort();
            guard.disconnect();
        }
    });
    guard.observe(container.parentNode || container, { childList: true });
    function button(parent, en, ar, action) {
        const b = t("button", en, ar);
        b.type = "button";
        b.onclick = () => {
            if (b.isConnected && parent.contains(b)) return perform(action);
        };
        parent.append(b);
        return b;
    }
    // Read-only activity requests have their own generation. They must not
    // acquire the payment mutation lock or make the whole pane inert: a new
    // explicit read may supersede an earlier unanswered read.
    function activityButton(parent, en, ar, action) {
        const b = t("button", en, ar);
        b.type = "button";
        b.onclick = () => {
            if (!busy && alive() && parent.isConnected && parent.contains(b))
                return action();
        };
        parent.append(b);
        return b;
    }
    async function perform(action) {
        if (busy || !alive()) return;
        busy = true;
        container.inert = true;
        container.setAttribute("aria-busy", "true");
        status.replaceChildren(
            t(
                "span",
                "Checking authoritative payment state…",
                "جار التحقق من حالة الدفع لدى المصدر…",
            ),
        );
        try {
            await action();
            if (alive()) status.textContent = "";
        } catch (e) {
            if (
                alive() &&
                !["AbortError", "SessionChangedError"].includes(e.name)
            )
                status.replaceChildren(
                    t(
                        "span",
                        "Payment was not confirmed. Refresh the original checkout; never start a replacement while its outcome is uncertain.",
                        "لم يُؤكد الدفع. حدّث عملية الدفع الأصلية ولا تنشئ بديلاً أثناء عدم وضوح النتيجة.",
                    ),
                );
        } finally {
            busy = false;
            if (alive()) {
                container.inert = false;
                container.removeAttribute("aria-busy");
            }
        }
    }
    const keyName = (context) =>
        corporate
            ? `creabiz-corporate-hosted-v1:${location.origin}:${owner}:${context.statement_id}`
            : `creabiz-hosted-v1:${location.origin}:${owner}:${context.scope}:${context.invoice_id}:${context.subscription_id || 0}`;
    function intent(context, retryRow = null) {
        const key = keyName(context),
            raw = localStorage.getItem(key);
        if (raw && !retryRow) {
            const value = JSON.parse(raw);
            if (
                value.scope !== context.scope ||
                value.invoice_id !== context.invoice_id ||
                value.subscription_id !== context.subscription_id ||
                value.statement_id !== context.statement_id ||
                (corporate &&
                    (value.line_fingerprint !== context.line_fingerprint ||
                        value.expected_amount_minor !==
                            context.expected_amount_minor ||
                        value.expected_currency !== context.expected_currency ||
                        value.expected_minor_units !==
                            context.expected_minor_units)) ||
                typeof value.idempotency_key !== "string"
            )
                throw Error("Stored checkout identity conflicts.");
            return value;
        }
        if (raw && retryRow && JSON.parse(raw).checkout_id !== retryRow.id)
            throw Error(
                "Recover the latest saved identity before a new attempt.",
            );
        const value = { ...context, idempotency_key: crypto.randomUUID() };
        localStorage.setItem(key, JSON.stringify(value));
        return value;
    }
    async function create(context, retryRow = null) {
        const payload = intent(context, retryRow);
        const row = validate(
            await api(
                endpoint,
                "POST",
                {
                    ...(corporate
                        ? { statement_id: payload.statement_id }
                        : {
                              scope: payload.scope,
                              invoice_id: payload.invoice_id,
                              ...(payload.subscription_id
                                  ? { subscription_id: payload.subscription_id }
                                  : {}),
                          }),
                    idempotency_key: payload.idempotency_key,
                    consent: true,
                },
                abort.signal,
            ),
        );
        if (!alive()) return;
        if (
            corporate &&
            (row.line_fingerprint !== payload.line_fingerprint ||
                row.amount_minor !== payload.expected_amount_minor ||
                row.currency !== payload.expected_currency ||
                row.minor_units !== payload.expected_minor_units)
        )
            throw Error("Corporate source terms do not reconcile.");
        if (
            row.scope !== context.scope ||
            (corporate
                ? row.statement_id !== context.statement_id
                : row.invoice_id !== context.invoice_id)
        )
            throw Error("Wrong checkout acknowledgement.");
        const saved = JSON.parse(
            localStorage.getItem(keyName(context)) || "null",
        );
        if (saved?.idempotency_key === payload.idempotency_key)
            localStorage.setItem(
                keyName(context),
                JSON.stringify({ ...saved, checkout_id: row.id }),
            );
        draw(row);
        await list();
    }
    function validate(raw) {
        const row = raw.hosted_checkout || raw.checkout || raw;
        if (
            !Number.isSafeInteger(row.id) ||
            row.id < 1 ||
            !Number.isSafeInteger(row.amount_minor) ||
            row.amount_minor < 1 ||
            !Number.isInteger(row.minor_units) ||
            row.minor_units < 0 ||
            row.minor_units > 3 ||
            !/^[A-Z]{3}$/.test(row.currency) ||
            !(corporate
                ? row.scope === "corporate" &&
                  Number.isSafeInteger(row.statement_id) &&
                  row.statement_id > 0
                : ["charging", "subscription"].includes(row.scope)) ||
            row.real_money_moved !== false ||
            row.external_provider_verified !== false ||
            !["MOCK_HOSTED", "STRIPE_TEST_CONTRACT"].includes(row.evidence)
        )
            throw Error("Unsupported hosted payment evidence.");
        return row;
    }
    const eventLabels = {
        prepared: ["Checkout prepared", "تم تجهيز عملية الدفع"],
        provider_creation_dispatched: ["Provider setup requested", "تم طلب الإعداد لدى المزود"],
        provider_session_observed: ["Provider session observed", "تم رصد جلسة المزود"],
        provider_creation_uncertain: ["Provider setup outcome uncertain", "نتيجة الإعداد لدى المزود غير مؤكدة"],
        provider_no_session_observed: ["Provider session unavailable", "جلسة المزود غير متاحة"],
        provider_cancellation_observed: ["Provider cancellation observed", "تم رصد الإلغاء لدى المزود"],
        provider_inspected: ["Provider status inspected", "تم فحص حالة المزود"],
        capture_observed: ["Test capture recorded", "تم تسجيل تحصيل اختباري"],
        cancellation_observed: ["Cancellation recorded", "تم تسجيل الإلغاء"],
        mock_opened: ["Test checkout opened", "تم فتح عملية دفع اختبارية"],
        mock_authorized: ["Test authorization recorded", "تم تسجيل تفويض اختباري"],
        mock_declined: ["Test authorization declined", "تم رفض التفويض الاختباري"],
        mock_abandoned: ["Test checkout abandoned", "تم ترك عملية الدفع الاختبارية"],
        mock_cancelled: ["Test checkout cancelled", "تم إلغاء عملية الدفع الاختبارية"],
        canonical_allocation_observed: ["Test allocation recorded", "تم تسجيل تخصيص اختباري"],
        reconciliation_requires_review: ["Reconciliation requires review", "تتطلب المطابقة المراجعة"],
        provider_case_requires_review: ["Provider case requires review", "تتطلب حالة المزود المراجعة"],
    };
    function eventInstant(value) {
        if (typeof value !== "string" || value !== value.trim() || value.startsWith("0000-")) return null;
        const sql = /^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}(?:\.\d{1,6})?$/.test(value);
        const iso = /^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d{1,6})?(?:Z|[+-]\d{2}:\d{2})$/.test(value);
        if ((!sql && !iso) || !window.EvStationTime.displayStationTime(value, "UTC", "en")) return null;
        const utc = new Date(sql ? value.replace(" ", "T") + "Z" : value);
        return Number.isFinite(utc.getTime()) && utc.getUTCFullYear() >= 1 && utc.getUTCFullYear() <= 9999 ? utc : null;
    }
    const eventRequests = new WeakMap();
    async function loadEvents(area, id, number) {
        // History list pagination has its own epoch and does not retire the
        // still-mounted checkout detail. The exact activity node is the scope;
        // replacement, hidden-tab cleanup or actor revocation retires it.
        const scoped = () => alive() && !document.hidden && area.isConnected
            && selected === id && detail.contains(area);
        if (!scoped() || !Number.isSafeInteger(number) || number < 1) return;
        const request = {};
        eventRequests.set(area, request);
        const current = () => scoped() && eventRequests.get(area) === request;
        const read = (page) => { if (current()) return loadEvents(area, id, page); };
        area.replaceChildren();
        const refresh = () => activityButton(
            area, "Refresh activity", "تحديث النشاط", () => read(number),
        );
        try {
            const response = await api(
                `${endpoint}/${id}/events?page=${number}`, "GET", undefined, abort.signal,
            );
            if (!current()) return;
            if (!response || !Array.isArray(response.data) ||
                response.current_page !== number ||
                !Number.isSafeInteger(response.last_page) || response.last_page < 1 ||
                !Number.isSafeInteger(response.total) || response.total < 0 ||
                response.per_page !== 25 ||
                response.last_page !== Math.max(1, Math.ceil(response.total / 25)) ||
                response.data.length !== (number > response.last_page
                    ? 0 : Math.min(25, Math.max(0, response.total - (number - 1) * 25)))) {
                throw Error("Invalid checkout event page.");
            }
            let previousId = null;
            const rows = response.data.map((row) => {
                const key = corporate ? "checkout_id" : "hosted_checkout_id";
                if (row?.[key] !== id || !Number.isSafeInteger(row.id) || row.id < 1 ||
                    typeof row.kind !== "string" ||
                    (previousId !== null && row.id >= previousId)) {
                    throw Error("Invalid checkout event.");
                }
                previousId = row.id;
                const utc = eventInstant(row.created_at);
                if (!utc) throw Error("Invalid checkout event time.");
                const name = Object.hasOwn(eventLabels, row.kind)
                    ? eventLabels[row.kind]
                    : ["Checkout event recorded", "تم تسجيل حدث لعملية الدفع"];
                const item = n("li", "");
                const time = window.EvStationTime.bindServerEventTime(n("time", ""), row.created_at);
                time.dateTime = utc.toISOString();
                item.append(t("span", ...name), document.createTextNode(" · "), time);
                return item;
            });
            area.append(t("h5", "Checkout activity", "نشاط عملية الدفع"));
            refresh();
            if (rows.length) {
                const list = n("ul", "");
                list.append(...rows);
                area.append(list);
            } else {
                area.append(t("p", "No checkout activity recorded.", "لا يوجد نشاط مسجل لعملية الدفع."));
            }
            if (number > 1) activityButton(area, "Previous activity", "النشاط السابق", () => read(number - 1));
            if (number < response.last_page) activityButton(area, "Next activity", "النشاط التالي", () => read(number + 1));
        } catch (error) {
            if (!current() || ["AbortError", "SessionChangedError"].includes(error.name)) return;
            const feedback = t("p", "Could not load checkout activity.", "تعذر تحميل نشاط عملية الدفع.");
            feedback.setAttribute("role", "status");
            area.replaceChildren(feedback);
            refresh();
        }
    }
    function draw(row) {
        if (!alive()) return;
        selected = row.id;
        if (document.hidden) return;
        detail.replaceChildren();
        const card = n("article", "");
        card.className = "finance-row";
        card.dataset.hostedId = row.id;
        card.append(
            n("h4", `#${row.id} · ${row.scope} · ${row.status}`),
            n(
                "p",
                `${row.currency} ${EvMoney.format(row.amount_minor, row.minor_units)}`,
            ),
            n("p", row.evidence),
        );
        const expiry = n("p", "");
        expiry.dataset.hostedExpiry = "";
        for (const language of ["en", "ar"]) {
            const label = language === "ar" ? "انتهاء جلسة المزود" : "Provider session expiry";
            const clock = window.EvStationTime?.serverEventTime(row.expires_at, language) ??
                (language === "ar" ? "وقت الحدث غير متاح" : "Event time unavailable");
            expiry.dataset[language] = label + ": " + clock;
        }
        expiry.textContent = document.documentElement.lang === "ar" ? expiry.dataset.ar : expiry.dataset.en;
        card.append(expiry);
        const activity = n("section", "");
        activity.dataset.checkoutActivity = "";
        activityButton(card, "View checkout activity", "عرض نشاط عملية الدفع", () => loadEvents(activity, row.id, 1));
        card.append(activity);
        if (row.hosted_url) {
            const url = new URL(row.hosted_url);
            if (
                url.protocol !== "https:" ||
                url.hostname !== "checkout.stripe.com" ||
                url.username ||
                url.password ||
                url.port ||
                url.search ||
                !/^\/c\/pay\/cs_test_[A-Za-z0-9]+$/.test(url.pathname)
            )
                throw Error("Unapproved hosted destination.");
            const a = t(
                "a",
                "Open secure provider checkout",
                "فتح الدفع الآمن لدى المزود",
            );
            a.href = url.href;
            a.target = "_blank";
            a.rel = "noopener noreferrer";
            a.referrerPolicy = "no-referrer";
            card.append(a);
        }
        if (row.simulation_url && row.can_simulate) {
            const u = new URL(row.simulation_url, location.origin);
            if (
                u.origin !== location.origin ||
                !(corporate
                    ? /^\/payments\/corporate-hosted-simulation\/\d+$/.test(
                          u.pathname,
                      )
                    : /^\/payments\/hosted-simulation\/\d+$/.test(
                          u.pathname,
                      )) ||
                u.search ||
                u.hash
            )
                throw Error("Unapproved simulation route.");
            const link = t(
                "a",
                "Open clearly labeled local simulation",
                "فتح المحاكاة المحلية المميزة",
            );
            link.href = u.href;
            link.target = "_blank";
            link.rel = "noopener noreferrer";
            card.append(link);
        }
        button(
            card,
            "Refresh source status",
            "تحديث الحالة من المصدر",
            async () =>
                draw(
                    validate(
                        await api(
                            `${endpoint}/${row.id}`,
                            "GET",
                            undefined,
                            abort.signal,
                        ),
                    ),
                ),
        );
        button(
            card,
            "Inspect provider outcome",
            "فحص النتيجة لدى المزود",
            async () =>
                draw(
                    validate(
                        await api(
                            `${endpoint}/${row.id}/inspect`,
                            "POST",
                            {},
                            abort.signal,
                        ),
                    ),
                ),
        );
        if (row.can_retry_preparation)
            button(
                card,
                "Retry original session preparation",
                "إعادة محاولة إعداد الجلسة الأصلية",
                async () => {
                    if (
                        !confirm(
                            document.documentElement.lang === "ar"
                                ? "إعادة إرسال إعداد الجلسة الأصلية بنفس الهوية؟ لن يتم إنشاء محاولة دفع بديلة."
                                : "Retry the original session preparation with its existing identity? This does not create a replacement payment attempt.",
                        )
                    )
                        return;
                    draw(
                        validate(
                            await api(
                                `${endpoint}/${row.id}/retry-preparation`,
                                "POST",
                                {},
                                abort.signal,
                            ),
                        ),
                    );
                },
            );
        if (row.can_capture)
            button(
                card,
                "Confirm capture of authorized amount",
                "تأكيد تحصيل المبلغ المفوض",
                async () => {
                    if (
                        !confirm(
                            document.documentElement.lang === "ar"
                                ? "تأكيد تحصيل المبلغ المفوض الأصلي الاختباري؟"
                                : "Capture the original authorized TEST amount?",
                        )
                    )
                        return;
                    draw(
                        validate(
                            await api(
                                `${endpoint}/${row.id}/capture`,
                                "POST",
                                {},
                                abort.signal,
                            ),
                        ),
                    );
                },
            );
        if (row.can_cancel)
            button(
                card,
                "Cancel original checkout",
                "إلغاء عملية الدفع الأصلية",
                async () => {
                    if (
                        !confirm(
                            document.documentElement.lang === "ar"
                                ? "إلغاء عملية الدفع الأصلية؟ الإلغاء غير المؤكد يتطلب الفحص."
                                : "Cancel the original checkout? An uncertain cancellation still requires inspection.",
                        )
                    )
                        return;
                    draw(
                        validate(
                            await api(
                                `${endpoint}/${row.id}/cancel`,
                                "POST",
                                {},
                                abort.signal,
                            ),
                        ),
                    );
                },
            );
        if (row.can_retry)
            button(
                card,
                "Start an explicitly confirmed new attempt",
                "بدء محاولة جديدة مؤكدة صراحةً",
                async () => {
                    const fresh = validate(
                        await api(
                            `${endpoint}/${row.id}`,
                            "GET",
                            undefined,
                            abort.signal,
                        ),
                    );
                    if (!fresh.can_retry)
                        throw Error("Original checkout is not terminal.");
                    if (
                        !confirm(
                            document.documentElement.lang === "ar"
                                ? "أكد الخادم انتهاء المحاولة السابقة دون دفع. بدء محاولة اختبار جديدة؟"
                                : "The backend confirms the original attempt ended without payment. Start a new TEST attempt?",
                        )
                    )
                        return;
                    await create(
                        {
                            ...(corporate
                                ? {
                                      scope: "corporate",
                                      statement_id: fresh.statement_id,
                                      line_fingerprint: fresh.line_fingerprint,
                                      expected_amount_minor: fresh.amount_minor,
                                      expected_currency: fresh.currency,
                                      expected_minor_units: fresh.minor_units,
                                  }
                                : {
                                      scope: fresh.scope,
                                      invoice_id: fresh.invoice_id,
                                      ...(fresh.subscription_id
                                          ? {
                                                subscription_id:
                                                    fresh.subscription_id,
                                            }
                                          : {}),
                                  }),
                        },
                        fresh,
                    );
                },
            );
        detail.append(card);
    }
    async function list(number = 1) {
        const version = ++epoch;
        const current = () => alive() && version === epoch;
        history.replaceChildren(t("h4", "Hosted checkout history", "سجل الدفع المستضاف"));
        try {
            const data = await api(
                `${endpoint}?page=${number}${corporate && sourceContext ? `&statement_id=${sourceContext.statement_id}` : ""}`,
                "GET",
                undefined,
                abort.signal,
            );
            if (!current()) return;
            if (!Array.isArray(data?.data) || data.current_page !== number ||
                !Number.isSafeInteger(data.last_page) || data.last_page < number ||
                !Number.isSafeInteger(data.total) || data.total < data.data.length) {
                throw Error("Invalid checkout history page.");
            }
            const rows = data.data.map(validate);
            if (new Set(rows.map(row => row.id)).size !== rows.length ||
                (corporate && sourceContext && rows.some(row => row.statement_id !== sourceContext.statement_id))) {
                throw Error("Invalid checkout history records.");
            }
            page = number;
            for (const row of rows) {
                const label = `#${row.id} · ${row.currency} · ${row.status}`;
                button(history, label, label, async () => {
                    const selectedRow = validate(await api(
                        `${endpoint}/${row.id}`, "GET", undefined, abort.signal,
                    ));
                    if (!current()) return;
                    if (selectedRow.id !== row.id || selectedRow.scope !== row.scope ||
                        (corporate && selectedRow.statement_id !== row.statement_id)) {
                        throw Error("Wrong checkout history record.");
                    }
                    draw(selectedRow);
                });
            }
            if (!rows.length)
                history.append(t("p", "No hosted checkouts.", "لا توجد عمليات دفع مستضافة."));
            if (page > 1)
                button(history, "Previous", "السابق", () => list(page - 1));
            if (page < data.last_page)
                button(history, "Next", "التالي", () => list(page + 1));
        } catch (error) {
            if (!current()) return;
            button(history, "Reload checkout history", "إعادة تحميل سجل الدفع",
                () => list(number));
            throw error;
        }
    }
    async function open(context) {
        if (
            context &&
            (corporate
                ? context.scope !== "corporate" ||
                  !Number.isSafeInteger(context.statement_id) ||
                  context.statement_id < 1
                : !["charging", "subscription"].includes(context.scope))
        )
            throw Error("Invalid original billable context.");
        sourceContext = context;
        container.scrollIntoView({ block: "start", behavior: "smooth" });
        return perform(async () => {
            await list();
            if (!context) return;
            detail.replaceChildren(
                t(
                    "h4",
                    corporate
                        ? "Review original corporate statement checkout"
                        : "Review original invoice checkout",
                    corporate
                        ? "مراجعة دفع كشف الشركة الأصلي"
                        : "مراجعة دفع الفاتورة الأصلية",
                ),
            );
            const source = await api(
                corporate
                    ? `commercial/corporate/statements/${context.statement_id}`
                    : context.scope === "charging"
                      ? `finance/invoices/${context.invoice_id}`
                      : `commercial/subscriptions/${context.subscription_id}`,
                "GET",
                undefined,
                abort.signal,
            );
            if (!alive()) return;
            const invoice = corporate
                ? source.statement
                : context.scope === "charging"
                  ? source.invoice
                  : source.invoices.find((i) => i.id === context.invoice_id);
            const due = corporate
                ? source.receipt
                    ? 0
                    : source.statement?.total_minor
                : context.scope === "charging"
                  ? source.amount_due_minor
                  : invoice?.paid
                    ? 0
                    : invoice?.total_minor;
            if (
                !invoice ||
                !Number.isSafeInteger(due) ||
                due < 0 ||
                !Number.isInteger(invoice.minor_units) ||
                invoice.minor_units < 0 ||
                invoice.minor_units > 3
            )
                throw Error("Unsupported source invoice.");
            detail.append(
                n("p", invoice.number),
                n(
                    "p",
                    `${invoice.currency} ${EvMoney.format(due, invoice.minor_units)}`,
                ),
            );
            if (corporate && source.can_collect_hosted !== true) {
                detail.append(
                    t(
                        "p",
                        "Only the original authorized corporate payer can collect this statement. Checkout history remains available.",
                        "يمكن للدافع المؤسسي الأصلي المصرح له وحده تحصيل هذا الكشف. يبقى سجل الدفع متاحاً.",
                    ),
                );
                return;
            }
            if (
                corporate &&
                (!/^[a-f0-9]{64}$/.test(source.line_fingerprint || "") ||
                    invoice.id !== context.statement_id)
            )
                throw Error("Invalid original statement terms.");
            const preparedContext = corporate
                ? {
                      ...context,
                      line_fingerprint: source.line_fingerprint,
                      expected_amount_minor: due,
                      expected_currency: invoice.currency,
                      expected_minor_units: invoice.minor_units,
                  }
                : context;
            if (!due) {
                detail.append(
                    t(
                        "p",
                        "No amount is due. Use the original checkout history.",
                        "لا يوجد مبلغ مستحق. استخدم سجل عملية الدفع الأصلية.",
                    ),
                );
                return;
            }

            const l = t(
                "label",
                corporate
                    ? "I authorize the original corporate statement TEST checkout. Its accepted source invoices, taxes and payer authority are checked by the server."
                    : "I authorize opening the provider TEST checkout for this invoice. Prices and taxes come from the server.",
                corporate
                    ? "أفوض الدفع الاختباري لكشف الشركة الأصلي. يتحقق الخادم من الفواتير والضرائب وصلاحية الدافع."
                    : "أوافق على فتح دفع اختباري لهذه الفاتورة لدى المزود. يحدد الخادم الأسعار والضرائب.",
            );
            const consent = document.createElement("input");
            consent.type = "checkbox";
            l.prepend(consent);
            detail.append(l);
            const start = button(
                detail,
                "Create or recover original hosted checkout",
                "إنشاء أو استعادة الدفع المستضاف الأصلي",
                async () => {
                    if (!consent.checked) return;
                    await create(preparedContext);
                },
            );
            start.disabled = true;
            consent.onchange = () => {
                start.disabled = !consent.checked;
            };
        });
    }
    document.addEventListener(
        "visibilitychange",
        () => {
            if (document.hidden) {
                epoch++;
                detail.replaceChildren();
            }
        },
        { signal: abort.signal },
    );
    window.addEventListener(
        "focus",
        () => {
            if (alive() && selected && !busy)
                perform(async () =>
                    draw(
                        validate(
                            await api(
                                `${endpoint}/${selected}`,
                                "GET",
                                undefined,
                                abort.signal,
                            ),
                        ),
                    ),
                );
        },
        { signal: abort.signal },
    );
    button(
        history,
        "Load hosted checkout history",
        "تحميل سجل الدفع المستضاف",
        () => list(),
    );
    return { open };
}
