/* Select dashboard views on the shared authenticated shell. */
(() => {
  "use strict";
  const params = new URLSearchParams(window.location.search);
  let selected = String(params.get("ui") || "").trim().toLowerCase();
  // Old explicit widget-administration bookmarks retain their configuration.
  if (selected === "v3" && params.get("adminDetail") === "widgets-v3") selected = "v4";
  const page = (window.location.pathname.split("/").pop() || "index.html").toLowerCase();
  const onDashboard = page === "ui-v2.html";
  const allowed = ["v2", "v3", "v4"].includes(selected);
  if (!onDashboard && !allowed) return;
  if (onDashboard && selected === "v2") return;
  if (onDashboard && allowed) {
    if (params.get("ui") !== selected) {
      const canonical = new URL(window.location.href);
      canonical.searchParams.set("ui", selected);
      window.location.replace(canonical.href);
      return;
    }
    const source = document.currentScript.src;
    const version = new URL(source).searchParams.get("v") || "2.16.9-pdr-1";
    // V4 keeps the legacy v3 asset and storage identifiers, not a copied layout.
    const asset = selected === "v4" ? "dashboard-v3" : "dashboard-pdr";
    const link = document.createElement("link");
    link.rel = "stylesheet";
    link.href = new URL("../../css/" + asset + ".css?v=" + encodeURIComponent(version), source).href;
    document.head.append(link);
    const script = document.createElement("script");
    script.src = new URL(asset + ".js?v=" + encodeURIComponent(version), source).href;
    document.head.append(script);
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
