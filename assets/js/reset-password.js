(() => {
    // Read before any other site scripts and keep only in this closure.
    const fragment = new URLSearchParams(location.hash.slice(1));
    const query = new URLSearchParams(location.search);
    const token = fragment.get("token") || query.get("token") || "";
    if (fragment.has("token") || query.has("token")) {
        // Do not retain recovery secrets in the address bar or history.
        try { history.replaceState(null, "", location.pathname); } catch (_) {}
    }
    document.addEventListener("DOMContentLoaded", () => {
        const f = document.getElementById("resetForm");
        const m = document.getElementById("resetMessage");
        const b = document.getElementById("resetSubmit");
        if (!f || !m || !b) return;
        if (!/^v2\.[1-9][0-9]{0,18}\.[a-f0-9]{64}$/.test(token)) {
            m.textContent = "This reset link is missing or no longer valid. Please request a fresh password reset link.";
            b.disabled = true;
            return;
        }
        f.addEventListener("submit", async e => {
            e.preventDefault();
            const p = Object.fromEntries(new FormData(f));
            if (p.password !== p.confirm_password) {
                m.textContent = "The passwords do not match.";
                return;
            }
            b.disabled = true;
            m.textContent = "Updating…";
            try {
                p.token = token;
                const r = await fetch("api/auth.php?action=reset_password", {
                    method:"POST", credentials:"same-origin", cache:"no-store",
                    referrerPolicy:"no-referrer",
                    headers:{"Content-Type":"application/json","Accept":"application/json"},
                    body:JSON.stringify(p)
                });
                const d = await r.json();
                if (!r.ok || !d.ok) throw Error(d.message || "We could not update your password.");
                f.reset();
                m.className = "reset-success";
                m.textContent = "Your password has been updated. You can now sign in.";
                setTimeout(() => location.replace("auth.html"),1200);
            } catch (e) {
                m.className = "library-message is-error";
                m.textContent = e.message || "Please try again.";
                b.disabled = false;
            }
        });
    });
})();
