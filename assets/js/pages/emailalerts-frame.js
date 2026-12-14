/* PRA pages use the dashboard's existing same-origin frame-height protocol. */
(() => {
  "use strict";
  if (window.parent === window) return;
  const main = document.querySelector("main");
  if (!main) return;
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
