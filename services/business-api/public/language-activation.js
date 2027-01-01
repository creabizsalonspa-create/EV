(() => {
    const preferenceKey = "creabiz.locale";
    const policyRevisionKey = "creabiz.language-policy-revision";
    let preferred = "en";
    let arabicEnabled = false;
    let revision = 0;
    let revisionAllowsArabic = false;
    let announcedRevision = readAnnouncedRevision();
    let request = 0;
    let pending;
    function parseRevision(value) {
        const parsed = Number(value);
        return Number.isSafeInteger(parsed) && parsed > 0 && String(parsed) === value ? parsed : 0;
    }
    function readAnnouncedRevision() {
        try {
            return parseRevision(localStorage.getItem(policyRevisionKey));
        } catch {
            return 0;
        }
    }
    function readPreference() {
        try {
            preferred = localStorage.getItem(preferenceKey) === "ar" ? "ar" : "en";
        } catch {}
    }
    readPreference();
    const effective = () => arabicEnabled ? preferred : "en";
    const notify = () => window.dispatchEvent(new Event("ev:language-activation"));
    function select(value) {
        if (value !== "en" && (value !== "ar" || !arabicEnabled)) return;
        preferred = value;
        try {
            localStorage.setItem(preferenceKey, value);
        } catch {}
        notify();
    }
    function applyPolicy(policy) {
        const languages = policy?.enabled_languages;
        const valid = policy?.default_language === "en" &&
            Number.isSafeInteger(policy.revision) && policy.revision > 0 &&
            Array.isArray(languages) && languages[0] === "en" &&
            (languages.length === 1 || (languages.length === 2 && languages[1] === "ar"));
        if (!valid) {
            arabicEnabled = false;
            return false;
        }
        // An older valid response cannot replace a newer confirmed decision.
        if (policy.revision < Math.max(revision, announcedRevision)) return false;
        const enabled = languages.length === 2;
        if (policy.revision > revision) {
            revision = policy.revision;
            revisionAllowsArabic = enabled;
        } else if (!enabled) {
            // Conflicting responses at the same revision must fail closed.
            revisionAllowsArabic = false;
        }
        arabicEnabled = revisionAllowsArabic;
        return true;
    }
    function refresh({ force = false, confirmedPolicy } = {}) {
        if (pending && !force) return pending;
        const generation = ++request;
        let confirmedPolicyApplied = false;
        const current = Promise.resolve().then(async () => {
            let policy, timeout;
            try {
                let signal = AbortSignal.timeout?.(5000);
                if (!signal) {
                    const controller = new AbortController();
                    timeout = setTimeout(() => controller.abort(), 5000);
                    signal = controller.signal;
                }
                const response = await fetch("/api/regions?include=languages", {
                    cache: "no-store",
                    signal,
                    headers: { Accept: "application/json" },
                });
                if (response.ok) policy = await response.json();
            } catch {} finally {
                if (timeout !== undefined) clearTimeout(timeout);
            }
            if (generation !== request) return;
            // A failed public read does not invalidate this refresh's confirmed Admin receipt.
            if (policy !== undefined || !confirmedPolicyApplied) applyPolicy(policy);
            pending = undefined;
            notify();
        });
        pending = current;
        if (confirmedPolicy) {
            const wasArabicEnabled = arabicEnabled;
            const previousRevision = revision;
            confirmedPolicyApplied = applyPolicy(confirmedPolicy);
            if (arabicEnabled !== wasArabicEnabled || revision !== previousRevision) notify();
        }
        return current;
    }
    function updateSelector(control, value = effective()) {
        if (!control) return;
        const arabic = control.querySelector('option[value="ar"]');
        if (arabic) {
            arabic.hidden = !arabicEnabled;
            arabic.disabled = !arabicEnabled;
            control.value = arabicEnabled && value === "ar" ? "ar" : "en";
        } else {
            control.hidden = !arabicEnabled;
        }
    }
    function announceRevision(confirmedRevision) {
        if (!Number.isSafeInteger(confirmedRevision) || confirmedRevision < 1) return;
        if (confirmedRevision < announcedRevision || confirmedRevision <= readAnnouncedRevision()) return;
        try {
            localStorage.setItem(policyRevisionKey, String(confirmedRevision));
        } catch {}
    }
    window.EvLanguages = {
        select, refresh, updateSelector, announceRevision,
        get arabicEnabled() { return arabicEnabled; },
        get language() { return effective(); },
        get policyRevision() { return revision; },
        get policyAllowsArabic() { return revisionAllowsArabic; },
    };
    window.addEventListener("storage", event => {
        if (event.key === policyRevisionKey) {
            const announced = parseRevision(event.newValue);
            if (announced <= Math.max(revision, announcedRevision)) return;
            // Require a fresh server decision before offering Arabic at the announced revision.
            announcedRevision = announced;
            arabicEnabled = false;
            refresh({ force: true });
            notify();
            return;
        }
        if (event.key !== preferenceKey && event.key !== null) return;
        readPreference();
        notify();
    });
    document.addEventListener("visibilitychange", () => {
        if (!document.hidden) refresh({ force: true });
    });
    window.addEventListener("pageshow", event => {
        if (event.persisted) refresh({ force: true });
    });
    document.addEventListener("DOMContentLoaded", () => refresh());
})();
