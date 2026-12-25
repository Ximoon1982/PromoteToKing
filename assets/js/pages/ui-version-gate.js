/* Select dashboard views on the shared authenticated shell. */
(() => {
  "use strict";
  const params = new URLSearchParams(window.location.search);
  const official = document.documentElement?.dataset?.p2kAppEntry === "official";
  let selected = String(params.get("ui") || "").trim().toLowerCase();
  if (official) {
    // Before F, the root supported classic tab bookmarks in the URL fragment.
    // The server cannot see the fragment, so preserve those explicit bookmarks
    // here, without redirecting ordinary root entry or official /app/ links.
    const classicTab = ["find","upcoming","creation","open","recruit","challenges","teamPoints"].includes(window.location.hash.slice(1).trim());
    if (window.location.pathname === "/" && !selected &&
        (params.has("adminTab") || (classicTab && !params.has("page") && !params.has("view")))) {
      const legacy = new URL("/index.html", window.location.href);
      legacy.search = window.location.search;
      legacy.hash = window.location.hash;
      window.location.replace(legacy.href);
      return;
    }
    // The application entry point is independent of the legacy UI-selection URL.
    // Explicit alternative-interface links and the historical widget bookmark remain supported.
    if (params.get("adminDetail") === "widgets-v3") selected = "v4";
    if (["v1", "v2", "v4"].includes(selected)) {
      const legacy = new URL(selected === "v1" ? "/index.html" : "/ui-v2.html", window.location.href);
      legacy.search = window.location.search;
      legacy.searchParams.set("ui", selected);
      legacy.hash = window.location.hash;
      window.location.replace(legacy.href);
      return;
    }
    selected = "v3";
    const canonical = new URL(window.location.href);
    if (canonical.pathname === "/app" || canonical.pathname === "/app/index.html") canonical.pathname = "/app/";
    canonical.searchParams.delete("ui");
    if (canonical.href !== window.location.href) window.history.replaceState(window.history.state, "", canonical.href);
    // Relative asset/API URLs must not inherit the nested application path.
    // Use this context only for official-shell resource and navigation resolution.
    window.P2K_APP_ENTRY = Object.freeze({ui:"v3", path:canonical.pathname, siteBase:new URL("/", canonical).href});
  }
  // Old explicit widget-administration bookmarks retain their configuration.
  if (selected === "v3" && params.get("adminDetail") === "widgets-v3") selected = "v4";
  const page = (window.location.pathname.split("/").pop() || "index.html").toLowerCase();
  const onDashboard = official || page === "ui-v2.html";
  const allowed = ["v2", "v3", "v4"].includes(selected);
  if (!onDashboard && !allowed) return;
  if (onDashboard && allowed) {
    if (!official && params.get("ui") !== selected) {
      const canonical = new URL(window.location.href);
      canonical.searchParams.set("ui", selected);
      window.location.replace(canonical.href);
      return;
    }
    const source = document.currentScript.src;
    const version = new URL(source).searchParams.get("v") || "2.16.9-pdr-1";
    // All shared shells use the public showcase for guests. Only authenticated
    // v4 users activate the existing configurable grid and storage namespace.
    for (const asset of selected === "v4" ? ["dashboard-pdr","dashboard-v3"] : ["dashboard-pdr"]) {
      const link = document.createElement("link");
      link.rel = "stylesheet";
      link.href = new URL("../../css/" + asset + ".css?v=" + encodeURIComponent(version), source).href;
      document.head.append(link);
      const script = document.createElement("script");
      script.src = new URL(asset + ".js?v=" + encodeURIComponent(version), source).href;
      document.head.append(script);
    }
    return;
  }
  const target = new URL(onDashboard ? "index.html" : "ui-v2.html", window.location.href);
  target.search = "";
  for (const [key, value] of params) {
    if (onDashboard && key === "ui") continue;
    target.searchParams.append(key, value);
  }
  if (!onDashboard) target.searchParams.set("ui", selected);
  window.location.replace(target.href);
})();
