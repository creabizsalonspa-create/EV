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

(async () => {
    await verifyForegroundRefresh("visibilitychange");
    await verifyForegroundRefresh("pageshow");
    console.log("PASS foreground refresh supersedes a pending language request.");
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
            if (["/locale.js", "/language-activation.js", "/locale-data.js"].includes(url.pathname)) {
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
