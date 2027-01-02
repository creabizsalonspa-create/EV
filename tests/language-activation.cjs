const assert = require("node:assert/strict");
const { readFileSync } = require("node:fs");
const { runInNewContext } = require("node:vm");
const { chromium } = require("playwright");

async function verifyTimeoutWithBaseAbortController() {
    const window = new EventTarget();
    const document = new EventTarget();
    const pending = new Map();
    let timerId = 0, requests = 0;
    runInNewContext(readFileSync("services/business-api/public/language-activation.js", "utf8"), {
        window, document, Event, AbortSignal: {}, AbortController,
        localStorage: { getItem: () => "ar" },
        setTimeout(callback, delay) {
            assert.equal(delay, 5000);
            pending.set(++timerId, callback);
            return timerId;
        },
        clearTimeout(id) { assert.equal(pending.delete(id), true); },
        fetch(_url, { signal }) {
            assert.equal(signal.aborted, false);
            if (++requests === 1) {
                return Promise.resolve({
                    ok: true,
                    json: async () => ({ default_language: "en", enabled_languages: ["en", "ar"], revision: 2 }),
                });
            }
            return new Promise((_, reject) => signal.addEventListener("abort", () => {
                reject(new Error("Synthetic timeout"));
            }, { once: true }));
        },
    });
    const languages = window.EvLanguages;
    await languages.refresh();
    assert.equal(languages.language, "ar");
    assert.equal(pending.size, 0);
    const refresh = languages.refresh();
    await Promise.resolve();
    assert.equal(pending.size, 1);
    pending.get(timerId)();
    await refresh;
    assert.equal(languages.language, "en");
    assert.equal(languages.policyRevision, 2);
    assert.equal(pending.size, 0);
}

async function verifyForegroundRefresh(eventName) {
    const window = new EventTarget();
    const document = new EventTarget();
    const requests = [];
    const source = readFileSync("services/business-api/public/language-activation.js", "utf8");
    runInNewContext(source, {
        window, document, Event, AbortSignal,
        localStorage: { getItem: () => "ar" },
        fetch: () => new Promise(resolve => requests.push(resolve)),
    });

    const policy = (revision, enabledLanguages) => ({
        ok: true,
        json: async () => ({ default_language: "en", enabled_languages: enabledLanguages, revision }),
    });
    const languages = window.EvLanguages;
    const oldRequest = languages.refresh();
    await Promise.resolve();
    if (eventName === "pageshow") {
        window.dispatchEvent(Object.assign(new Event(eventName), { persisted: true }));
    } else {
        document.dispatchEvent(new Event(eventName));
    }
    await Promise.resolve();

    assert.equal(requests.length, 2, eventName + " must start a fresh request");
    const freshRequest = languages.refresh();
    requests[1](policy(3, ["en"]));
    await freshRequest;
    requests[0](policy(2, ["en", "ar"]));
    await oldRequest;
    assert.equal(languages.language, "en");
}

async function verifyAdminRefresh() {
    const window = new EventTarget();
    const document = new EventTarget();
    const toggle = {};
    const form = { elements: { arabic_enabled: toggle }, reset() {}, querySelector: () => ({}) };
    const refresh = {};
    document.documentElement = { lang: "ar" };
    document.getElementById = id => ({
        "admin-settings": { querySelector: () => form },
        "admin-language-refresh": refresh,
        "admin-language-status": { dataset: {} },
    })[id];
    const policy = (revision, enabled) => ({
        default_language: "en", revision, arabic_enabled: enabled,
        enabled_languages: enabled ? ["en", "ar"] : ["en"],
    });
    const publicRead = { ok: true, json: async () => policy(1, true) };
    let publicReply = publicRead;
    const load = name => runInNewContext(readFileSync(`services/business-api/public/${name}`, "utf8"), {
        window, document, Event, AbortSignal,
        localStorage: { getItem: () => "ar" },
        fetch: async () => publicReply,
    });
    load("language-activation.js");
    await window.EvLanguages.refresh();
    window.EvLocale = {
        refreshLanguages: confirmedPolicy => window.EvLanguages.refresh({ force: true, confirmedPolicy }),
    };
    load("admin-language-settings.js");
    let currentSettings = policy(1, true);
    await window.EvAdminLanguageSettings.setActor({ role: "admin" }, async () => currentSettings);
    assert.equal(window.EvLanguages.language, "ar");

    currentSettings = policy(2, false);
    let finishPublic;
    publicReply = new Promise(resolve => { finishPublic = resolve; });
    const refreshed = refresh.onclick();
    await new Promise(setImmediate);
    try {
        assert.equal(window.EvLanguages.language, "en", "The authoritative admin read must apply the disable immediately");
    } finally {
        finishPublic(publicRead);
        await refreshed;
    }
    assert.equal(toggle.checked, false);
    assert.equal(window.EvLanguages.language, "en", "A stale public read cannot restore Arabic");
}

