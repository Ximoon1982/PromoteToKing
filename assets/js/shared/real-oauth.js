/* Real Chess.com OAuth adapter.
 * Real OAuth is the default on every P2K page. ?oauth=1 remains the explicit
 * simulated/serial override. ?name=<username> is display-only impersonation: it
 * never changes the real OAuth session, server credentials, CSRF identity or Bearer
 * transport. The Bearer token never leaves the P2K server.
 */
(() => {
  "use strict";
  const params = new URLSearchParams(window.location.search);
  const requestedSimulatedOAuth = params.get("oauth") === "1" || params.get("simulatedOAuth") === "1";
  const requestedRealOAuth = !requestedSimulatedOAuth;
  const requestedMemberView = params.get("memberView") === "1";
  const requestedDisplayName = (() => {
    const value = String(params.get("name") || "").trim();
    return /^[A-Za-z0-9_-]{1,80}$/.test(value) ? value : "";
  })();
  if (requestedSimulatedOAuth) return;

  const ENDPOINT = new URL("/server/team-points/public/oauth.php", window.location.href).href;
  const subscribers = new Set();
  let readyResolve = null;
  let readySettled = false;
  const readyPromise = new Promise(resolve => { readyResolve = resolve; });
  window.P2K_REAL_OAUTH_READY = readyPromise;
  let session = null;
  let csrf = "";
  let adminBootstrap = "";
  let adminBootstrapReceivedAt = 0;
  let enabled = true;
  let sessionStatusUnavailable = false;
  let sessionRecoveryTimer = null;
  let modal = null;
  let lastFocused = null;
  let renderQueued = false;
  let observer = null;
  let apiInstalled = false;

  const api = Object.freeze({
    enabled: true,
    mode: "real-oauth",
    realOAuth: true,
    get oauthVerified() { return Boolean(session); },
    getSession: () => session ? { ...session } : null,
    getDisplayUsername: () => session ? (requestedDisplayName || session.username) : "",
    getDisplaySession: () => session ? { ...session, username: requestedDisplayName || session.username, displayOnly: Boolean(requestedDisplayName), authenticatedUsername: session.username } : null,
    getMemberView: () => requestedMemberView,
    getCsrf: () => csrf,
    getAdminBootstrap: () => adminBootstrap,
    getAdminBootstrapAgeMs: () => adminBootstrap ? Math.max(0, Date.now() - adminBootstrapReceivedAt) : Number.POSITIVE_INFINITY,
    login: startLogin,
    logout,
    openLogin: startLogin,
    openProfile: () => session ? openModal() : startLogin(),
    subscribe(callback) { if (typeof callback !== "function") return () => {}; subscribers.add(callback); return () => subscribers.delete(callback); },
    refresh: refreshSession
  });
  if (requestedRealOAuth) installApi();

  if (document.readyState === "loading") document.addEventListener("DOMContentLoaded", initialize, { once: true });
  else initialize();

  function installApi() {
    if (apiInstalled) return;
    apiInstalled = true;
    window.P2K_AUTH = api;
    window.P2K_REAL_OAUTH_ENABLED = true;
  }

  function ensureObserver() {
    if (observer || !apiInstalled || !document.body || !("MutationObserver" in window)) return;
    observer = new MutationObserver(queueRender);
    observer.observe(document.body, { childList: true, subtree: true });
  }

  function activateSurface() {
    installApi();
    ensureHeaderControl();
    queueRender();
    ensureObserver();
  }

  function initialize() {
    activateSurface();
    refreshSession();
    window.addEventListener?.("online", () => {
      if (!sessionStatusUnavailable) return;
      clearSessionRecovery();
      void refreshSession();
    });
    window.addEventListener("p2k-admin-ready", () => {
      if (modal && !modal.hidden) renderProfile(modal.querySelector(".p2k-auth-dialog-body"));
    });
    window.addEventListener("pagehide", () => observer?.disconnect(), { once: true });
  }

  async function refreshSession(attempt = 0) {
    let terminalAttempt = true;
    try {
      const response = await fetch(`${ENDPOINT}?action=session`, { credentials: "same-origin", cache: "no-store", headers: { Accept: "application/json" } });
      const payload = await response.json();
      if (!response.ok || payload?.ok === false) throw new Error(payload?.error?.message || `HTTP ${response.status}`);
      if (typeof payload?.authenticated !== "boolean" || (payload.authenticated && !normalizeSession(payload.profile))) throw new Error("Invalid OAuth session response");
      sessionStatusUnavailable = false;
      clearSessionRecovery();
      enabled = payload.enabled !== false; csrf = String(payload.csrf || "");
      session = payload.authenticated && payload.profile ? normalizeSession(payload.profile) : null;
      adminBootstrap = session ? String(payload.admin_bootstrap || "") : "";
      adminBootstrapReceivedAt = adminBootstrap ? Date.now() : 0;
      activateSurface();
      syncApiMode();
      if (apiInstalled) { notify(); queueRender(); }
      return session;
    } catch (error) {
      if (attempt < 1) {
        terminalAttempt = false;
        await new Promise(resolve => window.setTimeout(resolve, 250));
        return refreshSession(attempt + 1);
      }
      sessionStatusUnavailable = true;
      // A failed status check is not an authoritative logout. Retain the last
      // verified identity and its Bearer transport; the bounded OAuth gateway
      // request remains authoritative for protected API traffic.
      enabled = false; syncApiMode(); scheduleSessionRecovery();
      activateSurface();
      if (apiInstalled) { notify(); queueRender(); }
      console.warn("Real OAuth session unavailable.", error); return session;
    } finally {
      if (terminalAttempt && !readySettled) { readySettled = true; readyResolve?.(session ? { ...session } : null); }
    }
  }

  function normalizeSession(value) {
    if (!value || typeof value !== "object" || !String(value.username || "").trim()) return null;
    return {
      ...value, version: 2, authMode: "real-oauth", realOAuth: true, oauthVerified: true,
      username: String(value.username || "").trim(), avatar: safeHTTPS(value.avatar), profileURL: safeHTTPS(value.profileURL),
      playerId: numberOrNull(value.playerId), followers: numberOrNull(value.followers), joined: numberOrNull(value.joined), lastOnline: numberOrNull(value.lastOnline), apiConcurrent: true
    };
  }
  function safeHTTPS(value) { try { const u = new URL(String(value || "")); return u.protocol === "https:" ? u.href : ""; } catch (_) { return ""; } }
  function numberOrNull(value) { const n = Number(value); return Number.isFinite(n) ? Math.trunc(n) : null; }

  function clearSessionRecovery() {
    if (sessionRecoveryTimer === null) return;
    try { window.clearTimeout?.(sessionRecoveryTimer); } catch (_) {}
    sessionRecoveryTimer = null;
  }

  function scheduleSessionRecovery() {
    if (sessionRecoveryTimer !== null) return;
    sessionRecoveryTimer = window.setTimeout(() => {
      sessionRecoveryTimer = null;
      if (sessionStatusUnavailable) void refreshSession();
    }, 30_000);
  }

  function syncApiMode() {
    // A transient status-probe failure is not an authoritative logout. Keep the
    // last verified session on the authenticated Bearer/gateway transport; the
    // gateway itself is bounded by timeout and can reject an invalid session.
    const bearerReady = Boolean(session);
    if (typeof window.P2K_API_CLIENT?.setOAuthBearerMode === "function") window.P2K_API_CLIENT.setOAuthBearerMode(bearerReady);
    else if (typeof window.P2K_API_CLIENT?.setConcurrentMode === "function") window.P2K_API_CLIENT.setConcurrentMode(false);
  }

  function notify() {
    const snapshot = session ? { ...session } : null;
    subscribers.forEach(fn => { try { fn(snapshot); } catch (error) { console.error(error); } });
    window.dispatchEvent(new CustomEvent("p2k-auth-change", { detail: snapshot }));
  }

  function returnPath() {
    const u = new URL(window.location.href); u.searchParams.delete("oauth"); u.searchParams.delete("oauth_result"); u.searchParams.delete("simulatedOAuth");
    return `${u.pathname}${u.search}${u.hash}`;
  }
  function startLogin() {
    if (sessionStatusUnavailable) { window.alert("Chess.com OAuth is temporarily unavailable. Please retry shortly."); return; }
    if (!enabled) { window.alert("Chess.com OAuth is not configured on this host."); return; }
    const url = new URL(ENDPOINT); url.searchParams.set("action", "login"); url.searchParams.set("return", returnPath()); window.location.assign(url.href);
  }
  async function logout() {
    try {
      const response = await fetch(`${ENDPOINT}?action=logout`, { method: "POST", credentials: "same-origin", cache: "no-store", headers: { "Content-Type": "application/json", "X-P2K-OAuth-CSRF": csrf, Accept: "application/json" }, body: JSON.stringify({ csrf }) });
      const payload = await response.json(); if (!response.ok || payload?.ok === false) throw new Error(payload?.error?.message || `HTTP ${response.status}`);
      csrf = String(payload.csrf || csrf); session = null; adminBootstrap = ""; adminBootstrapReceivedAt = 0; sessionStatusUnavailable = false; clearSessionRecovery(); syncApiMode(); notify(); closeModal(); queueRender(); clearAssistantUsername();
    } catch (error) { window.alert(error?.message || "Unable to log out."); }
  }

  function ensureHeaderControl() {
    const header = document.querySelector(".site-header"); if (!header || header.querySelector("#p2kAuthHost")) return;
    const host = document.createElement("div"); host.id = "p2kAuthHost"; host.className = "p2k-auth-host"; host.setAttribute("aria-live", "polite"); header.appendChild(host);
  }
  function queueRender() { if (!apiInstalled || renderQueued) return; renderQueued = true; requestAnimationFrame(() => { renderQueued = false; ensureHeaderControl(); renderHeader(); bindAssistant(); }); }
  function renderHeader() {
    const host = document.getElementById("p2kAuthHost"); if (!host) return;
    const sig = session ? `in:${session.username}:${session.avatar}:view:${requestedDisplayName}` : `out:${enabled}:unavailable:${sessionStatusUnavailable}`; if (host.dataset.p2kAuthSignature === sig) return;
    host.dataset.p2kAuthSignature = sig; host.replaceChildren();
    if (!session) { const b = document.createElement("button"); b.type = "button"; b.className = "p2k-auth-login-button"; b.textContent = sessionStatusUnavailable ? "Authentication temporarily unavailable" : "Log in with Chess.com"; b.title = sessionStatusUnavailable ? "The P2K OAuth session endpoint could not be reached. Reload or retry shortly." : "Log in securely with Chess.com OAuth."; b.disabled = !enabled || sessionStatusUnavailable; b.addEventListener("click", startLogin); host.appendChild(b); return; }
    const b = document.createElement("button"); b.type = "button"; b.className = "p2k-auth-avatar-button"; b.title = `${session.username} — open account details`; b.setAttribute("aria-label", `${session.username} account details`); b.addEventListener("click", openModal); b.appendChild(createAvatar(session, "p2k-auth-avatar")); host.appendChild(b);
    if (requestedDisplayName && requestedDisplayName.toLowerCase() !== session.username.toLowerCase()) { const badge=document.createElement("span"); badge.className="p2k-auth-viewing-as"; badge.textContent=`Viewing as ${requestedDisplayName}`; badge.title=`Display-only preview. Authenticated as ${session.username}.`; host.appendChild(badge); }
  }
  function createAvatar(value, className) {
    if (value?.avatar) { const img = document.createElement("img"); img.className = className; img.src = value.avatar; img.alt = `${value.username} avatar`; img.referrerPolicy = "no-referrer"; img.addEventListener("error", () => img.replaceWith(initials(value, className)), { once: true }); return img; }
    return initials(value, className);
  }
  function initials(value, className) { const s = document.createElement("span"); s.className = `${className} p2k-auth-avatar-fallback`; s.setAttribute("aria-hidden", "true"); s.textContent = String(value?.username || "?").slice(0, 2).toUpperCase(); return s; }

  function bindAssistant() {
    const input = document.getElementById("p2kUsername"); if (!(input instanceof HTMLInputElement)) return;
    const row = input.closest(".p2k-user-search-row") || input.parentElement; if (!row) return;
    let identity = row.querySelector(".p2k-auth-assistant-user");
    if (!session) { identity?.remove(); input.hidden = false; input.removeAttribute("aria-hidden"); input.removeAttribute("tabindex"); input.removeAttribute("data-p2k-auth-filled"); row.classList.remove("p2k-auth-assistant-row-authenticated"); return; }
    const displayUsername = requestedDisplayName || session.username;
    if (input.value !== displayUsername) { input.value = displayUsername; input.dispatchEvent(new Event("input", { bubbles: true })); input.dispatchEvent(new Event("change", { bubbles: true })); }
    input.hidden = true; input.setAttribute("aria-hidden", "true"); input.tabIndex = -1; input.dataset.p2kAuthFilled = "true"; row.classList.add("p2k-auth-assistant-row-authenticated");
    if (!identity) { identity = document.createElement("div"); identity.className = "p2k-auth-assistant-user"; const search = row.querySelector("#p2kSearchButton"); row.insertBefore(identity, search || row.firstChild); }
    const sig = `${session.username}:${session.avatar}:view:${displayUsername}`; if (identity.dataset.p2kAuthSignature !== sig) { identity.dataset.p2kAuthSignature = sig; const text = document.createElement("span"); text.className = "p2k-auth-assistant-label"; text.append(requestedDisplayName ? "Viewing as " : "Searching as "); const strong = document.createElement("strong"); strong.textContent = displayUsername; text.appendChild(strong); identity.replaceChildren(createAvatar(session, "p2k-auth-assistant-avatar"), text); }
  }
  function clearAssistantUsername() { document.querySelectorAll("#p2kUsername[data-p2k-auth-filled='true']").forEach(input => { input.value = ""; input.dispatchEvent(new Event("input", { bubbles: true })); input.dispatchEvent(new Event("change", { bubbles: true })); }); }

  function ensureModal() {
    if (modal?.isConnected) return modal;
    modal = document.createElement("div"); modal.id = "p2kAuthModal"; modal.className = "p2k-auth-modal"; modal.hidden = true; modal.setAttribute("aria-hidden", "true");
    modal.innerHTML = `<div class="p2k-auth-dialog" role="dialog" aria-modal="true" aria-labelledby="p2kAuthTitle"><div class="p2k-auth-dialog-header"><h2 id="p2kAuthTitle">Chess.com profile</h2><button type="button" class="p2k-auth-close" aria-label="Close">×</button></div><div class="p2k-auth-dialog-body"></div></div>`;
    modal.addEventListener("click", e => { if (e.target === modal) closeModal(); }); modal.querySelector(".p2k-auth-close")?.addEventListener("click", closeModal); document.addEventListener("keydown", e => { if (e.key === "Escape" && !modal.hidden) closeModal(); }); document.body.appendChild(modal); return modal;
  }
  function openModal() { if (!session) return startLogin(); const m = ensureModal(); lastFocused = document.activeElement instanceof HTMLElement ? document.activeElement : null; renderProfile(m.querySelector(".p2k-auth-dialog-body")); m.hidden = false; m.setAttribute("aria-hidden", "false"); document.body.classList.add("p2k-auth-modal-open"); requestAnimationFrame(() => m.querySelector("button,a")?.focus()); }
  function closeModal() { if (!modal) return; modal.hidden = true; modal.setAttribute("aria-hidden", "true"); document.body.classList.remove("p2k-auth-modal-open"); lastFocused?.focus?.(); lastFocused = null; }
  function renderProfile(body) {
    if (!body || !session) return; body.replaceChildren();
    const displayName = requestedDisplayName || session.username;
    const viewingOther = Boolean(requestedDisplayName && requestedDisplayName.toLowerCase() !== session.username.toLowerCase());
    const summary = document.createElement("div"); summary.className = "p2k-auth-profile-summary"; summary.appendChild(createAvatar(session, "p2k-auth-profile-avatar"));
    const identity = document.createElement("div"); identity.className = "p2k-auth-profile-identity";
    const user = document.createElement("strong"); user.textContent = viewingOther ? `Viewing as ${displayName}` : session.username; identity.appendChild(user);
    if (viewingOther) { const signed = document.createElement("span"); signed.textContent = `Signed in as ${session.username}`; identity.appendChild(signed); }
    else if (session.name) { const n = document.createElement("span"); n.textContent = session.name; identity.appendChild(n); }
    if (session.title || session.status || session.membership) { const m = document.createElement("span"); m.textContent = [session.title, session.status, session.membership].filter(Boolean).join(" · "); identity.appendChild(m); }
    summary.appendChild(identity);
    const details = document.createElement("dl"); details.className = "p2k-auth-profile-details"; detail(details, "Location", session.location || session.country); detail(details, "Country", session.countryCode); detail(details, "Followers", formatNumber(session.followers)); detail(details, "Joined", formatDate(session.joined)); detail(details, "Last online", formatDate(session.lastOnline, true));

    const adminControls = (window.P2K_ADMIN_MODE === true || requestedMemberView) ? buildAdminPreviewControls(viewingOther) : null;
    const actions = document.createElement("div"); actions.className = "p2k-auth-profile-actions"; if (session.profileURL) { const a = document.createElement("a"); a.className = "p2k-auth-secondary"; a.href = session.profileURL; a.target = "_blank"; a.rel = "noopener noreferrer"; a.textContent = "Open Chess.com profile"; actions.appendChild(a); } const out = document.createElement("button"); out.type = "button"; out.className = "p2k-auth-danger"; out.textContent = "Log off"; out.addEventListener("click", logout); actions.appendChild(out);
    // Exit is presentation-only and must not depend on the viewed user's admin
    // privileges. This button cannot grant or change any server permissions.
    if (viewingOther || requestedMemberView) {
      const own = document.createElement("button");
      own.type = "button"; own.className = "p2k-auth-secondary";
      own.textContent = "Return to my own view";
      own.addEventListener("click", () => applyPreviewURL({ memberView: false, displayName: "" }));
      actions.prepend(own);
    }
    body.append(summary); if (details.childElementCount) body.append(details); if (adminControls) body.append(adminControls); body.append(actions);
  }

  function previewURL({ memberView = requestedMemberView, displayName = requestedDisplayName } = {}) {
    const url = new URL(window.location.href);
    if (memberView) url.searchParams.set("memberView", "1"); else url.searchParams.delete("memberView");
    const clean = String(displayName || "").trim();
    if (clean && clean.toLowerCase() !== String(session?.username || "").toLowerCase()) url.searchParams.set("name", clean);
    else url.searchParams.delete("name");
    if (memberView) {
      url.searchParams.delete("view");
      url.searchParams.delete("adminCategory");
      url.searchParams.delete("adminDetail");
      url.searchParams.delete("adminDetailTab");
      url.searchParams.delete("adminTool");
      url.searchParams.delete("adminToolTab");
      url.searchParams.delete("adminContext");
      if (url.searchParams.get("page") === "administration") url.searchParams.set("page", "dashboard");
    }
    return url;
  }

  function applyPreviewURL(options) {
    closeModal();
    window.location.assign(previewURL(options).href);
  }

  function buildAdminPreviewControls(viewingOther) {
    const section = document.createElement("section"); section.className = "p2k-auth-admin-preview";
    const title = document.createElement("div"); title.className = "p2k-auth-admin-preview-title"; title.innerHTML = "<strong>Administrator preview</strong><span>Presentation only. Your authenticated administrator session and server permissions do not change.</span>";
    section.appendChild(title);

    const memberRow = document.createElement("div"); memberRow.className = "p2k-auth-preview-row";
    const memberCopy = document.createElement("div"); memberCopy.className = "p2k-auth-preview-copy"; memberCopy.innerHTML = "<strong>Member view</strong><span>Hide administrator navigation and controls.</span>";
    const memberToggle = document.createElement("label"); memberToggle.className = "p2k-auth-switch"; memberToggle.title = "Toggle member-only presentation";
    const memberInput = document.createElement("input"); memberInput.type = "checkbox"; memberInput.checked = requestedMemberView; memberInput.setAttribute("aria-label", "Member view");
    const memberTrack = document.createElement("span"); memberTrack.className = "p2k-auth-switch-track"; memberToggle.append(memberInput, memberTrack);
    memberInput.addEventListener("change", () => applyPreviewURL({ memberView: memberInput.checked }));
    memberRow.append(memberCopy, memberToggle); section.appendChild(memberRow);

    const asRow = document.createElement("div"); asRow.className = "p2k-auth-preview-row p2k-auth-preview-as";
    const asCopy = document.createElement("div"); asCopy.className = "p2k-auth-preview-copy"; asCopy.innerHTML = "<strong>View as member</strong><span>Use the existing display-only <code>?name=</code> preview.</span>";
    const asToggle = document.createElement("label"); asToggle.className = "p2k-auth-switch"; asToggle.title = "Toggle another-member preview";
    const asInput = document.createElement("input"); asInput.type = "checkbox"; asInput.checked = viewingOther; asInput.setAttribute("aria-label", "View as another member");
    const asTrack = document.createElement("span"); asTrack.className = "p2k-auth-switch-track"; asToggle.append(asInput, asTrack);
    asRow.append(asCopy, asToggle); section.appendChild(asRow);

    const form = document.createElement("form"); form.className = "p2k-auth-view-as-form"; form.hidden = !viewingOther;
    const input = document.createElement("input"); input.type = "text"; input.autocomplete = "off"; input.maxLength = 80; input.pattern = "[A-Za-z0-9_-]{1,80}"; input.placeholder = "Chess.com username"; input.value = viewingOther ? requestedDisplayName : "";
    input.setAttribute("aria-label", "Chess.com username to view as");
    const apply = document.createElement("button"); apply.type = "submit"; apply.className = "p2k-auth-secondary"; apply.textContent = "Apply";
    const error = document.createElement("span"); error.className = "p2k-auth-error"; error.setAttribute("aria-live", "polite");
    form.append(input, apply, error); section.appendChild(form);

    asInput.addEventListener("change", () => {
      if (!asInput.checked) return applyPreviewURL({ displayName: "" });
      form.hidden = false; input.focus();
    });
    form.addEventListener("submit", event => {
      event.preventDefault();
      const value = String(input.value || "").trim();
      if (!/^[A-Za-z0-9_-]{1,80}$/.test(value)) { error.textContent = "Enter a valid Chess.com username."; input.focus(); return; }
      error.textContent = "";
      applyPreviewURL({ displayName: value });
    });
    return section;
  }
  function detail(list, label, value) { if (value === null || value === undefined || value === "") return; const dt = document.createElement("dt"); dt.textContent = label; const dd = document.createElement("dd"); dd.textContent = String(value); list.append(dt, dd); }
  function formatNumber(value) { return Number.isFinite(Number(value)) ? new Intl.NumberFormat("en-GB").format(Number(value)) : ""; }
  function formatDate(value, time = false) { const n = Number(value); if (!Number.isFinite(n) || n <= 0) return ""; return new Intl.DateTimeFormat("en-GB", time ? { timeZone: "UTC", dateStyle: "medium", timeStyle: "short" } : { timeZone: "UTC", dateStyle: "medium" }).format(new Date(n * 1000)); }
})();
