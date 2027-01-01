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
    let pendingWrite = null;
    let revision = null;
    let confirmedRevision = 0;
    let confirmedArabicEnabled = false;
    let pageAvailable = true;

    function conflictsWithPolicy(settingsRevision, arabicEnabled) {
        const policy = window.EvLanguages;
        const latest = policy?.policyRevision ?? 0;
        return settingsRevision < latest ||
            (settingsRevision === latest && arabicEnabled && policy?.policyAllowsArabic === false);
    }

    function retireStaleForm() {
        const restoreFocus = !document.hidden && !refresh.disabled &&
            document.activeElement && form.contains(document.activeElement);
        revision = null;
        form.hidden = true;
        save.disabled = true;
        toggle.disabled = true;
        showStatus("Language settings changed since this form was loaded. Refresh to continue.",
            "تغيّرت إعدادات اللغة منذ فتح هذا النموذج. حدّث الإعدادات للمتابعة.");
        if (restoreFocus) refresh.focus({ preventScroll: true });
    }

    function clear() {
        generation++;
        request = null;
        pendingWrite = null;
        revision = null;
        confirmedRevision = 0;
        confirmedArabicEnabled = false;
        root.hidden = true;
        form.hidden = true;
        form.reset();
        showStatus("", "");
        save.disabled = true;
        toggle.disabled = true;
        refresh.disabled = false;
    }

    function restoreFocus(previous, target = previous) {
        const active = document.activeElement;
        if (!document.hidden && (active === document.body || active === previous)) {
            target.focus({ preventScroll: true });
        }
    }

    function showStatus(english, arabic) {
        status.dataset.en = english;
        status.dataset.ar = arabic;
        status.textContent = document.documentElement.lang === "ar" ? arabic : english;
    }

    function render(settings) {
        if (settings?.default_language !== "en"
            || typeof settings.arabic_enabled !== "boolean"
            || !Number.isSafeInteger(settings.revision) || settings.revision < 1
            || !Array.isArray(settings.enabled_languages)
            || settings.enabled_languages.length !== (settings.arabic_enabled ? 2 : 1)
            || settings.enabled_languages[0] !== "en"
            || (settings.arabic_enabled && settings.enabled_languages[1] !== "ar")) {
            throw Error("Invalid language settings.");
        }
        if (conflictsWithPolicy(settings.revision, settings.arabic_enabled) || settings.revision < confirmedRevision ||
            (settings.revision === confirmedRevision &&
                settings.arabic_enabled !== confirmedArabicEnabled)) {
            throw Error("Stale or conflicting language settings.");
        }
        confirmedRevision = settings.revision;
        revision = confirmedRevision;
        confirmedArabicEnabled = settings.arabic_enabled;
        toggle.checked = confirmedArabicEnabled;
        form.hidden = false;
    }

    async function load() {
        if (!pageAvailable || document.hidden || !request || refresh.disabled) return;
        const epoch = generation;
        const focusedRefresh = document.activeElement === refresh;
        revision = null;
        form.hidden = true;
        refresh.disabled = true;
        showStatus("Loading language settings…", "جارٍ تحميل إعدادات اللغة…");
        try {
            const settings = await request(path);
            if (epoch !== generation) return;
            const knownRevision = confirmedRevision;
            render(settings);
            showStatus("", "");
            if (confirmedRevision > knownRevision) {
                window.EvLanguages?.announceRevision?.(confirmedRevision);
            }
            await window.EvLocale?.refreshLanguages?.(settings);
        } catch {
            if (epoch === generation)
                showStatus("Language settings could not be loaded. Refresh to try again.", "تعذّر تحميل إعدادات اللغة. حدّث الصفحة للمحاولة مجدداً.");
        } finally {
            if (epoch === generation) {
                save.disabled = revision === null;
                toggle.disabled = revision === null;
                refresh.disabled = false;
                if (focusedRefresh) restoreFocus(refresh);
            }
        }
    }

    refresh.onclick = load;
    function retirePage() {
        if (!request) return;
        generation++;
        revision = null;
        form.hidden = true;
        form.reset();
        save.disabled = true;
        toggle.disabled = true;
        refresh.disabled = pendingWrite !== null;
        showStatus("Refresh to check current language settings.", "حدّث الصفحة للتحقق من إعدادات اللغة الحالية.");
    }
    window.addEventListener("pagehide", () => {
        pageAvailable = false;
        retirePage();
    });
    window.addEventListener("visibilitychange", () => {
        if (document.hidden) retirePage();
    });
    window.addEventListener("pageshow", () => { pageAvailable = true; });
    window.addEventListener("ev:language-activation", () => {
        if (request && revision !== null && conflictsWithPolicy(revision, confirmedArabicEnabled)) retireStaleForm();
    });
    form.onsubmit = async event => {
        event.preventDefault();
        if (!pageAvailable || document.hidden || !request || revision === null || save.disabled) return;
        if (conflictsWithPolicy(revision, confirmedArabicEnabled)) {
            retireStaleForm();
            return;
        }
        const epoch = generation;
        const activeControl = document.activeElement;
        const focusedControl = activeControl && form.contains(activeControl) ? activeControl : null;
        const write = {};
        pendingWrite = write;
        save.disabled = true;
        toggle.disabled = true;
        refresh.disabled = true;
        const enabled = toggle.checked;
        const changed = enabled !== confirmedArabicEnabled;
        const receiptRevision = revision + Number(changed);
        try {
            const settings = await request(path, "PUT", {
                arabic_enabled: enabled,
                expected_revision: revision,
            });
            if (epoch !== generation) return;
            if (settings?.arabic_enabled !== enabled || settings?.revision !== receiptRevision) {
                throw Error("Unexpected language settings receipt.");
            }
            render(settings);
            showStatus("Language settings saved.", "تم حفظ إعدادات اللغة.");
            if (changed) window.EvLanguages?.announceRevision?.(receiptRevision);
            await window.EvLocale?.refreshLanguages?.(settings);
        } catch {
            if (epoch !== generation) return;
            revision = null;
            form.hidden = true;
            showStatus("The save could not be confirmed. Refresh to check current settings.", "تعذّر تأكيد الحفظ. حدّث الصفحة للتحقق من الإعدادات الحالية.");
        } finally {
            if (pendingWrite === write) {
                pendingWrite = null;
                refresh.disabled = false;
            }
            if (epoch === generation) {
                save.disabled = revision === null;
                toggle.disabled = revision === null;
                if (focusedControl) restoreFocus(focusedControl, revision === null ? refresh : focusedControl);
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
            if (!pageAvailable || document.hidden) {
                retirePage();
                return;
            }
            return load();
        },
    };
})();
