/* P2K first-party, cookieless activity tracking.
 * The ephemeral tab key exists only in sessionStorage; no cross-day identity is sent.
 * Anonymous widget activity is aggregate-only. Search targets are logged separately.
 */
(() => {
  "use strict";
  if (window.__P2K_TRAFFIC_ANALYTICS_LOADED__) return;
  window.__P2K_TRAFFIC_ANALYTICS_LOADED__ = true;
  const script = document.currentScript;
  const embedded = !!script?.hasAttribute("data-p2k-widget-collector");
  // Automatic background recommendations are not a user-visible page.
  // Never suppress a direct visit, a visible assistant or a widget.
  if (!embedded && window.parent !== window) {
    try {
      if (window.frameElement?.classList.contains("dashboard-recommendation-engine") &&
          new URL(location.href).searchParams.get("dashboardRecommendations")==="1") return;
    } catch (_) { /* Cross-origin frames retain existing tracking policy. */ }
  }
  if (!embedded && window.parent !== window) {
    try {
      const frame=window.frameElement;
      if (window.parent.P2K_TRAFFIC_DASHBOARD && frame &&
          (["mySpaceGuidesFrame","mySpaceAlertsFrame"].includes(frame.id) ||
           frame.classList.contains("dashboard-integrated-frame") ||
           frame.classList.contains("dashboard-assistant-frame"))) return;
    } catch (_) { /* A standalone external embed records its own view. */ }
  }
  if (!embedded && document.body?.dataset.p2kTrafficPage === "/recap2026/" &&
      new URL(location.href).searchParams.get("preview") === "1") return;
  const cfg = window.P2K_SITE_CONFIG || {};
  const featureDisabled = cfg.features?.trafficAnalytics === false;
  const gpc = navigator.globalPrivacyControl === true;
  const dnt = String(navigator.doNotTrack || window.doNotTrack || "") === "1";
  const suppressedBy = featureDisabled ? "feature_disabled" : gpc ? "gpc" : dnt ? "dnt" : null;
  const endpoint = embedded
    ? new URL("../../../api/traffic/", script.src).href
    : new URL(cfg.serverStorage?.trafficAnalyticsEndpoint || "api/traffic/", window.P2K_APP_ENTRY?.siteBase || window.P2K_ASSISTANT_ENTRY?.siteBase || new URL("../../../", script.src).href).href;
  const eligible = !suppressedBy;
  const randomKey = () => {
    if (!window.crypto?.getRandomValues) return "";
    return Array.from(crypto.getRandomValues(new Uint8Array(16)), x => x.toString(16).padStart(2, "0")).join("");
  };
  let tabKey = "";
  if (eligible) {
    try {
      tabKey = sessionStorage.getItem("p2k-traffic-tab-v1") || "";
      if (!/^[a-f0-9]{32}$/.test(tabKey)) {
        tabKey = randomKey();
        if (tabKey) sessionStorage.setItem("p2k-traffic-tab-v1", tabKey);
      }
    } catch { tabKey = randomKey(); }
  }
  let pageKey = eligible ? randomKey() : "";
  const cleanPath = value => {
    try { return new URL(value || location.href, location.href).pathname.replace(/\/{2,}/g, "/").slice(0, 180) || "/"; }
    catch { return "/"; }
  };
  let currentPath = null;
  let previousPath = null;
  const send = (event, options = {}) => {
    if (!eligible) return;
    const body = JSON.stringify({
      event, path: cleanPath(options.path || currentPath || location.href),
      referrer: previousPath ? new URL(previousPath, location.origin).href : (() => {
        try { const r=new URL(document.referrer); return r.origin+"/"; } catch (_) { return ""; }
      })(), visit_key: tabKey, view_id: pageKey,
      widget: options.widget || "", action: options.action || ""
    });
    try {
      fetch(endpoint, {
        method: "POST", credentials: "same-origin", cache: "no-store",
        keepalive: true,
        headers: { "Content-Type": "application/json", "X-Club-Tools-Request": "traffic-analytics" },
        body
      }).catch(() => {});
    } catch { /* Never affect the page or widget. */ }
  };
  let closed = false;
  const pageview = path => {
    currentPath = cleanPath(path || document.body?.dataset.p2kTrafficPage || location.href);
    closed = false;
    pageKey = randomKey();
    send("pageview", {path:currentPath});
  };
  const navigate = path => {
    if (!eligible || embedded) return;
    const next = path ? cleanPath(path) : null;
    if (next === currentPath) return;
    if (currentPath && !closed) {
      send("pagehide", {path:currentPath});
      previousPath = currentPath;
    }
    currentPath = null;
    closed = true;
    if (next) pageview(next);
  };
  const widget = embedded ? String(document.body?.dataset.widget || "showcase").toLowerCase() : "";
  const competitionChild = embedded && new URL(location.href).searchParams.get("via") === "competition";
  const widgetTab = name => {
    if (embedded && widget === "competition" && ["showcase", "match-calls", "rivals"].includes(name))
      send("widgettab", {widget, action:name});
  };
  const widgetAction = name => {
    if (!embedded) return;
    if ((widget === "competition" && name === "open-match-assistant")
        || (widget === "administrator" && ["match-search","match-analysis-view","match-full-analysis-open"].includes(name)))
      send("widgetaction", {widget, action:name});
  };
  const diagnostics = () => Object.freeze({
    active:eligible, privacyOptOut:gpc || dnt, suppressedBy, dnt, gpc,
    featureEnabled:!featureDisabled, endpoint:new URL(endpoint).pathname,
    mode:"first-party cookieless; ephemeral per-tab visits"
  });
  window.P2K_TRAFFIC_ANALYTICS = Object.freeze({
    pageview, navigate, widgetTab, widgetAction, privacyOptOut:gpc || dnt,
    suppressionReason:suppressedBy, diagnostics, mode:"first-party-cookieless"
  });
  if (!eligible) return;
  const start = () => {
    if (embedded) {
      // The Competition parent records tab views; do not double-count child frames.
      if (!competitionChild) send("widgetview", {widget});
    } else if (window.P2K_TRAFFIC_DASHBOARD) navigate(window.P2K_TRAFFIC_VIEW || null);
    else pageview();
  };
  if (document.readyState === "loading") document.addEventListener("DOMContentLoaded", start, {once:true});
  else start();
  window.addEventListener("pagehide", () => {
    if (closed || (!embedded && !currentPath)) return;
    closed = true;
    send("pagehide", {widget});
  });
  document.addEventListener("visibilitychange", () => {
    if (closed || (!embedded && !currentPath)) return;
    if (document.visibilityState === "hidden") send("visibility", {widget});
    else if (document.visibilityState === "visible") send("resume", {widget});
  });
  window.addEventListener("pageshow", e => {
    if (e.persisted) {
      closed = false;
      pageKey = randomKey();
      if (!embedded && currentPath) send("pageview"); else if (embedded && !competitionChild) send("widgetview", {widget});
    }
  });
})();