async function verifyAdminSaveReceipts() {
    const announcements = [];
    const window = Object.assign(new EventTarget(), {
        EvLocale: { refreshLanguages: async settings => { refreshes.push(settings); } },
        EvLanguages: { announceRevision: revision => { announcements.push(revision); } },
    });
    const toggle = { checked: false };
    const save = {};
    const form = { elements: { arabic_enabled: toggle }, reset() {}, querySelector: () => save };
    const refresh = {};
    const status = { dataset: {} };
    const document = {
        documentElement: { lang: "en" },
        getElementById: id => ({
            "admin-settings": { querySelector: () => form },
            "admin-language-refresh": refresh,
            "admin-language-status": status,
        })[id],
    };
    const policy = (revision, enabled) => ({
        default_language: "en", revision, arabic_enabled: enabled,
        enabled_languages: enabled ? ["en", "ar"] : ["en"],
    });
    const refreshes = [];
    let settings = policy(4, false);
    let receipt;
    const writes = [];
    runInNewContext(readFileSync("services/business-api/public/admin-language-settings.js", "utf8"), {
        window, document,
    });
    await window.EvAdminLanguageSettings.setActor({ role: "admin" }, async (path, method, body) => {
        assert.equal(path, "admin/settings/languages");
        if (method !== "PUT") return settings;
        writes.push({ ...body });
        if (receipt instanceof Error) throw receipt;
        return receipt;
    });
    const submit = () => form.onsubmit({ preventDefault() {} });
    for (const invalid of [policy(4, true), policy(5, false), {
        ...policy(5, true), enabled_languages: ["en"],
    }]) {
        receipt = invalid;
        toggle.checked = true;
        await submit();
        assert.match(status.textContent, /could not be confirmed/);
        assert.equal(form.hidden, true);
        assert.equal(save.disabled, true);
        const reads = refreshes.length;
        const attempts = writes.length;
        await submit();
        assert.equal(writes.length, attempts);
        assert.equal(refreshes.length, reads);
        await refresh.onclick();
        assert.equal(toggle.checked, false);
    }
    assert.equal(refreshes.length, 4, "Only authoritative settings reads may refresh the language policy");
    receipt = policy(5, true);
    toggle.checked = true;
    await submit();
    assert.equal(status.textContent, "Language settings saved.");
    assert.deepEqual(writes.at(-1), { arabic_enabled: true, expected_revision: 4 });
    assert.equal(refreshes.at(-1), receipt);

    await submit();
    assert.equal(status.textContent, "Language settings saved.");
    assert.deepEqual(writes.at(-1), { arabic_enabled: true, expected_revision: 5 });
    assert.equal(refreshes.at(-1), receipt);
    assert.deepEqual(announcements, [4, 5], "The first verified read and a committed change announce their revisions");

    settings = { ...policy(5, true), enabled_languages: ["en"] };
    await refresh.onclick();
    assert.match(status.textContent, /could not be loaded/);
    assert.equal(form.hidden, true);
    assert.equal(save.disabled, true);
    assert.equal(refreshes.length, 6);

    const writesBeforeRefresh = writes.length;
    for (const stale of [policy(4, false), policy(5, false)]) {
        settings = stale;
        await refresh.onclick();
        assert.match(status.textContent, /could not be loaded/);
        assert.equal(form.hidden, true);
        assert.equal(save.disabled, true);
        await submit();
        assert.equal(writes.length, writesBeforeRefresh);
        assert.equal(refreshes.length, 6);
    }

    settings = policy(5, true);
    await refresh.onclick();
    assert.equal(form.hidden, false);
    assert.equal(toggle.checked, true);
    assert.equal(save.disabled, false);
    assert.equal(refreshes.at(-1), settings);

    receipt = Error("The change committed but the connection closed before its receipt arrived.");
    toggle.checked = false;
    await submit();
    assert.match(status.textContent, /could not be confirmed/);
    assert.deepEqual(announcements, [4, 5], "An ambiguous write cannot announce a revision");

    settings = policy(6, false);
    await refresh.onclick();
    assert.equal(toggle.checked, false);
    assert.equal(refreshes.at(-1), settings);
    assert.deepEqual(announcements, [4, 5, 6], "An authoritative recovery read must announce the newly observed revision");

    await refresh.onclick();
    assert.deepEqual(announcements, [4, 5, 6], "Re-reading the known revision must not announce it again");

    settings = policy(8, false);
    await refresh.onclick();
    assert.deepEqual(announcements, [4, 5, 6, 8], "Another tab may still hold an intermediate revision even if the effective setting matches");
}

