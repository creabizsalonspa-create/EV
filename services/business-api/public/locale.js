(() => {
    const messages = window.EV_MESSAGES;
    let language = "en";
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
    function applyLanguage() {
        language = EvLanguages.language;
        document.documentElement.lang = language;
        document.documentElement.dir = language === "ar" ? "rtl" : "ltr";
        apply();
        const toggle = document.getElementById("language");
        EvLanguages.updateSelector(toggle);
        if (toggle)
            toggle.textContent = language === "ar" ? "English" : "العربية";
        const profile = document.querySelector('#profile-form [name="locale"]');
        if (profile) {
            const previous = profile.dataset.arabicEnabled === "true";
            EvLanguages.updateSelector(profile, previous ? profile.value : profile.dataset.savedLocale);
            profile.dataset.arabicEnabled = String(EvLanguages.arabicEnabled);
        }
        window.dispatchEvent(new Event("ev:locale"));
    }
    window.EvLocale = {
        text,
        bind,
        attribute,
        set: value => EvLanguages.select(value),
        refreshLanguages: confirmedPolicy => EvLanguages.refresh({ force: true, confirmedPolicy }),
        get language() {
            return language;
        },
    };
    document.documentElement.lang = language;
    document.documentElement.dir = language === "ar" ? "rtl" : "ltr";
    window.addEventListener("ev:language-activation", applyLanguage);
    document.addEventListener("DOMContentLoaded", () => {
        applyLanguage();
        document
            .getElementById("language")
            ?.addEventListener("click", () =>
                EvLanguages.select(language === "ar" ? "en" : "ar"),
            );
        new MutationObserver((changes) => {
            for (const change of changes)
                for (const node of change.addedNodes)
                    if (node instanceof Element) apply(node);
        }).observe(document.body, { subtree: true, childList: true });
    });
})();
