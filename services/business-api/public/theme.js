(() => {
    const key = "creabiz.theme";
    const valid = (value) => ["light", "dark", "system"].includes(value);
    let media;
    try {
        media = window.matchMedia?.("(prefers-color-scheme: dark)");
    } catch {
        // Explicit appearance remains available without media queries.
    }
    let preference = "system";
    try {
        const saved = localStorage.getItem(key);
        if (valid(saved)) preference = saved;
    } catch {
        // Theme remains usable when browser storage is unavailable.
    }
    function apply() {
        document.documentElement.dataset.theme =
            preference === "system"
                ? media?.matches
                    ? "dark"
                    : "light"
                : preference;
        const control = document.getElementById("theme-choice");
        if (control) control.value = preference;
    }
    apply();
    if (typeof media?.addEventListener === "function")
        media.addEventListener("change", apply);
    else if (typeof media?.addListener === "function")
        media.addListener(apply);
    window.addEventListener("storage", (event) => {
        if (event.key !== key && event.key !== null) return;
        try {
            // Ignore sessionStorage and stale queued events. Read the current
            // persisted value, not a previous event payload.
            if (event.storageArea !== localStorage) return;
            const saved = localStorage.getItem(key);
            preference = valid(saved) ? saved : "system";
            apply();
        } catch {
            // Storage denial must not reset the current page choice.
        }
    });
    document.addEventListener("DOMContentLoaded", () => {
        apply();
        document
            .getElementById("theme-choice")
            ?.addEventListener("change", (event) => {
                preference = valid(event.target.value)
                    ? event.target.value
                    : "system";
                try {
                    localStorage.setItem(key, preference);
                } catch {
                    // Apply for the current page even without persistent storage.
                }
                apply();
            });
    });
})();
