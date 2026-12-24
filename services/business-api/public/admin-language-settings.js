"use strict";

window.EvAdminLanguageSettings = (() => {
    const root = document.getElementById("admin-settings");
    const form = root.querySelector("form");
    const toggle = form.elements.arabic_enabled;
    const save = form.querySelector("button");
    const refresh = document.getElementById("admin-language-refresh");
    const status = document.getElementById("admin-language-status");
    const path = "admin/settings/languages";
    let generation = 0;
    let request = null;
    let revision = null;

    function clear() {
        generation++;
        request = null;
        revision = null;
        root.hidden = true;
        form.hidden = true;
        form.reset();
        showStatus("", "");
        save.disabled = true;
        toggle.disabled = true;
        refresh.disabled = false;
    }

    function showStatus(english, arabic) {
        status.dataset.en = english;
        status.dataset.ar = arabic;
        status.textContent = document.documentElement.lang === "ar" ? arabic : english;
    }

    function render(settings) {
        if (settings?.default_language !== "en"
            || typeof settings.arabic_enabled !== "boolean"
            || !Number.isSafeInteger(settings.revision) || settings.revision < 1) {
            throw Error("Invalid language settings.");
        }
        revision = settings.revision;
        toggle.checked = settings.arabic_enabled;
        form.hidden = false;
    }

    async function load() {
        if (!request || refresh.disabled) return;
        const epoch = generation;
        revision = null;
        form.hidden = true;
        refresh.disabled = true;
        showStatus("Loading language settings…", "جارٍ تحميل إعدادات اللغة…");
        try {
            const settings = await request(path);
            if (epoch !== generation) return;
            render(settings);
            showStatus("", "");
            await window.EvLocale?.refreshLanguages?.(settings);
        } catch {
            if (epoch === generation)
                showStatus("Language settings could not be loaded. Refresh to try again.", "تعذّر تحميل إعدادات اللغة. حدّث الصفحة للمحاولة مجدداً.");
        } finally {
            if (epoch === generation) {
                save.disabled = revision === null;
                toggle.disabled = revision === null;
                refresh.disabled = false;
            }
        }
    }

    refresh.onclick = load;
    form.onsubmit = async event => {
        event.preventDefault();
        if (!request || revision === null || save.disabled) return;
        const epoch = generation;
        save.disabled = true;
        toggle.disabled = true;
        refresh.disabled = true;
        try {
            const settings = await request(path, "PUT", {
                arabic_enabled: toggle.checked,
                expected_revision: revision,
            });
            if (epoch !== generation) return;
            render(settings);
            showStatus("Language settings saved.", "تم حفظ إعدادات اللغة.");
            await window.EvLocale?.refreshLanguages?.(settings);
        } catch {
            if (epoch !== generation) return;
            revision = null;
            form.hidden = true;
            showStatus("The save could not be confirmed. Refresh to check current settings.", "تعذّر تأكيد الحفظ. حدّث الصفحة للتحقق من الإعدادات الحالية.");
        } finally {
            if (epoch === generation) {
                save.disabled = revision === null;
                toggle.disabled = revision === null;
                refresh.disabled = false;
            }
        }
    };

    return {
        clear,
        setActor(actor, api) {
            clear();
            if (actor?.role !== "admin") return;
            request = api;
            root.hidden = false;
            return load();
        },
    };
})();
