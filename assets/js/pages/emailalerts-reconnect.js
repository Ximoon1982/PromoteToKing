/* Explicit user-initiated reconnection uses the canonical admin bootstrap. */
(() => {
  "use strict";
  const button = document.getElementById("praReconnect");
  const status = document.getElementById("praReconnectStatus");
  if (!button || !status) return;
  button.addEventListener("click", async () => {
    button.disabled = true;
    status.textContent = "Connecting to your secured administrator session…";
    try {
      const session = await fetch("/server/team-points/public/oauth.php?action=session", {credentials:"same-origin",cache:"no-store"});
      const oauth = await session.json();
      if (!session.ok || oauth.authenticated !== true || oauth.real_oauth !== true || !oauth.admin_bootstrap) throw new Error("Log in with Chess.com again.");
      const response = await fetch("/server/team-points/public/session.php", {
        method:"POST", credentials:"same-origin",cache:"no-store",
        headers:{"Content-Type":"application/json"},
        body:JSON.stringify({bootstrap_assertion:oauth.admin_bootstrap})
      });
      const result = await response.json();
      if (!response.ok || result.ok !== true) throw new Error(result.error?.code === "ADMIN_AUTH_FAILED" ? "This Chess.com account is not authorized as a club administrator." : "Unable to establish the administrator session. Return to the dashboard and retry.");
      location.replace("/api/emailalerts/?pra_admin=1");
    } catch (error) {
      status.textContent = error.message || "Unable to reconnect.";
      button.disabled = false;
    }
  });
})();
