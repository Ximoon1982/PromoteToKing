/* PRA pages use the dashboard's existing same-origin frame-height protocol. */
(() => {
  "use strict";
  if (window.parent === window) return;
  const main = document.querySelector("main");
  if (!main) return;
  // Only the member-space integration suppresses the duplicate club header.
  // Standalone PRA and existing administration frames are unchanged.
  try {
    if (window.frameElement?.id === "mySpaceAlertsFrame") {
      document.documentElement.classList.add("pra-in-my-space");
      for (const link of document.querySelectorAll('a[href="/"], a[href="/app/"], a[href^="/server/team-points/public/oauth.php?action=login"], a[href^="/api/guides/"], a[href^="/guides/"]')) {
        link.target = "_top";
      }
    }
  } catch (_) { /* Standalone navigation remains available. */ }
  let pending = false, previous = 0;
  function report() {
    if (pending) return;
    pending = true;
    requestAnimationFrame(() => {
      pending = false;
      // Measure the content, not documentElement.scrollHeight: the latter
      // includes the current iframe viewport and would prevent shrinking.
      const height = Math.ceil(main.getBoundingClientRect().height) + 2;
      if (height <= 2 || height === previous) return;
      previous = height;
      window.parent.postMessage({type:"p2k-frame-height",height}, window.location.origin);
    });
  }
  if (typeof ResizeObserver === "function") new ResizeObserver(report).observe(main);
  window.addEventListener("resize", report);
  window.addEventListener("load", report);
  window.addEventListener("pageshow", () => { previous = 0; report(); });
  report();
})();
