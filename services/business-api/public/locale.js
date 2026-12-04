(() => {
    const messages = window.EV_MESSAGES;
    let language = "en";
    let arabicEnabled = false;
    let preferred = "en";
    let request = 0;
    let languageRequest;
    try {
        if (localStorage.getItem("creabiz.locale") === "ar") preferred = "ar";
    } catch {}
    function text(key, values = {}) {
        const template = Object.hasOwn(messages, key)
            ? messages[key][language]
            : key;
        // Expand only placeholders in the original resource. Replacement
        // callbacks preserve literal customer text, including dollar signs.
        return template.replace(/\{([A-Za-z0-9_]+)\}/g, (token, name) => {
            if (!Object.hasOwn(values, name)) return token;
            const raw = values[name];
            return raw &&
                typeof raw === "object" &&
                Object.hasOwn(raw, "translate")
                    ? text(raw.translate)
                    : String(raw);
        });
    }
    function update(node) {
        if (node.dataset.i18n) {
            let values = {};
            try {
                values = JSON.parse(node.dataset.i18nValues || "{}");
            } catch {}
            const value = text(node.dataset.i18n, values);
            if (node.textContent !== value) node.textContent = value;
        } else if (node.dataset.en !== undefined) {
            const value = node.dataset[language] || node.dataset.en;
            if (node.textContent !== value) node.textContent = value;
        }
        for (const [suffix, attr] of [
            ["i18nAria", "aria-label"],
            ["i18nPlaceholder", "placeholder"],
        ])
            if (node.dataset[suffix])
                node.setAttribute(attr, text(node.dataset[suffix]));
    }
    const selector =
        "[data-i18n],[data-en],[data-i18n-aria],[data-i18n-placeholder]";
    function apply(root = document) {
        if (root instanceof Element && root.matches(selector)) update(root);
        root.querySelectorAll?.(selector).forEach(update);
    }
    function bind(node, key, values = {}) {
        node.dataset.i18n = key;
        node.dataset.i18nValues = JSON.stringify(values);
        update(node);
        return node;
    }
    function attribute(node, attr, key) {
        node.dataset[attr === "aria-label" ? "i18nAria" : "i18nPlaceholder"] =
            key;
        update(node);
        return node;
    }
    function render() {
        language = arabicEnabled && preferred === "ar" ? "ar" : "en";
        document.documentElement.lang = language;
        document.documentElement.dir = language === "ar" ? "rtl" : "ltr";
        apply();
        const toggle = document.getElementById("language");
        if (toggle) {
            if (toggle.tagName === "SELECT") {
                toggle.value = language;
                const arabic = toggle.querySelector('option[value="ar"]');
                arabic.hidden = arabic.disabled = !arabicEnabled;
            } else {
                toggle.hidden = !arabicEnabled;
                toggle.textContent = language === "ar" ? "English" : "العربية";
            }
        }
        const profileLocale = document.querySelector?.("#profile-form select[name=locale]");
        if (profileLocale) {
            profileLocale.value = language;
            profileLocale.disabled = !arabicEnabled;
            const arabic = profileLocale.querySelector('option[value="ar"]');
            arabic.hidden = arabic.disabled = !arabicEnabled;
        }
        window.dispatchEvent(new Event("ev:locale"));
    }
    function set(value) {
        if (value === "ar" && !arabicEnabled) return;
        preferred = value === "ar" ? "ar" : "en";
        try {
            localStorage.setItem("creabiz.locale", preferred);
        } catch {}
        render();
    }
    async function refreshLanguages() {
        const epoch = ++request;
        languageRequest?.abort();
        const controller = new AbortController();
        languageRequest = controller;
        const timeout = setTimeout(() => controller.abort(), 5000);
        let enabled = false;
        try {
            const response = await fetch("/api/config", {
                headers: { Accept: "application/json" },
                cache: "no-store",
                signal: controller.signal,
            });
            if (response.ok) {
                const config = await response.json();
                const choices = config?.enabled_languages;
                enabled = Array.isArray(choices) && choices.includes("en") && choices.includes("ar");
            }
        } catch {
            // An unavailable policy falls back to English.
        } finally {
            clearTimeout(timeout);
        }
        if (epoch !== request) return;
        languageRequest = undefined;
        arabicEnabled = !controller.signal.aborted && enabled;
        render();
    }
    window.EvLocale = {
        text,
        bind,
        attribute,
        set,
        get arabicEnabled() {
            return arabicEnabled;
        },
        get language() {
            return language;
        },
    };
    document.documentElement.lang = language;
    document.documentElement.dir = language === "ar" ? "rtl" : "ltr";
    document.addEventListener("DOMContentLoaded", () => {
        render();
        refreshLanguages();
        document.addEventListener("visibilitychange", () => {
            if (document.visibilityState === "visible") refreshLanguages();
        });
        const selector = document.getElementById("language");
        if (selector?.tagName === "SELECT") {
            selector.addEventListener("change", () => set(selector.value));
        } else {
            selector?.addEventListener("click", () => set(language === "ar" ? "en" : "ar"));
        }
        window.addEventListener("pageshow", (event) => {
            if (event.persisted) refreshLanguages();
        });
        window.addEventListener("storage", (event) => {
            if (event.key === null || event.key === "creabiz.locale") {
                preferred = event.newValue === "ar" ? "ar" : "en";
                render();
            }
        });
        new MutationObserver((changes) => {
            for (const change of changes)
                for (const node of change.addedNodes)
                    if (node instanceof Element) apply(node);
        }).observe(document.body, { subtree: true, childList: true });
    });
})();
