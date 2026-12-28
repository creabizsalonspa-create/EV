"use strict";

window.EvAdminSessions = (() => {
    const root = document.getElementById("admin-session-security");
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
    }

    function setActor(actor, api) {
        clear();
        if (actor?.role !== "admin") return;

        const epoch = generation;
        request = api;
        const form = node("form");
        locale.attribute(form, "aria-label", "Admin session revocation form");
        const label = node("label");
        label.append(node("span", "Admin session confirm password"));
        const password = node("input");
        password.type = "password";
        password.required = true;
        password.maxLength = 128;
        password.autocomplete = "current-password";
        locale.attribute(password, "aria-label", "Admin session current password");
        label.append(password);

        const revoke = node("button", "Admin session sign out everywhere");
        revoke.type = "submit";
        const status = node("p", "Admin session revocation explanation");
        status.setAttribute("role", "status");
        status.setAttribute("aria-live", "polite");
        form.append(label, revoke);
        root.append(form, status);

        form.onsubmit = async event => {
            event.preventDefault();
            if (epoch !== generation || !request || revoke.disabled) return;
            if (!password.value) {
                locale.bind(status, "Admin session password required");
                return;
            }
            if (!window.confirm(locale.text("Admin session revocation confirmation")))
                return;

            revoke.disabled = true;
            const credential = password.value;
            password.value = "";
            password.disabled = true;
            try {
                await request("admin/sessions/revoke-all", "POST", {password: credential});
                if (epoch !== generation) return;
                clear();
                // A server-side revocation invalidates this browser as well.
                // Reload into a fresh anonymous context; never keep cached
                // private Admin components or create a replacement session.
                if (typeof signalSessionRevocation === "function") signalSessionRevocation();
                window.location.assign("/?sessions=revoked");
            } catch {
                if (epoch === generation) {
                    locale.bind(status, "Admin session revocation unavailable");
                }
            } finally {
                revoke.disabled = false;
                password.disabled = false;
            }
        };
    }

    return {setActor, clear};
})();