async function verifyRevisionConflicts() {
    const window = new EventTarget();
    const document = new EventTarget();
    let response;
    const preferred = "ar";
    runInNewContext(readFileSync("services/business-api/public/language-activation.js", "utf8"), {
        window, document, Event, AbortSignal,
        localStorage: { getItem: () => preferred },
        fetch: async () => response,
    });
    const languages = window.EvLanguages;
    const policy = (revision, enabled_languages) => ({ default_language: "en", revision, enabled_languages });
    async function refresh(publicPolicy, confirmedPolicy) {
        response = publicPolicy ? { ok: true, json: async () => publicPolicy } : { ok: false };
        await languages.refresh({ force: true, confirmedPolicy });
    }
    assert.equal(languages.language, "en");
    await refresh(policy(2, ["en"]), policy(3, ["en", "ar"]));
    assert.equal(languages.language, "ar", "Older public settings must not undo a confirmed enable");
    await refresh(policy(3, ["en"]));
    assert.equal(languages.language, "en", "Conflicting settings at the same revision fail closed");
    await refresh(policy(3, ["en", "ar"]));
    assert.equal(languages.language, "en", "The conflicting revision cannot restore Arabic");
    await refresh(policy(4, ["en", "ar"]));
    assert.equal(languages.language, "ar", "A fresh revision restores the saved preference");
    await refresh(null);
    assert.equal(languages.language, "en", "Unavailable policy falls back to English");
    await refresh(policy(3, ["en", "ar"]));
    assert.equal(languages.language, "en", "An older response cannot undo fallback");
    await refresh(policy(4, ["en", "ar"]));
    assert.equal(languages.language, "ar", "A valid current response restores availability");
    await refresh(null, policy(5, ["en", "ar"]));
    assert.equal(languages.language, "ar", "A failed public read cannot undo an authoritative enable from this refresh");
    await refresh(null);
    assert.equal(languages.language, "en", "A later public-only failure still falls back to English");
    await refresh(policy(6, ["en"]), policy(6, ["en", "ar"]));
    assert.equal(languages.language, "en", "A conflicting public response still fails closed");
    await refresh(null, policy(5, ["en", "ar"]));
    assert.equal(languages.language, "en", "An older Admin receipt cannot restore Arabic");
}

async function verifyCrossTabLanguageRefresh() {
    const window = new EventTarget();
    const document = new EventTarget();
    const writes = [];
    let policy = { default_language: "en", enabled_languages: ["en"], revision: 2 };
    let reads = 0;
    runInNewContext(readFileSync("services/business-api/public/language-activation.js", "utf8"), {
        window, document, Event, AbortSignal,
        localStorage: {
            getItem: () => "ar",
            setItem: (key, value) => { writes.push([key, value]); },
        },
        fetch: async path => {
            assert.equal(path, "/api/regions?include=languages");
            reads++;
            return { ok: true, json: async () => policy };
        },
    });
    const languages = window.EvLanguages;
    const key = "creabiz.language-policy-revision";
    const signal = newValue => window.dispatchEvent(
        Object.assign(new Event("storage"), { key, newValue }),
    );
    await languages.refresh();
    assert.equal(languages.language, "en");
    for (const value of [null, "1", "2", "003", "3e0", "ar"]) signal(value);
    await Promise.resolve();
    assert.equal(reads, 1);
    assert.equal(languages.language, "en");

    policy = { ...policy, enabled_languages: ["en", "ar"], revision: 3 };
    signal("3");
    assert.equal(languages.language, "en");
    await new Promise(setImmediate);
    assert.equal(languages.language, "ar");
    assert.equal(reads, 2);

    policy = { ...policy, enabled_languages: ["en"], revision: 4 };
    signal("4");
    assert.equal(languages.language, "en", "A newer Admin revision requires a fresh authorization for Arabic");
    await new Promise(setImmediate);
    assert.equal(languages.language, "en");
    assert.equal(reads, 3);
    assert.deepEqual(writes, [], "Receiving a signal must not announce it again");
    languages.announceRevision(4);
    assert.deepEqual(writes, [[key, "4"]]);
}

async function verifyAnnouncedRevisionRejectsStalePolicy() {
    const revisionKey = "creabiz.language-policy-revision";
    const preferenceKey = "creabiz.locale";
    const storage = new Map([[preferenceKey, "ar"]]);
    let policy = { default_language: "en", enabled_languages: ["en", "ar"], revision: 3 };
    const openTab = () => {
        const window = new EventTarget();
        const document = new EventTarget();
        runInNewContext(readFileSync("services/business-api/public/language-activation.js", "utf8"), {
            window, document, Event, AbortSignal,
            localStorage: {
                getItem: key => storage.get(key),
                setItem: (key, value) => storage.set(key, value),
            },
            fetch: async () => ({ ok: true, json: async () => policy }),
        });
        return window;
    };
    const window = openTab();
    const languages = window.EvLanguages;
    await languages.refresh();
    assert.equal(languages.language, "ar");

    storage.set(revisionKey, "5");
    policy = { ...policy, revision: 4 };
    window.dispatchEvent(Object.assign(new Event("storage"), { key: revisionKey, newValue: "5" }));
    await languages.refresh();
    assert.equal(languages.language, "en", "A stale read below the announced revision cannot enable Arabic");
    assert.equal(languages.policyRevision, 3, "A hint does not confirm a server policy");
    assert.equal(storage.get(preferenceKey), "ar");
    languages.announceRevision(4);
    assert.equal(storage.get(revisionKey), "5", "An older Admin receipt cannot lower the shared revision");

    const reloaded = openTab().EvLanguages;
    await reloaded.refresh();
    assert.equal(reloaded.language, "en", "Reload applies the stored revision before the first server read");
    policy = { ...policy, enabled_languages: ["en"], revision: 5 };
    await reloaded.refresh();
    assert.equal(reloaded.language, "en");
    assert.equal(reloaded.policyRevision, 5);
    policy = { ...policy, enabled_languages: ["en", "ar"], revision: 6 };
    await reloaded.refresh();
    assert.equal(reloaded.language, "ar");
}

