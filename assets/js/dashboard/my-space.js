/* MS2: member-space card navigation; the existing PRA endpoint owns all subscription data. */
(function registerMySpace(global) {
  "use strict";
  const modules = global.P2K_DASHBOARD_MODULES = global.P2K_DASHBOARD_MODULES || {};
  const normalize = value => ["home","alerts","preferences","recap","guides"].includes(value) ? value : "home";
  const guideNames = new Set(["concept","welcome","dashboard","match-assistant","recruitment-alerts","points-ranks","achievements","team-matches","arenas-tournaments","hall-profile"]);
  const normalizeGuide = value => guideNames.has(value) ? value : "";
  modules.mySpace = {
    normalize, normalizeGuide,
    create({state, byId, enabled, authenticated, identity, writeNavigationState}) {
      let loadedUser = "", active = false, loadedGuide = null;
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
          loadedUser = "";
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
        }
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
        byId("mySpacePage")?.querySelectorAll("[data-my-space-subtab]").forEach(button => {
          button.addEventListener("click", () => select(button.dataset.mySpaceSubtab));
        });
        byId("mySpaceSignIn")?.addEventListener("click", () => global.P2K_AUTH?.login?.());
      }
      return { render, select, bind };
    }
  };
})(window);
