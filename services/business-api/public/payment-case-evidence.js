/* Private internal case collaboration. Provider submission is a separate workflow. */
window.mountPaymentCaseEvidence = ({ container, api, ui, actor }) => {
    const owner = actor()?.id,
        controller = new AbortController();
    let epoch = 0,
        busy = false,
        target = 1,
        nextFocus;
    const drafts = new Map();
    const alive = () => container.isConnected && actor()?.id === owner;
    const observer = new MutationObserver(() => {
        if (!alive()) {
            epoch++;
            controller.abort();
            drafts.clear();
            container.replaceChildren();
            observer.disconnect();
        }
    });
    observer.observe(container.parentNode || container, { childList: true });
    const t = (tag, en, ar) => {
        window.EV_MESSAGES[en] ||= { en, ar };
        return ui(tag, en);
    };
    const literal = (tag, value) => {
        const e = document.createElement(tag);
        e.textContent = String(value ?? "");
        return e;
    };
    const content = document.createElement("div"),
        status = literal("p", "");
    status.setAttribute("role", "status");
    container.dataset.paymentCaseEvidence = "true";
    container.append(
        t(
            "p",
            "Private internal evidence only. Files are shared with the invoice customer, vendor and authorized reviewers. This does not submit a card-network chargeback or prove a refund.",
            "أدلة داخلية خاصة فقط. تُشارك الملفات مع عميل الفاتورة والمورد والمراجعين المصرح لهم. لا تُرسل اعتراضاً لشبكة بطاقات ولا تثبت استرداداً.",
        ),
        status,
        content,
    );
    const button = (parent, en, ar, action) => {
        const b = t("button", en, ar);
        b.type = "button";
        b.addEventListener("click", () => perform(action));
        parent.append(b);
        return b;
    };
    async function request(path, method = "GET", data) {
        if (!alive()) throw new DOMException("Session changed", "AbortError");
        const r = await api(path, method, data, controller.signal);
        if (!alive()) throw new DOMException("Session changed", "AbortError");
        return r;
    }
    async function perform(action) {
        if (busy || !alive()) return;
        const previousFocus = document.activeElement;
        const restoreFocus = previousFocus && container.contains(previousFocus);
        nextFocus = undefined;
        busy = true;
        container.inert = true;
        container.setAttribute("aria-busy", "true");
        try {
            status.textContent = "";
            await action();
        } catch (e) {
            if (
                alive() &&
                !controller.signal.aborted &&
                e.name !== "SessionChangedError"
            ) {
                if ([401, 403, 404, 419].includes(e.status)) {
                    epoch++;
                    content.replaceChildren();
                }
                const message = e.status === 401 || e.status === 419
                    ? t("span", "Please sign in again.", "يرجى تسجيل الدخول مجدداً.")
                    : t(
                        "span",
                        "Request unconfirmed or unavailable. Refresh before retrying.",
                        "الطلب غير مؤكد أو غير متاح. حدّث قبل إعادة المحاولة.",
                    );
                status.replaceChildren(message);
            }
        } finally {
            busy = false;
            if (alive()) {
                container.inert = false;
                container.removeAttribute("aria-busy");
                const active = document.activeElement;
                if (restoreFocus
                    && (active === previousFocus || active === document.body)) {
                    const destination = nextFocus ?? previousFocus;
                    (destination.isConnected ? destination : launcher).focus();
                }
            }
        }
    }
    function viewHeading(...label) {
        const heading = document.createElement("h4");
        heading.tabIndex = -1;
        heading.append(...label);
        content.append(heading);
        nextFocus = heading;
    }
    const evidenceKinds = new Map([
        ["service_record", ["Service record", "سجل الخدمة"]],
        ["receipt", ["Receipt", "إيصال"]],
        ["correspondence", ["Correspondence", "مراسلات"]],
        ["other", ["Other evidence", "دليل آخر"]],
    ]);
    const caseStatuses = new Map([
        ["open", ["Open internal case", "القضية الداخلية مفتوحة"]],
        ["approved", ["Internal case approved", "تمت الموافقة على القضية الداخلية"]],
        ["rejected", ["Internal case rejected", "تم رفض القضية الداخلية"]],
    ]);
    const fields = ["kind", "mime_type", "size_bytes", "sha256"];
    const confirmedNotice = () => status.replaceChildren(t(
        "span",
        "Upload confirmed. Refresh the evidence list to view the receipt.",
        "تم تأكيد الرفع. حدّث قائمة الأدلة لعرض الإيصال.",
    ));
    const valid = (r, id) =>
        r &&
        Number.isSafeInteger(r.id) &&
        r.case_id === id &&
        r.evidence_status === "PRIVATE_REVIEW_ONLY" &&
        r.provider_submitted === false &&
        /^[a-f0-9]{64}$/.test(r.sha256) &&
        ["application/pdf", "image/png", "image/jpeg"].includes(r.mime_type) &&
        Number.isSafeInteger(r.size_bytes) &&
        r.size_bytes > 0 &&
        r.size_bytes <= 4194304;
    async function evidence(id, number = 1, { focusRefresh = false } = {}) {
        const readEpoch = epoch;
        const page = await request(
            `commercial/cases/${id}/evidence?page=${number}`,
        );
        if (!alive() || readEpoch !== epoch) return;
        if (!Array.isArray(page.data) || page.data.some((r) => !valid(r, id)))
            throw new Error("Invalid private metadata");
        const draft = drafts.get(id);
        if (draft?.receiptId) {
            const matches = page.data.filter(r => r.id === draft.receiptId);
            if (matches.length) {
                if (
                    matches.length !== 1 ||
                    fields.some((key) => matches[0][key] !== draft[key]) ||
                    matches[0].created_at !== draft.createdAt
                )
                    throw new Error("Conflicting confirmed receipt metadata");
                drafts.delete(id);
            }
        }
        const version = ++epoch;
        content.replaceChildren();
        viewHeading(
            t("span", "Private evidence for case", "الأدلة الخاصة للقضية"),
            literal("span", ` #${id}`),
        );
        button(content, "Back to disputes", "العودة إلى النزاعات", () =>
            load(target, id),
        );
        for (const r of page.data) {
            const card = document.createElement("div");
            card.className = "finance-row";
            const clock = window.EvStationTime;
            const time = clock.bindServerEventTime(
                document.createElement("time"),
                r.created_at,
            );
            time.dataset.caseEvidenceTime = String(r.id);
            const datetime = clock.serverEventDateTime(r.created_at);
            if (datetime) time.dateTime = datetime;
            const heading = literal("p", "");
            const kind = evidenceKinds.get(r.kind) ?? [
                "Evidence category unavailable",
                "فئة الدليل غير متاحة",
            ];
            const category = t("span", ...kind);
            category.dataset.caseEvidenceCategory = "";
            heading.append(literal("span", `#${r.id} · `), category);
            card.append(
                heading,
                time,
                t(
                    "p",
                    "Private review only; not submitted to provider",
                    "مراجعة خاصة فقط؛ لم تُرسل للمزود",
                ),
            );
            button(
                card,
                "Download verified private evidence",
                "تنزيل دليل خاص متحقق منه",
                async () => {
                    const signal = AbortSignal.any([
                        controller.signal,
                        AbortSignal.timeout(20_000),
                    ]);
                    const response = await fetch(
                        `/api/commercial/cases/${id}/evidence/${r.id}`,
                        {
                            credentials: "same-origin",
                            cache: "no-store",
                            redirect: "error",
                            headers: { Accept: "application/octet-stream" },
                            signal,
                        },
                    );
                    if (!alive() || version !== epoch) return;
                    if ([401, 419].includes(response.status)) {
                        content.replaceChildren();
                        drafts.clear();
                        epoch++;
                        await request("me");
                        throw Object.assign(new Error("Session expired"), {
                            status: response.status,
                        });
                    }
                    if (!response.ok)
                        throw Object.assign(new Error("Private download unavailable"), {
                            status: response.status,
                        });
                    if (
                        response.headers.get("content-type")?.split(";")[0] !==
                        r.mime_type
                    )
                        throw new Error("Wrong type");
                    const declared = Number(
                        response.headers.get("content-length"),
                    );
                    if (declared > 4194304) throw new Error("Too large");
                    const reader = response.body.getReader(),
                        chunks = [];
                    let size = 0;
                    while (true) {
                        const item = await reader.read();
                        if (item.done) break;
                        size += item.value.length;
                        if (size > 4194304) {
                            await reader.cancel();
                            throw new Error("Too large");
                        }
                        chunks.push(item.value);
                    }
                    const bytes = new Uint8Array(size);
                    let at = 0;
                    for (const c of chunks) {
                        bytes.set(c, at);
                        at += c.length;
                    }
                    const hash = [
                        ...new Uint8Array(
                            await crypto.subtle.digest("SHA-256", bytes),
                        ),
                    ]
                        .map((n) => n.toString(16).padStart(2, "0"))
                        .join("");
                    if (!alive() || version !== epoch) return;
                    if (size !== r.size_bytes || hash !== r.sha256)
                        throw new Error("Integrity failure");
                    const url = URL.createObjectURL(
                            new Blob([bytes], { type: r.mime_type }),
                        ),
                        a = document.createElement("a");
                    a.href = url;
                    a.download = `case-evidence-${r.id}.${{ "application/pdf": "pdf", "image/png": "png", "image/jpeg": "jpg" }[r.mime_type]}`;
                    a.rel = "noopener";
                    document.body.append(a);
                    a.click();
                    a.remove();
                    setTimeout(() => URL.revokeObjectURL(url), 1000);
                },
            );
            content.append(card);
        }
        const form = document.createElement("form"),
            select = document.createElement("select"),
            file = document.createElement("input"),
            consent = document.createElement("input");
        select.name = "kind";
        for (const [key, [en, ar]] of evidenceKinds) {
            const o = t("option", en, ar);
            o.value = key;
            select.append(o);
        }
        file.type = "file";
        file.name = "document";
        file.accept = "application/pdf,image/png,image/jpeg";
        file.required = true;
        consent.type = "checkbox";
        consent.name = "consent";
        consent.required = true;
        const field = (en, ar, control) => {
            const label = document.createElement("label");
            label.append(t("span", en, ar), control);
            return label;
        };
        form.append(
            field("Evidence category", "فئة الدليل", select),
            field(
                "Choose private evidence up to 4 MiB",
                "اختيار دليل خاص حتى 4 ميبيبايت",
                file,
            ),
            field(
                "I consent to sharing this file with the invoice parties and authorized reviewers.",
                "أوافق على مشاركة الملف مع أطراف الفاتورة والمراجعين المصرح لهم.",
                consent,
            ),
        );
        const original = drafts.get(id);
        if (original) {
            select.value = original.kind;
            select.disabled = true;
            if (!original.receiptId) form.append(
                t(
                    "p",
                    "Unconfirmed upload: select the original file and explicitly retry its saved identity.",
                    "رفع غير مؤكد: اختر الملف الأصلي وأعد المحاولة صراحةً بمعرفه المحفوظ.",
                ),
            );
        }
        const submit = document.createElement("button");
        submit.type = "submit";
        function selectConfirmedRefresh() {
            file.disabled = consent.disabled = true;
            submit.replaceChildren(t("span", "Refresh evidence list", "تحديث قائمة الأدلة"));
        }
        if (original?.receiptId) {
            selectConfirmedRefresh();
            confirmedNotice();
            if (focusRefresh) nextFocus = submit;
        } else {
            submit.append(t("span", "Upload private evidence", "رفع دليل خاص"));
        }
        form.append(submit);
        async function refreshConfirmedEvidence() {
            try {
                await evidence(id, 1, { focusRefresh: true });
            } catch (error) {
                if (!alive() || [401, 403, 404, 419].includes(error.status)
                    || ["AbortError", "SessionChangedError"].includes(error.name)) {
                    throw error;
                }
                confirmedNotice();
            }
        }
        form.addEventListener("submit", (event) => {
            event.preventDefault();
            perform(async () => {
                if (drafts.get(id)?.receiptId) {
                    await refreshConfirmedEvidence();
                    return;
                }
                if (!consent.checked) throw new Error("Consent required");
                const selected = file.files?.[0];
                if (
                    !selected ||
                    !selected.size ||
                    selected.size > 4194304 ||
                    !["application/pdf", "image/png", "image/jpeg"].includes(
                        selected.type,
                    )
                )
                    throw new Error("Unsupported file");
                const snapshot = await selected.arrayBuffer();
                const digest = [
                    ...new Uint8Array(
                        await crypto.subtle.digest("SHA-256", snapshot),
                    ),
                ]
                    .map((n) => n.toString(16).padStart(2, "0"))
                    .join("");
                if (!alive() || version !== epoch) return;
                const meta = {
                    kind: select.value,
                    mime_type: selected.type,
                    size_bytes: selected.size,
                    sha256: digest,
                };
                let intent = drafts.get(id);
                if (intent && fields.some((k) => intent[k] !== meta[k]))
                    throw new Error("Original file required");
                if (!intent) {
                    intent = { ...meta, key: crypto.randomUUID() };
                    drafts.set(id, intent);
                }
                select.disabled = true;
                const data = new FormData();
                data.set("kind", intent.kind);
                data.set("consent", "1");
                data.set("idempotency_key", intent.key);
                data.set(
                    "document",
                    new Blob([snapshot], { type: selected.type }),
                    "evidence." +
                        {
                            "application/pdf": "pdf",
                            "image/png": "png",
                            "image/jpeg": "jpg",
                        }[selected.type],
                );
                const result = await request(
                    `commercial/cases/${id}/evidence`,
                    "POST",
                    data,
                );
                if (
                    !valid(result, id) ||
                    fields.some((k) => result[k] !== intent[k]) ||
                    !window.EvStationTime.serverEventDateTime(result.created_at)
                )
                    throw new Error("Invalid receipt");
                intent.receiptId = result.id;
                intent.createdAt = result.created_at;
                selectConfirmedRefresh();
                await refreshConfirmedEvidence();
            });
        });
        if (page.can_upload === true || drafts.has(id)) content.append(form);
        if (number > 1)
            button(content, "Previous", "السابق", () =>
                evidence(id, number - 1),
            );
        if (number < page.last_page)
            button(content, "Next", "التالي", () => evidence(id, number + 1));
    }
    async function load(number = 1, focusCaseId) {
        const readEpoch = epoch;
        const page = await request(`commercial/cases?page=${number}`);
        if (!alive() || readEpoch !== epoch) return;
        if (!Array.isArray(page?.data) || page.data.some(row => !row ||
            !Number.isSafeInteger(row.id) || row.id < 1)) {
            throw new Error("Invalid private case list");
        }
        epoch++;
        target = number;
        content.replaceChildren();
        viewHeading(t("span", "Internal disputes", "النزاعات الداخلية"));
        for (const row of page.data) {
            const card = document.createElement("div");
            card.className = "finance-row";
            card.dataset.caseId = String(row.id);
            const heading = literal("p", `#${row.id} · `);
            const caseStatus = t(
                "span",
                ...(caseStatuses.get(row.status) ?? [
                    "Internal case status unavailable",
                    "حالة القضية الداخلية غير متاحة",
                ]),
            );
            caseStatus.dataset.caseStatus = "";
            heading.append(caseStatus);
            card.append(heading, literal("p", row.reason));
            const openEvidence = button(
                card,
                "Open private case evidence",
                "فتح أدلة النزاع الخاصة",
                () => evidence(row.id),
            );
            if (row.id === focusCaseId) nextFocus = openEvidence;
            content.append(card);
        }
        if (!page.data.length)
            content.append(t("p", "No records.", "لا توجد سجلات."));
        if (number > 1)
            button(content, "Previous", "السابق", () => load(number - 1));
        if (number < page.last_page)
            button(content, "Next", "التالي", () => load(number + 1));
    }
    const launcher = button(
        container,
        "Open internal dispute evidence",
        "فتح أدلة النزاعات الداخلية",
        () => load(),
    );
};