async function verifyFirstAdminReadUpdatesOpenTab() {
    const tabs = [];
    const storage = new Map([["creabiz.locale", "ar"], ["creabiz.language-policy-revision", "4"]]);
    let policy = { default_language: "en", revision: 4, arabic_enabled: true, enabled_languages: ["en", "ar"] };
    function openTab() {
        const window = new EventTarget();
        const document = new EventTarget();
        const tab = { window, document, reads: 0 };
        tabs.push(tab);
        runInNewContext(readFileSync("services/business-api/public/language-activation.js", "utf8"), {
            window, document, Event, AbortSignal,
            localStorage: {
                getItem: key => storage.get(key),
                setItem: (key, value) => {
                    if (storage.get(key) === value) return;
                    storage.set(key, value);
                    for (const other of tabs) if (other !== tab) queueMicrotask(() =>
                        other.window.dispatchEvent(Object.assign(new Event("storage"), { key, newValue: value })));
                },
            },
            fetch: async path => {
                assert.equal(path, "/api/regions?include=languages");
                tab.reads++;
                return { ok: true, json: async () => policy };
            },
        });
        return tab;
    }
    const customer = openTab();
    const { window, document } = openTab();
    const toggle = {}, save = {}, refresh = {};
    const form = { elements: { arabic_enabled: toggle }, reset() {}, querySelector: () => save };
    const status = { dataset: {} };
    document.documentElement = { lang: "en" };
    document.getElementById = id => ({
        "admin-settings": { querySelector: () => form }, "admin-language-refresh": refresh,
        "admin-language-status": status,
    })[id];
    window.EvLocale = {
        refreshLanguages: confirmedPolicy => window.EvLanguages.refresh({ force: true, confirmedPolicy }),
    };
    runInNewContext(readFileSync("services/business-api/public/admin-language-settings.js", "utf8"), { window, document });
    await customer.window.EvLanguages.refresh();
    assert.equal(customer.window.EvLanguages.language, "ar");
    policy = { ...policy, revision: 5, arabic_enabled: false, enabled_languages: ["en"] };
    await window.EvAdminLanguageSettings.setActor({ role: "admin" }, async (path, method) => {
        assert.equal(path, "admin/settings/languages");
        assert.equal(method, undefined, "The first confirmation must be read-only");
        return policy;
    });
    await new Promise(setImmediate);
    assert.equal(storage.get("creabiz.language-policy-revision"), "5");
    assert.equal(customer.reads, 2, "The open tab must read authoritative policy after the first Admin read");
    assert.equal(customer.window.EvLanguages.language, "en");
    assert.equal(customer.window.EvLanguages.arabicEnabled, false);
    assert.equal(storage.get("creabiz.locale"), "ar");
    await refresh.onclick();
    await new Promise(setImmediate);
    assert.equal(customer.reads, 2, "Reading the same Admin settings must not repeat the cross-tab read");
}

