/* MS2: member-space card navigation; the existing PRA endpoint owns all subscription data. */
(function registerMySpace(global) {
  "use strict";
  const modules = global.P2K_DASHBOARD_MODULES = global.P2K_DASHBOARD_MODULES || {};
  const normalize = value => ["home","alerts","preferences","recap","guides"].includes(value) ? value : "home";
  const guideNames = new Set(["concept","welcome","dashboard","match-assistant","recruitment-alerts","points-ranks","achievements","team-matches","arenas-tournaments","hall-profile"]);
  const normalizeGuide = value => guideNames.has(value) ? value : "";
  // Measure the actual same-origin guide document, not its viewport. The
  // guide shell has natural height, so the iframe can shrink as well as grow.
  // Keep the existing scrollable CSS fallback for an unavailable/non-guide document.
  function createGuideFrameSizer(frame) {
    if (!frame) return null;
    let doc = null, shell = null, observer = null, animation = 0;
    const visible = () => !frame.closest("[hidden]") && frame.getBoundingClientRect().width > 0;
    function resetFit() {
      doc?.documentElement?.classList.remove("p2k-guide-auto-height");
      frame.removeAttribute("scrolling");
      frame.classList.remove("is-auto-height");
      frame.style.removeProperty("height");
    }
    const naturalHeight = () => Math.ceil(Math.max(shell.getBoundingClientRect().height, shell.scrollHeight)) + 2;
    function fit() {
      if (!shell || !visible() || frame.contentDocument !== doc) return false;
      const measured = naturalHeight();
      if (!Number.isFinite(measured) || measured <= 2) {
        resetFit();
        return false;
      }
      // A correctly sized frame can still show a viewport scrollbar on
      // some browsers/OS settings. Suppress it only for a measurable guide.
      // The child rule does not affect the nested horizontal table scrollers.
      doc.documentElement.classList.add("p2k-guide-auto-height");
      if (frame.getAttribute("scrolling") !== "no") frame.setAttribute("scrolling","no");
      // Removing a classic scrollbar gutter may change line wrapping.
      const height = naturalHeight();
      if (!Number.isFinite(height) || height <= 2) {
        resetFit();
        return false;
      }
      frame.classList.add("is-auto-height");
      if (frame.style.height !== height + "px") frame.style.height = height + "px";
      return true;
    }
    function schedule() {
      if (animation) return;
      animation = global.requestAnimationFrame(() => { animation = 0; fit(); });
    }
    function scrollToGuide() {
      if (!visible() || !fit()) return;
      let target = null;
      try {
        const hash = doc.location.hash;
        if (hash) target = doc.getElementById(decodeURIComponent(hash.slice(1)));
      } catch (_) { /* malformed fragment: retain normal guide navigation */ }
      if (target) {
        // Scroll the outer document too; the iframe itself has no scroll range.
        target.scrollIntoView({block:"start",behavior:"auto"});
      } else {
        frame.closest("[data-my-space-panel]")?.scrollIntoView({block:"start",behavior:"auto"});
      }
    }
    function disconnect() {
      observer?.disconnect();
      observer = null;
      if (animation) global.cancelAnimationFrame(animation);
      animation = 0;
      if (doc) {
        doc.removeEventListener("load",schedule,true);
        doc.removeEventListener("toggle",schedule,true);
        try { doc.defaultView?.removeEventListener("hashchange",scrollToGuide); } catch (_) { /* document has navigated */ }
      }
      resetFit();
      doc = null;
      shell = null;
    }
    function loaded() {
      disconnect();
      try {
        const current = frame.contentDocument;
        const url = new URL(current.location.href);
        if (url.origin === global.location.origin && url.searchParams.get("embed") === "1" &&
            ["/guides/","/guides","/api/guides/","/api/guides/index.php"].includes(url.pathname) &&
            current.body?.classList.contains("guide-embedded")) {
          const content = current.querySelector(".guide-shell");
          if (content) {
            doc = current;
            shell = content;
            if (global.ResizeObserver) {
              observer = new global.ResizeObserver(schedule);
              observer.observe(shell);
            }
            // Also covers delayed images and details toggles without relying
            // solely on observer delivery; resize handles older browsers.
            doc.addEventListener("load",schedule,true);
            doc.addEventListener("toggle",schedule,true);
            doc.defaultView.addEventListener("hashchange",scrollToGuide);
            doc.fonts?.ready.then(schedule);
            scrollToGuide();
            schedule();
            return;
          }
        }
      } catch (_) { /* cross-origin/unavailable document: safe fallback */ }
      disconnect();
    }
    frame.addEventListener("load",loaded);
    global.addEventListener("resize",schedule);
    return { schedule };
  }
  modules.mySpace = {
    normalize, normalizeGuide,
    create({state, byId, enabled, authenticated, identity, writeNavigationState, onTrafficView}) {
      let loadedUser = "", active = false, loadedGuide = null, guideSizer = null;
      let guideTrafficPath=null, alertsTrafficPath=null;
      function frameTrafficLoaded(event) {
        const frame=event.target;
        if (!frame || !["mySpaceGuidesFrame","mySpaceAlertsFrame"].includes(frame.id)) return;
        let path=null;
        try { path=frame.contentDocument?.body?.dataset.p2kTrafficPage || null; } catch (_) {}
        if (frame.id==="mySpaceGuidesFrame") {
          guideTrafficPath=path==="/guides/" || (path?.startsWith("/guides/") && guideNames.has(path.slice(8))) ? path : null;
        } else alertsTrafficPath=path==="/emailalerts/"?path:null;
        onTrafficView?.();
      }
      function trafficPath() {
        if (!active) return null;
        if (state.mySpaceSubtab==="guides") return guideTrafficPath;
        if (!authenticated()) return "/app/my-space/home";
        if (state.mySpaceSubtab==="alerts") return alertsTrafficPath;
        return state.mySpaceSubtab==="preferences"?"/app/my-space/preferences":"/app/my-space/home";
      }
      const preferences = modules.preferencesPanel?.create(byId);
      function render(visible) {
        const tab = byId("dashboardMySpaceTab"), page = byId("mySpacePage");
        if (!tab || !page) return;
        active = enabled && visible;
        tab.hidden = !enabled;
        page.hidden = !active;
        const user = enabled && authenticated() ? String(identity()).toLowerCase() : "";
        document.querySelectorAll("[data-member-guide]").forEach(link => {
          const [area,section] = link.dataset.memberGuide.split(":");
          const selected = area === "hall" ? state.hallSubtab : area === "insights" ? state.insightsSubtab : "";
          link.hidden = state.view === "admin" || state.publicPage !== area || Boolean(section && section !== selected);
        });
        if (enabled) document.querySelectorAll("[data-member-guide], [data-open-guide]").forEach(link => {
          const article = link.dataset.openGuide ?? new URL(link.getAttribute("href"), global.location.href).searchParams.get("guide") ?? "";
          const url = new URL(global.location.href);
          // Keep the entry path and login/display context, not unrelated dashboard filters.
          for (const key of [...url.searchParams.keys()]) if (!["ui","name","memberView","oauth","simulatedOAuth"].includes(key)) url.searchParams.delete(key);
          url.searchParams.set("page","my-space");
          url.searchParams.set("tab","guides");
          const guide = normalizeGuide(article);
          if (guide) url.searchParams.set("guide",guide);
          url.hash = "";
          link.href = url.href;
          link.removeAttribute("target");
          link.removeAttribute("rel");
        });
        let frame = byId("mySpaceAlertsFrame");
        // Destroy the previous browsing context when the real OAuth identity changes.
        // Never keep a former member's configuration or forms in the DOM.
        if (frame && loadedUser && loadedUser !== user) {
          const replacement = frame.cloneNode(false);
          replacement.removeAttribute("src");
          replacement.removeAttribute("style");
          frame.replaceWith(replacement);
          frame = replacement;
          frame.addEventListener("load",frameTrafficLoaded);
          loadedUser = "";
          alertsTrafficPath=null;
        }
        const selected = normalize(state.mySpaceSubtab);
        state.mySpaceSubtab = selected;
        const guidesVisible = active && selected === "guides";
        byId("mySpaceGuest").hidden = !active || Boolean(user) || guidesVisible;
        byId("mySpaceMember").hidden = !active || !user || guidesVisible;
        byId("mySpaceBack").hidden = !active || (!user && !guidesVisible) || selected === "home";
        page.querySelectorAll("[data-my-space-panel]").forEach(panel => {
          panel.hidden = !active || (panel.dataset.mySpacePanel !== "guides" && !user) || panel.dataset.mySpacePanel !== selected;
        });
        const guideFrame = byId("mySpaceGuidesFrame");
        const guide = normalizeGuide(state.mySpaceGuide);
        if (guidesVisible && guideFrame && loadedGuide !== guide) {
          guideTrafficPath=null;
          const url = new URL("/guides/", global.location.href);
          if (guide) url.searchParams.set("guide",guide);
          url.searchParams.set("embed","1");
          // A programmatic return to the catalogue/deep link should not add an extra
          // nested history entry to the dashboard's back/forward navigation.
          if (guideFrame.getAttribute("src")) {
            try { guideFrame.contentWindow.location.replace(url.href); }
            catch (_) { guideFrame.src = url.pathname + url.search; }
          } else guideFrame.src = url.pathname + url.search;
          loadedGuide = guide;
        } else if (!guidesVisible) {
          loadedGuide = null;
          guideTrafficPath=null;
        }
        if (guidesVisible) guideSizer?.schedule();
        preferences?.render(user,active && selected === "preferences");
        if (active && user && selected === "alerts" && frame && !loadedUser) {
          loadedUser = user;
          frame.src = "/emailalerts/";
        }
      }
      function select(value) {
        if (!active || (!authenticated() && !(state.mySpaceSubtab === "guides" && value === "home")) || normalize(value) !== value || value === state.mySpaceSubtab) return;
        const previous = state.mySpaceSubtab;
        state.mySpaceSubtab = value;
        state.mySpaceGuide = "";
        render(true);
        writeNavigationState();
        // Keep keyboard and mobile navigation anchored to the newly selected view.
        const target = value === "home"
          ? (previous==="recap"?byId("mySpaceRecapLink"):byId("mySpacePage").querySelector(`[data-my-space-subtab="${previous}"]`))
          : byId("mySpaceBack");
        if (target && !target.closest("[hidden]")) {
          target.focus({preventScroll:true});
          target.scrollIntoView({block:"nearest"});
        }
      }
      function bind() {
        byId("mySpaceGuidesFrame")?.addEventListener("load",frameTrafficLoaded);
        byId("mySpaceAlertsFrame")?.addEventListener("load",frameTrafficLoaded);
        guideSizer ||= createGuideFrameSizer(byId("mySpaceGuidesFrame"));
        byId("mySpacePage")?.querySelectorAll("[data-my-space-subtab]").forEach(button => {
          button.addEventListener("click", () => select(button.dataset.mySpaceSubtab));
        });
        byId("mySpaceSignIn")?.addEventListener("click", () => global.P2K_AUTH?.login?.());
      }
      return { render, select, bind, trafficPath };
    }
  };
})(window);
