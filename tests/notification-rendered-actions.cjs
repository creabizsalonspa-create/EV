const assert = require("node:assert/strict");
const fs = require("node:fs");
const { chromium } = require("playwright");

(async () => {
    const browser = await chromium.launch({
        executablePath: process.env.EV_CHROMIUM_PATH || undefined,
        args: ["--no-sandbox"],
    });
    try {
        const page = await browser.newPage();
        await page.setContent('<main id="notifications"></main>');
        const platform = fs.readFileSync("services/business-api/public/platform.js", "utf8");
        const start = platform.indexOf("async function refreshInbox()");
        const end = platform.indexOf("async function ticketDetail(", start);
        assert(start >= 0 && end > start);
        const observed = await page.evaluate(async source => {
            const mutationCalls = [];
            const client = { sessionEpoch: 1 };
            const user = { id: 1 };
            const el = id => document.getElementById(id);
            const ui = (tag, label) => Object.assign(document.createElement(tag), { textContent: label });
            const notice = error => { throw error; };
            let inboxGeneration = 0;
            let inboxPage = 1;
            let inboxUnreadOnly = false;
            let inboxCategory = "all";
            let inboxPreferencesFor = null;
            let latest = 12;
            const EvLocale = { attribute: (node, name, value) => node.setAttribute(name, value) };
            const api = async (path, method, body) => {
                if (method === "POST") {
                    mutationCalls.push([path, body.through_id]);
                    return;
                }
                if (path === "notifications/summary") return { unread_count: 1, latest_id: latest };
                return { data: [], current_page: 1, last_page: 1 };
            };
            const refresh = eval("(" + source + ")");
            await refresh();
            const staleSnapshot = el("notification-read-through");
            latest = 15;
            await refresh();
            await staleSnapshot.onclick();
            const staleAccount = el("notification-read-through");
            client.sessionEpoch++;
            user.id++;
            await staleAccount.onclick();
            await refresh();
            await el("notification-read-through").onclick();
            return mutationCalls;
        }, platform.slice(start, end));
        assert.deepEqual(observed, [["notifications/read-through", 15]]);
        console.log("PASS notification read-through only uses the currently rendered account snapshot.");
    } finally {
        await browser.close();
    }
})().catch(error => {
    console.error(error);
    process.exitCode = 1;
});