async function verifyOpenAdminFormTracksNewPolicy() {
    const window = new EventTarget();
    const document = new EventTarget();
    const toggle = {};
    const save = {};
    const form = { elements: { arabic_enabled: toggle }, reset() {}, querySelector: () => save };
    const refresh = {};
    const status = { dataset: {} };
    const root = { querySelector: () => form };
    document.documentElement = { lang: "en" };
    document.getElementById = id => ({
        "admin-settings": root,
        "admin-language-refresh": refresh,
        "admin-language-status": status,
    })[id];
    const policy = (revision, arabic_enabled) => ({
        default_language: "en", revision, arabic_enabled,
        enabled_languages: arabic_enabled ? ["en", "ar"] : ["en"],
    });
    let publicSettings = policy(4, true);
    let adminSettings = publicSettings;
    let adminReads = 0;
    let finishSave;
    let delayedPublicResponse;
    const writes = [];
    for (const script of ["language-activation.js", "admin-language-settings.js"]) {
        runInNewContext(readFileSync("services/business-api/public/" + script, "utf8"), {
            document, window, Event, AbortSignal,
            localStorage: { getItem: () => "ar" },
            fetch: async () => delayedPublicResponse ?? ({ ok: true, json: async () => publicSettings }),
        });
    }
    window.EvLocale = {
        refreshLanguages: confirmedPolicy => window.EvLanguages.refresh({ force: true, confirmedPolicy }),
    };
    const dispatch = () => form.onsubmit({ preventDefault() {} });
    await window.EvAdminLanguageSettings.setActor({ role: "admin" }, async (_, method, body) => {
        if (method === "PUT") {
            writes.push({ ...body });
            return new Promise(resolve => { finishSave = resolve; });
        }
        adminReads++;
        return adminSettings;
    });
    assert.equal(save.disabled, false);
    assert.equal(toggle.checked, true);
    assert.equal(window.EvLanguages.language, "ar");

    const signal = revision => window.dispatchEvent(Object.assign(new Event("storage"), {
        key: "creabiz.language-policy-revision", newValue: String(revision),
    }));
    delayedPublicResponse = {ok:false};
    await window.EvLanguages.refresh();
    assert.equal(window.EvLanguages.language, "en");
    assert.equal(save.disabled, false, "An unavailable public read does not contradict a confirmed Admin setting");
    delayedPublicResponse = undefined;
    publicSettings = policy(4, false);
    await window.EvLanguages.refresh();
    assert.equal(form.hidden, true, "Conflicting decisions at one revision retire the enabling form");
    assert.match(status.textContent, /changed since this form was loaded/);
    await dispatch();
    assert.equal(writes.length, 0);
    await refresh.onclick();
    assert.equal(form.hidden, true, "A stale enabling Admin receipt must not reopen the conflicted revision");

    publicSettings = policy(5, false);
    await window.EvLanguages.refresh();
    assert.equal(window.EvLanguages.language, "en");
    assert.equal(form.hidden, true, "A newer confirmed revision must retire the open form");
    assert.equal(save.disabled, true);
    await dispatch();
    assert.equal(writes.length, 0);
    assert.equal(adminReads, 2, "Reopening the editor requires an explicit authorized read");
    await refresh.onclick();
    assert.equal(form.hidden, true, "A delayed settings response must not reopen the form");

    adminSettings = publicSettings;
    await refresh.onclick();
    assert.equal(form.hidden, false);
    assert.equal(save.disabled, false);
    assert.equal(toggle.checked, false);
    toggle.checked = true;
    const saving = dispatch();
    assert.deepEqual(writes, [{ arabic_enabled: true, expected_revision: 5 }]);

    publicSettings = policy(7, false);
    signal(7);
    assert.equal(form.hidden, false, "A storage hint only must not invalidate the form");
    await window.EvLanguages.refresh();
    finishSave(policy(6, true));
    await saving;
    assert.equal(form.hidden, true, "An older in-flight receipt must not reopen the form");
    assert.equal(save.disabled, true);
    assert.equal(window.EvLanguages.language, "en");

    adminSettings = publicSettings;
    await refresh.onclick();
    assert.equal(form.hidden, false);
    let finishPublic;
    delayedPublicResponse = new Promise(resolve => { finishPublic = resolve; });
    const policyRefresh = window.EvLocale.refreshLanguages(policy(9, false));
    try {
        assert.equal(form.hidden, true, "A newer confirmed revision retires the form even if the language is unchanged");
        assert.equal(window.EvLanguages.language, "en");
    } finally {
        finishPublic({ ok: true, json: async () => publicSettings });
        await policyRefresh;
    }
}

async function verifyAdminLanguageNavigation(eventName) {
    const window = new EventTarget();
    const toggle = {checked:false}, save = {}, refresh = {};
    const form = {elements:{arabic_enabled:toggle}, reset(){toggle.checked=false;}, querySelector:()=>save};
    const status = {dataset:{}};
    const root = {querySelector:()=>form};
    const document = {hidden:false, documentElement:{lang:"en"}, getElementById:id=>({
        "admin-settings":root, "admin-language-refresh":refresh, "admin-language-status":status,
    })[id]};
    const policy = (revision, enabled) => ({
        default_language:"en", revision, arabic_enabled:enabled,
        enabled_languages:enabled ? ["en","ar"] : ["en"],
    });
    const reads = [], writes = [], confirmed = [];
    let finishRead, finishSave;
    window.EvLocale = {refreshLanguages:async settings => { confirmed.push(settings); }};
    runInNewContext(readFileSync("services/business-api/public/admin-language-settings.js","utf8"), {window, document});
    const submit = () => form.onsubmit({preventDefault(){}});
    const setVisible = visible => {
        if (eventName === "visibilitychange") {
            document.hidden = !visible;
            window.dispatchEvent(new Event(eventName));
        } else {
            window.dispatchEvent(new Event(visible ? "pageshow" : "pagehide"));
        }
    };
    const first = window.EvAdminLanguageSettings.setActor({role:"admin"}, (_, method, body) => {
        if (method === "PUT") {
            writes.push(body);
            return new Promise(resolve => { finishSave=resolve; });
        }
        reads.push(method);
        return new Promise(resolve => { finishRead=resolve; });
    });
    setVisible(false);
    finishRead(policy(4,false));
    await first;
    assert.equal(form.hidden,true);
    assert.deepEqual(confirmed,[]);
    await refresh.onclick();
    assert.equal(reads.length,1);
    setVisible(true);
    assert.equal(reads.length,1);
    const reopened = refresh.onclick();
    finishRead(policy(4,false));
    await reopened;
    assert.equal(form.hidden,false);
    toggle.checked = true;
    const pendingSave = submit();
    setVisible(false);
    assert.equal(save.disabled,true);
    assert.equal(toggle.checked,false);
    setVisible(true);
    assert.equal(refresh.disabled,true);
    await refresh.onclick();
    assert.equal(reads.length,2,"A retired save must settle before history can be read");
    finishSave(policy(5,true));
    await pendingSave;
    await submit();
    assert.equal(form.hidden,true);
    assert.equal(refresh.disabled,false);
    assert.equal(writes.length,1);
    assert.deepEqual(confirmed,[policy(4,false)]);
    const explicit = refresh.onclick();
    finishRead(policy(5,true));
    await explicit;
    assert.equal(toggle.checked,true);
    assert.equal(save.disabled,false);
    assert.deepEqual(confirmed,[policy(4,false),policy(5,true)]);
    setVisible(false);
    window.EvAdminLanguageSettings.setActor({role:"admin"}, () => {
        assert.fail("A hidden page cannot issue its initial read");
    });
    assert.equal(form.hidden,true);
    assert.match(status.textContent,/Refresh to check/);
    await refresh.onclick();
    await submit();
}

