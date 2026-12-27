const assert = require("node:assert/strict");
const { readFileSync } = require("node:fs");
const { runInNewContext } = require("node:vm");
const { chromium } = require("playwright");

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
}

(async () => {
    await verifyRevisionConflicts();
    console.log("PASS revision conflicts fail closed and stale policies preserve confirmed settings.");
    await verifyForegroundRefresh("visibilitychange");
    await verifyForegroundRefresh("pageshow");
    console.log("PASS foreground refresh supersedes a pending language request.");
    await verifyAdminRefresh();
    console.log("PASS authoritative Super Admin settings refresh switches the tab to English.");
    const browser = await chromium.launch({
        executablePath: process.env.EV_CHROMIUM_PATH || undefined,
        args: ["--no-sandbox"],
    });
    try {
        const page = await browser.newPage();
        let enabledLanguages = ["en"];
        let revision = 1;
        const errors = [];
        page.on("pageerror", error => errors.push(error.message));
        await page.addInitScript(() => localStorage.setItem("creabiz.locale", "ar"));
        await page.route("https://language-policy.example.test/**", route => {
            const url = new URL(route.request().url());
            if (url.pathname === "/api/regions") {
                assert.equal(url.searchParams.get("include"), "languages");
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
        const read = () => page.evaluate(() => ({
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
        await page.evaluate(() => EvAdminLanguageSettings.setActor({ role: "admin" }, async (path, method, body) => {
            if (method === "PUT") {
                if (path !== "admin/settings/languages" || body.arabic_enabled !== false || body.expected_revision !== 4) {
                    throw Error("Unexpected language settings update");
                }
                return { default_language: "en", enabled_languages: ["en"], arabic_enabled: false, revision: 5 };
            }
            return { default_language: "en", enabled_languages: ["en", "ar"], arabic_enabled: true, revision: 4 };
        }));
        await page.locator('#admin-settings [name="arabic_enabled"]').uncheck();
        await page.locator('#admin-settings [type="submit"]').click();
        await page.waitForFunction(() => !document.getElementById("admin-language-refresh").disabled);
        assert.equal(await page.locator("#admin-language-status").textContent(), "Language settings saved.");
        assert.deepEqual(await read(), english, "A stale public read must not undo the confirmed disable");
        revision = 6;
        await page.evaluate(() => EvLocale.refreshLanguages());
        assert.deepEqual(await read(), arabic);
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
