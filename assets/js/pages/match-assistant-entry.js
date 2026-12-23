/* Dedicated public Match Assistant: preserve the visible route and resolve resources at the site root. */
(() => {
  "use strict";
  if (document.documentElement?.dataset?.p2kAssistantEntry !== "standalone") return;
  const url = new URL(location.href);
  if (!["/matchassistant", "/matchassistant/", "/matchassistant/index.html"].includes(url.pathname)) return;
  url.pathname = "/matchassistant/";
  if (url.href !== location.href) history.replaceState(history.state, "", url.href);
  window.P2K_ASSISTANT_ENTRY = Object.freeze({path: url.pathname, siteBase: new URL("/", url).href});
})();