(async () => {
    await verifyAnnouncedRevisionRejectsStalePolicy();
    console.log("PASS browser tabs and reloads reject language policies older than a verified Admin revision.");
    await verifyTimeoutWithBaseAbortController();
    console.log("PASS policy request timeout and English fallback work with the base AbortController.");
    await verifyFirstAdminReadUpdatesOpenTab();
    console.log("PASS the first verified Admin read refreshes stale tabs following the same policy.");
    await verifyAdminLanguageNavigation("pagehide");
    await verifyAdminLanguageNavigation("visibilitychange");
    console.log("PASS retired Super Admin views cannot apply late language settings receipts.");
    await verifyCrossTabLanguageRefresh();
    console.log("PASS cross-tab changes refresh authoritative settings.");
    await verifyRevisionConflicts();
    console.log("PASS revision conflicts fail closed and stale policies preserve confirmed settings.");
    await verifyForegroundRefresh("visibilitychange");
    await verifyForegroundRefresh("pageshow");
    console.log("PASS foreground refresh supersedes a pending language request.");
    await verifyAdminRefresh();
    console.log("PASS authoritative Super Admin settings refresh switches the tab to English.");
    await verifyAdminSaveReceipts();
    console.log("PASS Super Admin accepts only matching language settings receipts.");
    await verifyOpenAdminFormTracksNewPolicy();
    console.log("PASS An open Super Admin form retires after a newer confirmed language policy.");
    const browser = await chromium.launch({
        executablePath: process.env.EV_CHROMIUM_PATH || undefined,
        args: ["--no-sandbox"],
    });
    try {
        const context = await browser.newContext();
        const page = await context.newPage();
        let enabledLanguages = ["en"];
        let revision = 1;
        let pendingPublicRead;
        const errors = [];
        page.on("pageerror", error => errors.push(error.message));
        await context.addInitScript(() => {
            Object.defineProperty(AbortSignal, "timeout", { value: undefined });
            localStorage.setItem("creabiz.locale", "ar");
        });
        await context.route("https://language-policy.example.test/**", async route => {
            const url = new URL(route.request().url());
            if (url.pathname === "/api/regions") {
                assert.equal(url.searchParams.get("include"), "languages");
                if (pendingPublicRead) await pendingPublicRead;
                return route.fulfill({ json: {
                    default_language: "en",
                    enabled_languages: enabledLanguages,
                    revision,
                    regions: [],
                } });
            }
            if (["/locale.js", "/language-activation.js", "/locale-data.js", "/admin-language-settings.js"].includes(url.pathname)) {
                return route.fulfill({
                    contentType: "text/javascript",
                    body: readFileSync("services/business-api/public" + url.pathname, "utf8"),
                });
            }
            return route.fulfill({ contentType: "text/html", body: `
                <!doctype html><html lang="en"><head><meta charset="utf-8">
                <script defer src="/locale-data.js"></script>
                <script defer src="/language-activation.js"></script>
                <script defer src="/locale.js"></script>
                </head><body><button id="language">Arabic</button>
                <form id="profile-form"><select name="locale" data-saved-locale="ar">
                <option value="en">English</option><option value="ar">العربية</option>
                </select></form>
                <p id="status" data-en="Saved" data-ar="محفوظ">Saved</p>
                <section id="admin-settings" hidden>
                <button id="admin-language-refresh" type="button">Refresh</button>
                <p id="admin-language-status"></p>
                <form hidden>
                <input name="arabic_enabled" type="checkbox">
                <button type="submit">Save</button>
                </form>
                </section>
                <script defer src="/admin-language-settings.js"></script>
                </body></html>` });
        });
        await page.goto("https://language-policy.example.test/");
        const read = (client = page) => client.evaluate(() => ({
            direction: document.documentElement.dir,
            active: document.documentElement.lang,
            saved: localStorage.getItem("creabiz.locale"),
            toggleHidden: document.querySelector("#language").hidden,
            optionDisabled: document.querySelector('option[value="ar"]').disabled,
            label: document.querySelector("#status").textContent,
        }));
        const english = { direction: "ltr", active: "en", saved: "ar",
            toggleHidden: true, optionDisabled: true, label: "Saved" };
        const arabic = { direction: "rtl", active: "ar", saved: "ar",
            toggleHidden: false, optionDisabled: false, label: "محفوظ" };
        await page.evaluate(() => EvLocale.set("ar"));
        assert.deepEqual(await read(), english);
        enabledLanguages = ["en", "ar"];
        revision = 2;
        await page.evaluate(() => EvLocale.refreshLanguages());
        assert.deepEqual(await read(), arabic);
        enabledLanguages = ["en"];
        revision = 3;
        await page.evaluate(() => EvLocale.refreshLanguages());
        assert.deepEqual(await read(), english);
        enabledLanguages = ["en", "ar"];
        revision = 2;
        await page.evaluate(() => EvLocale.refreshLanguages());
        assert.deepEqual(await read(), english);
        revision = 3;
        await page.evaluate(() => EvLocale.refreshLanguages());
        assert.deepEqual(await read(), english);
        revision = 4;
        await page.evaluate(() => EvLocale.refreshLanguages());
        assert.deepEqual(await read(), arabic);
        await page.evaluate(() => {
            let savedArabic = true;
            let savedRevision = 4;
            return EvAdminLanguageSettings.setActor({ role: "admin" }, async (path, method, body) => {
                if (method === "PUT") {
                    if (path !== "admin/settings/languages" || body.arabic_enabled === savedArabic || body.expected_revision !== savedRevision) {
                        throw Error("Unexpected language settings update");
                    }
                    savedArabic = body.arabic_enabled;
                    savedRevision++;
                }
                return {
                    default_language: "en", enabled_languages: savedArabic ? ["en", "ar"] : ["en"],
                    arabic_enabled: savedArabic, revision: savedRevision,
                };
            });
        });
        const adminForm = page.locator("#admin-settings form");
        const adminToggle = adminForm.locator("input");
        const adminSave = adminForm.locator("button");
        const adminRefresh = page.locator("#admin-language-refresh");
        await page.evaluate(() => {
            Object.defineProperty(document, "hidden", { configurable: true, value: true });
            document.dispatchEvent(new Event("visibilitychange", { bubbles: true }));
        });
        await adminForm.waitFor({ state: "hidden" });
        assert.equal(await adminForm.locator("button").isDisabled(), true);
        await page.evaluate(() => {
            delete document.hidden;
            document.dispatchEvent(new Event("visibilitychange", { bubbles: true }));
        });
        assert.equal(await adminForm.isHidden(), true, "Returning to the tab requires an explicit Admin read");
        const publicReply = Promise.withResolvers();
        pendingPublicRead = publicReply.promise;
        const publicRead = page.waitForRequest("https://language-policy.example.test/api/regions?include=languages");
        await adminRefresh.click();
        await publicRead;
        await adminForm.waitFor({ state: "visible" });
        assert.equal(await adminSave.isDisabled(), true, "The visible editor waits for the public policy read");
        publicReply.resolve();
        pendingPublicRead = null;
        await page.waitForFunction(() => !document.querySelector("#admin-settings form button").disabled);
        await adminToggle.press("Space");
        assert.equal(await adminToggle.isChecked(), false, "Space toggles Arabic after the editor is ready");
        await adminSave.focus();
        await page.keyboard.press("Enter");
        await page.waitForFunction(() => !document.getElementById("admin-language-refresh").disabled);
        assert.equal(await adminSave.evaluate(control => document.activeElement === control), true,
            "Keyboard focus returns to Save after a confirmed save");
        assert.equal(await page.locator("#admin-language-status").textContent(), "Language settings saved.");
        assert.deepEqual(await read(), english, "A stale public read must not undo the confirmed disable");
        enabledLanguages = ["en"];
        revision = 5;
        await page.locator('#admin-settings [name="arabic_enabled"]').check();
        await page.locator('#admin-settings [type="submit"]').click();
        await page.waitForFunction(() => !document.getElementById("admin-language-refresh").disabled);
        assert.equal(await page.locator("#admin-language-status").textContent(), "تم حفظ إعدادات اللغة.");
        assert.deepEqual(await read(), arabic, "A stale public read must not undo the confirmed enable");
        enabledLanguages = ["en", "ar"];
        revision = 6;
        await page.evaluate(() => EvLocale.refreshLanguages());
        assert.deepEqual(await read(), arabic);
        const other = await context.newPage();
        other.on("pageerror", error => errors.push(error.message));
        await other.goto("https://language-policy.example.test/");
        await other.evaluate(() => EvLocale.refreshLanguages());
        assert.deepEqual(await read(other), arabic);
        await other.exposeFunction("readPublicLanguageFixture", () => ({
            default_language: "en", enabled_languages: enabledLanguages,
            arabic_enabled: enabledLanguages.includes("ar"), revision,
        }));
        await other.evaluate(() => EvAdminLanguageSettings.setActor({ role: "admin" }, (_, method) => {
            if (method === "PUT") throw Error("The secondary fixture is read-only");
            return window.readPublicLanguageFixture();
        }));
        const otherForm = other.locator("#admin-settings form");
        await otherForm.waitFor({ state: "visible" });

        await page.exposeFunction("applyPublicLanguageFixture", (enabled, nextRevision) => {
            assert.equal(nextRevision, revision + 1);
            enabledLanguages = enabled ? ["en", "ar"] : ["en"];
            revision = nextRevision;
        });
        await page.evaluate(() => {
            let savedArabic = true;
            let savedRevision = 6;
            return EvAdminLanguageSettings.setActor({ role: "admin" }, async (path, method, body) => {
                if (method === "PUT") {
                    if (path !== "admin/settings/languages" || body.arabic_enabled === savedArabic ||
                        body.expected_revision !== savedRevision) throw Error("Unexpected language settings update");
                    savedArabic = body.arabic_enabled;
                    savedRevision++;
                    if (savedRevision === 10) {
                        await new Promise(resolve => { window.finishLanguageSave = resolve; });
                    }
                    await window.applyPublicLanguageFixture(savedArabic, savedRevision);
                    if (savedRevision === 9) throw Error("The response was lost after commit");
                }
                return {
                    default_language: "en", enabled_languages: savedArabic ? ["en", "ar"] : ["en"],
                    arabic_enabled: savedArabic, revision: savedRevision,
                };
            });
        });
        for (const [enabled, expected] of [[false, english], [true, arabic]]) {
            const focusBeforeChange = enabled ? other.locator("#profile-form select") : otherForm.locator("input");
            await focusBeforeChange.focus();
            assert.equal(await focusBeforeChange.evaluate(control => document.activeElement === control), true);
            await page.evaluate(value => {
                const form = document.querySelector("#admin-settings form");
                form.elements.arabic_enabled.checked = value;
                form.requestSubmit();
            }, enabled);
            await page.waitForFunction(() => !document.getElementById("admin-language-refresh").disabled);
            await other.waitForFunction(lang => document.documentElement.lang === lang, expected.active);
            assert.deepEqual(await read(other), expected, "An open tab must follow a confirmed language change");
            await otherForm.waitFor({ state: "hidden" });
            assert.equal(await otherForm.locator("button").isDisabled(), true);
            const nextFocus = enabled ? focusBeforeChange : other.locator("#admin-language-refresh");
            assert.equal(await nextFocus.evaluate(control => document.activeElement === control), true,
                enabled ? "Retirement leaves focus outside the form alone" : "Retirement focuses the available recovery action");
            await other.locator("#admin-language-refresh").click();
            await otherForm.waitFor({ state: "visible" });
            assert.equal(await otherForm.locator("input").isChecked(), enabled);
        }
        await adminToggle.press("Space");
        await adminSave.focus();
        await page.keyboard.press("Enter");
        await page.waitForFunction(() => !document.getElementById("admin-language-refresh").disabled);
        assert.equal(await adminForm.isHidden(), true);
        assert.equal(await page.locator("#admin-language-status").textContent(),
            "تعذّر تأكيد الحفظ. حدّث الصفحة للتحقق من الإعدادات الحالية.");
        assert.equal(await adminRefresh.evaluate(control => document.activeElement === control), true,
            "Keyboard focus moves to Refresh after an unconfirmed save");
        assert.equal(await page.evaluate(() => localStorage.getItem("creabiz.language-policy-revision")), "8");
        await page.keyboard.press("Enter");
        await page.waitForFunction(() => !document.getElementById("admin-language-refresh").disabled);
        assert.equal(await page.evaluate(() => localStorage.getItem("creabiz.language-policy-revision")), "9");
        assert.equal(await adminRefresh.evaluate(control => document.activeElement === control), true,
            "Keyboard focus remains on Refresh after the recovery read");
        assert.equal(await adminForm.isVisible(), true);
        assert.equal(await adminToggle.isChecked(), false);
        await other.waitForFunction(() => document.documentElement.lang === "en");
        assert.deepEqual(await read(other), english, "The recovery read must propagate the confirmed disable");
        await adminToggle.press("Space");
        await adminSave.focus();
        await page.keyboard.press("Enter");
        await page.waitForFunction(() => typeof window.finishLanguageSave === "function");
        const profileLanguage = page.locator("#profile-form select");
        await profileLanguage.focus();
        await page.evaluate(() => window.finishLanguageSave());
        await page.waitForFunction(() => !document.getElementById("admin-language-refresh").disabled);
        await other.waitForFunction(() => document.documentElement.lang === "ar");
        assert.deepEqual(await read(), arabic);
        assert.equal(await profileLanguage.evaluate(control => document.activeElement === control), true,
            "A delayed save leaves new focus outside the form alone");
        await other.evaluate(() => {
            let firstRead = true;
            return EvAdminLanguageSettings.setActor({ role: "admin" }, (_, method) => {
                if (method === "PUT") throw Error("The secondary fixture is read-only");
                if (!firstRead) return window.readPublicLanguageFixture();
                firstRead = false;
                return { default_language: "en", enabled_languages: ["en"], arabic_enabled: false, revision: 11 };
            });
        });
        await page.waitForFunction(() => document.documentElement.lang === "en");
        await page.evaluate(() => EvLocale.refreshLanguages());
        assert.deepEqual(await read(), english, "The first verified Admin read must supersede the stale public response");
        await page.reload();
        await page.evaluate(() => EvLocale.refreshLanguages());
        assert.deepEqual(await read(), english, "Reload must keep English while the public response is stale");
        enabledLanguages = ["en", "ar"];
        revision = 12;
        await other.evaluate(() => document.getElementById("admin-language-refresh").click());
        await page.waitForFunction(() => document.documentElement.lang === "ar");
        await other.close();
        await page.locator("#language").click();
        assert.deepEqual(await read(), { ...english, saved: "en", toggleHidden: false, optionDisabled: false });
        assert.deepEqual(errors, []);
        console.log("PASS centralized browser language activation, RTL, unsupported selection and saved preference restore.");
    } finally {
        await browser.close();
    }
})().catch(error => {
    console.error(error);
    process.exitCode = 1;
});
