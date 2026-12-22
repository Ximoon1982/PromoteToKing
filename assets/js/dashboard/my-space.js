/* MS2: member-space card navigation; the existing PRA endpoint owns all subscription data. */
(function registerMySpace(global) {
  "use strict";
  const modules = global.P2K_DASHBOARD_MODULES = global.P2K_DASHBOARD_MODULES || {};
  const normalize = value => ["home","alerts","preferences","recap","guides"].includes(value) ? value : "home";
  modules.mySpace = {
    normalize,
    create({state, byId, enabled, authenticated, identity, writeNavigationState}) {
      let loadedUser = "", active = false;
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
          link.hidden = !user || state.view === "admin" || state.publicPage !== area || Boolean(section && section !== selected);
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
        byId("mySpaceGuest").hidden = !active || Boolean(user);
        byId("mySpaceMember").hidden = !active || !user;
        const selected = normalize(state.mySpaceSubtab);
        state.mySpaceSubtab = selected;
        byId("mySpaceBack").hidden = !active || !user || selected === "home";
        page.querySelectorAll("[data-my-space-panel]").forEach(panel => {
          panel.hidden = !active || !user || panel.dataset.mySpacePanel !== selected;
        });
        preferences?.render(user,active && selected === "preferences");
        if (active && user && selected === "alerts" && frame && !loadedUser) {
          loadedUser = user;
          frame.src = "/emailalerts/";
        }
      }
      function select(value) {
        if (!active || !authenticated() || normalize(value) !== value || value === state.mySpaceSubtab) return;
        const previous = state.mySpaceSubtab;
        state.mySpaceSubtab = value;
        render(true);
        writeNavigationState();
        // Keep keyboard and mobile navigation anchored to the newly selected view.
        const target = value === "home"
          ? (previous==="recap"?byId("mySpaceRecapLink"):byId("mySpacePage").querySelector(`[data-my-space-subtab="${previous}"]`))
          : byId("mySpaceBack");
        if (target) {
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
