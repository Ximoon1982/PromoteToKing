/* MS1: member-space navigation; the existing PRA endpoint owns all subscription data. */
(function registerMySpace(global) {
  "use strict";
  const modules = global.P2K_DASHBOARD_MODULES = global.P2K_DASHBOARD_MODULES || {};
  const normalize = value => ["alerts","recap","guides"].includes(value) ? value : "alerts";
  modules.mySpace = {
    normalize,
    create({state, byId, enabled, authenticated, identity, writeNavigationState}) {
      let loadedUser = "", active = false;
      function render(visible) {
        const tab = byId("dashboardMySpaceTab"), page = byId("mySpacePage");
        if (!tab || !page) return;
        active = enabled && visible;
        tab.hidden = !enabled;
        page.hidden = !active;
        const user = enabled && authenticated() ? String(identity()).toLowerCase() : "";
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
        page.querySelectorAll("[data-my-space-subtab]").forEach(button => {
          const chosen = button.dataset.mySpaceSubtab === selected;
          button.classList.toggle("is-active", chosen);
          button.setAttribute("aria-pressed", String(chosen));
        });
        page.querySelectorAll("[data-my-space-panel]").forEach(panel => {
          panel.hidden = !active || !user || panel.dataset.mySpacePanel !== selected;
        });
        if (active && user && selected === "alerts" && frame && !loadedUser) {
          loadedUser = user;
          frame.src = "/emailalerts/";
        }
      }
      function select(value) {
        if (!active || !authenticated() || normalize(value) !== value || value === state.mySpaceSubtab) return;
        state.mySpaceSubtab = value;
        render(true);
        writeNavigationState();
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
