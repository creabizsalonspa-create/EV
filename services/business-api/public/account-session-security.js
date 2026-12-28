"use strict";

window.EvAccountSessions = (() => {
    const root = document.getElementById("account-session-security");
    const locale = window.EvLocale;
    let generation = 0;
    let request = null;

    function node(tag, key) {
        const item = document.createElement(tag);
        return key ? locale.bind(item, key) : item;
    }

    function clear() {
        generation++;
        request = null;
        root.replaceChildren();
        root.hidden = true;
    }

    function setActor(actor, api, onRevoked) {
        clear();
        root.hidden = !["customer", "vendor"].includes(actor?.role);
        if (root.hidden) return;

        const epoch = generation;
        let submitting = false;
        request = api;
        const form = node("form");
        locale.attribute(form, "aria-label", "Account session revocation form");
        const label = node("label");
        label.append(node("span", "Account session confirm password"));
        const password = node("input");
        password.type = "password";
        password.required = true;
        password.maxLength = 128;
        password.autocomplete = "current-password";
        locale.attribute(password, "aria-label", "Account session current password");
        label.append(password);

        const revoke = node("button", "Account session sign out everywhere");
        revoke.type = "submit";
        const status = node("p", "Account session revocation explanation");
        status.setAttribute("role", "status");
        status.setAttribute("aria-live", "polite");
        form.append(label, revoke);
        root.append(form, status);

        form.onsubmit = async event => {
            event.preventDefault();
            if (epoch !== generation || !request || submitting) return;
            if (!password.value) {
                locale.bind(status, "Account session password required");
                return;
            }

            submitting = true;
            revoke.disabled = true;
            const credential = password.value;
            password.value = "";
            try {
                await request("account/sessions/revoke-all", "POST", {password: credential});
                if (epoch !== generation) return;
                clear();
                // A server-side revocation invalidates this browser as well.
                // Reload into a fresh anonymous context; never keep cached
                // private account components or create a replacement session.
                onRevoked();
            } catch {
                if (epoch === generation) {
                    locale.bind(status, "Account session revocation unavailable");
                }
            } finally {
                submitting = false;
                revoke.disabled = false;
            }
        };
    }

    return {setActor, clear};
})();
