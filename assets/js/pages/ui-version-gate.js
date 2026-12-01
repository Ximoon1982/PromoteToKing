/* Select the optional dashboard views on the shared authenticated shell. */
(() => {
  "use strict";
  const params = new URLSearchParams(window.location.search);
  const selected = String(params.get("ui") || "").trim().toLowerCase();
  const page = (window.location.pathname.split("/").pop() || "index.html").toLowerCase();
  const onDashboard = page === "ui-v2.html";

  if (!onDashboard && selected !== "v2" && selected !== "v3") return;
  if (onDashboard && selected === "v2") return;
  if (onDashboard && selected === "v3") {
    if (params.get("ui") !== "v3") {
      const canonical = new URL(window.location.href);
      canonical.searchParams.set("ui", "v3");
      window.location.replace(canonical.href);
      return;
    }
    const source = document.currentScript.src;
    const link = document.createElement("link");
    link.rel = "stylesheet";
    link.href = new URL("../../css/dashboard-v3.css?v=2.16.3-1", source).href;
    document.head.append(link);
    const script = document.createElement("script");
    script.src = new URL("dashboard-v3.js?v=2.16.3-1", source).href;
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
