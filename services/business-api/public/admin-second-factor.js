"use strict";

// The server is authoritative for Admin authorization. This page stores no
// authenticator secret, code, or user information in browser storage.
(() => {
    const $ = (id) => document.getElementById(id);
    const locale = window.EvLocale;
    const status = $("factor-status");
    const beginForm = $("factor-begin");
    const secretPanel = $("factor-secret");
    const confirmForm = $("factor-confirm");
    const verifyForm = $("factor-verify");
    const keyText = $("factor-setup-key");
    const signout = $("factor-signout");
    const recoveryCodesPanel = $("factor-recovery-codes");
    const recoveryList = $("factor-recovery-list");
    const codesSaved = $("factor-codes-saved");
    const recoverForm = $("factor-recover");
    const resetForm = $("factor-reset");
    const rotateForm = $("factor-rotate");
    const manageMode = new URLSearchParams(window.location.search).get("manage") === "1";

    let csrf = document.querySelector('meta[name="csrf-token"]').content;
    let busy = false;

    class FactorRequestError extends Error {}

    function message(key) {
        locale.bind(status, key);
    }

    function messageError(error) {
        message(error instanceof FactorRequestError ? error.message : "Admin factor verify unavailable");
    }

    function clearSecret() {
        keyText.textContent = "";
        secretPanel.hidden = true;
        confirmForm.reset();
    }

    function clearRecoveryCodes() {
        recoveryList.textContent = "";
        recoveryCodesPanel.hidden = true;
    }

    function setBusy(value) {
        busy = value;
        document.querySelectorAll("button,input").forEach((node) => {
            node.disabled = value;
        });
    }

    async function request(path, method = "GET", body) {
        const response = await fetch("/api/" + path, {
            method,
            credentials: "same-origin",
            cache: "no-store",
            referrerPolicy: "no-referrer",
            headers: {
                Accept: "application/json",
                "Content-Type": "application/json",
                "X-CSRF-TOKEN": csrf,
            },
            body: body === undefined ? undefined : JSON.stringify(body),
        });
        if (response.status === 401 || response.status === 419) {
            clearSecret();
            throw new FactorRequestError("Admin factor session expired");
        }
        // Laravel logout returns 204 with no body. Treat an empty successful
        // response as success; never imply that a completed sign-out failed.
        if (response.ok && response.status === 204) return null;
        let result;
        try {
            result = await response.json();
        } catch {
            throw new FactorRequestError("Admin factor response invalid");
        }
        if (!response.ok) {
            throw new FactorRequestError(
                response.status === 429
                    ? "Admin factor attempt limit"
                    : "Admin factor verify unavailable",
            );
        }
        return result;
    }

    async function refresh() {
        try {
            const state = await request("admin/second-factor/status");
            const resetting = state.recovery_reset_available === true;
            const managing = manageMode && state.enrolled && state.verified && !resetting;
            beginForm.hidden = state.enrolled;
            verifyForm.hidden = !state.enrolled || resetting || managing;
            recoverForm.hidden = !state.enrolled || resetting || managing;
            resetForm.hidden = !resetting;
            rotateForm.hidden = !managing;
            if (state.enrolled) clearSecret();
            if (state.verified && !resetting && !managing) {
                window.location.replace("/");
                return;
            }
            message(resetting
                ? "Admin factor replacement prompt"
                : managing
                  ? "Admin factor rotate prompt"
                  : state.enrolled
                    ? "Admin factor verify prompt"
                    : "Admin factor enroll prompt");
        } catch {
            beginForm.hidden = true;
            verifyForm.hidden = true;
            recoverForm.hidden = true;
            resetForm.hidden = true;
            rotateForm.hidden = true;
            message("Admin factor session unavailable");
        }
    }

    beginForm.onsubmit = async (event) => {
        event.preventDefault();
        if (busy) return;
        setBusy(true);
        clearSecret();
        try {
            const password = beginForm.elements.namedItem("password").value;
            const result = await request("admin/second-factor/begin", "POST", {password});
            beginForm.reset();
            beginForm.hidden = true;
            keyText.textContent = result.secret;
            secretPanel.hidden = false;
            message("Admin factor enrollment code prompt");
        } catch (error) {
            messageError(error);
        } finally {
            setBusy(false);
        }
    };

    async function submitCode(event, endpoint) {
        event.preventDefault();
        if (busy) return;
        setBusy(true);
        try {
            const code = event.target.elements.namedItem("code").value;
            const result = await request("admin/second-factor/" + endpoint, "POST", {code});
            clearSecret();
            event.target.reset();
            if (endpoint === "confirm") {
                beginForm.hidden = true;
                verifyForm.hidden = true;
                recoverForm.hidden = true;
                if (!Array.isArray(result.recovery_codes) || result.recovery_codes.length !== 8) {
                    message("Admin factor enrollment recovery unavailable");
                    return;
                }
                recoveryList.textContent = result.recovery_codes.join("\n");
                recoveryCodesPanel.hidden = false;
                // The successful MFA challenge rotates the server session
                // and CSRF token; refresh it before allowing same-page sign-out.
                try {
                    const fresh = await request("csrf");
                    if (typeof fresh?.token === "string") csrf = fresh.token;
                } catch {
                    // Do not discard the one-time recovery codes on a transient
                    // network failure; navigation still obtains a fresh token.
                }
                message("Admin factor save recovery codes");
                return;
            }
            window.location.replace("/");
        } catch (error) {
            messageError(error);
            event.target.elements.namedItem("code").value = "";
        } finally {
            setBusy(false);
        }
    }

    confirmForm.onsubmit = (event) => submitCode(event, "confirm");
    verifyForm.onsubmit = (event) => submitCode(event, "verify");

    codesSaved.onclick = () => {
        clearRecoveryCodes();
        window.location.replace("/");
    };

    recoverForm.onsubmit = async (event) => {
        event.preventDefault();
        if (busy) return;
        setBusy(true);
        try {
            const recoveryCode = recoverForm.elements.namedItem("recovery_code").value;
            await request("admin/second-factor/recover", "POST", {recovery_code: recoveryCode});
            recoverForm.reset();
            // Recovery rotates the browser session and CSRF token. Reload the
            // challenge page before the password-confirmed replacement POST.
            // The server retains a recovery-scoped session flag.
            window.location.replace("/admin/second-factor");
        } catch (error) {
            messageError(error);
            recoverForm.elements.namedItem("recovery_code").value = "";
        } finally {
            setBusy(false);
        }
    };

    resetForm.onsubmit = async (event) => {
        event.preventDefault();
        if (busy) return;
        setBusy(true);
        try {
            const password = resetForm.elements.namedItem("password").value;
            await request("admin/second-factor/reset-after-recovery", "POST", {password});
            resetForm.reset();
            clearSecret();
            clearRecoveryCodes();
            window.location.replace("/admin/second-factor");
        } catch (error) {
            messageError(error);
        } finally {
            setBusy(false);
        }
    };

    rotateForm.onsubmit = async (event) => {
        event.preventDefault();
        if (busy) return;
        setBusy(true);
        try {
            const password = rotateForm.elements.namedItem("password").value;
            const code = rotateForm.elements.namedItem("code").value;
            const result = await request("admin/second-factor/rotate-recovery-codes", "POST", {
                password, code,
            });
            rotateForm.reset();
            if (!Array.isArray(result.recovery_codes) || result.recovery_codes.length !== 8) {
                rotateForm.hidden = true;
                message("Admin factor replacement recovery unavailable");
                return;
            }
            recoveryList.textContent = result.recovery_codes.join("\n");
            recoveryCodesPanel.hidden = false;
            rotateForm.hidden = true;
            message("Admin factor replacement codes ready");
        } catch (error) {
            rotateForm.reset();
            messageError(error);
        } finally {
            setBusy(false);
        }
    };

    signout.onclick = async () => {
        if (busy) return;
        setBusy(true);
        try {
            await request("logout", "POST");
            clearSecret();
            clearRecoveryCodes();
            window.location.replace("/");
        } catch {
            message("Admin factor sign out unavailable");
        } finally {
            setBusy(false);
        }
    };

    window.addEventListener("pagehide", () => {
        clearSecret();
        clearRecoveryCodes();
    });
    refresh();
})();
