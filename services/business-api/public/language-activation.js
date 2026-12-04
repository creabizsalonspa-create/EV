(() => {
    const preferenceKey = "creabiz.locale";
    let preferred = "en";
    let arabicEnabled = false;
    let request = 0;
    let pending;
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
    function refresh({ force = false } = {}) {
        if (pending && !force) return pending;
        const generation = ++request;
        pending = (async () => {
            let enabled = false;
            try {
                const response = await fetch("/api/regions?include=languages", {
                    cache: "no-store",
                    signal: AbortSignal.timeout(5000),
                    headers: { Accept: "application/json" },
                });
                if (response.ok) {
                    const policy = await response.json();
                    enabled = policy?.default_language === "en" &&
                        Array.isArray(policy.enabled_languages) &&
                        policy.enabled_languages.includes("en") &&
                        policy.enabled_languages.includes("ar");
                }
            } catch {}
            if (generation !== request) return;
            arabicEnabled = enabled;
            pending = undefined;
            notify();
        })();
        return pending;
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
    window.EvLanguages = {
        select, refresh, updateSelector,
        get arabicEnabled() { return arabicEnabled; },
        get language() { return effective(); },
    };
    window.addEventListener("storage", event => {
        if (event.key !== preferenceKey && event.key !== null) return;
        readPreference();
        notify();
    });
    document.addEventListener("visibilitychange", () => {
        if (!document.hidden) refresh();
    });
    window.addEventListener("pageshow", event => {
        if (event.persisted) refresh();
    });
    document.addEventListener("DOMContentLoaded", () => refresh());
})();
