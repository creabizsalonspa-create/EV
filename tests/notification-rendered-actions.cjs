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
            let inboxPreferences = {
                default_category: "all", default_unread_only: false,
                remind_unresolved_simulator_faults: false, fault_reminder_delay_minutes: 15,
            };
            let latest = 12;
            const reads = [];
            const controls = () => ({
                markAll: el("notification-read-through"),
                markOne: [...el("notifications").querySelectorAll("button")].find(
                    button => button.textContent === "Mark read",
                ),
                prefs: el("notification-preferences"),
                filter: el("notification-unread-filter"),
                category: el("notification-category"),
                next: [...el("notification-pagination").querySelectorAll("button")].find(
                    button => button.textContent === "Next notifications",
                ),
            });
            const submit = form => form.onsubmit({ preventDefault() {} });
            const EvLocale = { attribute: (node, name, value) => node.setAttribute(name, value) };
            const api = async (path, method, body) => {
                if (method === "POST") {
                    mutationCalls.push([path, body?.through_id ?? null]);
                    return;
                }
                if (method === "PUT") {
                    mutationCalls.push([path, body.default_category]);
                    return body;
                }
                reads.push(path);
                if (path === "notifications/summary") return { unread_count: 1, latest_id: latest };
                return {
                    data: [{ id: latest, kind: "account.security.enabled", read_at: null }],
                    current_page: path.includes("page=2") ? 2 : 1,
                    last_page: 2,
                };
            };
            const refresh = eval("(" + source + ")");
            inboxPreferencesFor = user.id;
            await refresh();
            const staleSnapshot = controls();
            latest = 15;
            await refresh();
            const listed = reads.length;
            await staleSnapshot.markAll.onclick();
            await staleSnapshot.markOne.onclick();
            await submit(staleSnapshot.prefs);
            await staleSnapshot.filter.onclick();
            staleSnapshot.category.value = "vehicle";
            await staleSnapshot.category.onchange();
            await staleSnapshot.next.onclick();
            const readsUnchanged = reads.length === listed;

            const staleAccount = controls();
            client.sessionEpoch++;
            user.id++;
            await staleAccount.markAll.onclick();
            await staleAccount.markOne.onclick();
            await submit(staleAccount.prefs);
            inboxPreferencesFor = user.id;
            await refresh();
            await controls().markAll.onclick();
            await controls().markOne.onclick();
            el("notification-default-category").value = "support";
            await submit(controls().prefs);
            await controls().next.onclick();
            const currentPageLoaded = reads.includes("notifications?page=2&category=support");
            return { mutationCalls, readsUnchanged, currentPageLoaded };
        }, platform.slice(start, end));
        assert.deepEqual(observed, {
            mutationCalls: [
                ["notifications/read-through", 15],
                ["notifications/15/read", null],
                ["notifications/preferences", "support"],
            ],
            readsUnchanged: true,
            currentPageLoaded: true,
        });
        console.log("PASS notification actions and pagination use the currently rendered account snapshot.");
    } finally {
        await browser.close();
    }
})().catch(error => {
    console.error(error);
    process.exitCode = 1;
});
